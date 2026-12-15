<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A service assigned to one SIM, with the SIM's own secrets / limits for it.
 *
 * The PIN is stored encrypted (APP_KEY) and is write-only in the admin panel:
 * it is never rendered back. It leaves the server only inside a job sent to
 * the agent device. (Planned: end-to-end encryption with the device's
 * Keystore public key, so the server can't read it either.)
 */
class AgentSimService extends Pivot
{
    protected $table = 'agent_sim_service';

    public $incrementing = true;

    /** What our own wallet account is. Actions can require one (ServiceAction::account_kind). */
    public const KINDS = ['personal' => 'Personal', 'agent' => 'Agent'];

    protected $fillable = [
        'agent_sim_id', 'service_id', 'pin', 'pin_set_at', 'account_number', 'account_kind',
        'daily_limit', 'limits', 'balance', 'balance_updated_at', 'balance_source', 'settings', 'is_active',
    ];

    protected $hidden = ['pin'];

    protected function casts(): array
    {
        return [
            'pin' => 'encrypted',
            'pin_set_at' => 'datetime',
            'daily_limit' => 'decimal:2',
            'balance' => 'decimal:2',
            'balance_updated_at' => 'datetime',
            'settings' => 'array',
            'limits' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function sim(): BelongsTo
    {
        return $this->belongsTo(AgentSim::class, 'agent_sim_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /** Record a new balance (manual entry, the app, or a parsed SMS). */
    public function setBalance(float|string $amount, string $source): void
    {
        $this->forceFill([
            'balance' => round((float) $amount, 2),
            'balance_updated_at' => now(),
            'balance_source' => $source,
        ])->save();
    }

    public function hasPin(): bool
    {
        return $this->getRawOriginal('pin') !== null;
    }
}
