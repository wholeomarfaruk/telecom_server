<?php

namespace App\Services\Transactions;

use App\Models\AgentSimService;
use App\Models\BalanceCheck;
use App\Models\PhoneSms;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Services\Agents\AgentMessenger;
use App\Services\Agents\PhoneConnections;
use Illuminate\Support\Str;
use Throwable;

/**
 * A wallet SMS whose balance doesn't add up. Usually something was done on the
 * wallet app (it sends no SMS); sometimes the SMS is fake. The wallet itself
 * knows: the phone runs the wallet's "check_balance" action (Admin → Services →
 * wallet → action with code check_balance: *247# → My bKash → Check Balance → PIN)
 * and reports the real balance.
 *
 *  real = the SMS's balance → the SMS is genuine: its flag is cleared (a cash out
 *         it made no longer waits for a check; a request it pays is confirmed).
 *         What the SMS says the balance was before it, minus what we had, moved
 *         without an SMS: a "gap" for staff to explain (screenshot / by hand).
 *  real ≠ the SMS's balance → "mismatch": the SMS may be fake, it stays flagged.
 *
 * Without such an action nothing is dialled; the gap still shows for staff.
 */
class BalanceChecks
{
    public const ACTION = 'check_balance';

    /** One check per account at a time; a new gap within this many seconds reuses it. */
    protected const SPACING_SECONDS = 120;

    /** A job not answered in this time is failed. */
    protected const ANSWER_SECONDS = 300;

    /** @param  array{problem: string, account: AgentSimService, before: float, after: float, amount: float, direction: string}  $gap */
    public function afterGap(PhoneSms $sms, array $gap): ?BalanceCheck
    {
        $account = $gap['account'];
        // What the SMS says the balance was just before it: its balance, without its own amount, fee and commission.
        $parsed = app(WalletSmsParser::class)->parse($sms->body) ?? [];
        $fee = (float) ($parsed['fee'] ?? 0);
        $commission = (float) ($parsed['commission'] ?? 0);
        $smsBefore = round($gap['direction'] === '+'
            ? $gap['after'] - $gap['amount'] - $commission + $fee
            : $gap['after'] + $gap['amount'] + $fee - $commission, 2);

        $check = BalanceCheck::create([
            'agent_sim_service_id' => $account->id,
            'phone_sms_id' => $sms->id,
            'status' => BalanceCheck::PENDING,
            'reason' => mb_substr($gap['problem'], 0, 250),
            'our_balance' => $gap['before'],
            'sms_before' => $smsBefore,
            'sms_balance' => $gap['after'],
            'gap' => round($smsBefore - $gap['before'], 2),
        ]);

        // A check already on its way answers this one too.
        $running = BalanceCheck::where('agent_sim_service_id', $account->id)->where('status', BalanceCheck::PENDING)
            ->whereNotNull('msg_id')->where('id', '!=', $check->id)
            ->where('created_at', '>=', now()->subSeconds(self::SPACING_SECONDS))->exists();
        if ($running) {
            return $check;
        }

        return $this->dial($check);
    }

    /** Staff asked ("Check now"): the wallet's real balance against ours. */
    public function checkNow(AgentSimService $account): BalanceCheck
    {
        return $this->dial(BalanceCheck::create([
            'agent_sim_service_id' => $account->id,
            'status' => BalanceCheck::PENDING,
            'reason' => 'Checked by hand',
            'our_balance' => $account->balance,
        ]));
    }

    /** Send the "check_balance" job to the phone that holds the account. */
    public function dial(BalanceCheck $check): BalanceCheck
    {
        $account = AgentSimService::with(['sim.agentDevice', 'service'])->find($check->agent_sim_service_id);
        $action = $account ? static::actionFor($account) : null;
        $phone = $account?->sim?->agentDevice;
        if (! $action || ! $phone) {
            $check->update(['status' => BalanceCheck::NO_ACTION, 'done_at' => now()]);

            return $check;
        }
        if (app(PhoneConnections::class)->isConnected($phone->id) === false) {
            $check->update(['status' => BalanceCheck::FAILED, 'response' => 'The phone is not connected.', 'done_at' => now()]);

            return $check;
        }

        $msgId = (string) Str::uuid();
        $check->update(['msg_id' => $msgId]);
        $vars = ['msisdn' => '', 'number' => '', 'account' => '', 'contact' => '', 'amount' => '', 'type' => (string) $account->account_kind, 'reference' => ''];
        $fill = fn (array $list) => collect($list)->map(fn ($s) => isset($s['value']) && is_string($s['value']) ? ['value' => TransactionService::render($s['value'], $vars)] + $s : $s)->all();

        app(AgentMessenger::class)->send($phone, 'job.assign', [
            'transaction' => null,
            'purpose' => 'balance',
            'slot' => $account->sim->slot,
            'wallet' => $account->service->code,
            'action' => $action->code,
            'ussd_code' => TransactionService::render((string) $action->ussd_code, $vars),
            'account_type' => $account->account_kind,
            'steps' => $fill($action->stepsFor($account->account_kind)),
            'rules' => $fill($action->allRules()),
            'timeout_seconds' => $action->timeout_seconds,
            ...TransactionService::jobGuards(),
            'requires_pin' => $action->usesPin($account->account_kind),
        ], $msgId);

        return $check->fresh();
    }

    public static function actionFor(AgentSimService $account): ?ServiceAction
    {
        return ServiceAction::where('service_id', $account->service_id)->where('code', self::ACTION)->where('is_active', true)->first();
    }

    /** The PIN a check job types (AgentMessenger adds it to the broadcast only). */
    public static function pinFor(string $msgId): ?string
    {
        $check = BalanceCheck::where('msg_id', $msgId)->first();
        $account = $check ? AgentSimService::find($check->agent_sim_service_id) : null;
        $action = $account ? static::actionFor($account) : null;

        return $action?->usesPin($account->account_kind) ? $account->pin : null;
    }

    /** The phone's answer to a check job ("app-job-result"). False: not a check job. */
    public function applyResult(array $data): bool
    {
        $msgId = is_string($data['msg_id'] ?? null) ? $data['msg_id'] : null;
        $check = $msgId ? BalanceCheck::where('msg_id', $msgId)->first() : null;
        if (! $check) {
            return false;
        }
        if ($check->status !== BalanceCheck::PENDING) {
            return true;   // answered already
        }

        $response = mb_substr(trim((string) ($data['response'] ?? '') . "\n" . (string) ($data['reason'] ?? '')), 0, 2000);
        $real = isset($data['balance']) && is_numeric($data['balance']) ? (float) $data['balance']
            : (app(WalletSmsParser::class)->parse((string) ($data['response'] ?? ''))['balance'] ?? null);

        if (($data['status'] ?? null) === 'failed' || $real === null) {
            $check->update(['status' => BalanceCheck::FAILED, 'response' => $response ?: null, 'done_at' => now()]);
            $this->alert($check, 'Balance check failed — check the balance on the wallet by hand (*247#).');

            return true;
        }

        $this->settle($check, round($real, 2), $response);

        return true;
    }

    /** The real balance is known: every check of this account waiting for it is answered. */
    protected function settle(BalanceCheck $answered, float $real, string $response): void
    {
        $account = AgentSimService::find($answered->agent_sim_service_id);
        $account?->setBalance($real, 'ussd');

        $waiting = BalanceCheck::where('agent_sim_service_id', $answered->agent_sim_service_id)->where('status', BalanceCheck::PENDING)
            ->where('created_at', '<=', $answered->created_at->copy()->addSeconds(self::SPACING_SECONDS))->orderBy('id')->get();

        // Several SMS that didn't add up (each after the gap): the gap is counted once, each SMS from the one before.
        $previous = null;
        foreach ($waiting as $check) {
            if ($check->sms_balance === null) {
                // "Check now": no SMS to judge — only what we had against the real one.
                $diff = $check->our_balance !== null ? round($real - (float) $check->our_balance, 2) : 0.0;
                $check->update(['real_balance' => $real, 'gap' => $diff, 'response' => $check->is($answered) ? ($response ?: null) : null,
                    'status' => abs($diff) >= 1 ? BalanceCheck::GAP : BalanceCheck::DONE, 'done_at' => now()]);

                continue;
            }
            $sms = $check->phone_sms_id ? PhoneSms::find($check->phone_sms_id) : null;
            // The SMS is genuine when the wallet's balance is its balance — or a later SMS's (more came since).
            $later = $sms ? PhoneSms::where('agent_device_id', $sms->agent_device_id)->where('slot', $sms->slot)->where('id', '>=', $sms->id)
                ->where('sender', $sms->sender)->latest('id')->limit(20)->get()
                ->map(fn (PhoneSms $s) => app(WalletSmsParser::class)->parse($s->body)['balance'] ?? null)->filter(fn ($b) => $b !== null) : collect();
            $genuine = abs((float) $check->sms_balance - $real) < 0.01 || $later->contains(fn ($b) => abs((float) $b - $real) < 0.01);

            $gap = $genuine && $previous !== null ? round((float) $check->sms_before - $previous, 2) : round((float) $check->gap, 2);
            if ($genuine) {
                $previous = (float) $check->sms_balance;
            }
            $check->update([
                'gap' => $gap,
                'real_balance' => $real,
                'response' => $check->is($answered) ? ($response ?: null) : null,
                'status' => ! $genuine ? BalanceCheck::MISMATCH : (abs($gap) >= 1 ? BalanceCheck::GAP : BalanceCheck::DONE),
                'done_at' => now(),
            ]);

            if (! $genuine) {
                $this->alert($check, sprintf('The wallet says ৳%s but the SMS said ৳%s — the SMS may be FAKE. Don\'t pay before you check.', number_format($real, 2), number_format((float) $check->sms_balance, 2)));

                continue;
            }
            if ($sms) {
                $this->trust($sms, $account);
            }
            if (abs($gap) >= 1) {
                $this->alert($check, sprintf('৳%s %s %s without an SMS (done on the wallet app?). Add it from a screenshot or by hand.',
                    number_format(abs($gap), 2), $gap < 0 ? 'went out of' : 'came into', TransactionService::accountLabel($account?->loadMissing('sim.agentDevice', 'service'))));
            }
        }
    }

    /** The wallet confirmed this SMS: clear its doubt and finish what it was holding back. */
    protected function trust(PhoneSms $sms, ?AgentSimService $account): void
    {
        $outcome = $sms->outcome;
        $sms->forceFill(['flag' => null, 'flag_reason' => null])->saveQuietly();
        app(SmsGuard::class)->learnSmsc($account, $sms->smsc);

        // A cash out it made: no longer waits for a person's check.
        Transaction::where('phone_sms_id', $sms->id)->where('kind', Transaction::KIND_CASH_OUT)->whereNull('verified_at')->whereNotNull('flag_reason')
            ->get()->each(function (Transaction $tx) {
                $tx->update(['verified_at' => now()]);
                app(TransactionService::class)->addNote($tx, 'Genuine: the wallet\'s own balance (USSD) matches this SMS', ['balance' => (float) $tx->balance_after]);
            });

        // A request it pays ("suspicious" kept it waiting): read the SMS again, now the balance fits.
        if ($outcome === 'suspicious') {
            try {
                app(SmsTransactions::class)->safelyProcess($sms->fresh());
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Check jobs the phone never answered. */
    public function expire(): int
    {
        return BalanceCheck::where('status', BalanceCheck::PENDING)
            ->where('updated_at', '<', now()->subSeconds(self::ANSWER_SECONDS))
            ->update(['status' => BalanceCheck::FAILED, 'response' => 'The phone did not answer the balance check.', 'done_at' => now()]);
    }

    /** Staff explained a gap (entry added, or it was nothing to book). */
    /** What of the gap no entry explains yet. */
    public static function remaining(BalanceCheck $check): float
    {
        return round(abs((float) $check->gap) - (float) $check->covered, 2);
    }

    /**
     * The gap this money belongs to, time-wise: an open gap of the account, the same
     * way (out / in), that showed up after it was done, with at least this much still
     * missing — the earliest such. E.g. ৳1000 → two ৳200 app sends → a ৳100 SMS says
     * ৳500: one ৳400 gap; each ৳200 receipt or late SMS from before it goes into it.
     */
    public function gapFor(AgentSimService $account, string $direction, float $amount, ?\DateTimeInterface $at = null): ?BalanceCheck
    {
        if ($amount <= 0) {
            return null;
        }

        return BalanceCheck::where('agent_sim_service_id', $account->id)->whereIn('status', BalanceCheck::OPEN)
            ->where('created_at', '>=', now()->subDays(3))
            ->when($at, fn ($q) => $q->where('created_at', '>=', \Illuminate\Support\Carbon::instance($at)->subMinutes(5)))
            ->orderBy('id')->get()
            ->first(fn (BalanceCheck $c) => ($direction === '-' ? (float) $c->gap < 0 : (float) $c->gap > 0)
                && static::remaining($c) >= $amount - 0.01);
    }

    /** Money found for a gap (a receipt, a late SMS): counted in; all found = sorted. */
    public function cover(BalanceCheck $check, float $amount, string $note, ?\App\Models\User $by = null): void
    {
        $covered = round((float) $check->covered + min($amount, max(0.0, static::remaining($check))), 2);
        $left = round(abs((float) $check->gap) - $covered, 2);
        $notes = trim(($check->explained_note ? $check->explained_note . ' · ' : '') . $note);
        $check->update(['covered' => $covered, 'explained_note' => mb_substr($notes, -250)]
            + ($left < 1 ? ['status' => BalanceCheck::EXPLAINED, 'explained_by' => $by?->id] : []));
    }

    public function explain(BalanceCheck $check, \App\Models\User $by, ?string $note = null): void
    {
        $check->update(['status' => BalanceCheck::EXPLAINED, 'explained_by' => $by->id, 'explained_note' => $note ? mb_substr($note, 0, 250) : null]);
    }

    protected function alert(BalanceCheck $check, string $message): void
    {
        try {
            \App\Notifications\AdminAlert::toHoldersOf('transaction.manage', mb_substr($message, 0, 250), route('admin.transactions.pos'), 'warning');
        } catch (Throwable $e) {
            report($e);
        }
    }
}
