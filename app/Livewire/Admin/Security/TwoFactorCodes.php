<?php

namespace App\Livewire\Admin\Security;

use App\Enums\User\TwoFactorMethod;
use App\Services\Otp\OtpException;
use App\Services\Otp\OtpService;
use App\Services\Otp\TwoFactorService;
use App\Support\SecuritySettings;
use Livewire\Component;

/**
 * Account Settings → "Two-step sign-in": pick email or SMS codes.
 * A channel is only switched on after the user enters a code sent to it,
 * which proves the address / phone actually receives messages.
 * The authenticator app keeps using Jetstream's form next to this one.
 */
class TwoFactorCodes extends Component
{
    public string $setupChannel = '';   // channel being confirmed
    public string $setupCode = '';
    public string $password = '';
    public bool $confirmingDisable = false;

    protected $listeners = ['refresh-two-factor' => '$refresh'];

    public function startSetup(string $channel, OtpService $otp): void
    {
        $this->resetErrorBag();
        $user = auth()->user();

        if (! in_array($channel, [OtpService::CHANNEL_EMAIL, OtpService::CHANNEL_SMS], true)) {
            return;
        }

        try {
            $otp->issue($user, OtpService::PURPOSE_SETUP, $channel);
        } catch (OtpException $e) {
            // A code sent moments ago is still valid — just show the input.
            if ($e->reason !== 'cooldown' || $otp->latest($user, OtpService::PURPOSE_SETUP)?->channel !== $channel) {
                $this->addError('setup', $e->getMessage());

                return;
            }
        }

        $this->setupChannel = $channel;
        $this->setupCode = '';
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Code sent to ' . $otp->maskedDestination($user, $channel)]);
    }

    public function confirmSetup(OtpService $otp, TwoFactorService $twoFactor): void
    {
        $this->validate(['setupCode' => 'required|string|max:12'], ['setupCode.required' => 'Enter the code we sent you.']);
        $user = auth()->user();

        // The method comes from the channel the code was really sent to —
        // never from the client-side $setupChannel alone.
        $sentVia = $otp->latest($user, OtpService::PURPOSE_SETUP)?->channel;
        if (! $sentVia || $sentVia !== $this->setupChannel || ! TwoFactorMethod::tryFrom($sentVia)?->isDelivered()) {
            $this->reset(['setupChannel', 'setupCode']);
            $this->addError('setup', 'Please start the setup again.');

            return;
        }

        if (! $otp->verify($user, OtpService::PURPOSE_SETUP, $this->setupCode)) {
            $this->setupCode = '';
            $this->addError('setupCode', $otp->needsNewCode($user, OtpService::PURPOSE_SETUP)
                ? 'The code expired or was entered wrong too often. Send a new one.'
                : 'That code is not correct.');

            return;
        }

        $method = TwoFactorMethod::from($sentVia);
        $twoFactor->enableDelivered($user, $method);

        $this->reset(['setupChannel', 'setupCode']);
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$method->label()}s are now required when you sign in"]);
    }

    public function cancelSetup(): void
    {
        $this->reset(['setupChannel', 'setupCode']);
        $this->resetErrorBag();
    }

    public function disable(TwoFactorService $twoFactor): void
    {
        $this->validate(['password' => 'required|current_password'], [
            'password.current_password' => 'The password is incorrect.',
        ]);

        $twoFactor->disable(auth()->user());
        $this->reset(['password', 'confirmingDisable']);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Two-step sign-in turned off']);
    }

    public function render()
    {
        $user = auth()->user();
        $otp = app(OtpService::class);

        return view('livewire.admin.security.two-factor-codes', [
            'current' => app(TwoFactorService::class)->method($user),
            'emailReady' => $otp->channelAvailable($user, OtpService::CHANNEL_EMAIL),
            'smsReady' => $otp->channelAvailable($user, OtpService::CHANNEL_SMS),
            'smsAllowed' => SecuritySettings::smsOtpEnabled(),
            'emailAllowed' => SecuritySettings::emailOtpEnabled(),
            'hasPhone' => filled($user->phoneE164()),
            'emailMasked' => $otp->maskedDestination($user, OtpService::CHANNEL_EMAIL),
            'phoneMasked' => $otp->maskedDestination($user, OtpService::CHANNEL_SMS),
            'enforced' => SecuritySettings::enforceForAdminPanel() && $user->hasPanel('admin'),
        ]);
    }
}
