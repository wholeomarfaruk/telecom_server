<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\DeviceApproval;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Gate 1 — nothing works on a device an admin didn't approve.
 *
 * Browsers: approved as a whole (a row without a user). Until then every page
 * shows "waiting for approval" (EnsureDeviceApproved), for superadmins too.
 * Android app: approved per user, at sign-in:
 *  - the first sign-in from a new (device, user) pair files a pending request
 *    and notifies staff; the sign-in is refused with a "waiting for approval"
 *    message until an admin approves it;
 *  - rejected / revoked pairs stay refused (no new request is filed);
 *  - revoking or rejecting signs the app out (its tokens are deleted) and the
 *    next web request ends the browser session (EnsureDeviceApproved).
 *
 * No browser approved yet (fresh install): the superadmin's becomes the first.
 */
class DeviceApprovalService
{
    protected const CACHE_TTL_SECONDS = 60;

    public function enabled(): bool
    {
        // Browsers are identified by DeviceTracker — without it there is nothing to approve.
        if (! config('devices.enabled')) {
            return false;
        }

        $default = (bool) config('devices.approval.enabled', true);

        try {
            return (bool) Setting::get('approval_required', $default, 'devices');
        } catch (Throwable) {
            return $default;   // settings table missing (fresh install / tests)
        }
    }

    public function setEnabled(bool $enabled): void
    {
        Setting::set('approval_required', $enabled ? 1 : 0, 'devices');
    }

    public function isExempt(User $user): bool
    {
        $roles = (array) config('devices.approval.exempt_roles', []);

        return $roles !== [] && $user->hasRole($roles);
    }

    /**
     * Allow the sign-in or throw. Files / refreshes the access request on the way.
     *
     * @throws DeviceAccessDenied
     */
    public function ensureAccess(?Device $device, User $user, Request $request, string $source = Device::SOURCE_WEB, array $meta = []): ?DeviceApproval
    {
        if (! $this->enabled() || ($source === Device::SOURCE_APP && $this->isExempt($user))) {
            return null;
        }

        if (! $device instanceof Device) {
            throw new DeviceAccessDenied('device_unknown', __('This device could not be identified. Allow cookies (or update the app) and try again.'));
        }

        if ($source === Device::SOURCE_WEB) {
            $this->startWith($device, $user, $request);
            // The browser itself is approved, unless this person was refused on it.
            $refused = $this->refusedPair($device, $user);
            $approval = $refused ?? $this->browserApproval($device) ?? $this->requestAccess($device, null, $request, $source, $meta + ['name' => $user->name]);
        } else {
            $approval = $this->requestAccess($device, $user, $request, $source, $meta);
        }

        return match ($approval->status) {
            DeviceApproval::APPROVED => $approval,
            DeviceApproval::PENDING => throw new DeviceAccessDenied('device_pending', $approval->wasRecentlyCreated
                ? __('New device detected. An access request (#:id) has been sent to the administrator — you can sign in once it is approved.', ['id' => $approval->id])
                : __('This device is still waiting for administrator approval (request #:id).', ['id' => $approval->id]), $approval),
            DeviceApproval::REJECTED => throw new DeviceAccessDenied('device_rejected', __('Access from this device was rejected by the administrator.'), $approval),
            default => throw new DeviceAccessDenied('device_revoked', __('Access from this device has been revoked by the administrator.'), $approval),
        };
    }

    /** Find or file the (device, user) request; refreshes its request details. */
    public function requestAccess(Device $device, ?User $user, Request $request, string $source, array $meta = []): DeviceApproval
    {
        $approval = DeviceApproval::firstOrNew(['device_id' => $device->id, 'user_id' => $user?->id]);
        $isNew = ! $approval->exists;

        $approval->fill([
            'source' => $source,
            'request_ip' => $request->ip(),
            'request_meta' => array_filter($meta + ['user_agent' => mb_substr((string) $request->userAgent(), 0, 500)]),
            'last_requested_at' => now(),
        ]);

        if ($isNew) {
            $approval->status = DeviceApproval::PENDING;
            $approval->request_count = 1;
        } else {
            $approval->request_count++;
        }

        $approval->save();

        if ($isNew) {
            AdminAlert::toHoldersOf(
                'device_access.manage',
                'Device access request from ' . ($user?->name ?? $meta['name'] ?? 'someone') . ": {$device->label()}",
                $this->adminUrl(),
                'warning',
            );
        }

        return $approval;
    }

    /** Cached check for every authenticated request (web middleware / API token). */
    public function isApproved(Device $device, User $user): bool
    {
        return (bool) Cache::remember(
            static::cacheKey($device->id, $user->id),
            self::CACHE_TTL_SECONDS,
            fn () => DeviceApproval::where('device_id', $device->id)->where('user_id', $user->id)
                ->where('status', DeviceApproval::APPROVED)->exists(),
        );
    }

    // ── Browsers ────────────────────────────────────────────────────────

    public function browserApproval(Device $device): ?DeviceApproval
    {
        return DeviceApproval::where('device_id', $device->id)->whereNull('user_id')->first();
    }

    /** May this browser open the site at all? */
    public function isBrowserApproved(Device $device): bool
    {
        // Only a yes is remembered: an approval must open the site at once, however it was given.
        $key = static::cacheKey($device->id, 0);
        if (Cache::get($key)) {
            return true;
        }
        if (! $this->browserApproval($device)?->isApproved()) {
            return false;
        }
        Cache::put($key, true, self::CACHE_TTL_SECONDS);

        return true;
    }

    /** This person was rejected / revoked on this device. */
    public function refusedPair(Device $device, User $user): ?DeviceApproval
    {
        return DeviceApproval::where('device_id', $device->id)->where('user_id', $user->id)
            ->whereIn('status', [DeviceApproval::REJECTED, DeviceApproval::REVOKED])->first();
    }

    /** Is any browser approved? If none is, nobody could approve one. */
    public function hasApprovedBrowser(): bool
    {
        return DeviceApproval::whereNull('user_id')->where('status', DeviceApproval::APPROVED)->exists();
    }

    /** Fresh install: the first browser a superadmin uses is approved, so there is one to approve the others from. */
    public function startWith(Device $device, User $user, Request $request): bool
    {
        if (! $user->hasRole('superadmin') || $this->hasApprovedBrowser()) {
            return false;
        }
        $this->approveBrowser($device, $user, $request->ip(), 'First browser');

        return true;
    }

    /** Approve a browser without a request (this one, or from the command line). */
    public function approveBrowser(Device $device, ?User $by, ?string $ip = null, ?string $note = null): void
    {
        $approval = $this->browserApproval($device) ?? new DeviceApproval(['device_id' => $device->id, 'request_count' => 1, 'request_ip' => $ip, 'last_requested_at' => now()]);
        $approval->fill(['status' => DeviceApproval::APPROVED, 'source' => Device::SOURCE_WEB, 'note' => $note, 'decided_by' => $by?->id, 'decided_at' => now()])->save();
        static::forget($device->id, 0);
    }

    public function approve(DeviceApproval $approval, User $admin, ?string $note = null): void
    {
        $this->decide($approval, DeviceApproval::APPROVED, $admin, $note);
    }

    public function reject(DeviceApproval $approval, User $admin, ?string $note = null): void
    {
        $this->decide($approval, DeviceApproval::REJECTED, $admin, $note);
    }

    public function revoke(DeviceApproval $approval, User $admin, ?string $note = null): void
    {
        $this->decide($approval, DeviceApproval::REVOKED, $admin, $note);
    }

    protected function decide(DeviceApproval $approval, string $status, User $admin, ?string $note): void
    {
        DB::transaction(function () use ($approval, $status, $admin, $note) {
            $approval->update([
                'status' => $status,
                'note' => $note !== null && trim($note) !== '' ? trim($note) : $approval->note,
                'decided_by' => $admin->id,
                'decided_at' => now(),
            ]);

            if ($status !== DeviceApproval::APPROVED && $approval->user) {
                // App sessions die immediately; browser sessions on their next request.
                PersonalAccessToken::where('device_id', $approval->device_id)
                    ->where('tokenable_type', $approval->user->getMorphClass())
                    ->where('tokenable_id', $approval->user_id)
                    ->delete();
            }
        });

        static::forget($approval->device_id, (int) $approval->user_id);

        activity('devices')->causedBy($admin)->performedOn($approval)->event('updated')
            ->withProperties(['status' => $status, 'device_id' => $approval->device_id, 'user_id' => $approval->user_id])
            ->log(ucfirst($status) . " device access #{$approval->id} (" . ($approval->user?->name ?? $approval->request_meta['name'] ?? 'browser') . ')');
    }

    public static function cacheKey(int $deviceId, int $userId): string
    {
        return "device_approval:{$deviceId}:{$userId}";
    }

    public static function forget(int $deviceId, int $userId): void
    {
        Cache::forget(static::cacheKey($deviceId, $userId));
    }

    protected function adminUrl(): ?string
    {
        try {
            return route('admin.devices.access');
        } catch (Throwable) {
            return null;
        }
    }
}
