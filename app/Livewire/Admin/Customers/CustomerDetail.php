<?php

namespace App\Livewire\Admin\Customers;

use App\Models\CustomerAccount;
use App\Models\CustomerFace;
use App\Models\CustomerEntry;
use App\Models\Product;
use App\Models\Profile;
use App\Models\Service;
use App\Models\Transaction;
use App\Services\Customers\CustomerBook;
use App\Services\Customers\FaceBook;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionException;
use App\Services\Transactions\TransactionService;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * One customer: their numbers (own SIM, mother's number they recharge,
 * bKash / Nagad, DPDC meter …), their khata (baki / advance, payments) and
 * every transaction.
 */
class CustomerDetail extends Component
{
    use WithPagination;

    public Profile $profile;

    #[Url(except: 'khata')] public string $tab = 'khata';   // khata | transactions

    // Number / wallet / meter form
    public bool $accModal = false;
    public ?int $accId = null;
    public string $accKind = 'mobile';
    public string $accNumber = '';
    public string $accServiceId = '';
    public string $accProductId = '';
    public string $accType = '';
    public string $accRelation = 'self';
    public string $accHolder = '';
    public string $accLabel = '';

    // Take payment / khata entry
    public bool $payModal = false;
    public string $payAmount = '';
    public string $payMethod = 'cash';
    public string $payNote = '';
    public string $payPin = '';

    public bool $entryModal = false;
    public string $entryType = 'deposit';
    public string $entryAmount = '';
    public string $entryMethod = 'cash';
    public string $entryNote = '';
    public string $entryPin = '';

    // Face (the customer panel's camera knows them: quick requests)
    public bool $faceModal = false;
    public ?int $faceTablet = null;   // asked this tablet to capture; its camera is live here
    public int $faceBefore = 0;       // newest face id before asking it (did it save one?)

    public function mount(Profile $profile): void
    {
        abort_unless(auth()->user()->canAny(['transaction.view', 'profile.view']), 403);
        $this->profile = $profile;
    }

    // ── Face ────────────────────────────────────────────────────────────

    protected function faceEdit(): void
    {
        abort_unless(auth()->user()->canAny(['profile.edit', 'transaction.manage']), 403);
    }

    public function openFace(): void
    {
        $this->faceEdit();
        $this->faceModal = true;
    }

    public function closeFace(): void
    {
        if ($this->faceTablet) {
            FaceBook::cancelAsk($this->faceTablet);
        }
        $this->reset(['faceModal', 'faceTablet']);
    }

    /** Captured with this computer's / phone's camera (the customer in front of it). */
    public function saveFace(mixed $embeddings, ?string $photo = null): void
    {
        $this->faceEdit();
        $book = app(FaceBook::class);
        $codes = collect(is_array($embeddings) ? $embeddings : [])->take(5)->map(fn ($e) => FaceBook::code($e))->filter()->values();
        if ($codes->isEmpty()) {
            $this->dispatch('toast', ['type' => 'warning', 'message' => 'No clear face: try again.']);

            return;
        }
        $tmp = $book->storeTemp($photo);
        foreach ($codes as $i => $code) {
            $book->addCode($this->profile, $code, 'admin', $i === 0 ? $tmp : null, auth()->user());
        }
        $this->reset(['faceModal', 'faceTablet']);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Face saved: the tablet will know ' . $this->profile->display_name]);
    }

    /** The counter tablet's camera, live here (the customer stands in front of it). */
    public function askTablet(int $userId): void
    {
        $this->faceEdit();
        abort_unless(FaceBook::tabletsFor(auth()->user())->contains('id', $userId), 404);
        FaceBook::askTablet($userId, $this->profile, auth()->user());
        $this->faceTablet = $userId;
        $this->faceBefore = (int) CustomerFace::where('profile_id', $this->profile->id)->max('id');
    }

    /** Staff see the customer well on the live view: the tablet reads the face now. */
    public function shootTablet(): void
    {
        $this->faceEdit();
        if ($this->faceTablet) {
            FaceBook::shoot($this->faceTablet);
        }
    }

    /** Polled while the tablet is asked: done when its ask is gone. */
    public function checkTablet(): void
    {
        if ($this->faceTablet && ! FaceBook::tabletAsk($this->faceTablet)) {
            $this->faceTablet = null;
            $this->faceModal = false;
            $now = (int) CustomerFace::where('profile_id', $this->profile->id)->max('id');
            $this->dispatch('toast', $now > $this->faceBefore
                ? ['type' => 'success', 'message' => 'Face saved: the tablet will know ' . $this->profile->display_name]
                : ['type' => 'warning', 'message' => 'The tablet closed it (cancelled or 3 minutes passed). Nothing saved.']);
        }
    }

    public function forgetFaces(): void
    {
        $this->faceEdit();
        $n = app(FaceBook::class)->forget($this->profile);
        $this->dispatch('toast', ['type' => 'success', 'message' => "Face removed ({$n})"]);
    }

    public function updatingTab(): void
    {
        $this->resetPage('k');
        $this->resetPage('t');
    }

    protected function manage(): void
    {
        abort_unless(auth()->user()->can('transaction.manage'), 403);
    }

    protected function editAccounts(): void
    {
        abort_unless(auth()->user()->canAny(['profile.edit', 'transaction.manage']), 403);
    }

    // ── Numbers ─────────────────────────────────────────────────────────

    public function openAccount(?int $id = null): void
    {
        $this->editAccounts();
        $this->resetValidation();
        $this->reset(['accId', 'accKind', 'accNumber', 'accServiceId', 'accProductId', 'accType', 'accRelation', 'accHolder', 'accLabel']);
        if ($id) {
            $a = $this->profile->customerAccounts()->findOrFail($id);
            $this->accId = $a->id;
            $this->accKind = $a->kind;
            $this->accNumber = $a->number;
            $this->accServiceId = (string) $a->service_id;
            $this->accProductId = (string) $a->product_id;
            $this->accType = (string) $a->account_type;
            $this->accRelation = $a->relation;
            $this->accHolder = (string) $a->holder_name;
            $this->accLabel = (string) $a->label;
        }
        $this->accModal = true;
    }

    public function saveAccount(): void
    {
        $this->editAccounts();
        $this->resetValidation();
        $this->validate([
            'accKind' => 'required|in:' . implode(',', array_keys(CustomerAccount::KINDS)),
            'accRelation' => 'required|in:' . implode(',', array_keys(CustomerAccount::RELATIONS)),
            'accNumber' => 'required|string|max:30',
            'accHolder' => 'nullable|string|max:100',
            'accLabel' => 'nullable|string|max:100',
        ], [], ['accNumber' => 'number', 'accHolder' => 'name', 'accLabel' => 'note']);

        if ($this->accKind === 'bill') {
            $number = preg_replace('/\D+/', '', $this->accNumber);
            if (strlen($number) < 4) {
                $this->addError('accNumber', 'Enter the meter / account number.');

                return;
            }
            if (! Product::whereKey((int) $this->accProductId)->where('category', 'bill_payment')->exists()) {
                $this->addError('accProductId', 'Choose the bill (DPDC, DESCO …).');

                return;
            }
        } else {
            $number = TransactionService::cleanNumber($this->accNumber, true);
            if ($number === null) {
                $this->addError('accNumber', 'Enter a mobile number like 01XXXXXXXXX.');

                return;
            }
            $number = CustomerAccount::digits($number);
        }
        if ($this->accKind === 'wallet' && ! Service::whereKey((int) $this->accServiceId)->where('category', 'mobile_banking')->exists()) {
            $this->addError('accServiceId', 'Choose the wallet (bKash, Nagad …).');

            return;
        }

        $data = [
            'kind' => $this->accKind,
            'number' => $number,
            'service_id' => $this->accKind === 'wallet' ? (int) $this->accServiceId : null,
            'product_id' => $this->accKind === 'bill' ? (int) $this->accProductId : null,
            'account_type' => array_key_exists($this->accType, $this->typeOptions()) ? $this->accType : null,
            'relation' => $this->accRelation,
            'holder_name' => filled($this->accHolder) ? trim($this->accHolder) : null,
            'label' => filled($this->accLabel) ? trim($this->accLabel) : null,
        ];

        $same = $this->profile->customerAccounts()->where('kind', $data['kind'])->where('number', $number)
            ->when($data['kind'] === 'wallet', fn ($q) => $q->where('service_id', $data['service_id']))
            ->when($this->accId, fn ($q) => $q->whereKeyNot($this->accId))->exists();
        if ($same) {
            $this->addError('accNumber', 'Already saved for this customer.');

            return;
        }

        $this->accId
            ? $this->profile->customerAccounts()->findOrFail($this->accId)->update($data)
            : $this->profile->customerAccounts()->create($data);

        $others = CustomerAccount::where('number', $number)->where('profile_id', '!=', $this->profile->id)->with('profile:id,display_name')->get();
        $this->accModal = false;
        $this->dispatch('toast', ['type' => $others->isEmpty() ? 'success' : 'warning', 'message' => $others->isEmpty()
            ? 'Saved'
            : 'Saved · this number is also saved for ' . $others->pluck('profile.display_name')->filter()->unique()->implode(', ') . ' — it won\'t pick a customer by itself, staff choose.']);
    }

    public function deleteAccount(int $id): void
    {
        $this->editAccounts();
        $this->profile->customerAccounts()->findOrFail($id)->delete();
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Number removed (its transactions stay)']);
    }

    /** Their own number becomes the one SMS go to. */
    public function makePrimary(int $id): void
    {
        abort_unless(auth()->user()->can('profile.edit'), 403);
        $a = $this->profile->customerAccounts()->where('kind', '!=', 'bill')->findOrFail($id);
        $old = $this->profile->phone;
        $this->profile->update(['phone' => $a->number, 'alt_phone' => $this->profile->alt_phone ?: $old]);
        $a->update(['relation' => 'self']);
        $this->dispatch('toast', ['type' => 'success', 'message' => "SMS now go to {$a->number}"]);
    }

    /** @return array<string, string> */
    protected function typeOptions(): array
    {
        return match ($this->accKind) {
            'wallet' => ['personal' => 'Personal', 'agent' => 'Agent', 'merchant' => 'Merchant'],
            'mobile' => ['prepaid' => 'Prepaid', 'postpaid' => 'Postpaid'],
            default => ['prepaid' => 'Prepaid', 'postpaid' => 'Postpaid'],
        };
    }

    // ── Khata ───────────────────────────────────────────────────────────

    public function openPay(): void
    {
        $this->manage();
        $this->resetValidation();
        $this->reset(['payAmount', 'payMethod', 'payNote', 'payPin']);
        $owes = app(CustomerBook::class)->balance($this->profile);
        $this->payAmount = $owes > 0 ? Product::amountText($owes) : '';
        $this->payModal = true;
    }

    public function savePay(CustomerBook $book): void
    {
        $this->manage();
        $this->resetValidation();
        try {
            $r = $book->takePayment($this->profile, (float) $this->payAmount, $this->payMethod, $this->payNote, auth()->user(), $this->payPin);
        } catch (TransactionException $e) {
            $this->addError('payPin', $e->getMessage());

            return;
        }
        $this->payModal = false;
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Payment saved'
            . ($r['paid']->isNotEmpty() ? ' · ' . $r['paid']->count() . ' due(s) paid' : '')
            . ($r['left'] >= 0.01 ? ' · ৳' . number_format($r['left'], 2) . ' kept as advance / part payment' : '')]);
    }

    public function openEntry(string $type = 'deposit'): void
    {
        $this->manage();
        $this->resetValidation();
        $this->reset(['entryAmount', 'entryMethod', 'entryNote', 'entryPin']);
        $this->entryType = array_key_exists($type, CustomerEntry::MANUAL) && $type !== 'payment' ? $type : 'deposit';
        $this->entryModal = true;
    }

    public function saveEntry(CustomerBook $book): void
    {
        $this->manage();
        $this->resetValidation();
        try {
            $book->addEntry($this->profile, $this->entryType, (float) $this->entryAmount, $this->entryMethod, $this->entryNote, auth()->user(), $this->entryPin);
        } catch (TransactionException $e) {
            $this->addError('entryPin', $e->getMessage());

            return;
        }
        $this->entryModal = false;
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Saved in the khata']);
    }

    // ── Page ────────────────────────────────────────────────────────────

    protected function khata()
    {
        $entries = $this->profile->customerEntries()->with(['transaction:id,reference,customer_number,product_id', 'transaction.product:id,name', 'user:id,name'])
            ->orderByDesc('id')->paginate(25, pageName: 'k');

        // Running balance after each line (oldest → newest).
        $ids = $entries->getCollection()->pluck('id');
        if ($ids->isNotEmpty()) {
            $running = (float) $this->profile->customerEntries()->where('id', '<', $ids->min())->sum('amount');
            foreach ($entries->getCollection()->sortBy('id') as $e) {
                $running = round($running + (float) $e->amount, 2);
                $e->running = $running;
            }
        }

        return $entries;
    }

    protected function totals(): array
    {
        $tx = Transaction::where('profile_id', $this->profile->id)->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED]);
        $done = (clone $tx)->whereIn('status', [Transaction::SUCCESSFUL, Transaction::SETTLED])
            ->when(\App\Services\Shops\Shops::walletProfitHidden(), fn ($q) => $q->with('shopCommissions'))->get();

        return [
            'count' => $done->count(),
            'out' => (float) $done->where('direction', '-')->sum('amount'),
            'in' => (float) $done->where('direction', '+')->sum('amount'),
            'profit' => round($done->sum(fn (Transaction $t) => $t->shownProfit() ?? 0), 2),
            'dues' => (clone $tx)->where('payment_status', Transaction::PAY_DUE)->orderBy('id')->get(),
        ];
    }

    public function render(): mixed
    {
        $book = app(CustomerBook::class);

        return view('livewire.admin.customers.customer-detail', [
            'balance' => $book->balance($this->profile),
            'cashShop' => \App\Services\Shops\Shops::count() > 1
                ? \App\Models\Shop::whereKey(\App\Services\Shops\Shops::forNew())->value('name') : null,
            'accounts' => $this->profile->customerAccounts()->with(['wallet:id,name', 'product:id,name'])->get()->groupBy('kind'),
            'totals' => $this->totals(),
            'entries' => $this->tab === 'khata' ? $this->khata() : null,
            'transactions' => $this->tab === 'transactions'
                ? Transaction::where('profile_id', $this->profile->id)->with(['product:id,name', 'wallet:id,name'])->orderByDesc('id')->paginate(25, pageName: 't')
                : null,
            'wallets' => Service::where('category', 'mobile_banking')->orderBy('sort_order')->get(['id', 'name']),
            'bills' => Product::where('category', 'bill_payment')->orderBy('sort_order')->get(['id', 'name']),
            'typeOptions' => $this->typeOptions(),
            'hasPin' => app(ActionPin::class)->isSet(auth()->user()),
            'faces' => CustomerFace::where('profile_id', $this->profile->id)->where('status', CustomerFace::APPROVED)
                ->orderByDesc('id')->get(['id', 'photo_path', 'source', 'matches', 'last_matched_at', 'updated_at']),
            'tablets' => $this->faceModal ? FaceBook::tabletsFor(auth()->user()) : collect(),
            'faceOn' => FaceBook::enabled(),
        ])->layout('layouts.admin.admin');
    }
}
