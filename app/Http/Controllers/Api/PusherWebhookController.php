<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Agents\PhoneSocketEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * POST /api/pusher/webhook — Pusher Channels webhooks, used when
 * BROADCAST_CONNECTION=pusher (hosting that can't run Reverb).
 *
 * With Reverb the server sees the phone's socket frames itself; with Pusher
 * they only reach us through these webhooks:
 *   client_event      the phone sent "client-app-…" on private-phone.{id}
 *   channel_vacated   the phone's last connection left (disconnect)
 *   channel_occupied  the phone joined
 *
 * Pusher dashboard → App settings: turn on "Enable client events"; Webhooks:
 * add this URL with Client events + Channel existence, batching on.
 *
 * Signed with the app secret (X-Pusher-Key / X-Pusher-Signature = HMAC-SHA256
 * of the raw body). Any non-2xx makes Pusher retry, so one bad event is
 * reported but doesn't fail the batch.
 */
class PusherWebhookController extends Controller
{
    public function __invoke(Request $request, PhoneSocketEvents $events): JsonResponse
    {
        $key = (string) config('broadcasting.connections.pusher.key');
        $secret = (string) config('broadcasting.connections.pusher.secret');
        $body = $request->getContent();

        if ($key === '' || $secret === ''
            || ! hash_equals($key, (string) $request->header('X-Pusher-Key'))
            || ! hash_equals(hash_hmac('sha256', $body, $secret), (string) $request->header('X-Pusher-Signature'))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $payload = json_decode($body, true);

        foreach ((array) ($payload['events'] ?? []) as $event) {
            if (! is_array($event)) {
                continue;
            }

            $channel = (string) ($event['channel'] ?? '');

            try {
                match ($event['name'] ?? null) {
                    'client_event' => $events->clientEvent($channel, (string) ($event['event'] ?? ''), $event['data'] ?? []),
                    'channel_vacated' => $events->channelVacated($channel),
                    'channel_occupied' => $events->channelOccupied($channel),
                    default => null,
                };
            } catch (Throwable $e) {
                report($e);
            }
        }

        return response()->json(['ok' => true]);
    }
}
