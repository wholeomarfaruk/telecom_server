<?php

namespace App\Services\Shops;

use App\Models\AgentSimService;
use App\Models\FundEntry;
use App\Models\Shop;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionException;
use Illuminate\Support\Facades\DB;

/**
 * Each shop's fund: how much of the (admin's) wallet money the shop may send.
 *
 *   a request is sent (cash in, send money, recharge, bill …)  − amount + fee
 *     failed / cancelled: back; sent again: taken again (never twice)
 *   a cash out is settled at the shop                          + amount
 *   commission the shop earns (CommissionBook)           + commission
 *   own transfer (our SIM to our SIM)                          nothing
 *   the admin: add, take back, move to another shop
 *
 * Nobody (admin too) can send more than the shop's fund: add fund first.
 * The fund never goes below zero by hand.
 *
 * The admin's own shop (settings.own_shop) gets no fund: it may send what is
 * in the wallets, less what the other shops still have and what is on the
 * way, so it never eats another shop's fund.
 */
class FundBook
{
    /** A request holds the shop's fund while in these. */
    public const HOLDING = [Transaction::PENDING, Transaction::PROCESSING, Transaction::WAITING, Transaction::REVIEW, Transaction::SUCCESSFUL];

    /** Held, but the wallet balance does not show it yet. */
    public const ON_THE_WAY = [Transaction::PENDING, Transaction::PROCESSING, Transaction::WAITING, Transaction::REVIEW];

    public function __construct(protected ActionPin $pin)
    {
    }

    public static function enforced(): bool
    {
        return (bool) config('shops.fund_check', true);
    }

    public static function isOwnShop(?Shop $shop): bool
    {
        return (bool) ($shop?->settings['own_shop'] ?? false);
    }

    /** The fund line(s) of the shop: what is written. */
    public function balance(Shop|int $shop): float
    {
        return round((float) FundEntry::where('shop_id', is_int($shop) ? $shop : $shop->id)->sum('amount'), 2);
    }

    /** @return array<int, float> shop id => fund */
    public function balances(): array
    {
        return FundEntry::groupBy('shop_id')->selectRaw('shop_id, SUM(amount) as total')->pluck('total', 'shop_id')
            ->map(fn ($v) => round((float) $v, 2))->all();
    }

    /** What the shop can send now. */
    public function available(Shop $shop): float
    {
        if (! static::isOwnShop($shop)) {
            return $this->balance($shop);
        }
        $wallets = (float) AgentSimService::where('balance', '>', 0)->sum('balance');
        $others = collect($this->balances())->except($shop->id)
            ->filter(fn ($v, $id) => ! static::isOwnShop(Shop::find($id)))->filter(fn ($v) => $v > 0)->sum();

        return round($wallets - $others - $this->onTheWay(), 2);
    }

    /** Sent, not yet in the wallet balance (every shop): the money is already gone. */
    protected function onTheWay(): float
    {
        return round(-(float) FundEntry::where('type', 'request')
            ->whereHas('transaction', fn ($q) => $q->whereIn('status', self::ON_THE_WAY))->sum('amount'), 2);
    }

    /** What a request needs from the fund: amount + fee (the action's expected fee if not set). */
    public static function need(Transaction $tx, ?float $fee = null, ?float $amount = null): float
    {
        $amount ??= (float) $tx->amount;
        $fee ??= $tx->fee !== null ? (float) $tx->fee : ($tx->action?->expectedFee($amount) ?? 0.0);

        return round($amount + $fee, 2);
    }

    /**
     * Run $do only if the request's shop has the fund for it. The shop is
     * locked meanwhile, so two sends can't both use the last taka. What this
     * request already holds counts (sent again from Check: nothing more).
     */
    public function guard(Transaction $tx, float $need, callable $do): mixed
    {
        if (! static::enforced() || ! $tx->shop_id || $need <= 0) {
            return $do();
        }

        return DB::transaction(function () use ($tx, $need, $do) {
            $shop = Shop::whereKey($tx->shop_id)->lockForUpdate()->first();
            if (! $shop) {
                return $do();
            }
            $held = -round((float) FundEntry::where('shop_id', $shop->id)->where('transaction_id', $tx->id)->whereIn('type', FundEntry::AUTO)->sum('amount'), 2);
            $free = round($this->available($shop) + max(0, $held), 2);
            if ($free + 0.001 < $need) {
                $has = '৳' . number_format(max(0, $free), 2);
                throw new TransactionException(static::isOwnShop($shop)
                    ? "Insufficient fund. {$shop->name} can send {$has} now (wallets less the other shops' fund), this needs ৳" . number_format($need, 2) . '. Add money to the wallets first.'
                    : "Insufficient fund. {$shop->name} has {$has}, this needs ৳" . number_format($need, 2) . '. Add fund to the shop first.');
            }

            return $do();
        });
    }

    /** Make the transaction's fund line equal what it is now. */
    public function syncTransaction(Transaction $tx): void
    {
        [$type, $want] = $this->wantFor($tx);

        $have = FundEntry::where('transaction_id', $tx->id)->whereIn('type', FundEntry::AUTO)
            ->groupBy('shop_id')->selectRaw('shop_id, SUM(amount) as total')->pluck('total', 'shop_id')
            ->map(fn ($v) => round((float) $v, 2))->all();
        $wantBy = $tx->shop_id && abs($want) >= 0.01 ? [$tx->shop_id => $want] : [];

        foreach (array_unique(array_merge(array_keys($wantBy), array_keys($have))) as $shopId) {
            $diff = round(($wantBy[$shopId] ?? 0) - ($have[$shopId] ?? 0), 2);
            if (abs($diff) < 0.01) {
                continue;
            }
            $back = $type === 'request' && $diff > 0;
            FundEntry::create([
                'shop_id' => $shopId,
                'type' => $type,
                'amount' => $diff,
                'transaction_id' => $tx->id,
                'note' => mb_substr(($back ? 'Back · ' : '') . $tx->title() . ' ' . ($tx->customer_number ?? '') . ' · ' . $tx->reference
                    . ($back ? ' (' . ($tx->isOwnTransfer() ? 'own transfer' : Transaction::statusLabel($tx->status)) . ')' : ''), 0, 250),
                'user_id' => auth()->id(),
            ]);
        }
    }

    /** @return array{0: string, 1: float} [type, fund the shop should have from it] */
    protected function wantFor(Transaction $tx): array
    {
        if ($tx->direction === '+') {
            // A settled cash out (we gave cash, the wallet got the money). Our own
            // transfer in has no cash given (charged null): not the shop's.
            return ['cash_out', $tx->status === Transaction::SETTLED && $tx->charged !== null ? round((float) $tx->amount, 2) : 0.0];
        }
        if ($tx->isOwnTransfer() || ! in_array($tx->status, self::HOLDING, true)) {
            return ['request', 0.0];
        }

        return ['request', -static::need($tx)];
    }

    // ── By the admin ────────────────────────────────────────────────────

    public function add(Shop $shop, float $amount, ?string $note, User $by, ?string $pin): FundEntry
    {
        $this->pin->verify($by, $pin);
        $amount = $this->amount($amount);
        if (static::isOwnShop($shop)) {
            throw new TransactionException("{$shop->name} is the admin's own shop — it sends from what is left in the wallets, no fund needed.");
        }

        return FundEntry::create(['shop_id' => $shop->id, 'type' => 'add', 'amount' => $amount,
            'note' => filled($note) ? mb_substr(trim($note), 0, 250) : null, 'user_id' => $by->id]);
    }

    public function takeBack(Shop $shop, float $amount, ?string $note, User $by, ?string $pin): FundEntry
    {
        $this->pin->verify($by, $pin);
        $amount = $this->amount($amount);

        return DB::transaction(function () use ($shop, $amount, $note, $by) {
            Shop::whereKey($shop->id)->lockForUpdate()->first();
            $this->mustHave($shop, $amount);

            return FundEntry::create(['shop_id' => $shop->id, 'type' => 'take_back', 'amount' => -$amount,
                'note' => filled($note) ? mb_substr(trim($note), 0, 250) : null, 'user_id' => $by->id]);
        });
    }

    /** Fund from one shop to another: less here, more there. */
    public function move(Shop $from, Shop $to, float $amount, ?string $note, User $by, ?string $pin): void
    {
        $this->pin->verify($by, $pin);
        $amount = $this->amount($amount);
        if ($from->id === $to->id) {
            throw new TransactionException('Choose the other shop.');
        }
        if (static::isOwnShop($to)) {
            throw new TransactionException("{$to->name} is the admin's own shop — it needs no fund.");
        }
        $note = filled($note) ? ' · ' . trim($note) : '';
        DB::transaction(function () use ($from, $to, $amount, $note, $by) {
            Shop::whereIn('id', [$from->id, $to->id])->orderBy('id')->lockForUpdate()->get();
            $this->mustHave($from, $amount);
            FundEntry::create(['shop_id' => $from->id, 'type' => 'move_out', 'amount' => -$amount, 'other_shop_id' => $to->id,
                'note' => mb_substr("To {$to->name}{$note}", 0, 250), 'user_id' => $by->id]);
            FundEntry::create(['shop_id' => $to->id, 'type' => 'move_in', 'amount' => $amount, 'other_shop_id' => $from->id,
                'note' => mb_substr("From {$from->name}{$note}", 0, 250), 'user_id' => $by->id]);
        });
    }

    protected function amount(float $amount): float
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new TransactionException('Enter the amount.');
        }

        return $amount;
    }

    /** By hand the fund never goes below zero. */
    protected function mustHave(Shop $shop, float $amount): void
    {
        $has = $this->balance($shop);
        if ($has + 0.001 < $amount) {
            throw new TransactionException("{$shop->name} has only ৳" . number_format(max(0, $has), 2) . ' fund.');
        }
    }
}
