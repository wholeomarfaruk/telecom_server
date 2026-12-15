<?php

namespace App\Services\Agents;

use App\Models\AgentDevice;
use App\Services\Transactions\TransactionService;
use Illuminate\Support\Facades\Cache;

/**
 * What the phone does on its WebSocket, whoever the socket server is:
 *   - Reverb: listeners inside `php artisan reverb:start`
 *     (HandleAgentSocketMessage, RecordPhoneDisconnect)
 *   - Pusher: its webhook, POST /api/pusher/webhook (PusherWebhookController)
 *
 * Callers must already know the sender is subscribed to the channel
 * (Reverb: checked in the listener; Pusher: only subscribers of a private
 * channel can send client events on it).
 */
class PhoneSocketEvents
{
    /**
     * An event the phone sent on its channel, e.g. "client-app-received" on
     * "private-phone.4". "client-app-…" (Pusher) == "app-…" (raw socket).
     * Returns false when it isn't a phone event (ignored).
     */
    public function clientEvent(string $channel, string $event, mixed $data): bool
    {
        $name = preg_replace('/^client-/', '', $event);
        if (! str_starts_with($name, 'app-')) {
            return false;
        }

        $agentId = $this->phoneId($channel);
        if ($agentId === null) {
            return false;
        }

        $agent = AgentDevice::find($agentId);
        if (! $agent?->isApproved()) {
            return false;
        }

        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        app(AgentMessenger::class)->receive($agent, $name, is_array($data) ? $data : []);

        return true;
    }

    /**
     * The last connection left private-phone.{id} (app closed, network lost,
     * phone off) → remember when, and move a job it was running to Check.
     */
    public function channelVacated(string $channel): void
    {
        $agentId = $this->phoneId($channel);
        if ($agentId === null) {
            return;
        }

        AgentDevice::whereKey($agentId)->update(['ws_disconnected_at' => now()]);
        Cache::forget('phone-connections');

        // A job it was running → Check now (staff decide: Resolve or Send again).
        if ($phone = AgentDevice::find($agentId)) {
            app(TransactionService::class)->phoneLost($phone);
        }
    }

    /** A phone joined its channel (the auth already stamped ws_connected_at). */
    public function channelOccupied(string $channel): void
    {
        if ($this->phoneId($channel) !== null) {
            Cache::forget('phone-connections');
        }
    }

    protected function phoneId(string $channel): ?int
    {
        return preg_match('/^private-phone\.(\d+)$/', $channel, $m) ? (int) $m[1] : null;
    }
}
