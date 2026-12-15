<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Gate 1: may this user sign in from this device (browser or app install)?
 * Managed by App\Services\Devices\DeviceApprovalService.
 */
class DeviceApproval extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const REVOKED = 'revoked';

    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED, self::REVOKED];

    protected $fillable = [
        'device_id', 'user_id', 'status', 'source', 'request_ip', 'request_meta',
        'request_count', 'last_requested_at', 'note', 'decided_by', 'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'request_meta' => 'array',
            'last_requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopeStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            self::APPROVED => 'bg-emerald-50 text-emerald-600',
            self::PENDING => 'bg-amber-50 text-amber-600',
            self::REJECTED => 'bg-red-50 text-red-500',
            default => 'bg-gray-100 text-gray-500',
        };
    }
}
