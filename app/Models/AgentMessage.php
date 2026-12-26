<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One WebSocket message to (out) or from (in) an agent. See AgentMessenger. */
class AgentMessage extends Model
{
    public const OUT = 'out';
    public const IN = 'in';

    public const SENT = 'sent';
    public const ACKED = 'acked';
    public const FAILED = 'failed';
    public const RECEIVED = 'received';

    protected $fillable = [
        'msg_id', 'agent_device_id', 'direction', 'type', 'payload', 'status',
        'attempts', 'sent_at', 'acked_at', 'ack_via', 'error',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'sent_at' => 'datetime',
            'acked_at' => 'datetime',
        ];
    }

    public function agentDevice(): BelongsTo
    {
        return $this->belongsTo(AgentDevice::class)->withTrashed();   // a deleted phone's history too
    }

    /** Plain words for the admin panel. */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::SENT => 'Waiting',
            self::ACKED => 'Delivered',
            self::RECEIVED => 'From app',
            default => 'Failed',
        };
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            self::ACKED, self::RECEIVED => 'bg-emerald-50 text-emerald-600',
            self::SENT => 'bg-amber-50 text-amber-600',
            default => 'bg-red-50 text-red-500',
        };
    }
}
