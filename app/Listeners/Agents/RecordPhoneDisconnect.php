<?php

namespace App\Listeners\Agents;

use App\Models\AgentDevice;
use App\Services\Transactions\TransactionService;
use Illuminate\Support\Facades\Cache;
use Laravel\Reverb\Events\ChannelRemoved;
use Throwable;

/**
 * Runs inside the Reverb server: the last connection left private-phone.{id}
 * (app closed, network lost, phone off) → remember when, and move a job it
 * was running to Check.
 */
class RecordPhoneDisconnect
{
    public function handle(ChannelRemoved $event): void
    {
        try {
            if (preg_match('/^private-phone\.(\d+)$/', $event->channel->name(), $m)) {
                AgentDevice::whereKey((int) $m[1])->update(['ws_disconnected_at' => now()]);
                Cache::forget('phone-connections');

                // A job it was running → Check now (staff decide: Resolve or Send again).
                if ($phone = AgentDevice::find((int) $m[1])) {
                    app(TransactionService::class)->phoneLost($phone);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
