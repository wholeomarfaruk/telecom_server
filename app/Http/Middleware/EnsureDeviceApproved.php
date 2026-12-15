<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Services\Devices\DeviceApprovalService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a browser session whose device access was revoked / rejected after
 * sign-in (the sign-in itself is gated in FortifyServiceProvider). Runs in
 * the web group after DeviceTracker, so it also covers Livewire requests.
 */
class EnsureDeviceApproved
{
    private const EXEMPT = ['logout', 'up', 'device-signal'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $request->is(...self::EXEMPT)) {
            return $next($request);
        }

        $approvals = app(DeviceApprovalService::class);

        if (! $approvals->enabled() || $approvals->isExempt($user)) {
            return $next($request);
        }

        $device = $request->attributes->get('device');

        // No device (tracking failed / cookies blocked): can't prove approval.
        if ($device instanceof Device && $approvals->isApproved($device, $user)) {
            return $next($request);
        }

        $isAdmin = $request->is('admin', 'admin/*');

        auth()->guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $message = __('Access from this device is not approved. Please sign in again.');

        if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
            abort(401, $message);
        }

        return redirect()->route($isAdmin ? 'admin.login' : 'login')->withErrors(['email' => $message]);
    }
}
