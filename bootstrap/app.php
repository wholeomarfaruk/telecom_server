<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Admin-branded login page (Livewire component, no layout wrapper —
            // it's a standalone auth page, not part of the authenticated admin
            // shell). The form still POSTs to Fortify's real `login` route
            // (AuthenticatedSessionController); this component only owns the UI.
            // Must be registered before the authenticated admin group below.
            Route::middleware(['web', 'guest'])
                ->get('/admin/login', \App\Livewire\Admin\Auth\Login::class)
                ->name('admin.login');

            // 1. Admin Panel: accessible via /admin
            Route::middleware(['web', 'auth', 'panel:admin', 'block.scope:admin_panel'])
                ->prefix('admin')
                ->name('admin.')
                ->group(base_path('routes/admin.php'));

        }
    )
    // WebSocket channel auth for the Android agent app: POST /api/broadcasting/auth
    // with the app's Bearer token. Gate 1 (app.device) + gate 2 (phone.approved)
    // run before routes/channels.php decides on the channel.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', [
        'prefix' => 'api',
        'middleware' => ['api', 'auth:sanctum', 'app.device', 'phone.approved'],
    ])
    ->withMiddleware(function (Middleware $middleware): void {
         $middleware->alias([
            'panel' => \App\Http\Middleware\PanelMiddleware::class,
            'block.scope' => \App\Http\Middleware\BlockScope::class,
            'app.device' => \App\Http\Middleware\Api\EnsureAppDevice::class,
            'phone.approved' => \App\Http\Middleware\Api\EnsureApprovedAgent::class,
        ]);

        // Devices (Admin → Devices): identify the browser (after the session
        // starts, so the signed-in user is known), then enforce full-site
        // blocks — website only, never /admin.
        $middleware->appendToGroup('web', [
            \App\Http\Middleware\DeviceTracker::class,
            \App\Http\Middleware\EnforceBlocks::class,
            // Device access approval: ends sessions whose device was revoked.
            \App\Http\Middleware\EnsureDeviceApproved::class,
        ]);

        // Request Monitor (Admin → Request Monitor): logs every request after
        // the response is sent and tags it with X-Request-Id. Global (not in
        // the web/api groups) so 404s for URLs that match no route — broken
        // links — are captured too; session / user / route are read in
        // terminate(), after the whole pipeline has run.
        $middleware->append(\App\Http\Middleware\MonitorRequests::class);

        // frontend_locale must stay plaintext so client-side JS can read/write it directly.
        // device_fingerprint too: the localStorage self-heal script restores it
        // (it is a random UUID, validated server-side — nothing secret).
        $middleware->encryptCookies(except: ['frontend_locale', 'device_fingerprint']);

        // /admin/* redirects unauthenticated visitors to the admin-branded login
        // page (admin.login) instead of Fortify's generic /login.
        $middleware->redirectGuestsTo(fn ($request) => $request->is('admin/*')
            ? route('admin.login')
            : route('login'));

        // NOTE: the staff-bypass for maintenance mode is NOT registered here as a
        // global-middleware replacement — global middleware runs before the `web`
        // group's StartSession/cookie-decryption, so auth()->check() is always
        // false at that point regardless of a valid session cookie. The bypass is
        // applied per-route instead, see routes/web.php.
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
