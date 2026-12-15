<?php

namespace App\Services\Shops;

use App\Models\CashClosing;
use App\Models\CashEntry;
use App\Models\CustomerEntry;
use App\Models\Shop;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionException;
use Illuminate\Support\Facades\DB;

/**
 * Each shop's cash drawer. Cash moves when:
 *
 *   a request is paid at the counter        + what the customer paid   (sale)
 *     (paid, refunded or failed later: the line follows, like the khata)
 *   a cash out is settled                    − the cash we gave         (payout)
 *   a khata line paid in cash                − its khata amount         (khata)
 *     payment / deposit / due paid → cash in; given to customer → cash out
 *   staff by hand                            expense, owner in / out, opening, adjust
 *   a transfer between shops                 − here, + there
 *   the drawer is counted                    the difference (short / over)
 *
 * A request whose due is in a customer's khata is paid through the khata
 * (its "due paid" line), so it is not counted twice.
 */
class CashBook
{
    public function __construct(protected ActionPin $pin)
    {
    }

    /** Make the transaction's cash line equal what it is now. */
    public function syncTransaction(Transaction $tx): void
    {
        if (! $tx->shop_id) {
            return;
        }
        [$type, $want] = $this->wantFor($tx);

        $have = CashEntry::where('transaction_id', $tx->id)->whereIn('type', ['sale', 'payout'])
            ->groupBy('shop_id')->selectRaw('shop_id, SUM(amount) as total')->pluck('total', 'shop_id')
            ->map(fn ($v) => round((float) $v, 2))->all();
        $wantBy = abs($want) >= 0.01 ? [$tx->shop_id => $want] : [];

        foreach (array_unique(array_merge(array_keys($wantBy), array_keys($have))) as $shopId) {
            $diff = round(($wantBy[$shopId] ?? 0) - ($have[$shopId] ?? 0), 2);
            if (abs($diff) < 0.01) {
                continue;
            }
            CashEntry::create([
                'shop_id' => $shopId,
                'type' => $type,
                'amount' => $diff,
                'transaction_id' => $tx->id,
                'profile_id' => $tx->profile_id,
                'note' => mb_substr(($type === 'payout' ? 'Gave · ' : ($diff > 0 ? 'Paid · ' : 'Back · '))
                    . $tx->title() . ' ' . ($tx->customer_number ?? '') . ' · ' . $tx->reference
                    . ($diff < 0 && $type === 'sale' ? ' (' . ($tx->isOwnTransfer() ? 'own transfer — not a sale' : Transaction::statusLabel($tx->status)) . ')' : ''), 0, 250),
                'user_id' => auth()->id(),
            ]);
        }
    }

    /** @return array{0: string, 1: float} [type, cash the drawer should have from it] */
    protected function wantFor(Transaction $tx): array
    {
        if ($tx->direction === '+') {
            return ['payout', $tx->status === Transaction::SETTLED ? -round((float) $tx->charged, 2) : 0.0];
        }
        $paid = $tx->payment_status === Transaction::PAY_PAID
            && ! in_array($tx->status, [Transaction::FAILED, Transaction::CANCELLED, Transaction::REQUESTED], true);
        // Due in a customer's khata: the money comes through the khata.
        $viaKhata = $tx->profile_id && CustomerEntry::where('transaction_id', $tx->id)
            ->where('profile_id', $tx->profile_id)->where('type', 'due')->exists();

        return ['sale', $paid && ! $viaKhata ? round($tx->billAmount(), 2) : 0.0];
    }

    /** A khata line paid in cash moves the drawer (the opposite way). */
    public function fromKhata(CustomerEntry $entry): void
    {
        if ($entry->method !== 'cash' || in_array($entry->type, ['due', 'reversal'], true) || ! $entry->shop_id) {
            return;
        }
        $amount = -round((float) $entry->amount, 2);
        if (abs($amount) < 0.01) {
            return;
        }
        CashEntry::create([
            'shop_id' => $entry->shop_id,
            'type' => 'khata',
            'amount' => $amount,
            'transaction_id' => $entry->transaction_id,
            'customer_entry_id' => $entry->id,
            'profile_id' => $entry->profile_id,
            'note' => mb_substr((CustomerEntry::TYPES[$entry->type] ?? $entry->type) . ($entry->profile ? ' · ' . $entry->profile->display_name : '')
                . ($entry->note ? ' · ' . $entry->note : ''), 0, 250),
            'user_id' => $entry->user_id ?? auth()->id(),
        ]);
    }

    // ── By hand ─────────────────────────────────────────────────────────

    public function add(Shop $shop, string $type, float $amount, ?string $note, User $by, ?string $pin): CashEntry
    {
        $this->pin->verify($by, $pin);
        if (! array_key_exists($type, CashEntry::MANUAL)) {
            throw new TransactionException('Choose what it is.');
        }
        $amount = round($amount, 2);
        $sign = CashEntry::MANUAL[$type];
        if ($sign !== 0 && $amount <= 0) {
            throw new TransactionException('Enter the amount.');
        }
        if ($sign === 0 && abs($amount) < 0.01) {
            throw new TransactionException('Enter + (more cash) or − (less cash).');
        }
        if (in_array($type, ['expense', 'adjust'], true) && ! filled($note)) {
            throw new TransactionException($type === 'expense' ? 'Write what it was for.' : 'Write why (adjustment).');
        }

        return CashEntry::create([
            'shop_id' => $shop->id,
            'type' => $type,
            'amount' => $sign === 0 ? $amount : $sign * $amount,
            'note' => filled($note) ? mb_substr(trim($note), 0, 250) : null,
            'user_id' => $by->id,
        ]);
    }

    /** Cash carried from one shop to another: out here, in there. */
    public function transfer(Shop $from, Shop $to, float $amount, ?string $note, User $by, ?string $pin): void
    {
        $this->pin->verify($by, $pin);
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new TransactionException('Enter the amount.');
        }
        if ($from->id === $to->id) {
            throw new TransactionException('Choose the other shop.');
        }
        $note = filled($note) ? ' · ' . trim($note) : '';
        DB::transaction(function () use ($from, $to, $amount, $note, $by) {
            CashEntry::create(['shop_id' => $from->id, 'type' => 'transfer_out', 'amount' => -$amount, 'other_shop_id' => $to->id,
                'note' => mb_substr("To {$to->name}{$note}", 0, 250), 'user_id' => $by->id]);
            CashEntry::create(['shop_id' => $to->id, 'type' => 'transfer_in', 'amount' => $amount, 'other_shop_id' => $from->id,
                'note' => mb_substr("From {$from->name}{$note}", 0, 250), 'user_id' => $by->id]);
        });
    }

    // ── Count the drawer ────────────────────────────────────────────────

    /**
     * Since the last count: what came in, went out, and what should be there.
     *
     * @return array{from: ?\Illuminate\Support\Carbon, opening: float, in: float, out: float, expected: float, types: array<string, float>}
     */
    public function sinceLastClosing(Shop $shop): array
    {
        $last = CashClosing::where('shop_id', $shop->id)->latest('id')->first();
        $rows = CashEntry::where('shop_id', $shop->id)
            ->when($last, fn ($q) => $q->where('id', '>', (int) ($last->summary['last_entry_id'] ?? 0)))
            ->groupBy('type')->selectRaw('type, SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) as cin, SUM(CASE WHEN amount < 0 THEN amount ELSE 0 END) as cout, SUM(amount) as net')
            ->get();
        $opening = $last ? round((float) $last->counted, 2) : 0.0;
        $in = round((float) $rows->sum('cin'), 2);
        $out = round((float) $rows->sum('cout'), 2);

        return [
            'from' => $last?->created_at,
            'opening' => $opening,
            'in' => $in,
            'out' => $out,
            'expected' => round($opening + $in + $out, 2),
            'types' => $rows->mapWithKeys(fn ($r) => [$r->type => round((float) $r->net, 2)])->sortKeys()->all(),
        ];
    }

    /**
     * The drawer was counted. The difference is written as "short / over", so
     * the drawer starts again from what is really there.
     *
     * @param  array<string|int, int>  $notes  note => how many (1000 => 3 …), optional
     */
    public function close(Shop $shop, float $counted, ?string $note, User $by, ?string $pin, array $notes = []): CashClosing
    {
        $this->pin->verify($by, $pin);
        $counted = round($counted, 2);
        if ($counted < 0) {
            throw new TransactionException('Cash counted can\'t be below zero.');
        }

        return DB::transaction(function () use ($shop, $counted, $note, $by, $notes) {
            Shop::whereKey($shop->id)->lockForUpdate()->first();
            $s = $this->sinceLastClosing($shop);
            $difference = round($counted - $s['expected'], 2);
            if (abs($difference) >= 0.01 && ! filled($note)) {
                throw new TransactionException('Cash is ' . ($difference < 0 ? 'short' : 'over') . ' by ৳' . number_format(abs($difference), 2) . ' — write a note.');
            }
            $lastEntry = (int) CashEntry::where('shop_id', $shop->id)->max('id');

            $closing = CashClosing::create([
                'shop_id' => $shop->id,
                'user_id' => $by->id,
                'from_at' => $s['from'],
                'opening' => $s['opening'],
                'cash_in' => $s['in'],
                'cash_out' => $s['out'],
                'expected' => $s['expected'],
                'counted' => $counted,
                'difference' => $difference,
                'note' => filled($note) ? mb_substr(trim($note), 0, 250) : null,
                'summary' => ['types' => $s['types'], 'notes' => array_filter($notes), 'last_entry_id' => $lastEntry],
            ]);

            if (abs($difference) >= 0.01) {
                $entry = CashEntry::create([
                    'shop_id' => $shop->id, 'type' => 'short_over', 'amount' => $difference, 'cash_closing_id' => $closing->id,
                    'note' => mb_substr(($difference < 0 ? 'Short' : 'Over') . ' at count' . ($note ? " · {$note}" : ''), 0, 250),
                    'user_id' => $by->id,
                ]);
                // The difference belongs to this count, not the next one.
                $closing->update(['summary' => ['last_entry_id' => $entry->id] + $closing->summary]);
            }

            return $closing;
        });
    }
}
