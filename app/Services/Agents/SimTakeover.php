<?php

namespace App\Services\Agents;

use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\BalanceCheck;
use App\Models\SharedProof;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The same SIM on a "new" phone: the app was reinstalled (a new install is a new
 * device to the server) or the SIM moved to another handset. Its wallet accounts
 * (bKash on 01684…) belong to the SIM number, not the old phone row: they move to
 * the new phone's SIM with their history, balance and PIN.
 *
 * When staff already added the wallet again on the new SIM, the two become one:
 * the oldest account (the one with the history) stays, everything of the others
 * (transactions, balance checks, shared receipts) points to it, and the newest
 * balance and PIN are kept.
 *
 * Only to an approved phone whose SIM matches its registration, and only from
 * phones not connected now (a SIM can't be in two phones at once).
 */
class SimTakeover
{
    /** @return list<string> what moved, for a message */
    public function forPhone(AgentDevice $phone, ?User $by = null): array
    {
        if ($phone->status !== AgentDevice::APPROVED) {
            return [];
        }

        return $phone->sims()->get()->flatMap(fn (AgentSim $sim) => $this->forSim($sim, $by))->values()->all();
    }

    /** @return list<string> */
    public function forSim(AgentSim $sim, ?User $by = null): array
    {
        $sim->loadMissing('agentDevice');
        if ($sim->agentDevice?->status !== AgentDevice::APPROVED || $sim->match_status !== AgentSim::MATCHED || ! $sim->msisdn) {
            return [];
        }

        $old = $this->oldSims($sim);
        if ($old->isEmpty()) {
            return [];
        }

        $moved = [];
        $accounts = AgentSimService::with('service')->whereIn('agent_sim_id', $old->pluck('id')->push($sim->id))->get();
        foreach ($accounts->groupBy('service_id') as $same) {
            // Nothing on an old phone for this wallet: nothing to move.
            if ($same->every(fn (AgentSimService $a) => $a->agent_sim_id === $sim->id)) {
                continue;
            }
            $keep = $same->sortBy('id')->first();   // the oldest: its history
            DB::transaction(function () use ($same, $keep, $sim) {
                foreach ($same->where('id', '!==', $keep->id) as $other) {
                    $this->merge($other, $keep);
                }
                $keep->forceFill(['agent_sim_id' => $sim->id, 'is_active' => true])->save();
            });
            $moved[] = "{$keep->service?->name} ({$sim->msisdn})";

            activity('agents')->causedBy($by)->performedOn($keep)->event('updated')
                ->withProperties(['to_phone' => $sim->agent_device_id, 'to_sim' => $sim->id, 'merged' => $same->pluck('id')->reject(fn ($id) => $id === $keep->id)->values()->all()])
                ->log("Wallet {$keep->service?->name} on {$sim->msisdn} moved to phone \"{$sim->agentDevice->nickname}\" (same SIM, new install)");
        }

        // The old phone's slot no longer holds this SIM.
        AgentSim::whereIn('id', $old->pluck('id'))->update(['is_active' => false]);

        return $moved;
    }

    /** The same number on other phones that are not connected now. */
    protected function oldSims(AgentSim $sim): Collection
    {
        $live = app(PhoneConnections::class)->connectedIds();
        $mine = $sim->agentDevice;

        return AgentSim::with('agentDevice')
            ->where('id', '!=', $sim->id)
            ->where('agent_device_id', '!=', $sim->agent_device_id)
            ->where(fn ($q) => $q->where('msisdn', $sim->msisdn)->orWhere('reported_msisdn', $sim->msisdn))
            ->get()
            ->filter(fn (AgentSim $old) => $live !== null
                ? ! in_array((int) $old->agent_device_id, $live, true)
                // Socket server down: only phones not seen for 10 minutes and older than this one.
                : $old->agentDevice?->last_seen_at === null || ($old->agentDevice->last_seen_at->lt(now()->subMinutes(10))
                    && ($mine?->last_seen_at === null || $old->agentDevice->last_seen_at->lt($mine->last_seen_at))));
    }

    /** $from becomes $into: its records point there, the newer balance / PIN win; $from is removed. */
    protected function merge(AgentSimService $from, AgentSimService $into): void
    {
        Transaction::where('agent_sim_service_id', $from->id)->update(['agent_sim_service_id' => $into->id]);
        Transaction::where('preferred_account_id', $from->id)->update(['preferred_account_id' => $into->id]);
        BalanceCheck::where('agent_sim_service_id', $from->id)->update(['agent_sim_service_id' => $into->id]);
        SharedProof::where('agent_sim_service_id', $from->id)->update(['agent_sim_service_id' => $into->id]);

        $set = [];
        // The balance the wallet told last.
        if ($from->balance !== null && ($into->balance_updated_at === null || ($from->balance_updated_at && $from->balance_updated_at->gt($into->balance_updated_at)))) {
            $set += ['balance' => $from->balance, 'balance_updated_at' => $from->balance_updated_at, 'balance_source' => $from->balance_source];
        }
        // The PIN entered last (copied as stored: still encrypted).
        if ($from->getRawOriginal('pin') !== null && ($into->getRawOriginal('pin') === null || ($from->pin_set_at && (! $into->pin_set_at || $from->pin_set_at->gt($into->pin_set_at))))) {
            $set += ['pin' => $from->getRawOriginal('pin'), 'pin_set_at' => $from->pin_set_at];
        }
        foreach (['account_number', 'account_kind', 'daily_limit', 'limits', 'settings'] as $field) {
            if ($into->getRawOriginal($field) === null && $from->getRawOriginal($field) !== null) {
                $set[$field] = $from->getRawOriginal($field);
            }
        }

        DB::table('agent_sim_service')->where('id', $from->id)->delete();
        if ($set) {
            DB::table('agent_sim_service')->where('id', $into->id)->update($set + ['updated_at' => now()]);
        }
        $into->refresh();
    }
}
