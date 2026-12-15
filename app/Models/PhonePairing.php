<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One QR pairing: open (shown) → scanned (a phone sent the code, waits for an
 * admin) → approved → used (the app took its token). Or rejected / expired.
 * Managed by App\Services\Agents\PhonePairingService.
 */
class PhonePairing extends Model
{
    public const OPEN = 'open';
    public const SCANNED = 'scanned';
    public const APPROVED = 'approved';
    public const USED = 'used';
    public const REJECTED = 'rejected';

    protected $fillable = [
        'code_hash', 'user_id', 'service_phone', 'status', 'device_id', 'scan_meta', 'scanned_ip', 'scanned_at',
        'created_by', 'decided_by', 'decided_at', 'used_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'service_phone' => 'boolean',
            'scan_meta' => 'array',
            'scanned_at' => 'datetime',
            'decided_at' => 'datetime',
            'used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** Scanned, waiting for an admin, still in time. */
    public function scopeAwaiting(Builder $query): Builder
    {
        return $query->where('status', self::SCANNED)->where('expires_at', '>', now());
    }

    public function isExpired(): bool
    {
        return in_array($this->status, [self::OPEN, self::SCANNED], true) && $this->expires_at->isPast();
    }

    /** "realme RMX3511 · Android 13" from what the app sent. */
    public function phoneLabel(): string
    {
        $meta = (array) $this->scan_meta;
        $name = trim(($meta['brand'] ?? '') . ' ' . ($meta['model'] ?? ''));

        return ($name !== '' ? $name : 'Android phone') . (! empty($meta['os_version']) ? ' · Android ' . $meta['os_version'] : '');
    }
}
