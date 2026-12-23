<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The phone asked the wallet for its real balance, because an SMS didn't add up
 * (usually something was done on the wallet app, which sends no SMS).
 * "gap": money moved without an SMS — staff explain it (screenshot / by hand).
 */
class BalanceCheck extends Model
{
    public const PENDING = 'pending';
    public const DONE = 'done';            // real balance fits: nothing missing
    public const GAP = 'gap';              // fits, but money moved without an SMS: explain it
    public const MISMATCH = 'mismatch';    // the SMS's balance isn't the real one: maybe a fake SMS
    public const FAILED = 'failed';
    public const NO_ACTION = 'no_action';  // the wallet has no "check_balance" action to run
    public const EXPLAINED = 'explained';

    /** Still needs a person. */
    public const OPEN = [self::GAP, self::MISMATCH, self::FAILED, self::NO_ACTION];

    protected $fillable = [
        'agent_sim_service_id', 'phone_sms_id', 'msg_id', 'status', 'reason', 'our_balance', 'sms_before', 'sms_balance',
        'real_balance', 'gap', 'covered', 'response', 'explained_by', 'explained_note', 'done_at',
    ];

    protected function casts(): array
    {
        return [
            'our_balance' => 'decimal:2', 'sms_before' => 'decimal:2', 'sms_balance' => 'decimal:2',
            'real_balance' => 'decimal:2', 'gap' => 'decimal:2', 'covered' => 'decimal:2', 'done_at' => 'datetime',
        ];
    }

    public function explainedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'explained_by');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AgentSimService::class, 'agent_sim_service_id')->withoutGlobalScope(AgentSimService::IN_USE);   // a removed SIM's history too
    }

    public function sms(): BelongsTo
    {
        return $this->belongsTo(PhoneSms::class, 'phone_sms_id');
    }

    public function explainer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'explained_by');
    }
}
