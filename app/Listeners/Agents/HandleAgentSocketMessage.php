<?php

namespace App\Listeners\Agents;

use App\Models\AgentDevice;
use App\Services\Agents\AgentMessenger;
use Laravel\Reverb\Events\MessageReceived;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Throwable;

/**
 * Runs inside the Reverb server (php artisan reverb:start) for every frame a
 * client sends. Picks out the app's events on a phone channel —
 *   { "event": "app-received", "channel": "private-phone.4", "data": { "msg_id": "…" } }
 * — and hands them to AgentMessenger. Event names are "app-…"; Pusher client
 * libraries require a "client-" prefix, so "client-app-…" is accepted too.
 *
 * Reverb still fires MessageReceived when it refused a client event (not a
 * member of the channel), so membership is checked again here: only a
 * connection that subscribed to private-phone.{id} — which needs an approved
 * agent's token, see routes/channels.php — can speak for that agent.
 */
class HandleAgentSocketMessage
{
    public function handle(MessageReceived $event): void
    {
        try {
            $frame = json_decode($event->message, true);

            if (! is_array($frame)) {
                return;
            }

            // "client-app-received" (Pusher libraries) == "app-received" (raw socket).
            $name = preg_replace('/^client-/', '', (string) ($frame['event'] ?? ''));
            if (! str_starts_with($name, 'app-')) {
                return;
            }

            if (! preg_match('/^private-phone\.(\d+)$/', (string) ($frame['channel'] ?? ''), $m)) {
                return;
            }

            $channel = app(ChannelManager::class)->for($event->connection->app())->find($frame['channel']);
            if (! $channel?->find($event->connection)) {
                return;
            }

            $agent = AgentDevice::find((int) $m[1]);
            if (! $agent?->isApproved()) {
                return;
            }

            $data = $frame['data'] ?? [];
            if (is_string($data)) {
                $data = json_decode($data, true);
            }

            app(AgentMessenger::class)->receive($agent, $name, is_array($data) ? $data : []);
        } catch (Throwable $e) {
            // Never let app logic take down the socket server.
            report($e);
        }
    }
}
