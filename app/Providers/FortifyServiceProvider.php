<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use App\Actions\Fortify\RedirectIfTwoFactorAuthenticatable;
use App\Services\Otp\TwoFactorService;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        // Our step: authenticator app → Fortify challenge, email/SMS → OTP challenge.
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        // Authenticator-app setup (Jetstream form) keeps users.two_factor_method in step.
        Event::listen(TwoFactorAuthenticationConfirmed::class, fn ($e) => app(TwoFactorService::class)->totpConfirmed($e->user));
        Event::listen(TwoFactorAuthenticationDisabled::class, fn ($e) => app(TwoFactorService::class)->totpDisabled($e->user));

        // Credentials check + account status: users whose login was disabled
        // (e.g. from a Master Profile's "Login access" card) cannot sign in.
        Fortify::authenticateUsing(function (Request $request) {
            $user = User::where(Fortify::username(), $request->input(Fortify::username()))->first();

            if (! $user || ! Hash::check((string) $request->input('password'), $user->password)) {
                return null;
            }

            if ($user->status && ! $user->status->isActive()) {
                throw ValidationException::withMessages([
                    Fortify::username() => __('This account has been disabled. Please contact the administrator.'),
                ]);
            }

            // Login page: "Customer" or "Admin". The session is locked to that
            // panel (see App\Support\AuthPanel + PanelMiddleware).
            $panel = (string) $request->input('panel', \App\Support\AuthPanel::CUSTOMER);
            if (! in_array($panel, \App\Support\AuthPanel::PANELS, true)) {
                throw ValidationException::withMessages([
                    Fortify::username() => __('Please choose Customer or Admin panel.'),
                ]);
            }
            // An account without the picked panel goes to the one it has.
            $panel = \App\Support\AuthPanel::forLogin($user, $panel);
            if ($panel === null) {
                throw ValidationException::withMessages([
                    Fortify::username() => __('This account does not have access to any panel. Please contact the administrator.'),
                ]);
            }

            // Admin → Devices → Blocks, scope "Sign-in" (IP, device or this user).
            if (app(\App\Services\BlockGuard::class)->isBlocked($request, \App\Models\Block::SCOPE_LOGIN, $user)) {
                throw ValidationException::withMessages([
                    Fortify::username() => __('Sign-in is not available from this account, device or network.'),
                ]);
            }

            // Admin → Devices → Access Requests: a new device files a request
            // and can't sign in until an admin approves it.
            try {
                app(\App\Services\Devices\DeviceApprovalService::class)->ensureAccess(
                    $request->attributes->get('device'), $user, $request,
                );
            } catch (\App\Services\Devices\DeviceAccessDenied $e) {
                throw ValidationException::withMessages([Fortify::username() => $e->getMessage()]);
            }

            \App\Support\AuthPanel::choose($panel);

            return $user;
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });
    }
}
