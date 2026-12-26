<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One look at the offers an operator has for a customer number (App\Services\Transactions\OfferChecks). */
class OfferCheck extends Model
{
    public const PENDING = 'pending';
    public const DONE = 'done';
    public const EMPTY = 'empty';     // the operator answered, but with no list
    public const FAILED = 'failed';

    protected $fillable = [
        'shop_id', 'recharge_action_id', 'service_action_id', 'agent_sim_service_id', 'agent_device_id', 'created_by',
        'customer_number', 'amount', 'msg_id', 'status', 'note', 'pages', 'offers', 'done_at',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'pages' => 'array', 'offers' => 'array', 'done_at' => 'datetime'];
    }

    public function scopeVisible(Builder $q): Builder
    {
        return \App\Services\Shops\Shops::scopeVisible($q);
    }

    /** The operator's code took the amount: it chose the offers. False: the amount is only our own filter. */
    public function askedByAmount(): bool
    {
        return $this->amount !== null && $this->action !== null && \App\Services\Transactions\OfferChecks::asksAmount($this->action);
    }

    /** The recharge tile the picked offer is sent with. */
    public function rechargeAction(): BelongsTo
    {
        return $this->belongsTo(ServiceAction::class, 'recharge_action_id');
    }

    /** The "check_offers…" action that reads the list. */
    public function action(): BelongsTo
    {
        return $this->belongsTo(ServiceAction::class, 'service_action_id');
    }

    public function phone(): BelongsTo
    {
        return $this->belongsTo(AgentDevice::class, 'agent_device_id')->withTrashed();   // a deleted phone's history too
    }
}
