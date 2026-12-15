<?php

namespace App\Actions\Fortify;

use App\Enums\User\TwoFactorMethod;
use App\Services\Otp\OtpException;
use App\Services\Otp\OtpService;
use App\Services\Otp\TwoFactorService;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable as FortifyRedirect;

/**
 * Login-pipeline step (bound over Fortify's in FortifyServiceProvider).
 * After the password checks out:
 *
 *   authenticator app → Fortify's /two-factor-challenge (unchanged)
 *   email / sms       → a code is sent and the user goes to /two-factor-otp
 *   nothing           → normal sign-in continues
 *
 * Both challenges share Fortify's session keys (login.id / login.remember),
 * so a TOTP user can fall back to an emailed code when allowed.
 */
class RedirectIfTwoFactorAuthenticatable extends FortifyRedirect
{
    public function handle($request, $next)
    {
        $user = $this->validateCredentials($request);

        $method = app(TwoFactorService::class)->loginChallenge($user);

        if ($method === TwoFactorMethod::TOTP) {
            return $this->twoFactorChallengeResponse($request, $user);
        }

        if ($method?->isDelivered()) {
            return $this->otpChallengeResponse($request, $user, $method);
        }

        return $next($request);
    }

    protected function otpChallengeResponse($request, $user, TwoFactorMethod $method)
    {
        $request->session()->put([
            'login.id' => $user->getKey(),
            'login.remember' => $request->boolean('remember'),
            'login.otp_channel' => $method->value,
            'login.started_at' => now()->timestamp,
        ]);

        try {
            app(OtpService::class)->issue($user, OtpService::PURPOSE_LOGIN, $method->value);
        } catch (OtpException $e) {
            // Shown on the challenge page, which offers resend / other channel.
            $request->session()->flash('otp_error', $e->getMessage());
        }

        return $request->wantsJson()
            ? response()->json(['two_factor' => true, 'method' => $method->value])
            : redirect()->route('two-factor.otp');
    }
}
