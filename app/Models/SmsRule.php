<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * How one kind of wallet SMS is understood, e.g.
 *   bkacr  "bKash agent cash out received"  (?i)cash\s*-?\s*out.*\bfrom\b  → money in
 *
 * A rule can be used by many wallets (service_sms_rule), each with its own
 * order: bKash, Nagad, Rocket and Upay can share one "cash out received".
 * A wallet's rules are checked in its order; the first match wins.
 */
class SmsRule extends Model
{
    public const MONEY_IN = 'money_in';
    public const CONFIRM = 'confirm';
    public const BALANCE = 'balance';
    public const IGNORE = 'ignore';
    public const REFUND = 'refund';

    public const DOES = [
        self::MONEY_IN => 'Money in — new unsettled entry',
        self::CONFIRM => 'Confirm our request (successful)',
        self::BALANCE => 'Only update the balance',
        self::IGNORE => 'Ignore',
        // "Your account has been credited back for failed transaction number R… to transfer 30 TK to 1302264607"
        self::REFUND => 'Operator refunded our request (failed) — send it to Check',
    ];

    protected $fillable = [
        'code', 'name', 'pattern', 'does', 'product_id',
        'needs_account', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'needs_account' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** Wallets using this rule, each with its own order (pivot sort_order). */
    public function wallets(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'service_sms_rule')->withPivot(['id', 'sort_order'])->withTimestamps();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }


    /** Does this rule's pattern match the SMS text (spacing normalised)? */
    public function matches(string $body): bool
    {
        return self::regexMatches($this->pattern, self::normalise($body));
    }

    /** Every way to write "every SMS" is saved as ".", so it is always known as the catch-all. */
    public static function tidyPattern(string $pattern): string
    {
        $pattern = trim($pattern);

        return in_array($pattern, ['.*', '.+', '(?i).', '(?i).*', '(?i).+'], true) ? '.' : $pattern;
    }

    /** A new rule's place in a wallet: last, but before the tail (90 "no money in it", 100 catch-all "."). */
    public static function nextOrder(int $walletId, string $pattern = ''): int
    {
        return $pattern === '.' ? 100
            : min(89, ((int) \Illuminate\Support\Facades\DB::table('service_sms_rule')->where('service_id', $walletId)->where('sort_order', '<', 90)->max('sort_order')) + 10);
    }

    /** "Cash out received" → "cash_out_received" (a free one), so nobody has to think of a code. */
    public static function codeFor(string $name): string
    {
        $code = trim(mb_substr(\Illuminate\Support\Str::slug($name, '_'), 0, 44), '_') ?: 'sms_rule';

        return self::where('code', $code)->exists() ? \App\Livewire\Admin\Services\ServiceList::freeCode($code) : $code;
    }

    public function doesLabel(): string
    {
        return self::DOES[$this->does] ?? $this->does;
    }

    public static function normalise(string $body): string
    {
        return (string) preg_replace('/\s+/u', ' ', trim($body));
    }

    /** Patterns are written Java-style ("(?i)cash out"); PCRE reads them the same. */
    public static function toPcre(string $pattern): string
    {
        return '~' . str_replace('~', '\~', $pattern) . '~u';
    }

    public static function validPattern(mixed $pattern): bool
    {
        return is_string($pattern) && $pattern !== '' && @preg_match(self::toPcre($pattern), '') !== false;
    }

    public static function regexMatches(string $pattern, string $text): bool
    {
        return self::validPattern($pattern) && preg_match(self::toPcre($pattern), $text) === 1;
    }
}
