<?php

namespace App\Http\Middleware;

use App\Models\Block;
use App\Services\BlockGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Full-site blocks: a blocked IP / device / user gets a 404 on the website.
 *
 * Never applies to the admin panel and the sign-in endpoints it relies on —
 * a visitor block must not be able to lock staff out because they share a
 * network or browser. (Use the "Admin panel" / "Sign-in" scopes for that.)
 * Runs after DeviceTracker, which resolves the device.
 */
class EnforceBlocks
{
    private const EXEMPT = [
        'admin', 'admin/*', 'livewire/*', 'up',
        'login', 'logout', 'two-factor-challenge', 'two-factor-otp', 'device-signal',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is(...self::EXEMPT)) {
            return $next($request);
        }

        if (app(BlockGuard::class)->isBlocked($request, Block::SCOPE_FULL_SITE)) {
            abort(404);
        }

        return $next($request);
    }
}
