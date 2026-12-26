<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A commission rule given to shops for services and wallets (null = all).
 * It counts what is done from starts_at until ends_at. To change one, stop it
 * and give it again: what was earned before never changes.
 */
class CommissionAssignment extends Model
{
    protected $fillable = ['commission_rule_id', 'shop_ids', 'product_ids', 'service_ids', 'instead', 'starts_at', 'ends_at', 'user_id'];

    protected function casts(): array
    {
        return ['shop_ids' => 'array', 'product_ids' => 'array', 'service_ids' => 'array', 'instead' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(CommissionRule::class, 'commission_rule_id')->withTrashed();
    }

    /** Running at that time. */
    public function scopeAt(Builder $q, CarbonInterface $at): Builder
    {
        return $q->where('starts_at', '<=', $at)->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', $at));
    }

    /** Running now or starting later. */
    public function scopeNotEnded(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    public function ended(): bool
    {
        return $this->ends_at !== null && $this->ends_at->lte(now());
    }

    /** Is the transaction's shop, service and wallet in it? */
    public function covers(Transaction $tx): bool
    {
        $in = fn (?array $ids, ?int $id) => $ids === null || ($id !== null && in_array($id, array_map('intval', $ids), true));

        return $in($this->shop_ids, (int) $tx->shop_id) && $in($this->product_ids, $tx->product_id) && $in($this->service_ids, $tx->service_id);
    }
}
