<?php

namespace App\Services\Shops;

use App\Models\CommissionAssignment;
use App\Models\CommissionEntry;
use App\Models\CommissionRule;
use App\Models\FundEntry;
use App\Models\Shop;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionException;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What each shop earns for its work. It goes into the shop's fund at once
 * (fund line "Commission"); the admin's own shop has no fund, so there it
 * waits until it is paid by hand.
 *
 *   a request is successful / a cash out is settled   + by every rule that fits
 *     it stops being so (failed later …)              the same money goes back
 *   a target (every ৳1 lac) is reached                + bonus
 *
 * Rules that fit add up, except: one given to chosen shops "instead" switches
 * the all-shops ones off there. What was earned keeps the rate of its day.
 */
class CommissionBook
{
    /** A change in one of these can change what a finished transaction earns. */
    protected const INPUTS = ['status', 'shop_id', 'amount', 'product_id', 'service_id', 'operator', 'account_type'];

    public function __construct(protected ActionPin $pin)
    {
    }

    public function balance(Shop|int $shop): float
    {
        return round((float) CommissionEntry::where('shop_id', is_int($shop) ? $shop : $shop->id)->sum('amount'), 2);
    }

    /** @return array<int, float> shop id => commission not given yet */
    public function balances(): array
    {
        return CommissionEntry::groupBy('shop_id')->selectRaw('shop_id, SUM(amount) as total')->pluck('total', 'shop_id')
            ->map(fn ($v) => round((float) $v, 2))->all();
    }

    /** @return array<int, float> shop id => earned since then */
    public function earnedSince(CarbonInterface $from): array
    {
        return CommissionEntry::whereIn('type', CommissionEntry::EARNED)->where('created_at', '>=', $from)
            ->groupBy('shop_id')->selectRaw('shop_id, SUM(amount) as total')->pluck('total', 'shop_id')
            ->map(fn ($v) => round((float) $v, 2))->all();
    }

    // ── From transactions ───────────────────────────────────────────────

    /** Called from the model's saved event (its old values are still there). */
    public function transactionSaved(Transaction $tx): void
    {
        $done = [Transaction::SUCCESSFUL, Transaction::SETTLED];
        $old = $tx->getRawOriginal('status');
        if (! in_array($tx->status, $done, true) && ! in_array($old, $done, true)) {
            return;   // never earned anything
        }
        $transferFlipped = $tx->wasChanged('payment_status')
            && in_array(Transaction::PAY_TRANSFER, [$tx->payment_status, $tx->getRawOriginal('payment_status')], true);
        if ($old === null || $transferFlipped || $tx->wasChanged(self::INPUTS)) {
            $this->syncTransaction($tx);
        }
    }

    /** Make the transaction's commission lines equal what it earns now. */
    public function syncTransaction(Transaction $tx): void
    {
        DB::transaction(function () use ($tx) {
            $lines = [];   // key => what it is, what we have, what we want
            foreach (CommissionEntry::where('transaction_id', $tx->id)->whereNotNull('commission_assignment_id')
                ->whereIn('type', [CommissionEntry::EARN, CommissionEntry::COUNT])
                ->groupBy('commission_assignment_id', 'shop_id', 'type', 'period')
                ->selectRaw('commission_assignment_id, shop_id, type, period, SUM(amount) as amount, SUM(base) as base')->toBase()->get() as $have) {
                $lines["{$have->commission_assignment_id}|{$have->shop_id}|{$have->type}|{$have->period}"] = [
                    'assignment' => (int) $have->commission_assignment_id, 'shop' => (int) $have->shop_id, 'type' => $have->type, 'period' => $have->period,
                    'amount' => -(float) $have->amount, 'base' => -(float) $have->base,
                ];
            }

            $assignments = $this->assignmentsFor($tx);
            foreach ($assignments as $a) {
                $type = $a->rule->isTotal() ? CommissionEntry::COUNT : CommissionEntry::EARN;
                $period = $a->rule->isTotal() ? static::periodKey($a->rule->period, static::doneAt($tx)) : null;
                $key = "{$a->id}|{$tx->shop_id}|{$type}|{$period}";
                $lines[$key] ??= ['assignment' => $a->id, 'shop' => (int) $tx->shop_id, 'type' => $type, 'period' => $period, 'amount' => 0.0, 'base' => 0.0];
                $lines[$key]['amount'] += $a->rule->commissionFor((float) $tx->amount);
                $lines[$key]['base'] += (float) $tx->amount;
            }
            $lines = collect($lines)->filter(fn ($l) => abs($l['amount']) >= 0.01 || abs($l['base']) >= 0.01);
            if ($lines->isEmpty()) {
                return;
            }

            // Two sales at once must not both reach (or both miss) the same target:
            // lock the targets first, always in the same order.
            $targets = $lines->where('type', CommissionEntry::COUNT);
            if ($targets->isNotEmpty()) {
                CommissionAssignment::whereIn('id', $targets->pluck('assignment')->unique())->orderBy('id')->lockForUpdate()->get();
            }
            $rules = CommissionAssignment::with('rule')->findMany($lines->pluck('assignment')->unique())->mapWithKeys(fn ($a) => [$a->id => $a->rule]);

            foreach ($lines as $l) {
                $this->write([
                    'shop_id' => $l['shop'], 'type' => $l['type'], 'amount' => round($l['amount'], 2), 'base' => round($l['base'], 2), 'period' => $l['period'],
                    'commission_assignment_id' => $l['assignment'], 'transaction_id' => $tx->id, 'user_id' => auth()->id(),
                    'note' => mb_substr(($l['base'] < 0 ? 'Back · ' : '') . "{$rules[$l['assignment']]?->name} · {$tx->title()} · {$tx->reference}", 0, 250),
                ]);
            }
            foreach ($targets as $l) {
                $this->syncTarget($rules[$l['assignment']], $l['assignment'], $l['shop'], $l['period'], $tx);
            }
        });
    }

    /** The bonus lines of a shop's target = the full steps its counted sales make. */
    protected function syncTarget(CommissionRule $rule, int $assignmentId, int $shopId, string $period, Transaction $tx): void
    {
        $lines = fn (string $type) => CommissionEntry::where('commission_assignment_id', $assignmentId)
            ->where('shop_id', $shopId)->where('period', $period)->where('type', $type)->lockForUpdate();

        $want = $rule->stepsIn((float) $lines(CommissionEntry::COUNT)->sum('base'));
        $have = (int) $lines(CommissionEntry::BONUS)->sum('steps');
        if ($want === $have) {
            return;
        }
        $diff = $want - $have;
        // Going back gives back what was given, also if the rule pays more now.
        $amount = $diff > 0 ? $diff * $rule->value : $diff * (float) $lines(CommissionEntry::BONUS)->sum('amount') / $have;
        $this->write([
            'shop_id' => $shopId, 'type' => CommissionEntry::BONUS, 'amount' => round($amount, 2), 'steps' => $diff, 'period' => $period,
            'commission_assignment_id' => $assignmentId, 'transaction_id' => $tx->id, 'user_id' => auth()->id(),
            'note' => mb_substr(($diff < 0 ? 'Back · ' : '') . "{$rule->name} · ৳" . CommissionRule::number($want * $rule->step) . ' reached' . ($period === 'always' ? '' : " · {$period}"), 0, 250),
        ]);
    }

    /** An earned (or taken back) line, and the same money in / out of the shop's fund. */
    protected function write(array $line): void
    {
        CommissionEntry::create($line);
        if (abs($line['amount']) < 0.01 || FundBook::isOwnShop(Shop::find($line['shop_id']))) {
            return;
        }
        $same = array_intersect_key($line, array_flip(['shop_id', 'transaction_id', 'note', 'user_id']));
        FundEntry::create($same + ['type' => 'commission', 'amount' => $line['amount']]);
        CommissionEntry::create($same + ['type' => CommissionEntry::TO_FUND, 'amount' => -$line['amount']]);
    }

    /** What the transaction earns by. @return Collection<int, CommissionAssignment> */
    public function assignmentsFor(Transaction $tx): Collection
    {
        if (! static::earns($tx)) {
            return collect();
        }
        $fits = CommissionAssignment::with('rule')->at(static::doneAt($tx))->orderBy('id')->get()->filter(fn ($a) => $a->covers($tx));
        if ($fits->contains(fn ($a) => $a->instead && $a->shop_ids !== null)) {
            $fits = $fits->filter(fn ($a) => $a->shop_ids !== null);
        }

        return $fits->filter(fn ($a) => $a->rule->takes((float) $tx->amount, $tx->operator, $tx->account_type))->values();
    }

    protected static function earns(Transaction $tx): bool
    {
        if (! $tx->shop_id || $tx->isOwnTransfer()) {
            return false;
        }

        return $tx->direction === '+'
            ? $tx->status === Transaction::SETTLED && $tx->charged !== null   // no cash given: our own transfer in
            : $tx->status === Transaction::SUCCESSFUL;
    }

    protected static function doneAt(Transaction $tx): CarbonInterface
    {
        return ($tx->direction === '+' ? $tx->settled_at : $tx->completed_at) ?? now();
    }

    protected static function periodKey(?string $period, CarbonInterface $at): string
    {
        return match ($period) {
            'always' => 'always',
            'day' => local_time($at)->format('Y-m-d'),
            default => local_time($at)->format('Y-m'),
        };
    }

    // ── By the admin ────────────────────────────────────────────────────

    /**
     * Commission of the admin's own shop (it has no fund to add to) taken out
     * by hand. Every other shop gets its commission in the fund at once.
     */
    public function pay(Shop $shop, float $amount, ?string $note, User $by, ?string $pin): CommissionEntry
    {
        $this->pin->verify($by, $pin);
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new TransactionException('Enter the amount.');
        }

        return DB::transaction(function () use ($shop, $amount, $note, $by) {
            Shop::whereKey($shop->id)->lockForUpdate()->first();
            $has = $this->balance($shop);
            if ($has + 0.001 < $amount) {
                throw new TransactionException("{$shop->name} has only ৳" . number_format(max(0, $has), 2) . ' commission.');
            }

            return CommissionEntry::create(['shop_id' => $shop->id, 'type' => CommissionEntry::PAID, 'amount' => -$amount,
                'note' => filled($note) ? mb_substr(trim($note), 0, 240) : null, 'user_id' => $by->id]);
        });
    }
}
