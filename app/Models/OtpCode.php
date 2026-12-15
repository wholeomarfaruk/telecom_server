<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time code sent by email or SMS. Only the hash is stored.
 * Issue and verify codes through App\Services\Otp\OtpService.
 */
class OtpCode extends Model
{
    protected $fillable = [
        'user_id', 'purpose', 'channel', 'destination', 'code_hash',
        'attempts', 'expires_at', 'consumed_at', 'ip_address',
    ];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Not yet used and not expired. */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->whereNull('consumed_at')->where('expires_at', '>', now());
    }

    public function isUsable(): bool
    {
        return $this->consumed_at === null && $this->expires_at->isFuture();
    }
}
