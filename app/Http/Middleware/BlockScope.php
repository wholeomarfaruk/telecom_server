<?php

namespace App\Http\Middleware;

use App\Services\BlockGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces one narrow block scope on the routes it is attached to, e.g.
 * Route::middleware('block.scope:admin_panel'). Unlike the full-site 404 the
 * visitor gets a clear 403.
 */
class BlockScope
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        if (app(BlockGuard::class)->isBlocked($request, $scope)) {
            abort(403, 'Access from this account, device or network has been blocked.');
        }

        return $next($request);
    }
}
