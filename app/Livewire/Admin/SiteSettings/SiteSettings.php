<?php

namespace App\Livewire\Admin\SiteSettings;

use App\Livewire\Traits\WithMediaPicker;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Language;
use App\Models\Setting;
use App\Support\SecuritySettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class SiteSettings extends Component
{
    use WithMediaPicker;

    public string $activeGroup = 'general';

    // General
    public string  $site_name        = '';
    public string  $site_short_name  = '';
    public string  $site_tagline     = '';

    // Application (read-only display + maintenance toggle, not part of the general save)
    public bool $maintenance_mode = false;

    // Company
    public string $company_name          = '';
    public string $company_legal_name    = '';
    public string $company_email         = '';
    public string $company_phone_code    = '';
    public string $company_phone         = '';
    public string $company_mobile_code   = '';
    public string $company_mobile        = '';
    public string $company_website       = '';
    public string $company_address       = '';
    public string $company_city          = '';
    public string $company_state         = '';
    public ?int   $company_country_id    = null;
    public string $company_postal_code   = '';
    public string $company_tax_number    = '';
    public string $company_trade_license = '';
    public string $company_map_location  = '';

    public ?int $company_logo    = null;
    public ?int $company_favicon = null;

    // Branding (file IDs)
    public ?int $site_logo        = null;
    public ?int $site_logo_black  = null;
    public ?int $site_logo_white  = null;
    public ?int $site_logo_symbol = null;
    public ?int $site_favicon     = null;

    // Localization
    public string  $timezone           = 'UTC';
    public string  $date_format        = 'd-m-Y';
    public string  $time_format        = 'H:i';
    public string  $currency           = 'USD';
    public string  $currency_symbol    = '$';
    public string  $number_format      = '1,234.56';
    public ?int    $default_language_id = null;

    // Mail
    public string $mail_from_name    = '';
    public string $mail_from_address = '';

    // Social
    public string $facebook       = '';
    public string $facebook_group = '';
    public string $twitter        = '';
    public string $instagram      = '';
    public string $linkedin       = '';
    public string $tiktok         = '';

    // Registration
    public bool $allow_registration    = true;
    public bool $restrict_by_country   = false;
    public bool $require_email_verify  = false;

    // Security — two-step sign-in (email / SMS one-time codes)
    public bool $two_factor_email_enabled  = true;
    public bool $two_factor_sms_enabled    = true;
    public bool $two_factor_allow_fallback = true;
    public bool $two_factor_enforce_admin  = false;
    public $otp_length         = 6;   // untyped: an emptied number input must reach validation (Livewire would reset a typed int)
    public $otp_ttl_minutes    = 5;
    public $otp_max_attempts   = 5;
    public $otp_resend_seconds = 60;
    /** @var array<int, string> */
    public array $timezoneOptions = [];

    public function mount(): void
    {
        $this->timezoneOptions = timezone_identifiers_list();

        $this->loadSettings();
    }

    public function setGroup(string $group): void
    {
        $this->activeGroup = $group;
    }

    /**
     * Applies immediately — not part of the "Save Settings" form flow, since
     * this mutates live filesystem/maintenance state rather than a Setting row.
     */
    public function toggleMaintenanceMode(): void
    {
        $goingDown = ! app()->isDownForMaintenance();

        Artisan::call($goingDown ? 'down' : 'up');

        $this->maintenance_mode = app()->isDownForMaintenance();

        activity('settings')
            ->causedBy(auth()->user())
            ->event('updated')
            ->log($goingDown ? 'Application was put into maintenance mode' : 'Application was brought back online');

        $this->dispatch('toast', [
            'type'    => 'success',
            'message' => $goingDown ? 'Application is now in maintenance mode' : 'Application is back online',
        ]);
    }

    public function save(): void
    {
        if ($this->activeGroup === 'general') {
            $this->validate([
                'site_name'       => 'required|string|max:100',
                'site_short_name' => 'nullable|string|max:50',
            ]);

            $old = [
                'site_name'       => Setting::get('site_name'),
                'site_short_name' => Setting::get('site_short_name'),
                'site_tagline'    => Setting::get('site_tagline'),
            ];

            Setting::set('site_name',         $this->site_name);
            Setting::set('site_short_name',   $this->site_short_name);
            Setting::set('site_tagline',      $this->site_tagline);
            Setting::set('site_logo',         $this->site_logo        ? (string) $this->site_logo        : null);
            Setting::set('site_logo_black',   $this->site_logo_black  ? (string) $this->site_logo_black  : null);
            Setting::set('site_logo_white',   $this->site_logo_white  ? (string) $this->site_logo_white  : null);
            Setting::set('site_logo_symbol',  $this->site_logo_symbol ? (string) $this->site_logo_symbol : null);
            Setting::set('site_favicon',      $this->site_favicon     ? (string) $this->site_favicon     : null);

            $new = [
                'site_name'       => $this->site_name,
                'site_short_name' => $this->site_short_name,
                'site_tagline'    => $this->site_tagline,
            ];

            $this->logSettingsChange('General settings were updated', $old, $new);
        }

        if ($this->activeGroup === 'company') {
            $this->validate([
                'company_name'       => 'required|string|max:150',
                'company_legal_name' => 'nullable|string|max:150',
                'company_email'      => 'nullable|email|max:150',
                'company_phone_code' => 'nullable|exists:countries,phone_code',
                'company_phone'      => ['nullable', 'string', 'max:30', 'regex:/^\+?[0-9\s\-().]+$/'],
                'company_mobile_code' => 'nullable|exists:countries,phone_code',
                'company_mobile'     => ['nullable', 'string', 'max:30', 'regex:/^\+?[0-9\s\-().]+$/'],
                'company_website'    => 'nullable|url|max:150',
                'company_address'    => 'nullable|string|max:255',
                'company_city'       => 'nullable|string|max:100',
                'company_state'      => 'nullable|string|max:100',
                'company_country_id' => 'nullable|integer|exists:countries,id',
                'company_postal_code'   => 'nullable|string|max:20',
                'company_tax_number'    => 'nullable|string|max:50',
                'company_trade_license' => 'nullable|string|max:50',
                'company_map_location'  => 'nullable|string|max:1000',
            ]);

            $companyFields = [
                'company_name', 'company_legal_name', 'company_email',
                'company_phone_code', 'company_phone', 'company_mobile_code',
                'company_mobile', 'company_website', 'company_address', 'company_city',
                'company_state', 'company_country_id', 'company_postal_code',
                'company_tax_number', 'company_trade_license', 'company_map_location',
            ];

            $old = [];
            foreach ($companyFields as $field) {
                $old[$field] = Setting::get($field, null, 'company');
            }

            foreach ($companyFields as $field) {
                Setting::set($field, $this->$field !== null ? (string) $this->$field : null, 'company');
            }

            Setting::set('company_logo',    $this->company_logo    ? (string) $this->company_logo    : null, 'company');
            Setting::set('company_favicon', $this->company_favicon ? (string) $this->company_favicon : null, 'company');

            $new = [];
            foreach ($companyFields as $field) {
                $new[$field] = $this->$field;
            }

            $this->logSettingsChange('Company information was updated', $old, $new);
        }

        if ($this->activeGroup === 'localization') {
            $this->validate([
                'timezone'            => 'required|string|timezone',
                'date_format'         => 'required|string',
                'time_format'         => 'required|string',
                'currency'            => 'required|string|exists:currencies,code',
                'default_language_id' => 'required|integer|exists:languages,id',
            ]);

            $old = [
                'timezone'        => Setting::get('timezone', null, 'localization'),
                'date_format'     => Setting::get('date_format', null, 'localization'),
                'time_format'     => Setting::get('time_format', null, 'localization'),
                'currency'        => Setting::get('currency', null, 'localization'),
                'currency_symbol' => Setting::get('currency_symbol', null, 'localization'),
                'number_format'   => Setting::get('number_format', null, 'localization'),
            ];

            $selectedCurrency = Currency::where('code', $this->currency)->firstOrFail();
            $this->currency_symbol = $selectedCurrency->symbol ?? '';

            Setting::set('timezone',        $this->timezone,        'localization');
            Setting::set('date_format',     $this->date_format,     'localization');
            Setting::set('time_format',     $this->time_format,     'localization');
            Setting::set('currency',        $this->currency,        'localization');
            Setting::set('currency_symbol', $this->currency_symbol, 'localization');
            Setting::set('number_format',   $this->number_format,   'localization');

            $language = Language::findOrFail($this->default_language_id);

            if (! $language->is_default) {
                DB::transaction(function () use ($language) {
                    Language::where('is_default', true)->update(['is_default' => false]);
                    $language->update(['is_default' => true]);
                });

                Cache::forget('languages:active');
            }

            $new = [
                'timezone'        => $this->timezone,
                'date_format'     => $this->date_format,
                'time_format'     => $this->time_format,
                'currency'        => $this->currency,
                'currency_symbol' => $this->currency_symbol,
                'number_format'   => $this->number_format,
            ];

            $this->logSettingsChange('Localization settings were updated', $old, $new);
        }

        if ($this->activeGroup === 'mail') {
            $this->validate([
                'mail_from_name'    => 'required|string|max:100',
                'mail_from_address' => 'required|email',
            ]);

            $old = [
                'from_name'    => Setting::get('from_name',    '', 'mail'),
                'from_address' => Setting::get('from_address', '', 'mail'),
            ];

            Setting::set('from_name',    $this->mail_from_name,    'mail');
            Setting::set('from_address', $this->mail_from_address, 'mail');

            $this->logSettingsChange('Mail settings were updated', $old, [
                'from_name'    => $this->mail_from_name,
                'from_address' => $this->mail_from_address,
            ]);
        }

        if ($this->activeGroup === 'social') {
            $old = [
                'facebook'       => Setting::get('facebook',       '', 'social'),
                'facebook_group' => Setting::get('facebook_group', '', 'social'),
                'twitter'        => Setting::get('twitter',        '', 'social'),
                'instagram'      => Setting::get('instagram',      '', 'social'),
                'linkedin'       => Setting::get('linkedin',       '', 'social'),
                'tiktok'         => Setting::get('tiktok',         '', 'social'),
            ];

            Setting::set('facebook',       $this->facebook,       'social');
            Setting::set('facebook_group', $this->facebook_group, 'social');
            Setting::set('twitter',        $this->twitter,        'social');
            Setting::set('instagram',      $this->instagram,      'social');
            Setting::set('linkedin',       $this->linkedin,       'social');
            Setting::set('tiktok',         $this->tiktok,         'social');

            $this->logSettingsChange('Social settings were updated', $old, [
                'facebook'       => $this->facebook,
                'facebook_group' => $this->facebook_group,
                'twitter'        => $this->twitter,
                'instagram'      => $this->instagram,
                'linkedin'       => $this->linkedin,
                'tiktok'         => $this->tiktok,
            ]);
        }

        if ($this->activeGroup === 'security') {
            $this->validate([
                'otp_length'         => 'required|integer|min:6|max:8',
                'otp_ttl_minutes'    => 'required|integer|min:1|max:30',
                'otp_max_attempts'   => 'required|integer|min:3|max:10',
                'otp_resend_seconds' => 'required|integer|min:30|max:600',
            ]);

            $fields = [
                'two_factor_email_enabled', 'two_factor_sms_enabled', 'two_factor_allow_fallback',
                'two_factor_enforce_admin', 'otp_length', 'otp_ttl_minutes', 'otp_max_attempts', 'otp_resend_seconds',
            ];

            $old = [];
            foreach ($fields as $field) {
                $old[$field] = Setting::get($field, null, SecuritySettings::GROUP);
            }

            foreach ($fields as $field) {
                $value = $this->$field;
                Setting::set($field, is_bool($value) ? ($value ? '1' : '0') : (string) $value, SecuritySettings::GROUP);
            }
            Setting::forgetGroup(SecuritySettings::GROUP);

            $this->logSettingsChange('Security settings were updated', $old, collect($fields)->mapWithKeys(fn ($f) => [$f => $this->$f])->all());
        }

        if ($this->activeGroup === 'registration') {
            $old = [
                'allow_registration'   => (bool) Setting::get('allow_registration',   '1', 'registration'),
                'restrict_by_country'  => (bool) Setting::get('restrict_by_country',  '0', 'registration'),
                'require_email_verify' => (bool) Setting::get('require_email_verify', '0', 'registration'),
            ];

            Setting::set('allow_registration',   $this->allow_registration   ? '1' : '0', 'registration');
            Setting::set('restrict_by_country',  $this->restrict_by_country  ? '1' : '0', 'registration');
            Setting::set('require_email_verify', $this->require_email_verify ? '1' : '0', 'registration');
            Setting::forgetGroup('registration');

            $this->logSettingsChange('Registration settings were updated', $old, [
                'allow_registration'   => $this->allow_registration,
                'restrict_by_country'  => $this->restrict_by_country,
                'require_email_verify' => $this->require_email_verify,
            ]);
        }

        $this->dispatch('toast', ['type' => 'success', 'message' => 'Settings saved successfully']);
    }

    private function logSettingsChange(string $description, array $old, array $new): void
    {
        $changed = array_filter(array_keys($new), fn ($k) => ($old[$k] ?? null) != ($new[$k] ?? null));

        if (empty($changed)) {
            return;
        }

        activity('settings')
            ->causedBy(auth()->user())
            ->withProperties([
                'old'        => array_intersect_key($old, array_flip($changed)),
                'attributes' => array_intersect_key($new, array_flip($changed)),
            ])
            ->event('updated')
            ->log($description);
    }

    /** Picking the company country pre-selects its dial code for empty phone fields. */
    public function updatedCompanyCountryId($value): void
    {
        $code = $value ? Country::whereKey($value)->value('phone_code') : null;
        if (! $code) {
            return;
        }

        if ($this->company_phone === '') {
            $this->company_phone_code = $code;
        }
        if ($this->company_mobile === '') {
            $this->company_mobile_code = $code;
        }
    }

    public function render()
    {
        return view('livewire.admin.site-settings.site-settings', [
            'languages'  => Language::active()->ordered()->get(),
            'currencies' => Currency::ordered()->get(),
            'countries'  => Country::active()->orderBy('name')->get(),
        ])->layout('layouts.admin.admin');
    }

    private function loadSettings(): void
    {
        $this->site_name        = Setting::get('site_name',       'Laravel Starter Kit');
        $this->site_short_name  = Setting::get('site_short_name', '');
        $this->site_tagline     = Setting::get('site_tagline',    '');

        $this->maintenance_mode = app()->isDownForMaintenance();

        $this->company_name          = Setting::get('company_name',          '', 'company');
        $this->company_legal_name    = Setting::get('company_legal_name',    '', 'company');
        $this->company_email         = Setting::get('company_email',         '', 'company');
        $this->company_phone         = Setting::get('company_phone',         '', 'company');
        $this->company_mobile        = Setting::get('company_mobile',        '', 'company');
        $this->company_phone_code    = Setting::get('company_phone_code',    '', 'company') ?: (string) default_phone_code();
        $this->company_mobile_code   = Setting::get('company_mobile_code',   '', 'company') ?: (string) default_phone_code();
        $this->company_website       = Setting::get('company_website',       '', 'company');
        $this->company_address       = Setting::get('company_address',       '', 'company');
        $this->company_city          = Setting::get('company_city',          '', 'company');
        $this->company_state         = Setting::get('company_state',         '', 'company');
        $this->company_postal_code   = Setting::get('company_postal_code',   '', 'company');
        $this->company_tax_number    = Setting::get('company_tax_number',    '', 'company');
        $this->company_trade_license = Setting::get('company_trade_license', '', 'company');
        $this->company_map_location  = Setting::get('company_map_location',  '', 'company');

        $this->company_country_id = ($v = Setting::get('company_country_id', null, 'company')) ? (int) $v : null;
        $this->company_logo       = ($v = Setting::get('company_logo',       null, 'company')) ? (int) $v : null;
        $this->company_favicon    = ($v = Setting::get('company_favicon',    null, 'company')) ? (int) $v : null;

        $this->site_logo        = ($v = Setting::get('site_logo'))        ? (int) $v : null;
        $this->site_logo_black  = ($v = Setting::get('site_logo_black'))  ? (int) $v : null;
        $this->site_logo_white  = ($v = Setting::get('site_logo_white'))  ? (int) $v : null;
        $this->site_logo_symbol = ($v = Setting::get('site_logo_symbol')) ? (int) $v : null;
        $this->site_favicon     = ($v = Setting::get('site_favicon'))     ? (int) $v : null;

        $this->timezone         = Setting::get('timezone',        'Asia/Dhaka', 'localization');
        $this->date_format      = Setting::get('date_format',     'd-m-Y',      'localization');
        $this->time_format      = Setting::get('time_format',     'H:i',        'localization');
        $this->currency         = Setting::get('currency',        'BDT',        'localization');
        $this->currency_symbol  = Setting::get('currency_symbol', '৳',          'localization');
        $this->number_format    = Setting::get('number_format',  '1,234.56',    'localization');

        $this->default_language_id = Language::where('is_default', true)->value('id');

        $this->mail_from_name    = Setting::get('from_name',    'Laravel Starter Kit', 'mail');
        $this->mail_from_address = Setting::get('from_address', '', 'mail');

        $this->facebook       = Setting::get('facebook',       '', 'social');
        $this->facebook_group = Setting::get('facebook_group', '', 'social');
        $this->twitter        = Setting::get('twitter',        '', 'social');
        $this->instagram      = Setting::get('instagram',      '', 'social');
        $this->linkedin       = Setting::get('linkedin',       '', 'social');
        $this->tiktok         = Setting::get('tiktok',         '', 'social');

        $this->allow_registration   = (bool) Setting::get('allow_registration',   '1', 'registration');
        $this->restrict_by_country  = (bool) Setting::get('restrict_by_country',  '0', 'registration');
        $this->require_email_verify = (bool) Setting::get('require_email_verify', '0', 'registration');

        $this->two_factor_email_enabled  = SecuritySettings::emailOtpEnabled();
        $this->two_factor_sms_enabled    = SecuritySettings::smsOtpEnabled();
        $this->two_factor_allow_fallback = SecuritySettings::allowFallback();
        $this->two_factor_enforce_admin  = SecuritySettings::enforceForAdminPanel();
        $this->otp_length         = SecuritySettings::codeLength();
        $this->otp_ttl_minutes    = SecuritySettings::ttlMinutes();
        $this->otp_max_attempts   = SecuritySettings::maxAttempts();
        $this->otp_resend_seconds = SecuritySettings::resendSeconds();    }
}
