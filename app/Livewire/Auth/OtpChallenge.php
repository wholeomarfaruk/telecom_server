<?php

namespace App\Livewire\Auth;

use App\Enums\User\TwoFactorMethod;
use App\Models\User;
use App\Services\Otp\OtpException;
use App\Services\Otp\OtpService;
use App\Services\Otp\TwoFactorService;
use App\Support\SecuritySettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use App\Http\Responses\LoginResponse;
use Livewire\Component;

/**
 * Second step of sign-in for email / SMS codes (/two-factor-otp).
 * Reached after a correct password (login.id in the session). Also used as
 * the "send me a code instead" fallback from the authenticator-app page.
 */
class OtpChallenge extends Component
{
    public string $code = '';
    public string $channel = '';
    public ?string $notice = null;

    public function mount(OtpService $otp, TwoFactorService $twoFactor)
    {
        $user = $this->challengedUser();
        if (! $user) {
            return $this->redirectRoute('login');
        }

        // Fortify's authenticator-app redirect doesn't stamp a start time.
        session()->put('login.started_at', session('login.started_at', now()->timestamp));

        $this->channel = (string) session('login.otp_channel', '');
        $allowed = $twoFactor->challengeChannels($user, $this->channel ?: null);

        // ?via=email|sms → user picked another channel (or came from the TOTP page).
        $via = (string) request()->query('via', '');
        if ($via !== '' && $via !== $this->channel && in_array($via, $allowed, true)) {
            $this->switchTo($user, $via, $otp);
        } elseif ($this->channel === '' || ! in_array($this->channel, $allowed, true)) {
            if (! $allowed) {
                session()->flash('otp_error', 'No code delivery method is available for this account.');
            } else {
                $this->switchTo($user, $allowed[0], $otp);
            }
        }

        if (session()->has('otp_error')) {
            $this->addError('code', session('otp_error'));
        }

        return null;
    }

    public function verify(OtpService $otp)
    {
        $user = $this->challengedUser();
        if (! $user) {
            return $this->redirectRoute('login');
        }

        $this->validate(['code' => ['required', 'string', 'max:12']], ['code.required' => 'Enter the code we sent you.']);

        $key = 'otp-verify:' . $user->id . '|' . request()->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            $this->addError('code', 'Too many attempts. Try again in ' . RateLimiter::availableIn($key) . ' seconds.');

            return null;
        }
        RateLimiter::hit($key, 60);

        // Account-wide cap on wrong codes, so resending can't buy endless guesses.
        $failKey = 'otp-fail:' . $user->id;
        if (RateLimiter::tooManyAttempts($failKey, SecuritySettings::MAX_FAILURES_PER_HOUR)) {
            $this->addError('code', 'Too many wrong codes. Try again in ' . ceil(RateLimiter::availableIn($failKey) / 60) . ' minute(s).');

            return null;
        }

        if (! $otp->verify($user, OtpService::PURPOSE_LOGIN, $this->code)) {
            RateLimiter::hit($failKey, 3600);
            $this->code = '';
            $this->addError('code', $otp->needsNewCode($user, OtpService::PURPOSE_LOGIN)
                ? 'This code has expired or too many wrong attempts were made. Request a new code.'
                : 'That code is not correct. ' . $otp->attemptsLeft($user, OtpService::PURPOSE_LOGIN) . ' attempt(s) left.');

            activity('auth')->causedBy($user)->performedOn($user)
                ->withProperties(['channel' => $this->channel, 'ip' => request()->ip()])
                ->event('two_factor_failed')->log('Wrong one-time code entered at sign-in');

            return null;
        }

        // The account may have been disabled while the code was on its way.
        if ($user->status && ! $user->status->isActive()) {
            session()->forget(['login.id', 'login.remember', 'login.otp_channel', 'login.started_at']);
            session()->flash('status', 'This account has been disabled. Please contact the administrator.');

            return $this->redirectRoute('login');
        }

        RateLimiter::clear($key);
        RateLimiter::clear($failKey);
        $remember = (bool) session('login.remember', false);
        session()->forget(['login.id', 'login.remember', 'login.otp_channel', 'login.started_at']);

        Auth::guard(config('fortify.guard', 'web'))->login($user, $remember);
        session()->regenerate();

        activity('auth')->causedBy($user)->performedOn($user)
            ->withProperties(['channel' => $this->channel])
            ->event('two_factor_passed')->log("Signed in with a one-time code ({$this->channel})");

        return $this->redirectIntended(LoginResponse::homeFor($user));
    }

    public function resend(OtpService $otp)
    {
        $user = $this->challengedUser();
        if (! $user) {
            return $this->redirectRoute('login');
        }

        $this->send($user, $this->channel, $otp);

        return null;
    }

    public function useChannel(string $channel, OtpService $otp, TwoFactorService $twoFactor)
    {
        $user = $this->challengedUser();
        if (! $user) {
            return $this->redirectRoute('login');
        }

        if (! in_array($channel, $twoFactor->challengeChannels($user, session('login.otp_channel')), true)) {
            return null;
        }

        $this->switchTo($user, $channel, $otp);

        return null;
    }

    public function render()
    {
        $otp = app(OtpService::class);
        $twoFactor = app(TwoFactorService::class);
        $user = $this->challengedUser();

        return view('livewire.auth.otp-challenge', [
            'destination' => $user && $this->channel ? $otp->maskedDestination($user, $this->channel) : '',
            'cooldown' => $user ? $otp->cooldownRemaining($user, OtpService::PURPOSE_LOGIN) : 0,
            'otherChannels' => $user ? array_values(array_diff($twoFactor->challengeChannels($user, session('login.otp_channel')), [$this->channel])) : [],
            'hasTotp' => $user && $twoFactor->method($user) === TwoFactorMethod::TOTP,
            'codeLength' => SecuritySettings::codeLength(),
            'minutes' => SecuritySettings::ttlMinutes(),
        ])->layout('layouts.admin.guest', ['title' => 'Verify sign-in']);
    }

    /* ───────────────────────── Helpers ───────────────────────── */

    protected function switchTo(User $user, string $channel, OtpService $otp): void
    {
        $this->channel = $channel;
        session()->put('login.otp_channel', $channel);
        $this->send($user, $channel, $otp, quietCooldown: true);
    }

    protected function send(User $user, string $channel, OtpService $otp, bool $quietCooldown = false): void
    {
        $this->resetErrorBag();

        try {
            $otp->issue($user, OtpService::PURPOSE_LOGIN, $channel);
            $this->notice = 'A new code has been sent.';
            $this->dispatch('otp-sent'); // restarts the resend countdown
        } catch (OtpException $e) {
            // Switching back to a channel that just got a code: keep using that code.
            if (! ($quietCooldown && $e->reason === 'cooldown'
                && $otp->latest($user, OtpService::PURPOSE_LOGIN)?->channel === $channel)) {
                $this->addError('code', $e->getMessage());
            }
        }
    }

    /** User with a correct password whose challenge is still fresh. */
    protected function challengedUser(): ?User
    {
        $id = session('login.id');
        $startedAt = (int) session('login.started_at', now()->timestamp);

        if (! $id || now()->timestamp - $startedAt > SecuritySettings::CHALLENGE_LIFETIME) {
            session()->forget(['login.id', 'login.remember', 'login.otp_channel', 'login.started_at']);

            return null;
        }

        return User::find($id);
    }
}
