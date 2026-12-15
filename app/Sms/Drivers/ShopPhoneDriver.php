<?php

namespace App\Sms\Drivers;

use App\Models\AgentSim;
use App\Services\Agents\AgentMessenger;
use App\Services\Agents\PhoneConnections;
use App\Sms\Contracts\SmsGatewayInterface;
use App\Sms\DTO\SmsMessage;
use App\Sms\DTO\SmsResponse;

/**
 * SMS gateway "Shop phone SIM": the server tells one of the shop's own
 * phones (WebSocket, message "sms.send") to send the SMS from a SIM.
 *
 *  - SIM: the one in $message->meta['agent_sim_id'], else the first SIM with
 *    "SMS on" whose number matched, on an approved phone that is connected
 *  - the SMS log starts as "queued"; the phone reports "app-sms-status"
 *    (sent / failed) and AgentMessenger updates the log
 */
class ShopPhoneDriver implements SmsGatewayInterface
{
    public const KEY = 'shop_phone';

    public function __construct(array $credentials = [], array $options = [])
    {
    }

    public function send(SmsMessage $message): SmsResponse
    {
        $sim = isset($message->meta['agent_sim_id'])
            ? AgentSim::with('agentDevice')->find($message->meta['agent_sim_id'])
            : $this->pickSim();

        if (! $sim) {
            return SmsResponse::failure(self::KEY, 'no_phone', 'No connected phone has a SIM with SMS on.');
        }
        if (! $sim->isUsable()) {
            return SmsResponse::failure(self::KEY, 'sim_not_ready', "SIM {$sim->slot} can't send: it must be on, matched, and on an approved phone.");
        }
        if (! app(PhoneConnections::class)->isConnected($sim->agent_device_id)) {
            return SmsResponse::failure(self::KEY, 'phone_offline', "{$sim->agentDevice->nickname} is not connected right now.");
        }

        $sent = app(AgentMessenger::class)->send($sim->agentDevice, 'sms.send', [
            'slot' => $sim->slot,
            'to' => AgentSim::normalize($message->to) ?? $message->to,
            'text' => $message->message,
        ]);

        if ($sent->error) {
            return SmsResponse::failure(self::KEY, 'socket_unreachable', 'The WebSocket server is not reachable.');
        }

        return SmsResponse::success(self::KEY, $sent->msg_id, 'queued', providerResponse: [
            'phone' => $sim->agentDevice->nickname,
            'slot' => $sim->slot,
            'from' => $sim->msisdn,
        ]);
    }

    public function sendBulk(array $messages): array
    {
        return array_map(fn (SmsMessage $m) => $this->send($m), $messages);
    }

    /** First ready SMS SIM on a connected phone, or null. */
    public function pickSim(): ?AgentSim
    {
        $live = app(PhoneConnections::class)->connectedIds() ?? [];

        return AgentSim::with('agentDevice')
            ->where('sms_enabled', true)
            ->where('is_active', true)
            ->where('match_status', AgentSim::MATCHED)
            ->whereIn('agent_device_id', $live)
            ->orderBy('id')
            ->get()
            ->first(fn (AgentSim $sim) => $sim->isUsable());
    }

    public function getBalance(): SmsResponse
    {
        return SmsResponse::failure(self::KEY, 'not_supported', 'SMS cost comes from the SIM balance.');
    }

    public function testConnection(): SmsResponse
    {
        $sim = $this->pickSim();

        return $sim
            ? SmsResponse::success(self::KEY, status: 'ok', providerResponse: ['phone' => $sim->agentDevice->nickname, 'slot' => $sim->slot])
            : SmsResponse::failure(self::KEY, 'no_phone', 'No connected phone has a SIM with SMS on.');
    }

    public function validateCredentials(): SmsResponse
    {
        return $this->testConnection();
    }

    public function getStatus(): array
    {
        return ['online' => $this->pickSim() !== null, 'last_checked_at' => now()->toIso8601String()];
    }

    public function supportedFeatures(): array
    {
        return ['bulk' => true, 'delivery_status' => true, 'balance_check' => false, 'sender_id' => false];
    }

    public static function meta(): array
    {
        return [
            'key' => self::KEY,
            'label' => 'Shop phone SIM',
            'version' => '1.0.0',
            'fields' => [],
        ];
    }
}
