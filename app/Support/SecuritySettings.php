<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Two-factor / OTP policy, edited in Site Settings → Security
 * (settings group "security"). Values are clamped to safe ranges.
 */
class SecuritySettings
{
    public const GROUP = 'security';

    /** Max codes per user + purpose inside SEND_WINDOW seconds. */
    public const MAX_SENDS = 5;
    public const SEND_WINDOW = 900;

    /** Wrong sign-in codes allowed per user per hour, across all codes. */
    public const MAX_FAILURES_PER_HOUR = 20;

    /** A started sign-in challenge expires after this many seconds. */
    public const CHALLENGE_LIFETIME = 900;

    public static function emailOtpEnabled(): bool
    {
        return (bool) Setting::get('two_factor_email_enabled', '1', self::GROUP);
    }

    public static function smsOtpEnabled(): bool
    {
        return (bool) Setting::get('two_factor_sms_enabled', '1', self::GROUP);
    }

    /** Let users switch to another available channel on the challenge screen. */
    public static function allowFallback(): bool
    {
        return (bool) Setting::get('two_factor_allow_fallback', '1', self::GROUP);
    }

    /** Admin-panel users without any 2FA get an email code at sign-in. */
    public static function enforceForAdminPanel(): bool
    {
        return (bool) Setting::get('two_factor_enforce_admin', '0', self::GROUP);
    }

    public static function codeLength(): int
    {
        // ≥ 6 digits: with the attempt / resend limits below, guessing stays negligible.
        return self::clamp(Setting::get('otp_length', 6, self::GROUP), 6, 8);
    }

    public static function ttlMinutes(): int
    {
        return self::clamp(Setting::get('otp_ttl_minutes', 5, self::GROUP), 1, 30);
    }

    public static function maxAttempts(): int
    {
        return self::clamp(Setting::get('otp_max_attempts', 5, self::GROUP), 3, 10);
    }

    public static function resendSeconds(): int
    {
        return self::clamp(Setting::get('otp_resend_seconds', 60, self::GROUP), 30, 600);
    }

    protected static function clamp(mixed $value, int $min, int $max): int
    {
        return max($min, min($max, (int) $value));
    }
}
