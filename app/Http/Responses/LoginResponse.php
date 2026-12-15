<?php

namespace App\Http\Responses;

use App\Models\Panel;
use App\Models\User;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

class LoginResponse implements LoginResponseContract
{
    public function toResponse($request)
    {
        return redirect()->intended(static::homeFor(auth()->user()));
    }

    /**
     * Where a user lands after signing in (unless an intended URL exists).
     * Shared with the email/SMS one-time-code challenge.
     */
    public static function homeFor(User $user): string
    {
        // The panel picked on the login page wins (session is locked to it).
        if ($panel = \App\Support\AuthPanel::current()) {
            return \App\Support\AuthPanel::home($panel);
        }

        // Find the first active panel the user belongs to, ordered by sort_order
        $panel = Panel::whereHas('users', fn ($q) => $q->where('users.id', $user->id))
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->first();

        if ($panel && $panel->route_name) {
            return route($panel->route_name);
        }

        // Fallback: superadmin/admin → admin panel, everyone else → public site
        // (there's no separate authenticated "app" area — only admin + website).
        if ($user->hasRole(['superadmin', 'admin'])) {
            return route('admin.dashboard');
        }

        return route('home');
    }
}
