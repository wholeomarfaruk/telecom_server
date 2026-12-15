<?php

namespace App\Services\Otp;

use App\Mail\TemplatedMail;
use App\Models\EmailTemplate;
use App\Models\OtpCode;
use App\Models\Setting;
use App\Models\SmsGatewayConfig;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Sms\DTO\SmsMessage;
use App\Sms\SmsManager;
use App\Support\SecuritySettings;
use Closure;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Email / SMS one-time codes for any purpose (2FA sign-in, confirming a
 * channel, verifying a phone, approving a sensitive action…).
 *
 *   $otp->issue($user, OtpService::PURPOSE_LOGIN, 'sms');
 *   $otp->verify($user, OtpService::PURPOSE_LOGIN, $request->code);
 *
 * Security: random_int codes, stored only as a hash, single use, short
 * lifetime, limited wrong attempts, resend cooldown + per-window send cap,
 * previous codes invalidated when a new one is issued. Codes are sent
 * synchronously (not queued) so sign-in never waits on a queue worker.
 */
class OtpService
{
    public const PURPOSE_LOGIN = 'login';
    public const PURPOSE_SETUP = 'setup';

    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_SMS = 'sms';

    /** Test hook: OtpService::generateUsing(fn () => '123456'). */
    protected static ?Closure $generator = null;

    public static function generateUsing(?Closure $generator): void
    {
        static::$generator = $generator;
    }

    /* ───────────────────────── Channels ───────────────────────── */

    public function channelAvailable(User $user, string $channel): bool
    {
        return match ($channel) {
            self::CHANNEL_EMAIL => SecuritySettings::emailOtpEnabled()
                && filled($user->email)
                && (bool) Setting::get('enabled', true, 'email'),
            self::CHANNEL_SMS => SecuritySettings::smsOtpEnabled()
                && filled($user->phoneE164())
                && (bool) Setting::get('enabled', true, 'sms')
                && SmsGatewayConfig::active() !== null,
            default => false,
        };
    }

    /** @return array<int, string> */
    public function availableChannels(User $user): array
    {
        return array_values(array_filter(
            [self::CHANNEL_EMAIL, self::CHANNEL_SMS],
            fn ($c) => $this->channelAvailable($user, $c),
        ));
    }

    public function destination(User $user, string $channel): ?string
    {
        return $channel === self::CHANNEL_SMS ? $user->phoneE164() : $user->email;
    }

    /** "ra***@gm***.com" / "+880******4567" — safe to show on the challenge screen. */
    public function maskedDestination(User $user, string $channel): string
    {
        return static::mask($channel, (string) $this->destination($user, $channel));
    }

    public static function mask(string $channel, string $value): string
    {
        if ($value === '') {
            return '';
        }

        if ($channel === self::CHANNEL_SMS) {
            $digits = strlen($value);

            return substr($value, 0, min(4, $digits)) . str_repeat('*', max(0, $digits - 8)) . substr($value, -4);
        }

        [$local, $domain] = array_pad(explode('@', $value, 2), 2, '');
        $dot = strrpos($domain, '.');
        $host = $dot !== false ? substr($domain, 0, $dot) : $domain;
        $tld = $dot !== false ? substr($domain, $dot) : '';

        return mb_substr($local, 0, 2) . '***@' . mb_substr($host, 0, 2) . '***' . $tld;
    }

    /* ───────────────────────── Issue ───────────────────────── */

    /**
     * Create and deliver a new code. Any earlier unused code for the same
     * purpose stops working.
     *
     * @throws OtpException
     */
    public function issue(User $user, string $purpose, string $channel): OtpCode
    {
        if (! $this->channelAvailable($user, $channel)) {
            throw OtpException::unavailable($channel);
        }

        if (($wait = $this->cooldownRemaining($user, $purpose)) > 0) {
            throw OtpException::cooldown($wait);
        }

        $limiterKey = "otp-send:{$user->id}:{$purpose}";
        if (RateLimiter::tooManyAttempts($limiterKey, SecuritySettings::MAX_SENDS)) {
            throw OtpException::tooMany(RateLimiter::availableIn($limiterKey));
        }

        $code = $this->generate();
        $minutes = SecuritySettings::ttlMinutes();

        // Only the newest code is valid.
        OtpCode::where('user_id', $user->id)->where('purpose', $purpose)->usable()
            ->update(['expires_at' => now()]);

        $otp = OtpCode::create([
            'user_id' => $user->id,
            'purpose' => $purpose,
            'channel' => $channel,
            'destination' => $this->destination($user, $channel),
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes($minutes),
            'ip_address' => request()?->ip(),
        ]);

        if (! $this->deliver($user, $channel, $code, $minutes)) {
            $otp->delete();
            throw OtpException::sendFailed($channel);
        }

        RateLimiter::hit($limiterKey, SecuritySettings::SEND_WINDOW);

        activity('auth')
            ->causedBy($user)
            ->performedOn($user)
            ->withProperties(['purpose' => $purpose, 'channel' => $channel, 'to' => $this->maskedDestination($user, $channel)])
            ->event('otp_sent')
            ->log("One-time code sent by {$channel}");

        return $otp;
    }

    /** Seconds until another code may be requested (0 = now). */
    public function cooldownRemaining(User $user, string $purpose): int
    {
        $last = $this->latest($user, $purpose);
        if (! $last) {
            return 0;
        }

        $readyAt = $last->created_at->copy()->addSeconds(SecuritySettings::resendSeconds());

        return $readyAt->isFuture() ? (int) ceil(now()->diffInSeconds($readyAt, true)) : 0;
    }

    public function latest(User $user, string $purpose): ?OtpCode
    {
        return OtpCode::where('user_id', $user->id)->where('purpose', $purpose)->latest('id')->first();
    }

    /* ───────────────────────── Verify ───────────────────────── */

    /**
     * Check a code. Correct → the code is consumed (single use) and true is
     * returned. Wrong → the attempt is counted; after the limit the code dies.
     */
    public function verify(User $user, string $purpose, string $code): bool
    {
        $code = preg_replace('/\D+/', '', $code);

        $otp = OtpCode::where('user_id', $user->id)->where('purpose', $purpose)->usable()->latest('id')->first();
        if (! $otp || $code === '') {
            return false;
        }

        if ($otp->attempts >= SecuritySettings::maxAttempts()) {
            $otp->update(['expires_at' => now()]);

            return false;
        }

        if (Hash::check($code, $otp->code_hash)) {
            $otp->update(['consumed_at' => now()]);

            return true;
        }

        $otp->attempts++;
        if ($otp->attempts >= SecuritySettings::maxAttempts()) {
            $otp->expires_at = now();
        }
        $otp->save();

        return false;
    }

    /** True when the latest code can no longer be tried (used up / expired). */
    public function needsNewCode(User $user, string $purpose): bool
    {
        return ! OtpCode::where('user_id', $user->id)->where('purpose', $purpose)->usable()->exists();
    }

    public function attemptsLeft(User $user, string $purpose): int
    {
        $otp = OtpCode::where('user_id', $user->id)->where('purpose', $purpose)->usable()->latest('id')->first();

        return $otp ? max(0, SecuritySettings::maxAttempts() - $otp->attempts) : 0;
    }

    /* ───────────────────────── Internals ───────────────────────── */

    protected function generate(): string
    {
        if (static::$generator) {
            return (string) call_user_func(static::$generator);
        }

        $length = SecuritySettings::codeLength();

        return str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
    }

    protected function deliver(User $user, string $channel, string $code, int $minutes): bool
    {
        $data = [
            'name' => $user->name,
            'email' => $user->email,
            'code' => $code,
            'minutes' => $minutes,
            'app_name' => Setting::get('site_name', config('app.name'), 'general'),
            'year' => now()->year,
        ];

        try {
            return $channel === self::CHANNEL_SMS
                ? $this->deliverSms($user, $data)
                : $this->deliverEmail($user, $data);
        } catch (\Throwable $e) {
            Log::warning('OTP delivery failed.', ['user_id' => $user->id, 'channel' => $channel, 'error' => $e->getMessage()]);

            return false;
        }
    }

    protected function deliverEmail(User $user, array $data): bool
    {
        $template = EmailTemplate::where('key', 'otp')->where('is_active', true)->first();

        if ($template) {
            Mail::to($user->email)->sendNow(new TemplatedMail($template, $data));
        } else {
            Mail::raw(
                "Your {$data['app_name']} verification code is {$data['code']}. It expires in {$data['minutes']} minutes.\n\nIf you didn't try to sign in, change your password.",
                fn ($m) => $m->to($user->email)->subject("Your {$data['app_name']} verification code")
            );
        }

        return true;
    }

    protected function deliverSms(User $user, array $data): bool
    {
        $template = SmsTemplate::where('key', 'otp')->where('is_active', true)->first();
        $body = $template?->render($data)
            ?: "Your {$data['app_name']} code is {$data['code']}. It expires in {$data['minutes']} minutes.";

        // Make sure the code is in the text even if the template was edited badly.
        if (! str_contains($body, $data['code'])) {
            $body = "{$data['code']} — {$body}";
        }

        $response = app(SmsManager::class)->sendNow(new SmsMessage($user->phoneE164(), $body, context: 'otp'));

        return (bool) $response->success;
    }
}
