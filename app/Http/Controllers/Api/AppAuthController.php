<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Api\EnsureAppDevice;
use App\Models\AgentDevice;
use App\Models\Block;
use App\Models\Device;
use App\Models\User;
use App\Models\PhonePairing;
use App\Services\Agents\PairingDenied;
use App\Services\Agents\PhonePairingService;
use App\Services\BlockGuard;
use App\Services\Devices\AppTokens;
use App\Services\Devices\DeviceAccessDenied;
use App\Services\Devices\DeviceApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Android app sign-in (gate 1). The app generates, once per install, a
 * random device id (UUID) and a device secret, keeps both in private
 * storage, and sends them with every login. The secret proves it's the same
 * install — the id alone may leak (logs, screenshots).
 *
 * A new device gets 403 device_pending until an admin approves it; the app
 * shows the message and retries later. See docs/android-phone-api.md.
 */
class AppAuthController extends Controller
{
    public function login(Request $request, DeviceApprovalService $approvals): JsonResponse|Response
    {
        $data = $request->validate([
            'email' => 'required|email|max:255',
            'password' => 'required|string|max:255',
            'device' => 'required|array',
            'device.id' => 'required|uuid',
            'device.secret' => 'required|string|min:32|max:128',
            'device.brand' => 'nullable|string|max:60',
            'device.model' => 'nullable|string|max:60',
            'device.os_version' => 'nullable|string|max:30',
            'device.sdk' => 'nullable|integer|min:1|max:100',
            'device.app_version' => 'nullable|string|max:30',
        ]);

        $user = User::where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return EnsureAppDevice::deny('invalid_credentials', 'These credentials do not match our records.', 422);
        }

        if ($user->status && ! $user->status->isActive()) {
            return EnsureAppDevice::deny('account_disabled', 'This account has been disabled. Please contact the administrator.', 403);
        }

        $device = $this->resolveDevice($data['device'], $request);
        if (! $device instanceof Device) {
            return EnsureAppDevice::deny('device_identity_mismatch', 'This device id is already registered with a different secret. Reinstall the app or contact the administrator.', 403);
        }
        $request->attributes->set('device', $device);

        if (app(BlockGuard::class)->isBlocked($request, Block::SCOPE_LOGIN, $user)) {
            return EnsureAppDevice::deny('login_blocked', 'Sign-in is not available from this account, device or network.', 403);
        }

        try {
            $approvals->ensureAccess($device, $user, $request, Device::SOURCE_APP, array_filter([
                'brand' => $data['device']['brand'] ?? null,
                'model' => $data['device']['model'] ?? null,
                'os_version' => $data['device']['os_version'] ?? null,
                'sdk' => $data['device']['sdk'] ?? null,
                'app_version' => $data['device']['app_version'] ?? null,
            ]));
        } catch (DeviceAccessDenied $e) {
            return EnsureAppDevice::deny($e->reason, $e->getMessage(), 403, ['request_id' => $e->approval?->id]);
        }

        // One live session per (device, user).
        $token = app(AppTokens::class)->issue($user, $device);

        return $this->signedIn($user, $device, $token);
    }

    /**
     * Sign in with a QR (Admin → Phones → Pair phone). The app sends the QR's code
     * with its device id + secret, then asks again every few seconds:
     * 202 pair_pending until an admin approves, then 200 with the token (same as login).
     */
    public function pair(Request $request, PhonePairingService $pairings): JsonResponse|Response
    {
        $data = $request->validate([
            'code' => 'required|string|min:20|max:100',
            'device' => 'required|array',
            'device.id' => 'required|uuid',
            'device.secret' => 'required|string|min:32|max:128',
            'device.brand' => 'nullable|string|max:60',
            'device.model' => 'nullable|string|max:60',
            'device.os_version' => 'nullable|string|max:30',
            'device.sdk' => 'nullable|integer|min:1|max:100',
            'device.app_version' => 'nullable|string|max:30',
        ]);

        // A wrong code never touches the device records.
        if (! $pairings->find($data['code'])) {
            return EnsureAppDevice::deny('pair_invalid', 'This QR code is not valid. Ask the admin for a new one.', 422);
        }

        $device = $this->resolveDevice($data['device'], $request);
        if (! $device instanceof Device) {
            return EnsureAppDevice::deny('device_identity_mismatch', 'This device id is already registered with a different secret. Reinstall the app or contact the administrator.', 403);
        }
        $request->attributes->set('device', $device);

        try {
            $pairing = $pairings->scan($data['code'], $device, $request, array_intersect_key($data['device'], array_flip(['brand', 'model', 'os_version', 'sdk', 'app_version'])));

            $user = $pairing->user;
            if (! $user || ($user->status && ! $user->status->isActive())) {
                return EnsureAppDevice::deny('account_disabled', 'This account has been disabled. Please contact the administrator.', 403);
            }
            if (app(BlockGuard::class)->isBlocked($request, Block::SCOPE_LOGIN, $user)) {
                return EnsureAppDevice::deny('login_blocked', 'Sign-in is not available from this account, device or network.', 403);
            }

            if ($pairing->status !== PhonePairing::APPROVED) {
                return response()->json([
                    'ok' => false,
                    'code' => 'pair_pending',
                    'message' => __('Waiting for the admin to approve this phone.'),
                    'retry_after' => 3,
                    'expires_at' => $pairing->expires_at->toIso8601String(),
                ], 202);
            }

            return $this->signedIn($user, $device, $pairings->claim($pairing, $device));
        } catch (PairingDenied $e) {
            return EnsureAppDevice::deny($e->reason, $e->getMessage(), $e->status);
        }
    }

    protected function signedIn(User $user, Device $device, string $token): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'device' => ['id' => $device->id, 'approval' => 'approved'],
            'phone' => $this->agentSummary($device),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $device = $request->attributes->get('device');

        return response()->json([
            'ok' => true,
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'device' => ['id' => $device->id, 'approval' => 'approved'],
            'phone' => $this->agentSummary($device),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Find the install by its id, or create it. Returns null when the id is
     * known but the secret doesn't match (or it belongs to a browser).
     */
    protected function resolveDevice(array $info, Request $request): ?Device
    {
        $fingerprint = strtolower($info['id']);
        $secretHash = hash('sha256', $info['secret']);
        $device = Device::where('fingerprint', $fingerprint)->first();

        if ($device && ($device->source !== Device::SOURCE_APP
            || ($device->secret_hash !== null && ! hash_equals($device->secret_hash, $secretHash)))) {
            return null;
        }

        $attributes = [
            'source' => Device::SOURCE_APP,
            'secret_hash' => $secretHash,
            'user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
            'device_type' => 'smartphone',
            'platform' => 'Android',
            'device_brand' => $info['brand'] ?? $device?->device_brand,
            'device_model' => $info['model'] ?? $device?->device_model,
            'operating_system' => 'Android',
            'os_version' => $info['os_version'] ?? $device?->os_version,
            'app_version' => $info['app_version'] ?? $device?->app_version,
            'ip_address' => $request->ip(),
            'last_active_at' => now(),
        ];

        if ($device) {
            $device->update($attributes);

            return $device;
        }

        return Device::create(['fingerprint' => $fingerprint] + $attributes);
    }

    protected function agentSummary(Device $device): ?array
    {
        $agent = AgentDevice::where('device_id', $device->id)->first();

        return $agent ? ['id' => $agent->id, 'nickname' => $agent->nickname, 'status' => $agent->status] : null;
    }
}
