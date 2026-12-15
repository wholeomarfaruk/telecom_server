<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One status change of a transaction (audit trail). */
class TransactionEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['transaction_id', 'from_status', 'to_status', 'note', 'data', 'user_id', 'created_at'];

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
