<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line in a customer's khata. amount > 0: they owe us more (pabo);
 * amount < 0: they paid / we owe them (debo).
 */
class CustomerEntry extends Model
{
    public const TYPES = [
        'due' => 'Due (baki)',
        'paid' => 'Due paid',
        'reversal' => 'Reversed',
        'payment' => 'Payment received',
        'deposit' => 'Deposit (jama)',
        'given' => 'Given to customer',
        'adjust' => 'Adjustment',
    ];

    /** Staff entries from the customer page: [type => sign]. */
    public const MANUAL = ['payment' => -1, 'deposit' => -1, 'given' => 1, 'adjust' => 0];

    public const METHODS = ['cash' => 'Cash', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket', 'upay' => 'Upay', 'bank' => 'Bank', 'other' => 'Other'];

    protected $fillable = ['shop_id', 'profile_id', 'transaction_id', 'type', 'amount', 'method', 'note', 'user_id'];

    protected static function booted(): void
    {
        // Where it happened. A due (or its reversal) belongs to the transaction's shop;
        // money taken belongs to the shop where staff took it (it is in that drawer).
        static::creating(function (CustomerEntry $entry) {
            $txShop = fn () => $entry->transaction_id ? Transaction::whereKey($entry->transaction_id)->value('shop_id') : null;
            $entry->shop_id ??= in_array($entry->type, ['due', 'reversal'], true)
                ? ($txShop() ?? \App\Services\Shops\Shops::forNew())
                : ((auth()->check() ? \App\Services\Shops\Shops::forNew() : null) ?? $txShop() ?? \App\Services\Shops\Shops::forNew());
        });
        // Paid in cash: the shop's drawer moves.
        static::created(fn (CustomerEntry $entry) => app(\App\Services\Shops\CashBook::class)->fromKhata($entry));
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst((string) $this->type);
    }
}
