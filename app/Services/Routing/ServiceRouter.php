<?php

namespace App\Services\Routing;

use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\Product;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Services\Agents\PhoneConnections;
use Illuminate\Support\Collection;

/**
 * "Who can do this service, for this amount, right now?"
 *
 * A service (Product: DPDC meter, mobile recharge …) has no money. It is done
 * through a wallet action (bKash → DPDC, Rocket → DPDC …), on one of that
 * wallet's accounts (a SIM + its balance + PIN). An account is ready when:
 *
 *   wallet + action + account active · PIN set (if the wallet needs one)
 *   SIM active and its number matched · phone approved, connected (live) and not paused
 *   balance − jobs still running ≥ amount + the wallet's fee (unknown balance is allowed, ranked last)
 *   the wallet's limits not reached (AccountLimits: per day / month, amount / count)
 *   action serves the operator (mobile recharge)
 *
 * Ready accounts come first: the one with the most room (balance and limit
 * left after this one) first, so the load spreads over the SIMs. Blocked
 * ones carry the reasons, so the admin sees why a SIM wasn't picked.
 */
class ServiceRouter
{
    protected AccountLimits $limits;

    /**
     * @return array{ready: Collection<int, array>, blocked: Collection<int, array>}
     */
    /** @param  string|null  $toNumber  where the money goes: that account can't send to itself */
    public function candidates(Product $product, float $amount, ?string $operator = null, ?int $actionId = null, ?int $accountId = null, ?string $accountType = null, ?string $toNumber = null): array
    {
        $toTail = AgentSimService::numberTail($toNumber);
        $live = app(PhoneConnections::class)->connectedIds();
        $this->limits = new AccountLimits();

        $actions = ServiceAction::with(['service.accounts.sim.agentDevice.device'])
            ->where('product_id', $product->id)
            ->when($actionId, fn ($q) => $q->whereKey($actionId))   // a wallet-specific request (bKash cash in …)
            ->get();

        $rows = collect();
        $busy = $this->busyPhones();

        foreach ($actions as $action) {
            foreach ($action->service?->accounts ?? [] as $account) {
                if ($accountId && $account->id !== $accountId) {
                    continue;   // staff chose the SIM: only that phone, busy or not (it waits in its line)
                }
                // A request for a chosen action (the tile) isn't re-judged by operator:
                // the operator came from that tile, and prefixes lie after number porting.
                $row = $this->evaluate($product, $action, $account, $amount, $actionId ? null : $operator, $live, $actionId !== null, $accountType);
                // Own transfer: the SIM it goes to can't be the one that sends it.
                if ($toTail && in_array($toTail, [AgentSimService::numberTail($account->account_number), AgentSimService::numberTail($account->sim?->msisdn)], true)) {
                    $row['reasons'][] = 'It is the number we send to';
                }
                $row['busy'] = (int) ($busy[$row['phone']?->id] ?? 0);
                $rows->push($row);
            }
        }

        [$ready, $blocked] = $rows->partition(fn (array $row) => $row['reasons'] === []);

        return [
            'ready' => $ready->sortBy([
                // Auto: a free phone before a busy one (a phone runs one USSD at a time); all
                // busy → the shortest line. Then the usual: known balance, most room.
                fn ($a, $b) => $a['busy'] <=> $b['busy'],
                fn ($a, $b) => ($a['account']->balance === null) <=> ($b['account']->balance === null),
                fn ($a, $b) => ($b['room'] ?? PHP_FLOAT_MAX) <=> ($a['room'] ?? PHP_FLOAT_MAX),
                fn ($a, $b) => (float) $b['account']->balance <=> (float) $a['account']->balance,
            ])->values(),
            'blocked' => $blocked->values(),
        ];
    }

    /**
     * Jobs each phone has on it now (sent and not acked, or running): its line.
     * "waiting" ones are done on the phone (only the wallet's SMS is to come).
     *
     * @return array<int, int>  phone id => jobs
     */
    protected function busyPhones(): array
    {
        return Transaction::query()
            ->whereNotNull('agent_device_id')
            ->where(fn ($q) => $q->where('status', Transaction::PROCESSING)
                ->orWhere(fn ($p) => $p->where('status', Transaction::PENDING)->whereNotNull('job_msg_id')))
            ->selectRaw('agent_device_id, count(*) as jobs')
            ->groupBy('agent_device_id')
            ->pluck('jobs', 'agent_device_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /** The best ready account, or null. */
    public function pick(Product $product, float $amount, ?string $operator = null, ?int $actionId = null, ?int $accountId = null, ?string $accountType = null, ?string $toNumber = null): ?array
    {
        return $this->candidates($product, $amount, $operator, $actionId, $accountId, $accountType, $toNumber)['ready']->first();
    }

    /** @param  array<int, int>|null  $live  connected phone ids (null = socket server down) */
    protected function evaluate(Product $product, ServiceAction $action, AgentSimService $account, float $amount, ?string $operator, ?array $live, bool $chosen = false, ?string $accountType = null): array
    {
        $wallet = $action->service;
        $sim = $account->sim;
        $phone = $sim?->agentDevice;
        $reasons = [];

        if (! $product->is_active) {
            $reasons[] = 'Service is off';
        }
        if ($product->min_amount !== null && $amount < (float) $product->min_amount) {
            $reasons[] = 'Below minimum ৳' . number_format((float) $product->min_amount);
        }
        if ($product->max_amount !== null && $amount > (float) $product->max_amount) {
            $reasons[] = 'Above maximum ৳' . number_format((float) $product->max_amount);
        }
        if (! $wallet->is_active) {
            $reasons[] = "{$wallet->name} is off";
        }
        if (! $action->is_active) {
            $reasons[] = "{$wallet->name} action \"{$action->name}\" is off";
        }
        if ($product->isMobileRecharge() && ! $chosen && ! $action->supportsOperator($operator)) {
            $reasons[] = $operator ? "Doesn't serve " . strtoupper($operator) : 'Choose the operator';
        }
        if (! $account->is_active) {
            $reasons[] = 'Account is off';
        }
        // Cash in runs on an agent account, agent cashout on a personal one …
        if ($action->account_kind && $account->account_kind !== $action->account_kind) {
            $reasons[] = $account->account_kind
                ? 'Needs a ' . strtolower(AgentSimService::KINDS[$action->account_kind] ?? $action->account_kind) . ' account'
                : 'Account type (personal / agent) not set';
        }
        if ($action->usesPin($accountType) && ! $account->hasPin()) {
            $reasons[] = 'PIN missing';
        }
        if (! $sim?->is_active) {
            $reasons[] = 'SIM is off';
        } elseif ($sim->match_status !== AgentSim::MATCHED) {
            $reasons[] = 'SIM: ' . $sim->matchLabel();
        }
        if (! $phone?->isApproved()) {
            $reasons[] = 'Phone not approved';
        } elseif ($live === null) {
            $reasons[] = 'WebSocket server offline';
        } elseif (! in_array($phone->id, $live, true)) {
            $reasons[] = 'Phone not connected';
        }
        if ($phone?->jobsPaused()) {
            $reasons[] = 'Phone paused';
        }
        // Balance: what jobs still running will take is not ours any more; the fee comes off too.
        $fee = (float) ($action->expectedFee($amount) ?? 0);
        $reserved = $account->balance !== null ? $this->limits->reserved($account) : 0.0;
        $free = $account->balance !== null ? round((float) $account->balance - $reserved, 2) : null;
        if ($free !== null && $free < $amount + $fee - 0.001) {
            $reasons[] = 'Low balance (৳' . number_format($free, 2)
                . ($reserved > 0 ? ' free, ৳' . number_format($reserved, 2) . ' in jobs running' : '')
                . ($fee > 0 ? ' · needs ৳' . number_format($amount + $fee, 2) . ' with fee' : '') . ')';
        }

        // The wallet's limits on this account.
        $limit = $this->limits->check($account, $action, $amount);
        array_push($reasons, ...$limit['reasons']);
        $room = collect([$free !== null ? $free - $amount - $fee : null, $limit['room']])->filter(fn ($v) => $v !== null)->min();

        return [
            'room' => $room,
            'free' => $free,
            'reserved' => $reserved,
            'fee' => $fee,
            'usage' => $limit['usage'],
            'action' => $action,
            'wallet' => $wallet,
            'account' => $account,
            'sim' => $sim,
            'phone' => $phone,
            'balance_known' => $account->balance !== null,
            'reasons' => $reasons,
        ];
    }
}
