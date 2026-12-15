<?php

namespace App\Services\Otp;

use App\Enums\User\TwoFactorMethod;
use App\Models\User;
use App\Support\SecuritySettings;

/**
 * Decides which second factor a user is challenged with and switches
 * methods. One method is active at a time:
 *
 *   totp  → Fortify authenticator-app challenge (/two-factor-challenge)
 *   email → code by email   (/two-factor-otp)
 *   sms   → code by SMS     (/two-factor-otp)
 */
class TwoFactorService
{
    public function __construct(protected OtpService $otp)
    {
    }

    /** The method the user has set up (null = off). */
    public function method(User $user): ?TwoFactorMethod
    {
        if ($method = TwoFactorMethod::tryFrom((string) $user->two_factor_method)) {
            return $method === TwoFactorMethod::TOTP && ! $this->hasConfirmedTotp($user) ? null : $method;
        }

        // Accounts that set up the authenticator app before methods existed.
        return $this->hasConfirmedTotp($user) ? TwoFactorMethod::TOTP : null;
    }

    /**
     * What to challenge at sign-in, or null to sign straight in.
     *
     * A delivered method whose channel is down (SMS gateway off, phone
     * removed…) automatically uses the user's other working channel — a code
     * on another channel is still a second factor (this is not the user-facing
     * "try another way" switch, which SecuritySettings::allowFallback governs).
     * If no channel works at all (e.g. the admin turned email + SMS codes off)
     * a confirmed authenticator app is used, otherwise the password alone —
     * never a challenge that can't be completed, which would lock users out.
     */
    public function loginChallenge(User $user): ?TwoFactorMethod
    {
        $method = $this->method($user);

        if ($method === TwoFactorMethod::TOTP) {
            return $method;
        }

        if ($method?->isDelivered()) {
            if ($this->otp->channelAvailable($user, $method->value)) {
                return $method;
            }

            if ($other = $this->otp->availableChannels($user)[0] ?? null) {
                return TwoFactorMethod::from($other);
            }

            return $this->hasConfirmedTotp($user) ? TwoFactorMethod::TOTP : null;
        }

        if (SecuritySettings::enforceForAdminPanel()
            && $user->hasPanel('admin')
            && $this->otp->channelAvailable($user, OtpService::CHANNEL_EMAIL)) {
            return TwoFactorMethod::EMAIL;
        }

        return null;
    }

    /**
     * Channels the user may receive a sign-in code on. With fallback off,
     * only the primary channel is offered.
     *
     * @return array<int, string>
     */
    public function challengeChannels(User $user, ?string $primary = null): array
    {
        $available = $this->otp->availableChannels($user);

        if (SecuritySettings::allowFallback()) {
            return $available;
        }

        return array_values(array_intersect($available, array_filter([$primary])));
    }

    /** Turn on email / SMS codes. Replaces the authenticator app if it was on. */
    public function enableDelivered(User $user, TwoFactorMethod $method): void
    {
        if (! $method->isDelivered()) {
            throw new \InvalidArgumentException('Use the authenticator-app setup for TOTP.');
        }

        $user->forceFill([
            'two_factor_method' => $method->value,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        activity('auth')->causedBy(auth()->user() ?? $user)->performedOn($user)
            ->withProperties(['method' => $method->value])->event('two_factor_enabled')
            ->log("Two-factor authentication set to {$method->label()}");
    }

    /** Switch every second factor off (also used by admins to unlock an account). */
    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_method' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        activity('auth')->causedBy(auth()->user() ?? $user)->performedOn($user)
            ->event('two_factor_disabled')->log('Two-factor authentication turned off');
    }

    /* Fortify (authenticator app) events keep the method column in step. */

    public function totpConfirmed(User $user): void
    {
        $user->forceFill(['two_factor_method' => TwoFactorMethod::TOTP->value])->save();
    }

    public function totpDisabled(User $user): void
    {
        if ($user->two_factor_method === TwoFactorMethod::TOTP->value) {
            $user->forceFill(['two_factor_method' => null])->save();
        }
    }

    protected function hasConfirmedTotp(User $user): bool
    {
        return filled($user->two_factor_secret) && $user->two_factor_confirmed_at !== null;
    }
}
