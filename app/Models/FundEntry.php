<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line in a shop's fund (FundBook). amount > 0: the shop can send more;
 * < 0: less. Request / cash out lines follow the transaction; the rest the
 * admin enters (add, take back, move between shops).
 */
class FundEntry extends Model
{
    public const TYPES = [
        'request' => 'Sent',
        'cash_out' => 'Cash out',
        'add' => 'Fund added',
        'take_back' => 'Taken back',
        'move_in' => 'From other shop',
        'move_out' => 'To other shop',
        'commission' => 'Commission',
    ];

    /** Written by the system from transactions. */
    public const AUTO = ['request', 'cash_out'];

    protected $fillable = ['shop_id', 'type', 'amount', 'transaction_id', 'other_shop_id', 'note', 'user_id'];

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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
