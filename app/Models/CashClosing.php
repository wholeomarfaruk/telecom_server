<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The drawer was counted: what should be there vs what was there. */
class CashClosing extends Model
{
    protected $fillable = ['shop_id', 'user_id', 'from_at', 'opening', 'cash_in', 'cash_out', 'expected', 'counted', 'difference', 'summary', 'note'];

    protected function casts(): array
    {
        return [
            'from_at' => 'datetime',
            'opening' => 'decimal:2',
            'cash_in' => 'decimal:2',
            'cash_out' => 'decimal:2',
            'expected' => 'decimal:2',
            'counted' => 'decimal:2',
            'difference' => 'decimal:2',
            'summary' => 'array',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
