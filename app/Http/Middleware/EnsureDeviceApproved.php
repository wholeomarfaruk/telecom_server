<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Models\DeviceApproval;
use App\Services\Devices\DeviceApprovalService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A browser no admin approved opens nothing: every page (login included)
 * shows "waiting for approval", signed in or not; refused ones are signed out.
 * Superadmins too. Runs in the web group after DeviceTracker, so it also covers Livewire.
 */
class EnsureDeviceApproved
{
    private const EXEMPT = ['logout', 'up', 'device-signal', 'device-access'];

    public function handle(Request $request, Closure $next): Response
    {
        $approvals = app(DeviceApprovalService::class);

        if ($request->is(...self::EXEMPT) || ! $approvals->enabled()) {
            return $next($request);
        }

        $user = $request->user();
        $device = $request->attributes->get('device');
        $device = $device instanceof Device ? $device : null;   // null: cookies blocked, or a script

        if ($device && ($approvals->isBrowserApproved($device) || ($user && $approvals->startWith($device, $user, $request)))) {
            if ($user === null || ! $approvals->refusedPair($device, $user)) {
                return $next($request);
            }
            $isAdmin = $request->is('admin', 'admin/*');
            $this->signOut($request);
            $message = __('Access from this device is not approved. Please sign in again.');

            if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
                abort(401, $message);
            }

            return redirect()->route($isAdmin ? 'admin.login' : 'login')->withErrors(['email' => $message]);
        }

        // Fresh install, no browser approved yet: the superadmin must be able to sign in (the first one is approved then).
        if ($device && ! $user && $request->is('login', 'admin/login', 'two-factor*', 'livewire*') && ! $approvals->hasApprovedBrowser()) {
            return $next($request);
        }

        // Refused by the admin: end the session too. Not asked / waiting: it only can't be used.
        $approval = $device ? $approvals->browserApproval($device) : null;
        if ($user && $approval && in_array($approval->status, [DeviceApproval::REJECTED, DeviceApproval::REVOKED], true)) {
            $this->signOut($request);
        }

        if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
            abort(401, __('This device is not approved.'));
        }

        return response()->view('auth.device-waiting', [
            'device' => $device,
            'approval' => $approval,
        ], 403)->header('Cache-Control', 'no-store');
    }

    protected function signOut(Request $request): void
    {
        auth()->guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
