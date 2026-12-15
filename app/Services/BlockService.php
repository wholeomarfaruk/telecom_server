<?php

namespace App\Services;

use App\Models\Block;
use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Create / toggle / delete access blocks (Admin → Devices). Clears the
 * BlockGuard cache so changes apply on the next request, writes the
 * activity log, and refuses blocks that would lock the acting admin out.
 */
class BlockService
{
    /**
     * @param  Model|string  $target  Device, User, or an IP address string
     */
    public function create(Model|string $target, string $scope, ?string $reason = null, mixed $expiresAt = null): Block
    {
        if (! in_array($scope, Block::SCOPES, true)) {
            throw new InvalidArgumentException('Unknown block scope.');
        }

        $this->guardSelfLockout($target, $scope);

        $attributes = is_string($target)
            ? ['ip_address' => $this->validIp($target)]
            : ['blockable_type' => $target->getMorphClass(), 'blockable_id' => $target->getKey()];

        $block = Block::create($attributes + [
            'scope' => $scope,
            'reason' => $reason ?: null,
            'blocked_by' => auth()->id(),
            'expires_at' => $expiresAt ?: null,
            'is_active' => true,
        ]);

        BlockGuard::forgetBlock($block);

        activity('blocks')->causedBy(auth()->user())->performedOn($block)->event('created')
            ->withProperties(['target' => $block->targetLabel(), 'scope' => $scope, 'expires_at' => $block->expires_at])
            ->log("Blocked {$block->targetType()} {$block->targetLabel()} ({$block->scopeLabel()})");

        return $block;
    }

    public function toggle(Block $block): Block
    {
        if (! $block->is_active) {
            $this->guardSelfLockout($block->ip_address ?? $block->blockable, $block->scope);
        }

        $block->update(['is_active' => ! $block->is_active]);
        BlockGuard::forgetBlock($block);

        activity('blocks')->causedBy(auth()->user())->performedOn($block)->event('updated')
            ->log(($block->is_active ? 'Re-enabled' : 'Disabled') . " block on {$block->targetType()} {$block->targetLabel()}");

        return $block;
    }

    public function delete(Block $block): void
    {
        BlockGuard::forgetBlock($block);
        $label = "{$block->targetType()} {$block->targetLabel()} ({$block->scopeLabel()})";
        $block->delete();

        activity('blocks')->causedBy(auth()->user())->event('deleted')->log("Removed block on {$label}");
    }

    /** Full-site toggle used by the device list's quick button. */
    public function toggleFullSite(Device $device): bool
    {
        $existing = $device->activeBlocks()->forScope(Block::SCOPE_FULL_SITE)->first();

        if ($existing) {
            $this->delete($existing);

            return false;
        }

        $this->create($device, Block::SCOPE_FULL_SITE);

        return true;
    }

    /**
     * An admin must not cut off their own sign-in / admin access by blocking
     * their own account, current device or current IP.
     */
    protected function guardSelfLockout(Model|string|null $target, string $scope): void
    {
        if (! in_array($scope, [Block::SCOPE_LOGIN, Block::SCOPE_ADMIN_PANEL], true) || $target === null) {
            return;
        }

        $request = request();
        $currentDevice = $request->attributes->get('device');
        $me = auth()->user();

        $isSelf = match (true) {
            is_string($target) => $target === $request->ip(),
            $target instanceof Device => $currentDevice instanceof Device && $currentDevice->is($target)
                || ($me && (int) $target->user_id === (int) $me->getKey()),
            $target instanceof User => $me && $target->is($me),
            default => false,
        };

        if ($isSelf) {
            throw new InvalidArgumentException("This would lock you out — you can't block your own account, device or IP from sign-in / the admin panel.");
        }

        if ($target instanceof User && $target->hasRole('superadmin')) {
            throw new InvalidArgumentException('The superadmin account cannot be blocked from sign-in / the admin panel.');
        }
    }

    protected function validIp(string $ip): string
    {
        $ip = trim($ip);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException('Enter a valid IPv4 or IPv6 address.');
        }

        return $ip;
    }
}
