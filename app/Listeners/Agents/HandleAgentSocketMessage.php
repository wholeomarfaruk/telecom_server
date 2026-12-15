<?php

namespace App\Listeners\Agents;

use App\Services\Agents\PhoneSocketEvents;
use Laravel\Reverb\Events\MessageReceived;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Throwable;

/**
 * Runs inside the Reverb server (php artisan reverb:start) for every frame a
 * client sends. Picks out the app's events on a phone channel —
 *   { "event": "client-app-received", "channel": "private-phone.4", "data": { "msg_id": "…" } }
 * — and hands them to PhoneSocketEvents (the Pusher webhook does the same).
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

            $name = (string) ($frame['event'] ?? '');
            $channelName = (string) ($frame['channel'] ?? '');

            if (! str_starts_with(preg_replace('/^client-/', '', $name), 'app-')
                || ! str_starts_with($channelName, 'private-phone.')) {
                return;
            }

            $channel = app(ChannelManager::class)->for($event->connection->app())->find($channelName);
            if (! $channel?->find($event->connection)) {
                return;
            }

            app(PhoneSocketEvents::class)->clientEvent($channelName, $name, $frame['data'] ?? []);
        } catch (Throwable $e) {
            // Never let app logic take down the socket server.
            report($e);
        }
    }
}
