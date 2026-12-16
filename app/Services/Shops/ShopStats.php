<?php

namespace App\Services\Shops;

use App\Models\Shop;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/** How each shop did today (Admin → Shops and the owner's dashboard). */
class ShopStats
{
    /** Today per shop: sales, cash out, profit, dues, drawer. */
    public static function today(): array
    {
        $start = local_today();
        $rows = Transaction::query()
            ->where(fn ($q) => $q
                ->where(fn ($r) => $r->where('kind', Transaction::KIND_REQUEST)->where('status', Transaction::SUCCESSFUL)->where('completed_at', '>=', $start))
                ->orWhere(fn ($c) => $c->where('kind', Transaction::KIND_CASH_OUT)->where('status', Transaction::SETTLED)->where('settled_at', '>=', $start)))
            ->get(['id', 'shop_id', 'kind', 'direction', 'status', 'amount', 'charged', 'commission', 'fee'])
            ->groupBy('shop_id');
        $dues = Transaction::requests()->where('payment_status', Transaction::PAY_DUE)->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED])
            ->groupBy('shop_id')->selectRaw('shop_id, SUM(COALESCE(charged, amount)) as total')->pluck('total', 'shop_id');
        $cash = DB::table('cash_entries')->groupBy('shop_id')->selectRaw('shop_id, SUM(amount) as total')->pluck('total', 'shop_id');

        $out = [];
        foreach (Shop::pluck('id') as $id) {
            $tx = $rows->get($id, collect());
            $req = $tx->where('kind', Transaction::KIND_REQUEST);
            $co = $tx->where('kind', Transaction::KIND_CASH_OUT);
            $out[$id] = [
                'sold' => round((float) $req->sum('amount'), 2),
                'soldCount' => $req->count(),
                'cashOut' => round((float) $co->sum('amount'), 2),
                'profit' => round($tx->sum(fn ($t) => (float) $t->profit()), 2),
                'due' => round((float) ($dues[$id] ?? 0), 2),
                'cash' => round((float) ($cash[$id] ?? 0), 2),
            ];
        }

        return $out;
    }
}
