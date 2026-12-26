<?php
//Helpers/Helpers.php
use App\Models\File;
use App\Models\Language;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

if (!function_exists('file_path')) {
    /**
     * $type = 'thumbnail' falls back to the original when no thumbnail
     * exists (generation is best-effort — see App\Services\Media\ThumbnailService).
     */
    function file_path($id, $type = 'original')
    {
        $file = File::with('items')->find($id);

        if (!$file) {
            return null;
        }

        $item = $file->items->firstWhere('type', $type);

        if (!$item && $type === 'thumbnail') {
            $item = $file->items->firstWhere('type', 'original');
        }

        return $item ? asset('storage/' . $item->path) : null;
    }
}

if (!function_exists('site_logo')) {
    /**
     * URL of the first of these Site Settings logos that is set (and whose file still exists).
     * Light pages: site_logo, site_logo_black, site_logo_white. Null when there is none.
     */
    function site_logo(string ...$keys): ?string
    {
        foreach ($keys ?: ['site_logo', 'site_logo_black', 'site_logo_white'] as $key) {
            $id = \App\Models\Setting::get($key, null, 'general');
            if ($id && ($url = file_path($id))) {
                return $url;
            }
        }

        return null;
    }
}

if (!function_exists('site_timezone')) {
    /**
     * The site's configured display timezone (falls back to config('app.timezone'), i.e. UTC storage).
     */
    function site_timezone(): string
    {
        $timezone = Setting::get('timezone', config('app.timezone'), 'localization');

        return in_array($timezone, timezone_identifiers_list(), true) ? $timezone : config('app.timezone');
    }
}

if (!function_exists('local_time')) {
    /**
     * Convert a stored (UTC) datetime to the site's configured display timezone.
     * Storage/casting stays UTC; only this converts for display.
     */
    function local_time(\DateTimeInterface|string|null $date): ?Carbon
    {
        if ($date === null) {
            return null;
        }

        return Carbon::parse($date)->setTimezone(site_timezone());
    }
}

if (!function_exists('local_today')) {
    /**
     * Midnight of today in the site's timezone (Bangladesh), as a stored-time
     * (UTC) Carbon, ready to compare with database columns: "today" starts at
     * 12 AM local, not 12 AM UTC.
     */
    function local_today(): Carbon
    {
        return Carbon::now(site_timezone())->startOfDay()->setTimezone(config('app.timezone'));
    }
}

if (!function_exists('active_languages')) {
    /**
     * All active languages, cached. Bust via Cache::forget('languages:active')
     * whenever a Language row's is_active/direction/is_default changes.
     *
     * @return \Illuminate\Support\Collection<int, Language>
     */
    function active_languages(): \Illuminate\Support\Collection
    {
        return Cache::rememberForever('languages:active', function () {
            return Language::active()->ordered()->get();
        });
    }
}

if (!function_exists('site_direction')) {
    /**
     * Layout direction ('ltr'|'rtl') for a given language code, or the default
     * language if no code is given. Used by the public frontend only — the
     * admin panel always renders ltr regardless of language data.
     */
    function site_direction(?string $code = null): string
    {
        $languages = active_languages();

        $language = $code
            ? $languages->firstWhere('code', $code)
            : $languages->firstWhere('is_default', true);

        return $language->direction ?? 'ltr';
    }
}

if (!function_exists('phone_e164')) {
    /**
     * International form of a stored phone: phone_e164('+880', '01711-000000') → "+8801711000000".
     * Falls back to the default dial code when $code is empty.
     */
    function phone_e164(?string $code, ?string $phone): ?string
    {
        return \App\Support\PhoneNumber::e164($code, $phone, \App\Support\PhoneNumber::defaultCode());
    }
}

if (!function_exists('phone_display')) {
    /** Display form: phone_display('+880', '01711000000') → "+880 01711000000". */
    function phone_display(?string $code, ?string $phone): ?string
    {
        return \App\Support\PhoneNumber::display($code, $phone);
    }
}

if (!function_exists('default_phone_code')) {
    /** Default dial code for new phone fields (company country, else SMS gateway default). */
    function default_phone_code(): ?string
    {
        return \App\Support\PhoneNumber::defaultCode();
    }
}
