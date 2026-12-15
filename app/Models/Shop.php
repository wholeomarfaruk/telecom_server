<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A shop / branch: its staff work in it, its requests and cash outs are its
 * own, and it has its own cash drawer (CashEntry). Phones, SIMs and wallets
 * are shared by every shop (the admin sets them up).
 */
class Shop extends Model
{
    public const ROLES = ['manager' => 'Manager', 'staff' => 'Staff'];

    protected $fillable = ['code', 'name', 'address', 'phone', 'is_active', 'is_default', 'settings'];

    protected static function booted(): void
    {
        static::saved(fn () => \App\Services\Shops\Shops::flush());
        static::deleted(fn () => \App\Services\Shops\Shops::flush());
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'settings' => 'array',
        ];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function cashEntries(): HasMany
    {
        return $this->hasMany(CashEntry::class);
    }

    public function closings(): HasMany
    {
        return $this->hasMany(CashClosing::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }

    /** Cash that should be in the drawer now. */
    public function cashBalance(): float
    {
        return round((float) $this->cashEntries()->sum('amount'), 2);
    }
}
