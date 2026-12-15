<?php

namespace App\Support;

use App\Models\Country;
use App\Models\Setting;
use App\Models\SmsGatewayConfig;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * One place for phone-number handling.
 *
 * Storage convention (users, profiles, settings): the dial code lives in its
 * own column (`country_code`, e.g. "+880") and the number holds the national
 * part as typed ("01711-000000"). Use e164() whenever a number leaves the
 * app (SMS, WhatsApp, tel: links) and display() for showing it.
 */
class PhoneNumber
{
    /**
     * International (E.164) form: "+8801711000000".
     *
     *  - numbers already starting with "+" or "00" keep their own code;
     *  - otherwise $code (or $fallbackCode) is prefixed and a single national
     *    trunk "0" is dropped (01711… → +8801711…);
     *  - without any code the cleaned digits are returned unchanged.
     */
    public static function e164(?string $code, ?string $phone, ?string $fallbackCode = null): ?string
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return null;
        }

        $hasPlus = str_starts_with($phone, '+');
        $digits = preg_replace('/\D+/', '', $phone);
        if ($digits === '') {
            return null;
        }

        if ($hasPlus) {
            return '+' . $digits;
        }
        if (str_starts_with($digits, '00')) {
            return '+' . substr($digits, 2);
        }

        $dial = self::cleanCode($code) ?? self::cleanCode($fallbackCode);
        if ($dial === null) {
            return $digits;
        }

        $dialDigits = substr($dial, 1);

        // Already contains the country code without the plus (8801711…). The
        // length guard keeps national numbers that merely start with the same
        // digits (e.g. Indian 91xxxxxxxx with +91) from being misread.
        if (str_starts_with($digits, $dialDigits) && strlen($digits) > strlen($dialDigits) + 8) {
            return '+' . $digits;
        }

        return $dial . preg_replace('/^0/', '', $digits);
    }

    /** Human form: "+880 01711-000000" (keeps what the user typed for the national part). */
    public static function display(?string $code, ?string $phone): ?string
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return null;
        }

        if (str_starts_with($phone, '+') || ! ($dial = self::cleanCode($code))) {
            return $phone;
        }

        return $dial . ' ' . $phone;
    }

    /** "+880" from "880", " +880 ", "00880"; null when empty/invalid. */
    public static function cleanCode(?string $code): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $code);
        $digits = preg_replace('/^00/', '', $digits);

        return $digits !== '' ? '+' . $digits : null;
    }

    /**
     * Default dial code for new forms and SMS: the company country's code
     * (Site Settings → Company), else the active SMS gateway's default.
     */
    public static function defaultCode(): ?string
    {
        return once(function () {
            $countryId = Setting::get('company_country_id', null, 'company');
            $code = $countryId ? Country::whereKey($countryId)->value('phone_code') : null;

            return self::cleanCode($code) ?? self::gatewayDefaultCode();
        });
    }

    /** Default code configured on the active SMS gateway. */
    public static function gatewayDefaultCode(): ?string
    {
        return once(fn () => self::cleanCode(SmsGatewayConfig::active()?->default_country_code));
    }

    /**
     * Active countries with a dial code, one per code, for pickers. Cached
     * briefly; call forgetCountries() after editing the country list.
     */
    public static function countries(): Collection
    {
        return Cache::remember('phone_code_countries', now()->addMinutes(10), fn () => Country::active()
            ->whereNotNull('phone_code')
            ->where('phone_code', '!=', '')
            ->orderBy('name')
            ->get(['id', 'name', 'phone_code', 'emoji_flag'])
            ->unique('phone_code')
            ->values());
    }

    public static function forgetCountries(): void
    {
        Cache::forget('phone_code_countries');
    }
}
