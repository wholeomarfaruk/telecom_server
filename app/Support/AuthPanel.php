<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

/**
 * Which panel a session signed in to (chosen on the login page; an account with
 * only one panel always gets that one).
 *
 * A session is locked to exactly one panel: signed in as Admin it can never
 * open the Customer panel, and the other way round — even for a superadmin
 * who has both panels. To switch, sign out and sign in again.
 */
class AuthPanel
{
    public const ADMIN = 'admin';

    public const CUSTOMER = 'customer';

    public const PANELS = [self::ADMIN, self::CUSTOMER];

    private const SESSION_KEY = 'auth_panel';

    /** Kept so a "remember me" sign-in (new session) gets the same panel back. */
    private const COOKIE = 'auth_panel';

    public static function label(string $panel): string
    {
        return $panel === self::ADMIN ? 'Admin' : 'Customer';
    }

    /** Called from the login check, after the password is verified. */
    public static function choose(string $panel): void
    {
        session()->put(self::SESSION_KEY, $panel);
        Cookie::queue(self::COOKIE, $panel, 60 * 24 * 400);
    }

    /**
     * The panel to sign in to: the picked one if the account has it, else the
     * one it does have (staff left "Customer" selected → Admin). Null: no panel.
     */
    public static function forLogin(User $user, string $picked): ?string
    {
        foreach ([$picked, ...self::PANELS] as $panel) {
            if ($user->hasPanel($panel)) {
                return $panel;
            }
        }

        return null;
    }

    /** What the login page starts on: the panel last used in this browser. */
    public static function lastUsed(string $default): string
    {
        $last = request()->cookie(self::COOKIE);

        return in_array($last, self::PANELS, true) ? $last : $default;
    }

    /** The panel this session is locked to, or null if it can't be told. */
    public static function current(?Request $request = null): ?string
    {
        $request ??= request();
        $user = Auth::user();

        $panel = session(self::SESSION_KEY);
        if (in_array($panel, self::PANELS, true)) {
            return $panel;
        }

        if (! $user instanceof User) {
            return null;
        }

        // "Remember me" brought the user back in a fresh session.
        $remembered = Auth::guard('web')->viaRemember() ? $request->cookie(self::COOKIE) : null;
        if (in_array($remembered, self::PANELS, true) && $user->hasPanel($remembered)) {
            session()->put(self::SESSION_KEY, $remembered);

            return $remembered;
        }

        // Signed in without the login form (registration, old sessions):
        // lock to the panel the account has, admin first.
        foreach (self::PANELS as $candidate) {
            if ($user->hasPanel($candidate)) {
                session()->put(self::SESSION_KEY, $candidate);

                return $candidate;
            }
        }

        return null;
    }

    public static function home(string $panel): string
    {
        return $panel === self::ADMIN ? route('admin.dashboard') : route('customer.home');
    }
}
