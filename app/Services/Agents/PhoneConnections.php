<?php

namespace App\Services\Agents;

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Which phones have a live WebSocket right now? Asks the socket server (Reverb or Pusher) for
 * its occupied private-phone.* channels (Pusher HTTP API), so the answer is
 * what the socket server actually holds — not a guess from timestamps.
 */
class PhoneConnections
{
    protected const CACHE_SECONDS = 3;

    /**
     * Phone (agent device) ids with at least one live connection, or null
     * when the WebSocket server can't be reached.
     *
     * @return array<int, int>|null
     */
    public function connectedIds(): ?array
    {
        return Cache::remember('phone-connections', self::CACHE_SECONDS, function () {
            $driver = self::driver();
            if ($driver === null) {
                return null;
            }

            // Both list only occupied channels. Pusher gives subscription_count
            // only when "subscription counting" is on, so it isn't asked there.
            $query = ['filter_by_prefix' => 'private-phone.'];
            if ($driver === 'reverb') {
                $query['info'] = 'subscription_count';
            }

            try {
                $result = Broadcast::driver($driver)->getPusher()->get('/channels', $query, true);
            } catch (Throwable) {
                return null;
            }

            if (! is_array($result) || ! isset($result['channels'])) {
                return null;
            }

            $ids = [];
            foreach ((array) $result['channels'] as $name => $info) {
                if (preg_match('/^private-phone\.(\d+)$/', (string) $name, $m) && (int) (((array) $info)['subscription_count'] ?? 1) > 0) {
                    $ids[] = (int) $m[1];
                }
            }

            return $ids;
        });
    }

    /**
     * The phone socket server: "pusher" when BROADCAST_CONNECTION=pusher
     * (Pusher Channels), else "reverb". null when broadcasting is off (log/null).
     */
    public static function driver(): ?string
    {
        $default = (string) config('broadcasting.default');

        return match (config("broadcasting.connections.{$default}.driver")) {
            'pusher' => $default,
            'reverb' => $default,
            default => null,
        };
    }

    /** true / false, or null when the WebSocket server is down. */
    public function isConnected(int $phoneId): ?bool
    {
        $ids = $this->connectedIds();

        return $ids === null ? null : in_array($phoneId, $ids, true);
    }
}
