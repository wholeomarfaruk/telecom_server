<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Access block on an IP address, a Device or a User, for one scope.
 * Enforced by App\Services\BlockGuard. Expired / disabled rows stay for history.
 */
class Block extends Model
{
    public const SCOPE_FULL_SITE = 'full_site';
    public const SCOPE_LOGIN = 'login';
    public const SCOPE_REGISTRATION = 'registration';
    public const SCOPE_ADMIN_PANEL = 'admin_panel';

    public const SCOPES = [
        self::SCOPE_FULL_SITE,
        self::SCOPE_LOGIN,
        self::SCOPE_REGISTRATION,
        self::SCOPE_ADMIN_PANEL,
    ];

    protected $fillable = [
        'blockable_type', 'blockable_id', 'ip_address',
        'scope', 'reason', 'blocked_by', 'expires_at', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public static function scopeOptions(): array
    {
        return [
            self::SCOPE_FULL_SITE => 'Full site — website returns 404 (admin panel unaffected)',
            self::SCOPE_LOGIN => 'Sign-in — cannot log in',
            self::SCOPE_REGISTRATION => 'Registration — cannot create an account',
            self::SCOPE_ADMIN_PANEL => 'Admin panel — cannot open /admin',
        ];
    }

    public function blockable(): MorphTo
    {
        return $this->morphTo();
    }

    public function blockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }

    /** Active and not expired — the only blocks that are enforced. */
    public function scopeApplicable(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function scopeForScope(Builder $query, string $scope): Builder
    {
        return $query->where('scope', $scope);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function scopeLabel(): string
    {
        return match ($this->scope) {
            self::SCOPE_FULL_SITE => 'Full Site',
            self::SCOPE_LOGIN => 'Sign-in',
            self::SCOPE_REGISTRATION => 'Registration',
            self::SCOPE_ADMIN_PANEL => 'Admin Panel',
            default => ucfirst((string) $this->scope),
        };
    }

    public function targetLabel(): string
    {
        if ($this->ip_address) {
            return $this->ip_address;
        }

        return match ($this->blockable_type) {
            Device::class => $this->blockable ? $this->blockable->label() . " (#{$this->blockable_id})" : "Device #{$this->blockable_id}",
            User::class => $this->blockable ? "{$this->blockable->name} ({$this->blockable->email})" : "User #{$this->blockable_id}",
            default => '—',
        };
    }

    public function targetType(): string
    {
        return $this->ip_address ? 'IP' : class_basename((string) $this->blockable_type);
    }
}
