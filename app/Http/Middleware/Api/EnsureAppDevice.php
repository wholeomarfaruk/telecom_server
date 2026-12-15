<?php

namespace App\Http\Middleware\Api;

use App\Models\Device;
use App\Services\Devices\DeviceApprovalService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate 1 for the Android app (after auth:sanctum): the token must belong to
 * an app device that is still approved for this user. Sets
 * $request->attributes['device'].
 */
class EnsureAppDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || ! $token->device_id) {
            return self::deny('token_invalid', 'This token is not bound to a device. Sign in from the app.', 401);
        }

        $device = Device::find($token->device_id);
        if (! $device instanceof Device) {
            $token->delete();

            return self::deny('device_unknown', 'This device no longer exists. Sign in again.', 401);
        }

        if ($user->status && ! $user->status->isActive()) {
            $token->delete();

            return self::deny('account_disabled', 'This account has been disabled. Please contact the administrator.', 403);
        }

        $approvals = app(DeviceApprovalService::class);
        if ($approvals->enabled() && ! $approvals->isExempt($user) && ! $approvals->isApproved($device, $user)) {
            $token->delete();

            return self::deny('device_revoked', 'Access from this device is no longer approved.', 403);
        }

        $request->attributes->set('device', $device);

        if (Cache::add('device-touch:' . $device->id, true, (int) config('devices.activity_throttle_seconds', 300))) {
            Device::whereKey($device->id)->update(['last_active_at' => now(), 'ip_address' => $request->ip()]);
        }

        return $next($request);
    }

    public static function deny(string $code, string $message, int $status, array $extra = []): Response
    {
        return response()->json(['ok' => false, 'code' => $code, 'message' => __($message)] + $extra, $status);
    }
}
