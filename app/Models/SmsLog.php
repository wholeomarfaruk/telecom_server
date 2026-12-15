<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsLog extends Model
{
    protected $fillable = [
        'driver_key',
        'to',
        'message',
        'status',
        'message_id',
        'cost',
        'error_code',
        'error_message',
        'provider_response',
        'raw_response',
        'context',
        'retry_count',
        'sent_at',
    ];

    protected static function booted(): void
    {
        // "Shop phone SIM": the phone may report sent/failed before this row exists.
        static::created(function (SmsLog $log) {
            if ($log->driver_key !== \App\Sms\Drivers\ShopPhoneDriver::KEY || ! $log->message_id) {
                return;
            }
            if ($early = \Illuminate\Support\Facades\Cache::pull('sms-status:' . $log->message_id)) {
                \App\Services\Agents\AgentMessenger::applySmsStatus($log->message_id, $early['status'], $early['error']);
            }
        });
    }

    protected $casts = [
        'provider_response' => 'array',
        'raw_response' => 'array',
        'cost' => 'decimal:4',
        'sent_at' => 'datetime',
    ];
}
