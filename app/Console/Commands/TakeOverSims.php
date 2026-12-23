<?php

namespace App\Console\Commands;

use App\Models\AgentDevice;
use App\Services\Agents\PhoneConnections;
use App\Services\Agents\SimTakeover;
use Illuminate\Console\Command;

/**
 * Wallets left on an old phone row (the app was reinstalled, so the phone came back
 * as a new one): move them to the connected phone that now has the same SIM.
 */
class TakeOverSims extends Command
{
    protected $signature = 'phones:take-over-sims {--phone= : Only this phone (id)}';

    protected $description = 'Move wallet accounts from old phone rows to the connected phone with the same SIM number';

    public function handle(SimTakeover $takeover, PhoneConnections $connections): int
    {
        $live = $connections->connectedIds();
        $phones = AgentDevice::where('status', AgentDevice::APPROVED)
            ->when($this->option('phone'), fn ($q, $id) => $q->whereKey((int) $id))
            ->when(! $this->option('phone'), fn ($q) => $q->whereIn('id', $live ?? []))
            ->get();

        if ($phones->isEmpty()) {
            $this->warn($live === null ? 'Socket server not reachable: give --phone=ID.' : 'No connected approved phone.');

            return self::FAILURE;
        }

        foreach ($phones as $phone) {
            $moved = $takeover->forPhone($phone);
            $this->line("{$phone->nickname} (#{$phone->id}): " . ($moved ? 'moved ' . implode(', ', $moved) : 'nothing to move'));
        }

        return self::SUCCESS;
    }
}
