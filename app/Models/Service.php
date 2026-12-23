<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** bKash, Nagad, GP recharge… — what an agent SIM can be assigned to do. */
class Service extends Model
{
    public const CATEGORIES = [
        'mobile_banking' => 'Mobile banking',
        'recharge' => 'Mobile recharge',
        'other' => 'Other',
    ];

    /** Allowed PIN lengths (digits). */
    public const PIN_LENGTHS = [4, 5, 6];

    protected $fillable = [
        'code', 'name', 'provider', 'category', 'description', 'logo_id',
        'pin_required', 'pin_length', 'settings', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'pin_required' => 'boolean',
            'pin_length' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function actions(): HasMany
    {
        return $this->hasMany(ServiceAction::class)->orderBy('name');
    }

    /** How this wallet's SMS are understood, in order (first match wins). */
    public function smsRules(): BelongsToMany
    {
        return $this->belongsToMany(SmsRule::class, 'service_sms_rule')->withPivot(['id', 'sort_order'])->withTimestamps()
            ->orderByPivot('sort_order')->orderBy('sms_rules.id');
    }

    /** Accounts of this wallet (one per SIM), with their balances. */
    public function accounts(): HasMany
    {
        return $this->hasMany(AgentSimService::class);
    }

    public function sims(): BelongsToMany
    {
        return $this->belongsToMany(AgentSim::class, 'agent_sim_service')
            ->using(AgentSimService::class)
            ->withPivot(['id', 'is_active'])
            ->wherePivotNull('removed_at')
            ->withTimestamps();
    }

    public function logoUrl(): ?string
    {
        return $this->logo_id ? once(fn () => file_path($this->logo_id, 'thumbnail')) : null;
    }

    /** "5 digits" / "4–6 digits" — for hints next to PIN inputs. */
    public function pinHint(): string
    {
        return $this->pin_length ? "{$this->pin_length} digits" : '4–8 digits';
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst((string) $this->category);
    }
}
