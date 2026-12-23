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

    /** What our own wallet account is: the types bKash, Nagad, Rocket, Upay all offer. Actions can require one (ServiceAction::account_kind). */
    public const KINDS = ['personal' => 'Personal', 'agent' => 'Agent', 'merchant' => 'Merchant'];

    protected $fillable = [
        'agent_sim_id', 'service_id', 'pin', 'pin_set_at', 'account_number', 'account_kind',
        'daily_limit', 'limits', 'balance', 'balance_updated_at', 'balance_source', 'settings', 'is_active',
        'removed_at', 'removed_by',
    ];

    /**
     * A removed account (a SIM we no longer have) is not ours any more: hidden from every list,
     * the router, balances and the own-number check. Its history still reaches it through
     * Transaction / BalanceCheck / SharedProof ->account (no scope there). withRemoved() sees it.
     */
    public const IN_USE = 'in_use';

    protected static function booted(): void
    {
        static::addGlobalScope(self::IN_USE, fn ($q) => $q->whereNull('agent_sim_service.removed_at'));
    }

    public static function withRemoved(): \Illuminate\Database\Eloquent\Builder
    {
        return static::withoutGlobalScope(self::IN_USE);
    }

    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }

    /** Transactions, balance checks or shared receipts point at it: deleting would lose them. */
    public function hasHistory(): bool
    {
        return Transaction::where('agent_sim_service_id', $this->id)->orWhere('preferred_account_id', $this->id)->exists()
            || BalanceCheck::where('agent_sim_service_id', $this->id)->exists()
            || SharedProof::where('agent_sim_service_id', $this->id)->exists();
    }

    /** We no longer have this SIM: keep its history, drop its PIN, stop treating it as ours. */
    public function markRemoved(?User $by): void
    {
        $this->forceFill(['removed_at' => now(), 'removed_by' => $by?->id, 'is_active' => false, 'pin' => null, 'pin_set_at' => null])->save();
    }

    /** It is ours again: back in the lists, off until staff set the PIN and turn it on. */
    public function addBack(): void
    {
        $this->forceFill(['removed_at' => null, 'removed_by' => null, 'is_active' => false])->save();
    }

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
            'removed_at' => 'datetime',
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

    /**
     * Our own account of this wallet that has this number (its account number
     * or its SIM's), if any — money to / from it moves between our own SIMs.
     */
    public static function ownByNumber(?int $walletId, ?string $number, ?int $exceptId = null): ?self
    {
        $tail = static::numberTail($number);
        if (! $tail || ! $walletId) {
            return null;
        }

        return static::with('sim')->where('service_id', $walletId)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->get()
            ->first(fn (self $a) => static::numberTail($a->account_number) === $tail || static::numberTail($a->sim?->msisdn) === $tail);
    }

    /** Last 10 digits of a mobile number ("+8801812…" = "01812…"), or null. */
    public static function numberTail(?string $number): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $number);

        return strlen($digits) >= 10 ? substr($digits, -10) : null;
    }

    /** Record a new balance (manual entry, the app, or a parsed SMS). */
    /** Balances the wallet itself reported (USSD check, SMS, wallet app) — not typed or worked out by us. */
    public const WALLET_SOURCES = ['ussd', 'sms', 'app'];

    /**
     * Does our balance already count something done at $at? Yes when the wallet reported
     * it after that (a balance check or a wallet SMS since then includes it).
     */
    public function balanceCounts(\DateTimeInterface $at): bool
    {
        return $this->balance !== null && in_array($this->balance_source, self::WALLET_SOURCES, true)
            && $this->balance_updated_at !== null && $this->balance_updated_at->greaterThanOrEqualTo($at);
    }

    /** $at: when the wallet had this balance (an SMS's time), default now. */
    public function setBalance(float|string $amount, string $source, ?\DateTimeInterface $at = null): void
    {
        $this->forceFill([
            'balance' => round((float) $amount, 2),
            'balance_updated_at' => $at ?? now(),
            'balance_source' => $source,
        ])->save();
    }

    public function hasPin(): bool
    {
        return $this->getRawOriginal('pin') !== null;
    }
}
