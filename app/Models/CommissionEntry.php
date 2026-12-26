<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line in a shop's commission account (CommissionBook). amount > 0: earned;
 * < 0: gone into the fund, paid by hand, or taken back with a failed transaction.
 */
class CommissionEntry extends Model
{
    public const EARN = 'earn';
    /** A sale counted towards a target: no money of its own. */
    public const COUNT = 'count';
    public const BONUS = 'bonus';
    /** The other side of an earned line: it went into the shop's fund at once. */
    public const TO_FUND = 'to_fund';
    public const PAID = 'paid';

    public const TYPES = [self::EARN => 'Commission', self::BONUS => 'Target bonus', self::TO_FUND => 'Added to fund', self::PAID => 'Paid by hand'];
    public const EARNED = [self::EARN, self::BONUS];

    protected $fillable = ['shop_id', 'type', 'amount', 'base', 'steps', 'period', 'commission_assignment_id', 'transaction_id', 'note', 'user_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'base' => 'decimal:2', 'steps' => 'integer'];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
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
