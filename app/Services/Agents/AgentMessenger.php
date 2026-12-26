<?php

namespace App\Services\Agents;

use App\Events\Agents\AgentMessageEvent;
use App\Models\AgentDevice;
use App\Models\AgentMessage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Server ↔ agent messaging over the WebSocket, with acknowledgements.
 *
 *  send()        logs the message (status "sent") and broadcasts it on
 *                private-phone.{id}; the app must answer "app-received"
 *                with the same msg_id
 *  ack()         marks it delivered — via the socket (app-received, see
 *                HandleAgentSocketMessage) or HTTP (POST /api/phone/received)
 *  retryUnacked  re-sends an unacked message with the SAME msg_id (the app
 *                ignores ids it already handled, ACKing again); after
 *                agents.messaging.max_attempts it is marked failed
 */
class AgentMessenger
{
    public function send(AgentDevice $agent, string $type, array $data = [], ?string $msgId = null): AgentMessage
    {
        $message = AgentMessage::create([
            'msg_id' => $msgId ?? (string) Str::uuid(),
            'agent_device_id' => $agent->id,
            'direction' => AgentMessage::OUT,
            'type' => $type,
            'payload' => $data,
            'status' => AgentMessage::SENT,
            'attempts' => 0,
        ]);

        $this->deliver($message);

        return $message;
    }

    /** One broadcast attempt. A down WebSocket server marks the attempt, it doesn't throw. */
    public function deliver(AgentMessage $message): AgentMessage
    {
        $message->forceFill(['attempts' => $message->attempts + 1, 'sent_at' => now(), 'error' => null]);

        try {
            broadcast(new AgentMessageEvent($message, $this->secretsFor($message)));
        } catch (Throwable $e) {
            $message->error = 'Broadcast failed: ' . mb_substr($e->getMessage(), 0, 500);
        }

        $message->save();

        return $message;
    }

    /**
     * Secrets that travel with a message but are never stored in the message
     * log: the wallet PIN of a job (looked up again on every resend).
     */
    protected function secretsFor(AgentMessage $message): array
    {
        if ($message->type !== 'job.assign') {
            return [];
        }

        $tx = \App\Models\Transaction::with(['account', 'action'])->where('job_msg_id', $message->msg_id)->first();
        if (! $tx) {
            // A "check balance" / "check offers" job: its account's PIN, when its action types it.
            $pin = \App\Services\Transactions\BalanceChecks::pinFor($message->msg_id) ?? \App\Services\Transactions\OfferChecks::pinFor($message->msg_id);

            return $pin ? ['pin' => $pin] : [];
        }

        // Only when the action types the PIN (ServiceAction::usesPin) — never more often than needed.
        return $tx->runUsesPin() && $tx->account?->pin ? ['pin' => $tx->account->pin] : [];
    }

    /** Idempotent. Only the agent the message was sent to can ACK it. */
    public function ack(AgentDevice $agent, string $msgId, string $via): ?AgentMessage
    {
        $message = AgentMessage::where('msg_id', $msgId)
            ->where('agent_device_id', $agent->id)
            ->where('direction', AgentMessage::OUT)
            ->first();

        if ($message && $message->status !== AgentMessage::ACKED) {
            $message->update(['status' => AgentMessage::ACKED, 'acked_at' => now(), 'ack_via' => $via, 'error' => null]);

            // A job reached the phone → the transaction is processing.
            if ($message->type === 'job.assign') {
                app(\App\Services\Transactions\TransactionService::class)->markProcessing($message);
            }
        }

        return $message;
    }

    /** A client event from the agent's socket (already verified as a channel member). */
    public function receive(AgentDevice $agent, string $event, array $data): void
    {
        $agent->forceFill(['last_seen_at' => now()])->save();

        // "app-received": the app got one of our messages.
        if ($event === 'app-received') {
            if (is_string($data['msg_id'] ?? null)) {
                $this->ack($agent, $data['msg_id'], 'socket');
            }

            return;
        }

        // "app-sms": { id, slot, from, body, received_at } — an SMS the phone received.
        // Stored in the SMS inbox only (not in this log — it would just duplicate it).
        if ($event === 'app-sms') {
            $this->recordIncomingSms($agent, $data);

            return;
        }

        // "app-job-result": { msg_id | transaction, status: successful|failed|waiting, response, trx_id?, balance? }
        if ($event === 'app-job-result') {
            app(\App\Services\Transactions\TransactionService::class)->applyResult($agent, $data);
        }

        // "app-job-status": { msg_id | transaction, state: queued|running|done|unknown, position?, note? }
        if ($event === 'app-job-status') {
            app(\App\Services\Transactions\TransactionService::class)->applyJobStatus($agent, $data);
        }

        // "app-need-input": { msg_id, input_id, screen, seconds } — a USSD list, staff choose.
        if ($event === 'app-need-input') {
            app(\App\Services\Transactions\TransactionService::class)->askStaff($agent, $data);
        }

        // "app-balance": { slot, wallet, balance } — the phone read a wallet balance.
        if ($event === 'app-balance') {
            $this->recordBalance($agent, (int) ($data['slot'] ?? 0), (string) ($data['wallet'] ?? ''), $data['balance'] ?? null);
        }

        // "app-sms-status": { msg_id, status: sent|failed, error? } for an sms.send we asked for.
        if ($event === 'app-sms-status') {
            $this->recordSmsStatus($data);
        }

        // Everything (app-sent, app-balance, app-sms-status …) is logged; jobs come in the next phase.
        AgentMessage::create([
            // Own id: the payload's msg_id usually points at OUR message (app-sms-status …).
            'msg_id' => (string) Str::uuid(),
            'agent_device_id' => $agent->id,
            'direction' => AgentMessage::IN,
            'type' => mb_substr($event, 0, 50),
            'payload' => $data,
            'status' => AgentMessage::RECEIVED,
            'sent_at' => now(),
        ]);
    }

    /**
     * Balance of one account (this phone's SIM in `slot` × wallet code), as
     * reported by the app. Returns the account, or null if there is none.
     */
    public function recordBalance(AgentDevice $agent, int $slot, string $walletCode, mixed $balance): ?\App\Models\AgentSimService
    {
        if (! is_numeric($balance) || (float) $balance < 0 || $slot < 1 || $walletCode === '') {
            return null;
        }

        $account = \App\Models\AgentSimService::query()
            ->whereHas('sim', fn ($q) => $q->where('agent_device_id', $agent->id)->where('slot', $slot))
            ->whereHas('service', fn ($q) => $q->where('code', $walletCode))
            ->first();

        $account?->setBalance($balance, 'app');

        return $account;
    }

    /** Store an SMS the phone received, once (see IncomingSms for duplicate rules). */
    public function recordIncomingSms(AgentDevice $agent, array $data): array
    {
        return app(IncomingSms::class)->record($agent, $data);
    }

    /** Update the SMS log of an sms.send the phone finished. */
    public function recordSmsStatus(array $data): void
    {
        $status = $data['status'] ?? null;
        if (! is_string($data['msg_id'] ?? null) || ! in_array($status, ['sent', 'failed'], true)) {
            return;
        }

        $updated = static::applySmsStatus($data['msg_id'], $status, $data['error'] ?? null);

        // The phone can answer before the SMS log row is written (it is saved
        // after the driver returns) — keep the answer for SmsLog to pick up.
        if ($updated === 0) {
            \Illuminate\Support\Facades\Cache::put('sms-status:' . $data['msg_id'], ['status' => $status, 'error' => $data['error'] ?? null], now()->addMinutes(10));
        }
    }

    /** Set the final status on the "Shop phone SIM" SMS log row. Returns rows changed. */
    public static function applySmsStatus(string $msgId, string $status, ?string $error = null): int
    {
        return \App\Models\SmsLog::where('driver_key', \App\Sms\Drivers\ShopPhoneDriver::KEY)
            ->where('message_id', $msgId)
            ->update([
                'status' => $status,
                'sent_at' => $status === 'sent' ? now() : null,
                'error_message' => $status === 'failed' ? mb_substr((string) ($error ?: 'Failed on the phone'), 0, 250) : null,
                'updated_at' => now(),
            ]);
    }

    /** Re-send overdue unacked messages; give up after max attempts. Returns [resent, failed]. */
    public function retryUnacked(): array
    {
        $timeout = (int) config('agents.messaging.ack_timeout_seconds', 10);
        $max = (int) config('agents.messaging.max_attempts', 3);
        $resent = $failed = 0;

        AgentMessage::with('agentDevice')
            ->where('direction', AgentMessage::OUT)
            ->where('status', AgentMessage::SENT)
            ->where('sent_at', '<=', now()->subSeconds($timeout))
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->each(function (AgentMessage $message) use ($max, &$resent, &$failed) {
                if ($message->attempts >= $max || ! $message->agentDevice?->isApproved()) {
                    $message->update(['status' => AgentMessage::FAILED, 'error' => $message->error ?? 'No reply after ' . $message->attempts . ' tries']);
                    $failed++;

                    // The phone never got the SMS request → that SMS failed.
                    if ($message->type === 'sms.send') {
                        static::applySmsStatus($message->msg_id, 'failed', 'The phone did not receive the request.');
                    }
                    if ($message->type === 'job.assign') {
                        app(\App\Services\Transactions\TransactionService::class)->deliveryFailed($message);
                    }

                    return;
                }

                $this->deliver($message);
                $resent++;
            });

        return [$resent, $failed];
    }
}
