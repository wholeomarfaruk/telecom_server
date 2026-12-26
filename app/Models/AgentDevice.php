<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Gate 2: an approved app device registered to handle actions (USSD jobs,
 * WebSocket channel). Managed by App\Services\Agents\AgentRegistrationService.
 *
 * A deleted one (AgentRegistrationService::delete) is also disabled, so nothing runs on it. It is
 * out of every list; its SIMs, SMS and transactions still reach it (their relations use withTrashed).
 */
class AgentDevice extends Model
{
    use SoftDeletes;

    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const DISABLED = 'disabled';

    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED, self::DISABLED];

    protected $fillable = [
        'device_id', 'user_id', 'nickname', 'status', 'public_key', 'public_key_fingerprint',
        'app_version', 'meta', 'status_note', 'decided_by', 'decided_at', 'last_seen_at', 'ws_connected_at', 'ws_disconnected_at',
        'jobs_paused_at', 'jobs_paused_by',
    ];

    protected $hidden = ['public_key'];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'decided_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'ws_connected_at' => 'datetime',
            'ws_disconnected_at' => 'datetime',
            'jobs_paused_at' => 'datetime',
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

    /** Who paused its jobs (null: paused from the phone itself). */
    public function jobsPausedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'jobs_paused_by');
    }

    /** "Pause jobs": the router sends it no new jobs. */
    public function jobsPaused(): bool
    {
        return $this->jobs_paused_at !== null;
    }

    public function sims(): HasMany
    {
        return $this->hasMany(AgentSim::class)->orderBy('slot');
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->greaterThanOrEqualTo(now()->subSeconds((int) config('agents.online_seconds', 120)));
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
