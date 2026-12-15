<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line in a shop's cash drawer. amount > 0: cash came in; < 0: cash went out.
 * Sales, cash out payouts and khata payments are written by CashBook from the
 * transaction / khata line; the rest staff enter by hand.
 */
class CashEntry extends Model
{
    public const TYPES = [
        'sale' => 'Sale (customer paid)',
        'payout' => 'Cash out given',
        'khata' => 'Khata (customer)',
        'expense' => 'Expense',
        'owner_in' => 'Owner put in',
        'owner_out' => 'Owner took',
        'transfer_in' => 'From other shop',
        'transfer_out' => 'To other shop',
        'opening' => 'Opening cash',
        'short_over' => 'Count short / over',
        'adjust' => 'Adjustment',
    ];

    /** Staff entries by hand: [type => sign] (0 = either way). */
    public const MANUAL = ['expense' => -1, 'owner_in' => 1, 'owner_out' => -1, 'opening' => 1, 'adjust' => 0];

    /** Written by the system from transactions and khata. */
    public const AUTO = ['sale', 'payout', 'khata'];

    protected $fillable = ['shop_id', 'type', 'amount', 'transaction_id', 'customer_entry_id', 'profile_id', 'other_shop_id', 'cash_closing_id', 'note', 'user_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function otherShop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'other_shop_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function typeLabel(): string
    {
        return static::TYPES[$this->type] ?? ucfirst(str_replace('_', ' ', $this->type));
    }
}
