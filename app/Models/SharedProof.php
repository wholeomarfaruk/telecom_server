<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A wallet app receipt shared from an agent phone, waiting to become an entry. */
class SharedProof extends Model
{
    public const NEW = 'new';

    public const USED = 'used';

    public const IGNORED = 'ignored';

    protected $fillable = [
        'agent_device_id', 'agent_sim_service_id', 'msg_id', 'app_package', 'path', 'sha1', 'text', 'ocr_text', 'trx_id',
        'status', 'transaction_id', 'balance_check_id', 'handled_by', 'handled_at', 'shared_at',
    ];

    protected function casts(): array
    {
        return ['handled_at' => 'datetime', 'shared_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AgentDevice::class, 'agent_device_id')->withTrashed();   // a deleted phone's history too
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AgentSimService::class, 'agent_sim_service_id')->withoutGlobalScope(AgentSimService::IN_USE);   // a removed SIM's history too
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function balanceCheck(): BelongsTo
    {
        return $this->belongsTo(BalanceCheck::class);
    }

    public function url(): ?string
    {
        return $this->path ? Storage::disk('public')->url($this->path) : null;
    }
}
