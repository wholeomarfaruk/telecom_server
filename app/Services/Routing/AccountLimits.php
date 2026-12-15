<?php

namespace App\Services\Routing;

use App\Models\AgentSimService;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Support\LimitRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How much more one of our accounts may send today / this month.
 *
 * Wallets limit each account per kind of transaction (send money 50,000/day,
 * 3 lakh/month …; sometimes a count). Limits come from the wallet action
 * (one rule for every SIM), an account can have its own (a SIM with a lower
 * KYC level), and "*" caps everything the SIM sends (its daily limit).
 *
 * Used = what this account sent and is not failed / cancelled — including
 * jobs still running — counted on the day / month it ran (shop's timezone).
 *
 * One instance per routing decision: it remembers what it counted.
 */
class AccountLimits
{
    /** Still running: the money may be gone, the balance may not show it yet. */
    public const IN_FLIGHT = [Transaction::PENDING, Transaction::PROCESSING, Transaction::WAITING, Transaction::REVIEW];

    /** @var array<string, Collection> */
    protected array $sent = [];

    /** @var array<int, float> */
    protected array $reserved = [];

    /** @var array<string, Collection> */
    protected array $walletActions = [];

    /**
     * The limits that apply to this account for this action. First found:
     * this SIM's own limit for the group → the action's → the wallet's
     * default for personal / agent accounts. "*" (and the daily limit) on top.
     *
     * @return array<int, array{label: string, limits: array, action_ids: ?array}>
     */
    public function rulesFor(AgentSimService $account, ServiceAction $action): array
    {
        $own = $account->limits ?? [];
        $kind = $account->account_kind ?? $action->account_kind;
        $group = $action->limitGroupFor($kind);
        $rules = [];

        $limits = ($group ? ($own[$group] ?? null) : null) ?? ($own[$action->code] ?? null) ?? $action->limits
            ?? ($group && $kind ? $this->walletDefaults($action->service_id)[$kind][$group] ?? null : null);
        if ($this->any($limits)) {
            // Every action of this wallet that uses the same limit on this kind of account.
            $ids = $group
                ? $this->actionsOf($action->service_id)->filter(fn (ServiceAction $a) => $a->limitGroupFor($kind) === $group)->pluck('id')->push($action->id)->unique()->values()->all()
                : [$action->id];
            $rules[] = ['label' => ServiceAction::limitLabel($group, $action->name), 'limits' => array_merge(array_fill_keys(LimitRules::KEYS, null), $limits), 'action_ids' => $ids];
        }

        // Everything this SIM sends on this wallet.
        $all = $own['*'] ?? [];
        if ($account->daily_limit !== null && ($all['day'] ?? null) === null) {
            $all['day'] = (float) $account->daily_limit;
        }
        if ($this->any($all)) {
            $rules[] = ['label' => 'All', 'limits' => array_merge(array_fill_keys(LimitRules::KEYS, null), $all), 'action_ids' => null];
        }

        return $rules;
    }

    /**
     * What the receiving number may still get from us today / this month
     * (a customer's cash in limit: 50,000/day across all agents — we can
     * only count ours). A warning for staff, not a block.
     */
    public function customerWarning(ServiceAction $action, ?string $number, float $amount): ?string
    {
        $group = $action->limitGroupFor($action->account_kind ?? 'agent');
        $limits = $group ? ($this->walletDefaults($action->service_id)['customer'][$group] ?? null) : null;
        if (! $number || ! $this->any($limits)) {
            return null;
        }
        $ids = $this->actionsOf($action->service_id)->filter(fn (ServiceAction $a) => $a->limitGroupFor($a->account_kind ?? 'agent') === $group)->pluck('id')->all();
        $tz = site_timezone();
        $rows = Transaction::where('customer_number', $number)->where('direction', '-')->whereIn('service_action_id', $ids)
            ->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED, Transaction::REQUESTED])
            ->where('created_at', '>=', Carbon::now($tz)->startOfMonth()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'))
            ->get(['amount', 'created_at']);
        $day = (float) $rows->filter(fn ($t) => $t->created_at->copy()->setTimezone($tz)->gte(Carbon::now($tz)->startOfDay()))->sum('amount');
        $month = (float) $rows->sum('amount');
        $label = ServiceAction::limitLabel($group);

        foreach (['day' => [$day, 'today'], 'month' => [$month, 'this month']] as $p => [$used, $when]) {
            if (($limits[$p] ?? null) !== null && $used + $amount > (float) $limits[$p]) {
                return "This number already got " . LimitRules::money($used) . " {$label} from us {$when} — its limit is " . LimitRules::money((float) $limits[$p])
                    . '. The wallet may refuse it (other shops count too).';
            }
        }

        return null;
    }

    /** kind → group → limits, from the wallet's settings. */
    public function walletDefaults(int $walletId): array
    {
        return $this->actionsOf($walletId)->first()?->service?->settings['limits']
            ?? (\App\Models\Service::find($walletId)?->settings['limits'] ?? []);
    }

    /** @return Collection<int, ServiceAction> */
    protected function actionsOf(int $walletId): Collection
    {
        return $this->walletActions[$walletId] ??= ServiceAction::with(['product:id,code,category', 'service:id,settings'])->where('service_id', $walletId)->get();
    }

    /**
     * Can this account send this amount now?
     *
     * @return array{reasons: string[], room: ?float, usage: array<int, array>}
     */
    public function check(AgentSimService $account, ServiceAction $action, float $amount): array
    {
        $reasons = [];
        $room = null;
        $usage = [];

        foreach ($this->rulesFor($account, $action) as $rule) {
            $used = $this->used($account, $rule['action_ids']);
            $l = $rule['limits'];
            $usage[] = ['label' => $rule['label'], 'limits' => $l, 'used' => $used];

            foreach (['day' => 'daily', 'month' => 'monthly'] as $p => $word) {
                if (($l[$p] ?? null) !== null) {
                    $left = round((float) $l[$p] - $used[$p], 2);
                    if ($amount > $left + 0.001) {
                        $reasons[] = "{$rule['label']} {$word} limit: " . LimitRules::money(max(0, $left)) . ' left of ' . LimitRules::money((float) $l[$p]);
                    }
                    $room = $room === null ? $left - $amount : min($room, $left - $amount);
                }
                if (($l["{$p}_count"] ?? null) !== null && $used["{$p}_count"] + 1 > (int) $l["{$p}_count"]) {
                    $reasons[] = "{$rule['label']}: {$used["{$p}_count"]} of {$l["{$p}_count"]} transactions " . ($p === 'day' ? 'today' : 'this month');
                }
            }
        }

        return ['reasons' => $reasons, 'room' => $room, 'usage' => $usage];
    }

    /**
     * Every limit on this account with what is used: one row per kind of
     * transaction of its wallet (shared groups once) and "All".
     *
     * @return array<int, array{label: string, limits: array, used: array, left_day: ?float, left_month: ?float, full: bool}>
     */
    public function summary(AgentSimService $account): array
    {
        $rows = [];
        $actions = $this->actionsOf($account->service_id)->where('is_active', true)->sortBy('id');
        $seen = [];
        foreach ($actions as $action) {
            if ($action->account_kind && $account->account_kind && $action->account_kind !== $account->account_kind) {
                continue;   // a cash in action on a personal account never runs
            }
            foreach ($this->rulesFor($account, $action) as $rule) {
                $key = $rule['action_ids'] === null ? '*' : implode(',', $rule['action_ids']);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $used = $this->used($account, $rule['action_ids']);
                $l = $rule['limits'];
                $leftDay = ($l['day'] ?? null) !== null ? max(0.0, round((float) $l['day'] - $used['day'], 2)) : null;
                $leftMonth = ($l['month'] ?? null) !== null ? max(0.0, round((float) $l['month'] - $used['month'], 2)) : null;
                $rows[$key === '*' ? 'zz' : $key] = [
                    'label' => $rule['label'], 'limits' => $l, 'used' => $used, 'left_day' => $leftDay, 'left_month' => $leftMonth,
                    'full' => ($leftDay !== null && $leftDay < 1) || ($leftMonth !== null && $leftMonth < 1)
                        || (($l['day_count'] ?? null) !== null && $used['day_count'] >= $l['day_count'])
                        || (($l['month_count'] ?? null) !== null && $used['month_count'] >= $l['month_count']),
                ];
            }
        }
        ksort($rows);

        return array_values($rows);
    }

    /**
     * Sent from this account (optionally only these actions): today / this month, amount and count.
     *
     * @return array{day: float, month: float, day_count: int, month_count: int}
     */
    public function used(AgentSimService $account, ?array $actionIds = null): array
    {
        $tz = site_timezone();
        $dayStart = Carbon::now($tz)->startOfDay();
        $rows = $this->sentThisMonth($account);
        if ($actionIds !== null) {
            $rows = $rows->whereIn('service_action_id', $actionIds);
        }
        $today = $rows->filter(fn ($r) => $r['at']->gte($dayStart));

        return [
            'day' => round($today->sum('amount'), 2),
            'month' => round($rows->sum('amount'), 2),
            'day_count' => $today->count(),
            'month_count' => $rows->count(),
        ];
    }

    /**
     * Money of jobs still running that the known balance doesn't show yet
     * (the balance was read before they started). Two jobs at once on one
     * SIM must not both count on the same taka.
     */
    public function reserved(AgentSimService $account): float
    {
        return $this->reserved[$account->id] ??= round((float) Transaction::query()
            ->where('agent_sim_service_id', $account->id)->where('direction', '-')
            ->whereIn('status', self::IN_FLIGHT)->whereNotNull('job_msg_id')
            ->when($account->balance_updated_at, fn ($q) => $q->where(fn ($q) => $q
                ->whereRaw('COALESCE(processing_at, sent_at, created_at) >= ?', [$account->balance_updated_at->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s')])))
            ->get(['amount', 'fee'])->sum(fn ($t) => (float) $t->amount + (float) $t->fee), 2);
    }

    /** @return Collection<int, array{amount: float, service_action_id: ?int, at: Carbon}> */
    protected function sentThisMonth(AgentSimService $account): Collection
    {
        return $this->sent[$account->id] ??= (function () use ($account) {
            $tz = site_timezone();
            $from = Carbon::now($tz)->startOfMonth()->setTimezone(config('app.timezone'));

            return Transaction::query()
                ->where('agent_sim_service_id', $account->id)->where('direction', '-')
                ->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED, Transaction::REQUESTED])
                ->where(fn ($q) => $q->where('status', '!=', Transaction::PENDING)->orWhereNotNull('job_msg_id'))
                ->whereRaw('COALESCE(completed_at, processing_at, sent_at, created_at) >= ?', [$from->format('Y-m-d H:i:s')])
                ->get(['amount', 'service_action_id', 'completed_at', 'processing_at', 'sent_at', 'created_at'])
                ->map(fn (Transaction $t) => [
                    'amount' => (float) $t->amount,
                    'service_action_id' => $t->service_action_id,
                    'at' => ($t->completed_at ?? $t->processing_at ?? $t->sent_at ?? $t->created_at)->copy()->setTimezone($tz),
                ]);
        })();
    }

    protected function any(?array $limits): bool
    {
        return collect($limits ?? [])->only(LimitRules::KEYS)->contains(fn ($v) => $v !== null);
    }
}
