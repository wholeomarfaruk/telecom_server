<?php

namespace App\Services\Transactions;

use App\Models\CommissionEntry;
use App\Models\Transaction;
use App\Services\Shops\Shops;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Today's money for the shop being looked at (Shops::scopeShared): what the
 * POS header and the dashboard both show, so the two never disagree.
 */
class TodayStats
{
    /** Where "today" starts: 12 AM in the site's timezone (stored-time Carbon). */
    public static function dayStart(): CarbonInterface
    {
        return local_today();
    }

    /**
     * One POS tab (new, active, review, cashout, due, done) for the shop being
     * looked at, plus cash outs no shop has settled yet.
     */
    public static function tab(string $tab): Builder
    {
        return Shops::scopeShared(match ($tab) {
            'new' => Transaction::requests()->where('status', Transaction::REQUESTED),
            'active' => Transaction::requests()->whereIn('status', Transaction::ACTIVE),
            'review' => Transaction::requests()->where('status', Transaction::REVIEW),
            'cashout' => Transaction::cashOuts()->where('status', Transaction::UNSETTLED),
            'due' => Transaction::requests()->where('payment_status', Transaction::PAY_DUE),
            default => Transaction::whereIn('status', [...Transaction::FINAL])->where('updated_at', '>=', static::dayStart()),
        });
    }

    /** Requests sold since $from (transfers to our own SIMs are not sales). */
    public static function soldSince(CarbonInterface $from): Builder
    {
        return Transaction::requests()->inShop()->where('status', Transaction::SUCCESSFUL)->where('completed_at', '>=', $from)
            ->where(fn ($q) => $q->whereNull('payment_status')->orWhere('payment_status', '!=', Transaction::PAY_TRANSFER));
    }

    /**
     * sold, received, due, unsettled + charges, commission, fees, profit.
     * For the other shops' people: their shop's commission, not the wallets'.
     *
     * @return array<string, float>
     */
    public static function summary(): array
    {
        $today = static::dayStart();

        return [
            'sold' => (float) static::soldSince($today)->sum('amount'),
            'received' => (float) Transaction::cashOuts()->inShop()->where('created_at', '>=', $today)->sum('amount'),
            'due' => (float) Transaction::requests()->inShop()->where('payment_status', Transaction::PAY_DUE)->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED])
                ->sum(DB::raw('COALESCE(charged, amount)')),
            'unsettled' => (float) Transaction::cashOuts()->inShop()->where('status', Transaction::UNSETTLED)->sum('amount'),
        ] + static::profit();
    }

    /** @return array{charges: float, commission: float, fees: float, profit: float} */
    public static function profit(): array
    {
        $today = static::dayStart();
        $rows = Transaction::query()->inShop()
            ->where(fn ($q) => $q
                ->where(fn ($r) => $r->where('kind', Transaction::KIND_REQUEST)->where('status', Transaction::SUCCESSFUL)->where('completed_at', '>=', $today))
                ->orWhere(fn ($c) => $c->where('kind', Transaction::KIND_CASH_OUT)->where('status', '!=', Transaction::CANCELLED)
                    ->where(fn ($t) => $t->where('created_at', '>=', $today)->orWhere('settled_at', '>=', $today))))
            ->get(['id', 'kind', 'direction', 'status', 'amount', 'charged', 'commission', 'fee']);

        $charges = round($rows->sum(fn ($t) => (float) $t->serviceCharge()), 2);
        if (Shops::walletProfitHidden()) {
            // Same sum as Transaction::shownProfit(), plus the target bonuses.
            $commission = round((float) CommissionEntry::where('shop_id', Shops::id())->whereIn('type', CommissionEntry::EARNED)
                ->where('created_at', '>=', $today)->sum('amount'), 2);
            $fees = round($rows->sum(fn ($t) => $t->shopFee()), 2);
        } else {
            $commission = round($rows->sum(fn ($t) => (float) $t->commission), 2);
            $fees = round($rows->sum(fn ($t) => (float) $t->fee), 2);
        }

        return ['charges' => $charges, 'commission' => $commission, 'fees' => $fees, 'profit' => round($charges + $commission - $fees, 2)];
    }
}
