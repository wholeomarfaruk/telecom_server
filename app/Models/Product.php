<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What a customer buys (UI: "Services"): mobile recharge, DPDC meter,
 * send money … It has no balance — it is done through a wallet (bKash,
 * Rocket …) whose ServiceAction is linked to it. See ServiceRouter.
 */
class Product extends Model
{
    public const CATEGORIES = [
        'mobile_recharge' => 'Mobile recharge',
        'bill_payment' => 'Bill payment',
        'money_transfer' => 'Money transfer',
        'other' => 'Other',
    ];

    protected $fillable = [
        'code', 'name', 'category', 'description', 'logo_id',
        'min_amount', 'max_amount', 'quick_amounts', 'charge_rules', 'account_types', 'default_account_type',
        'number_length', 'number_label', 'contact_mode', 'contact_label', 'contact_length', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'min_amount' => 'decimal:2',
            'max_amount' => 'decimal:2',
            'account_types' => 'array',
            'quick_amounts' => 'array',
            'charge_rules' => 'array',
            'number_length' => 'integer',
            'contact_length' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** Wallet actions that can do this service (bKash → DPDC, Rocket → DPDC …). */
    public function actions(): HasMany
    {
        return $this->hasMany(ServiceAction::class);
    }

    /** SMS rules that record money in as this service (bkacr → Cash out). */
    public function smsRules(): HasMany
    {
        return $this->hasMany(SmsRule::class);
    }

    public function logoUrl(): ?string
    {
        return $this->logo_id ? once(fn () => file_path($this->logo_id, 'thumbnail')) : null;
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst((string) $this->category);
    }

    /**
     * Account types offered for this service: the admin's list (Services →
     * edit), or all of them when none is set. [key => label]
     */
    public function accountTypeOptions(): array
    {
        $all = Transaction::ACCOUNT_TYPES;

        return $this->account_types ? array_intersect_key($all, array_flip($this->account_types)) : $all;
    }

    /**
     * Types the customer panel offers: the admin's list, or prepaid / postpaid
     * for mobile recharge; nothing for other services without a list.
     */
    public function customerTypeOptions(): array
    {
        if ($this->account_types) {
            return $this->accountTypeOptions();
        }

        return $this->isMobileRecharge() ? ['prepaid' => 'Prepaid', 'postpaid' => 'Postpaid'] : [];
    }

    /** The pre-selected type, only if it is still offered. */
    public function defaultAccountType(): string
    {
        $options = $this->accountTypeOptions();
        if ($this->default_account_type && isset($options[$this->default_account_type])) {
            return $this->default_account_type;
        }

        return count($options) === 1 ? (string) array_key_first($options) : '';
    }

    public const DEFAULT_QUICK_AMOUNTS = [50, 100, 500, 1000];

    /**
     * Chips under the amount: the admin's list (a label makes it an offer,
     * e.g. ৳49 "1GB · 7 days"), else the defaults that fit the min/max.
     *
     * @return list<array{amount: float, label: ?string}>
     */
    public function quickAmounts(): array
    {
        if ($this->quick_amounts) {
            return array_map(fn ($q) => ['amount' => (float) $q['amount'], 'label' => $q['label'] ?? null], $this->quick_amounts);
        }

        return array_values(array_map(fn ($a) => ['amount' => (float) $a, 'label' => null], array_filter(self::DEFAULT_QUICK_AMOUNTS,
            fn ($a) => ($this->min_amount === null || $a >= (float) $this->min_amount) && ($this->max_amount === null || $a <= (float) $this->max_amount))));
    }

    /** "500\n49 | 1GB · 7 days" ⇄ quick_amounts — one per line for the admin form. */
    public static function parseQuickAmounts(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', trim($text)) as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$amount, $label] = array_pad(array_map('trim', explode('|', $line, 2)), 2, null);
            $amount = str_replace([',', '৳'], '', (string) $amount);
            if (! is_numeric($amount) || (float) $amount <= 0) {
                throw new \InvalidArgumentException("\"{$line}\" — start each line with an amount.");
            }
            $out[] = array_filter(['amount' => round((float) $amount, 2), 'label' => $label ? mb_substr($label, 0, 40) : null], fn ($v) => $v !== null);
        }

        return array_slice($out, 0, 20);
    }

    public function quickAmountsText(): string
    {
        return collect($this->quick_amounts ?? [])
            ->map(fn ($q) => static::amountText((float) $q['amount']) . (! empty($q['label']) ? ' | ' . $q['label'] : ''))
            ->implode("\n");
    }

    // ── What the customer pays ──────────────────────────────────────────

    /**
     * Suggested bill (we send money out): amount + fee, rounded up.
     *   "499 | 10"  up to ৳499 → +৳10      "* | 1%"  anything else → +1%      "round 5"  199 → 200
     */
    public function chargeFor(float $amount): float
    {
        return \App\Support\MoneyRules::roundUp($this->charge_rules, $amount + \App\Support\MoneyRules::fee($this->charge_rules, $amount));
    }

    /**
     * Suggested cash to give (money came in to us, e.g. the customer sent to
     * our personal number): amount − what we keep, rounded down.
     *   "* | 1.5%" → 1000 in, ৳985 out.
     */
    public function payoutFor(float $amount): float
    {
        return \App\Support\MoneyRules::roundDown($this->charge_rules, $amount - \App\Support\MoneyRules::fee($this->charge_rules, $amount));
    }

    /** Admin text ⇄ charge_rules (see MoneyRules). */
    public static function parseChargeRules(string $text): ?array
    {
        return \App\Support\MoneyRules::parse($text);
    }

    public function chargeRulesText(): string
    {
        return \App\Support\MoneyRules::text($this->charge_rules);
    }

    public static function amountText(float $amount): string
    {
        return $amount == (int) $amount ? (string) (int) $amount : number_format($amount, 2, '.', '');
    }

    public const CONTACT_MODES = ['optional' => 'Optional', 'required' => 'Required'];

    /** Mobile-number services (recharge, send money, cash in …) vs meter / account numbers. */
    public function takesMobileNumber(): bool
    {
        return in_array($this->category, ['mobile_recharge', 'money_transfer'], true);
    }

    public function numberLabel(): string
    {
        return $this->number_label ?: ($this->takesMobileNumber() ? 'Mobile number' : 'Number');
    }

    /** 11 → "01XXXXXXXXX", 10 → "XXXXXXXXXX". */
    public function numberPlaceholder(): string
    {
        if ($this->number_length) {
            return $this->takesMobileNumber() && $this->number_length >= 11
                ? '01' . str_repeat('X', $this->number_length - 2)
                : str_repeat('X', $this->number_length);
        }

        return $this->takesMobileNumber() ? '01XXXXXXXXX' : 'Number';
    }

    /** Longest number the keypad accepts. */
    public function numberMaxLength(): int
    {
        return $this->number_length ?: ($this->takesMobileNumber() ? 11 : 20);
    }

    public function asksContact(): bool
    {
        return isset(self::CONTACT_MODES[(string) $this->contact_mode]);
    }

    public function contactRequired(): bool
    {
        return $this->contact_mode === 'required';
    }

    public function contactLabel(): string
    {
        return $this->contact_label ?: 'Contact number';
    }

    /** Digits of the contact number: the service's setting, else an 11-digit mobile number. */
    public function contactDigits(): int
    {
        return $this->contact_length ?: 11;
    }

    public function contactPlaceholder(): string
    {
        $n = $this->contactDigits();

        return $n === 11 ? '01XXXXXXXXX' : str_repeat('X', $n);
    }

    public function isMobileRecharge(): bool
    {
        return $this->category === 'mobile_recharge';
    }
}
