<?php

namespace App\Services\Customers;

use App\Models\CustomerAccount;
use App\Models\CustomerEntry;
use App\Models\Product;
use App\Models\Profile;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A customer (Master profile, type "customer") and everything they use with
 * us: their own SIM, their mother's number they recharge, their bKash /
 * Nagad, a DPDC meter … and their khata (what they owe us / we owe them).
 *
 *  - match():   a typed number → the one customer it belongs to
 *  - learn():   a finished transaction teaches us the customer's number
 *  - sync():    a transaction's due ↔ khata entries (always kept equal)
 *  - takePayment(): customer pays a lump sum → oldest dues paid first
 */
class CustomerBook
{
    public function __construct(protected ActionPin $pin)
    {
    }

    // ── Who is it? ──────────────────────────────────────────────────────

    /**
     * The customer a number belongs to, only when exactly one does. First
     * the same kind of account (this meter on DPDC, this bKash), then any of
     * their numbers or their own phone.
     */
    public function match(?string $number, ?Product $product = null, ?int $walletId = null): ?Profile
    {
        $digits = CustomerAccount::digits($number);
        if (strlen($digits) < 4) {
            return null;
        }

        $kind = CustomerAccount::kindFor($product);
        $same = CustomerAccount::where('number', $digits)->where('kind', $kind)
            ->when($kind === 'wallet' && $walletId, fn ($q) => $q->where('service_id', $walletId))
            ->whereHas('profile')
            ->distinct()->pluck('profile_id');
        if ($same->count() === 1) {
            return Profile::find($same->first());
        }
        if ($same->count() > 1) {
            return null;
        }

        $ids = CustomerAccount::where('number', $digits)->whereHas('profile')->distinct()->pluck('profile_id');
        if (strlen($digits) >= 10) {
            $tail = substr($digits, -10);
            $ids = $ids->merge(static::byPhone(Profile::ofType('customer'), $tail)->pluck('id'))->unique()->values();
        }

        return $ids->count() === 1 ? Profile::find($ids->first()) : null;
    }

    /**
     * Profiles whose phone / alt phone ends with these digits, whatever way
     * it was saved ("01911-223344", "+880 1911 223344" …).
     */
    public static function byPhone($query, string $digits, bool $anywhere = false)
    {
        $like = $anywhere ? "%{$digits}%" : "%{$digits}";
        $clean = fn (string $col) => "REPLACE(REPLACE(REPLACE(COALESCE({$col}, ''), '-', ''), ' ', ''), '+', '')";

        return $query->where(fn ($q) => $q->whereRaw($clean('phone') . ' LIKE ?', [$like])->orWhereRaw($clean('alt_phone') . ' LIKE ?', [$like]));
    }

    /** Customers whose name, phone or any saved number has this text. */
    public function search(string $term, int $limit = 8): Collection
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            return collect();
        }
        $digits = preg_replace('/\D+/', '', $term);

        return Profile::ofType('customer')
            ->where(function ($q) use ($term, $digits) {
                $q->where('display_name', 'like', "%{$term}%");
                if (strlen($digits) >= 3) {
                    $q->orWhere(fn ($q) => static::byPhone($q, $digits, true))
                        ->orWhereIn('id', CustomerAccount::where('number', 'like', "%{$digits}%")->select('profile_id'));
                }
                $q->orWhereIn('id', CustomerAccount::where('label', 'like', "%{$term}%")->orWhere('holder_name', 'like', "%{$term}%")->select('profile_id'));
            })
            ->orderBy('display_name')->limit($limit)->get();
    }

    // ── Find a number while typing (POS: number, name or nickname) ──────

    /** Kinds of saved numbers that fit a service: a meter for DPDC, a phone / wallet number for the rest. */
    public static function kindsFor(?Product $product): array
    {
        return CustomerAccount::kindFor($product) === 'bill' ? ['bill'] : ['mobile', 'wallet'];
    }

    /**
     * Saved numbers that fit this service, by number, nickname ("1st
     * meter"), whose it is ("Rasel", "mother") or the customer's name. Their
     * own phone too. Best first: same kind / wallet, most used.
     *
     * Numbers used before but saved under nobody come last ("Used before", unsaved).
     *
     * @return Collection<int, array{key: string, number: string, title: string, sub: string, profile_id: ?int, profile_name: ?string, account_type: ?string, account_id: ?int, label: ?string}>
     */
    public function suggest(string $term, ?Product $product = null, ?int $walletId = null, int $limit = 8): Collection
    {
        $term = trim($term);
        $digits = preg_replace('/\D+/', '', $term);
        $words = trim(preg_replace('/[\d+\-\s]+/', ' ', $term));
        if (strlen($digits) < 3 && mb_strlen($words) < 2) {
            return collect();
        }
        $kinds = static::kindsFor($product);
        $relations = collect(CustomerAccount::RELATIONS)->filter(fn ($l, $k) => $words !== '' && str_contains(mb_strtolower($l . ' ' . $k), mb_strtolower($words)))->keys()->all();

        $accounts = CustomerAccount::with(['profile:id,uuid,display_name,phone', 'wallet:id,name', 'product:id,name'])
            ->whereIn('kind', $kinds)->whereHas('profile')
            ->where(function ($q) use ($term, $digits, $words, $relations) {
                if (strlen($digits) >= 3) {
                    $q->orWhere('number', 'like', "%{$digits}%");
                }
                if ($words !== '') {
                    foreach (array_unique([$term, $words]) as $text) {
                        $q->orWhere('label', 'like', "%{$text}%")->orWhere('holder_name', 'like', "%{$text}%")
                            ->orWhereHas('profile', fn ($p) => $p->where('display_name', 'like', "%{$text}%"));
                    }
                    if ($relations) {
                        $q->orWhereIn('relation', $relations);
                    }
                }
            })
            ->orderByDesc('use_count')->orderByDesc('last_used_at')->limit(40)->get()
            ->sortByDesc(fn (CustomerAccount $a) => ($a->kind === CustomerAccount::kindFor($product) ? 4 : 0)
                + ($walletId && $a->service_id === $walletId ? 2 : 0)
                + ($product && $a->product_id === $product->id ? 2 : 0)
                + ($digits !== '' && str_starts_with($a->number, $digits) ? 1 : 0))
            ->map(fn (CustomerAccount $a) => [
                'key' => 'a' . $a->id,
                'number' => $a->number,
                'title' => $a->label ?: $a->title(),
                'sub' => collect([
                    $a->label ? $a->title() : null,
                    $a->relation !== 'self' || $a->holder_name ? $a->relationLabel() . ($a->holder_name ? " {$a->holder_name}" : '') : null,
                    $a->profile->display_name,
                ])->filter()->implode(' · '),
                'profile_id' => $a->profile_id,
                'profile_name' => $a->profile->display_name,
                'account_type' => $a->account_type,
                'account_id' => $a->id,
                'label' => $a->label,
            ]);

        // Their own phone (primary), when not saved as a number yet.
        if (! in_array('bill', $kinds, true)) {
            $own = Profile::ofType('customer')->whereNotNull('phone')
                ->where(function ($q) use ($digits, $words) {
                    if (strlen($digits) >= 3) {
                        $q->orWhere(fn ($q) => static::byPhone($q, $digits, true));
                    }
                    if ($words !== '') {
                        $q->orWhere('display_name', 'like', "%{$words}%");
                    }
                })->limit(10)->get(['id', 'display_name', 'phone']);
            foreach ($own as $p) {
                $number = CustomerAccount::digits($p->phone);
                if (strlen($number) >= 10 && ! $accounts->contains(fn ($r) => $r['profile_id'] === $p->id && substr($r['number'], -10) === substr($number, -10))) {
                    $accounts->push(['key' => 'p' . $p->id, 'number' => $number, 'title' => 'Own number', 'sub' => $p->display_name,
                        'profile_id' => $p->id, 'profile_name' => $p->display_name, 'account_type' => null, 'account_id' => null, 'label' => null]);
                }
            }
        }

        // Used before but saved under no one: past transactions by number or the name typed then.
        $categories = in_array('bill', $kinds, true) ? ['bill_payment'] : array_values(array_diff(array_keys(Product::CATEGORIES), ['bill_payment']));
        $seen = $accounts->pluck('number')->map(fn ($n) => substr($n, -10))->all();
        $past = Transaction::query()
            ->whereNotNull('customer_number')->whereNull('profile_id')
            ->whereIn('product_id', Product::whereIn('category', $categories)->select('id'))
            ->where(function ($q) use ($digits, $words) {
                if (strlen($digits) >= 3) {
                    $q->orWhere('customer_number', 'like', "%{$digits}%");
                }
                if ($words !== '') {
                    $q->orWhere('customer_name', 'like', "%{$words}%")->orWhere('note', 'like', "%{$words}%");
                }
            })
            ->with('product:id,name')->latest('id')->limit(80)->get(['id', 'customer_number', 'customer_name', 'product_id', 'amount', 'account_type', 'created_at']);
        $byNumber = $past->groupBy('customer_number');
        $savedElsewhere = $byNumber->isEmpty() ? collect() : CustomerAccount::with(['profile:id,display_name', 'wallet:id,name', 'product:id,name'])
            ->whereIn('kind', $kinds)->whereIn('number', $byNumber->keys()->map(fn ($n) => CustomerAccount::digits((string) $n)))
            ->whereHas('profile')->get()->groupBy('number');
        $uses = $byNumber->isEmpty() ? collect() : Transaction::whereIn('customer_number', $byNumber->keys())->whereNull('profile_id')
            ->groupBy('customer_number')->selectRaw('customer_number, COUNT(*) as n')->pluck('n', 'customer_number');
        foreach ($byNumber as $number => $txs) {
            $number = (string) $number;
            if (in_array(substr(CustomerAccount::digits($number), -10), $seen, true)) {
                continue;
            }
            foreach ($savedElsewhere->get(CustomerAccount::digits($number), collect()) as $a) {
                $accounts->push(['key' => 'a' . $a->id, 'number' => $a->number, 'title' => $a->label ?: $a->title(),
                    'sub' => collect([$a->relation !== 'self' ? $a->relationLabel() . ($a->holder_name ? " {$a->holder_name}" : '') : null, $a->profile->display_name])->filter()->implode(' · '),
                    'profile_id' => $a->profile_id, 'profile_name' => $a->profile->display_name, 'account_type' => $a->account_type, 'account_id' => $a->id, 'label' => $a->label]);
            }
            if ($savedElsewhere->has(CustomerAccount::digits($number))) {
                continue;
            }
            $last = $txs->first();
            $name = $txs->pluck('customer_name')->filter()->first();
            $accounts->push([
                'key' => 't' . $last->id,
                'number' => $number,
                'title' => 'Used before · ' . ($uses[$number] ?? $txs->count()) . '×',
                'sub' => collect([$name, $last->product?->name, '৳' . number_format((float) $last->amount, 2) . ' ' . local_time($last->created_at)?->format('d M')])->filter()->implode(' · '),
                'profile_id' => null,
                'profile_name' => $name,
                'account_type' => $last->account_type,
                'account_id' => null,
                'label' => null,
                'unsaved' => true,
            ]);
        }

        $accounts = $accounts->unique(fn ($r) => ($r['profile_id'] ?? '-') . ':' . $r['number']);

        // Saved ones first; unsaved ones keep a few places of their own.
        return $accounts->reject(fn ($r) => $r['unsaved'] ?? false)->take($limit)
            ->concat($accounts->filter(fn ($r) => $r['unsaved'] ?? false)->take(4))->values();
    }

    /**
     * Numbers this service was used for lately (nothing typed yet), with
     * their nickname / customer when saved.
     *
     * @return Collection<int, array{number: string, title: ?string, profile_id: ?int, profile_name: ?string, amount: float}>
     */
    public function recent(Product $product, int $limit = 6): Collection
    {
        $rows = Transaction::where('product_id', $product->id)->whereNotNull('customer_number')
            ->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED])
            ->with('profile:id,display_name')->latest('id')->limit(60)->get(['id', 'customer_number', 'profile_id', 'amount', 'customer_name'])
            ->unique('customer_number')->take($limit);
        $labels = CustomerAccount::whereIn('number', $rows->pluck('customer_number')->map(fn ($n) => CustomerAccount::digits($n)))
            ->whereIn('kind', static::kindsFor($product))->get(['number', 'label', 'holder_name', 'relation'])->keyBy('number');

        return $rows->map(function (Transaction $t) use ($labels) {
            $acc = $labels->get(CustomerAccount::digits($t->customer_number));

            return [
                'number' => $t->customer_number,
                'title' => $acc?->label ?: ($acc && $acc->relation !== 'self' ? $acc->relationLabel() . ($acc->holder_name ? " {$acc->holder_name}" : '') : null),
                'profile_id' => $t->profile_id,
                'profile_name' => $t->profile?->display_name ?? $t->customer_name,
                'amount' => (float) $t->amount,
            ];
        })->values();
    }

    /** Amounts this number was sent lately on this service (newest first). */
    public function lastAmounts(Product $product, string $number, int $limit = 4): array
    {
        return Transaction::where('product_id', $product->id)->where('customer_number', $number)
            ->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED])
            ->latest('id')->limit(20)->pluck('amount')->map(fn ($a) => (float) $a)->unique()->take($limit)->values()->all();
    }

    /** Same number, service and amount just now: maybe it is being sent twice. */
    public function recentSame(Product $product, string $number, float $amount, int $minutes = 15): ?Transaction
    {
        return Transaction::where('product_id', $product->id)->where('customer_number', $number)->where('amount', $amount)
            ->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED])
            ->where('created_at', '>=', now()->subMinutes($minutes))->latest('id')->first();
    }

    /**
     * Save a number under a customer with a nickname ("1st meter",
     * "Rasel er bKash"). Already saved: the nickname / relation are updated.
     */
    public function remember(Profile $profile, ?Product $product, ?int $walletId, string $number, ?string $type, string $relation = 'self', ?string $label = null, ?string $holder = null): CustomerAccount
    {
        $kind = CustomerAccount::kindFor($product);
        $digits = CustomerAccount::digits($number);
        $account = CustomerAccount::firstOrNew(['profile_id' => $profile->id, 'kind' => $kind, 'number' => $digits]
            + ($kind === 'wallet' ? ['service_id' => $walletId] : []));
        $account->fill(array_filter([
            'service_id' => $kind === 'wallet' ? $walletId : null,
            'product_id' => $kind === 'bill' ? $product?->id : null,
            'account_type' => $type ?: null,
            // Already saved (mother's number …): its relation stays.
            'relation' => $account->exists ? null : (array_key_exists($relation, CustomerAccount::RELATIONS) ? $relation : 'other'),
            'label' => filled($label) ? mb_substr(trim($label), 0, 100) : null,
            'holder_name' => filled($holder) ? mb_substr(trim($holder), 0, 100) : null,
        ], fn ($v) => $v !== null));
        $account->save();

        return $account;
    }

    // ── Their numbers ───────────────────────────────────────────────────

    /** Remember the number this finished transaction used, under its customer. */
    public function learn(Transaction $tx): ?CustomerAccount
    {
        if (! $tx->profile_id || ! filled($tx->customer_number)) {
            return null;
        }
        $digits = CustomerAccount::digits($tx->customer_number);
        if (strlen($digits) < 4) {
            return null;
        }
        $product = $tx->product;
        $kind = $tx->kind === Transaction::KIND_CASH_OUT ? 'wallet' : CustomerAccount::kindFor($product);

        $key = ['profile_id' => $tx->profile_id, 'kind' => $kind, 'number' => $digits]
            + match ($kind) {
                'wallet' => ['service_id' => $tx->service_id],
                default => [],   // a meter number is the meter, whichever service paid it (DPDC via bKash / direct)
            };

        $account = CustomerAccount::firstOrNew($key);
        if (! $account->exists) {
            $account->fill([
                'service_id' => $kind === 'wallet' ? $tx->service_id : null,
                'product_id' => $kind === 'bill' ? $tx->product_id : null,
                'relation' => $this->ownNumber($tx->profile, $digits) ? 'self' : 'other',
            ]);
        }
        $type = $tx->kind === Transaction::KIND_CASH_OUT
            ? ($tx->account?->account_kind === 'agent' ? 'personal' : $account->account_type)
            : $tx->account_type;
        $account->account_type = $type ?: $account->account_type;
        if ($kind === 'bill' && $tx->product_id) {
            $account->product_id = $tx->product_id;
        }
        $account->use_count = (int) $account->use_count + 1;
        $account->last_used_at = now();
        $account->save();

        return $account;
    }

    public function ownNumber(?Profile $profile, string $digits): bool
    {
        if (! $profile || strlen($digits) < 10) {
            return false;
        }
        $tail = substr($digits, -10);

        return collect([$profile->phone, $profile->alt_phone])
            ->filter()->contains(fn ($p) => substr(preg_replace('/\D+/', '', $p), -10) === $tail);
    }

    // ── Khata ───────────────────────────────────────────────────────────

    /** + they owe us (pabo) · − we owe them / advance (debo). */
    public function balance(Profile|int $profile): float
    {
        return round((float) CustomerEntry::where('profile_id', is_int($profile) ? $profile : $profile->id)->sum('amount'), 2);
    }

    /** @param  int[]  $ids  @return array<int, float> */
    public function balances(array $ids): array
    {
        return CustomerEntry::whereIn('profile_id', $ids)->groupBy('profile_id')
            ->selectRaw('profile_id, SUM(amount) as total')->pluck('total', 'profile_id')
            ->map(fn ($v) => round((float) $v, 2))->all();
    }

    /**
     * Make the khata agree with the transaction: a due one of a customer
     * owes its bill; paid / failed / cancelled / moved to someone else owes
     * nothing. Writes only the difference, so it is safe to call any time.
     */
    /** How "due paid" lines were paid (Take payment sets it; the counter is cash). */
    protected static string $payMethod = 'cash';   // static: the transaction's saved hook syncs through its own instance

    public function sync(Transaction $tx): void
    {
        $want = [];
        if ($tx->profile_id && $tx->payment_status === Transaction::PAY_DUE
            && ! in_array($tx->status, [Transaction::FAILED, Transaction::CANCELLED], true)) {
            $want[$tx->profile_id] = round($tx->billAmount(), 2);
        }

        $have = CustomerEntry::where('transaction_id', $tx->id)->whereIn('type', ['due', 'paid', 'reversal'])
            ->groupBy('profile_id')->selectRaw('profile_id, SUM(amount) as total')->pluck('total', 'profile_id')
            ->map(fn ($v) => round((float) $v, 2))->all();

        foreach (array_unique(array_merge(array_keys($want), array_keys($have))) as $profileId) {
            $diff = round(($want[$profileId] ?? 0) - ($have[$profileId] ?? 0), 2);
            if (abs($diff) < 0.01) {
                continue;
            }
            $type = $diff > 0 ? 'due' : ($tx->payment_status === Transaction::PAY_PAID ? 'paid' : 'reversal');
            CustomerEntry::create([
                'profile_id' => $profileId,
                'transaction_id' => $tx->id,
                'type' => $type,
                'amount' => $diff,
                'method' => $type === 'paid' ? static::$payMethod : null,   // paid at the counter: cash, unless Take payment says
                'note' => mb_substr(match ($type) {
                    'due' => 'Due · ' . $tx->title() . ' ' . ($tx->customer_number ?? ''),
                    'paid' => 'Paid · ' . $tx->reference,
                    default => 'Reversed · ' . $tx->reference . ' (' . Transaction::statusLabel($tx->status) . ($tx->profile_id != $profileId ? ', other customer' : '') . ')',
                }, 0, 250),
                'user_id' => auth()->id(),
            ]);
        }
    }

    /**
     * The customer pays a lump sum. It pays their dues oldest first (each
     * becomes Paid); what is left stays in the khata as their payment
     * (advance, if they owed nothing more).
     *
     * @return array{paid: Collection<int, Transaction>, left: float}
     */
    public function takePayment(Profile $profile, float $amount, string $method, ?string $note, User $by, ?string $pin): array
    {
        $this->pin->verify($by, $pin);
        \App\Services\Shops\Shops::mustPick();
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new TransactionException('Enter the amount the customer paid.');
        }
        $method = array_key_exists($method, CustomerEntry::METHODS) ? $method : 'cash';

        return DB::transaction(function () use ($profile, $amount, $method, $note, $by) {
            $dues = Transaction::where('profile_id', $profile->id)->where('payment_status', Transaction::PAY_DUE)
                ->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED])
                ->orderBy('id')->lockForUpdate()->get();
            $dues->each(fn (Transaction $t) => $this->sync($t));   // a due must be in the khata before credit is counted

            // Money already given before (advance) counts too.
            $credit = max(0.0, round($dues->sum(fn ($t) => $t->billAmount()) - $this->balance($profile), 2));
            $available = $amount + $credit;

            $paid = collect();
            static::$payMethod = $method;
            try {
                foreach ($dues as $tx) {
                    $bill = round($tx->billAmount(), 2);
                    if ($bill > $available + 0.001) {
                        break;   // oldest first: a later smaller one waits its turn
                    }
                    $available = round($available - $bill, 2);
                    $tx->update(['payment_status' => Transaction::PAY_PAID]);   // khata: "paid" entry (sync)
                    \App\Models\TransactionEvent::create([
                        'transaction_id' => $tx->id, 'from_status' => $tx->status, 'to_status' => $tx->status,
                        'note' => 'Due paid (customer payment ৳' . number_format($amount, 2) . ')', 'user_id' => $by->id, 'created_at' => now(),
                    ]);
                    $paid->push($tx);
                }
            } finally {
                static::$payMethod = 'cash';
            }

            // The rest of the change in the khata: −amount in total.
            $rest = round(-$amount + $paid->sum(fn ($t) => round($t->billAmount(), 2)), 2);
            if (abs($rest) >= 0.01) {
                CustomerEntry::create([
                    'profile_id' => $profile->id,
                    'type' => $rest < 0 ? 'payment' : 'adjust',
                    'amount' => $rest,
                    'method' => $method,
                    'note' => mb_substr($rest < 0
                        ? 'Payment ৳' . number_format($amount, 2) . ($paid->isNotEmpty() ? ' · ' . $paid->count() . ' due(s) paid' : '') . (filled($note) ? " · {$note}" : '')
                        : 'Advance used for dues' . (filled($note) ? " · {$note}" : ''), 0, 250),
                    'user_id' => $by->id,
                ]);
            }

            return ['paid' => $paid, 'left' => max(0.0, $available)];
        });
    }

    /** Staff entry: deposit (they leave money with us), given (we gave them money), adjust. */
    public function addEntry(Profile $profile, string $type, float $amount, ?string $method, ?string $note, User $by, ?string $pin): CustomerEntry
    {
        $this->pin->verify($by, $pin);
        \App\Services\Shops\Shops::mustPick();
        if (! array_key_exists($type, CustomerEntry::MANUAL)) {
            throw new TransactionException('Choose what it is.');
        }
        $amount = round($amount, 2);
        $sign = CustomerEntry::MANUAL[$type];
        if ($sign !== 0 && $amount <= 0) {
            throw new TransactionException('Enter the amount.');
        }
        if ($sign === 0 && abs($amount) < 0.01) {
            throw new TransactionException('Enter + (they owe more) or − (they owe less).');
        }
        if ($type === 'adjust' && ! filled($note)) {
            throw new TransactionException('Write why (adjustment).');
        }
        if ($type === 'payment') {
            throw new TransactionException('Use Take payment.');
        }

        return CustomerEntry::create([
            'profile_id' => $profile->id,
            'type' => $type,
            'amount' => $sign === 0 ? $amount : $sign * $amount,
            'method' => $method && array_key_exists($method, CustomerEntry::METHODS) ? $method : null,
            'note' => filled($note) ? mb_substr(trim($note), 0, 250) : null,
            'user_id' => $by->id,
        ]);
    }
}
