<?php

namespace App\Services;

use App\Models\Block;
use App\Models\Device;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * "Is this visitor blocked, at this scope?"
 *
 * A block targets an IP, a Device or a User. A User block also covers every
 * device that user has signed in on (devices.user_id) — so a blocked user
 * stays blocked after logging out on the same browser.
 *
 * Results are cached for a minute per (target, scope) — this runs on every
 * website request — and the cache is cleared whenever a block changes.
 */
class BlockGuard
{
    protected const CACHE_TTL_SECONDS = 60;

    /**
     * @param  User|null  $user  the account being acted on when it isn't the
     *                           signed-in user yet (sign-in attempts)
     */
    public function isBlocked(Request $request, string $scope, ?User $user = null): bool
    {
        $user ??= $request->user();

        // The superadmin can never be locked out of signing in / the panel.
        if ($user?->hasRole('superadmin') && in_array($scope, [Block::SCOPE_LOGIN, Block::SCOPE_ADMIN_PANEL], true)) {
            return false;
        }

        $ip = $request->ip();
        $device = $request->attributes->get('device');

        if ($ip && $this->ipBlocked($ip, $scope)) {
            return true;
        }

        if ($device instanceof Device) {
            if ($this->targetBlocked(Device::class, $device->id, $scope)) {
                return true;
            }
            if ($device->user_id && $this->targetBlocked(User::class, $device->user_id, $scope)) {
                return true;
            }
        }

        return $user !== null && $this->targetBlocked(User::class, $user->getKey(), $scope);
    }

    /** Is there an active block on this IP for the scope? (cached) */
    public function ipBlocked(string $ip, string $scope): bool
    {
        return $this->remember("ip:{$ip}:{$scope}", fn () => Block::applicable()->forScope($scope)
            ->where('ip_address', $ip)->exists());
    }

    public function targetBlocked(string $type, int $id, string $scope): bool
    {
        return $this->remember("target:{$type}:{$id}:{$scope}", fn () => Block::applicable()->forScope($scope)
            ->where('blockable_type', $type)->where('blockable_id', $id)->exists());
    }

    protected function remember(string $key, \Closure $callback): bool
    {
        return (bool) Cache::remember('block_guard:' . $key, self::CACHE_TTL_SECONDS, $callback);
    }

    /** Call after any block create / toggle / delete so it applies immediately. */
    public static function forgetBlock(Block $block): void
    {
        if ($block->ip_address) {
            static::forgetIp($block->ip_address);
        } elseif ($block->blockable_type && $block->blockable_id) {
            static::forget($block->blockable_type, (int) $block->blockable_id);
        }
    }

    public static function forget(string $type, int $id): void
    {
        foreach (Block::SCOPES as $scope) {
            Cache::forget("block_guard:target:{$type}:{$id}:{$scope}");
        }
    }

    public static function forgetIp(string $ip): void
    {
        foreach (Block::SCOPES as $scope) {
            Cache::forget("block_guard:ip:{$ip}:{$scope}");
        }
    }
}
