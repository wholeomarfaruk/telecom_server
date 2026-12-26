<?php

namespace App\Models;

use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One SIM slot of an agent device. The admin registers the number
 * (msisdn / operator); the app reports what it sees (reported_*). Only a
 * matched, active SIM on an approved agent may run services.
 */
class AgentSim extends Model
{
    /** Admin registered the SIM; the app hasn't reported this slot yet. */
    public const PENDING = 'pending';
    /** App reports this slot; no number registered by the admin yet. */
    public const UNREGISTERED = 'unregistered';
    /** App reports the SIM but no number was set for it in the app. */
    public const UNVERIFIED = 'unverified';
    public const MATCHED = 'matched';
    public const MISMATCH = 'mismatch';
    /** The app's latest report doesn't include this slot (SIM removed?). */
    public const MISSING = 'missing';

    /** Statuses an admin must look at. */
    public const ALERT_STATUSES = [self::MISMATCH, self::MISSING];

    protected $fillable = [
        'agent_device_id', 'slot', 'label', 'msisdn', 'operator',
        'present_in_device', 'reported_msisdn', 'reported_carrier', 'subscription_id', 'reported_at',
        'match_status', 'is_active', 'sms_enabled',
    ];

    protected function casts(): array
    {
        return [
            'present_in_device' => 'boolean',
            'reported_at' => 'datetime',
            'is_active' => 'boolean',
            'sms_enabled' => 'boolean',
        ];
    }

    public function agentDevice(): BelongsTo
    {
        return $this->belongsTo(AgentDevice::class)->withTrashed();   // a deleted phone's history too
    }

    /** SIMs of phones we still have (not of deleted ones). */
    public function scopeOnPhones($query): void
    {
        $query->whereIn('agent_device_id', AgentDevice::query()->select('id'));
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'agent_sim_service')
            ->using(AgentSimService::class)
            ->withPivot(['id', 'pin_set_at', 'account_number', 'daily_limit', 'balance', 'balance_updated_at', 'settings', 'is_active'])
            ->wherePivotNull('removed_at')
            ->withTimestamps();
    }

    public function serviceAssignments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AgentSimService::class);
    }

    public static function normalize(?string $number): ?string
    {
        return PhoneNumber::e164(config('agents.default_dial_code', '+880'), $number);
    }

    /** Match status from the admin's and the app's side (no save). */
    public function computeMatchStatus(): string
    {
        if ($this->reported_at === null) {
            return $this->msisdn ? self::PENDING : self::UNREGISTERED;
        }
        if (! $this->present_in_device) {
            return self::MISSING;
        }
        if (! $this->msisdn) {
            return self::UNREGISTERED;
        }
        if (! $this->reported_msisdn) {
            return self::UNVERIFIED;
        }

        return self::normalize($this->msisdn) === self::normalize($this->reported_msisdn)
            ? self::MATCHED
            : self::MISMATCH;
    }

    public function isUsable(): bool
    {
        return $this->is_active
            && $this->match_status === self::MATCHED
            && $this->agentDevice?->isApproved();
    }

    public function matchColor(): string
    {
        return match ($this->match_status) {
            self::MATCHED => 'bg-emerald-50 text-emerald-600',
            self::MISMATCH, self::MISSING => 'bg-red-50 text-red-500',
            self::UNREGISTERED, self::UNVERIFIED => 'bg-amber-50 text-amber-600',
            default => 'bg-gray-100 text-gray-500',
        };
    }

    public function matchLabel(): string
    {
        return match ($this->match_status) {
            self::PENDING => 'Waiting for app',
            self::UNREGISTERED => 'Not registered',
            self::UNVERIFIED => 'No number in app',
            self::MATCHED => 'Matched',
            self::MISMATCH => 'Number mismatch',
            self::MISSING => 'Not in device',
            default => ucfirst((string) $this->match_status),
        };
    }
}
