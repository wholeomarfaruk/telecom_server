<?php

namespace App\Livewire\Customer;

use App\Models\CustomerAccount;
use App\Models\Product;
use App\Models\Profile;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Customers\CustomerBook;
use App\Services\Customers\FaceBook;
use App\Services\Transactions\TransactionException;
use App\Services\Transactions\TransactionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Customer panel (site root "/") — a kiosk: the shop keeps a tablet logged in
 * (by an admin, with one shared customer account) and walk-in customers tap a
 * service, fill number + amount on the same page and submit. The request shows
 * up live on the POS as "New".
 *
 * Because many people use one screen: numbers in the recent list are masked
 * and only today's last few show, an idle form clears itself, and logging out
 * needs the account's password.
 */
class Panel extends Component
{
    /** 1 service → 2 number → 3 amount → 4 contact (only if the service asks) → 5 confirm */
    public const SERVICE = 1, NUMBER = 2, AMOUNT = 3, CONTACT = 4, CONFIRM = 5;

    public int $step = 1;
    public ?int $actionId = null;
    public string $number = '';
    public string $contactNumber = '';
    public string $accountType = '';
    public string $amount = '';

    // Logout (staff only: needs the account password)
    public bool $logoutModal = false;
    public string $logoutPassword = '';

    /** Goes up on every Next / Submit tap: a mistake pops up again even when it is the same one. */
    public int $tries = 0;

    /**
     * The customer the camera knows (FaceBook): only so their numbers come up.
     * Set here, never by the page. The face seen now (code + small photo) goes
     * with the request, for staff to link when nobody knows it yet.
     */
    #[Locked]
    public ?int $faceProfileId = null;

    #[Locked]
    public ?float $faceScore = null;

    #[Locked]
    public ?int $faceId = null;

    #[Locked]
    public ?string $faceCode = null;

    #[Locked]
    public ?string $facePhoto = null;

    public function mount(): void
    {
        abort_unless(auth()->user()->can('transaction.create'), 403);
    }

    protected function product(): ?\App\Models\Product
    {
        return $this->tiles()->firstWhere('id', $this->actionId)?->product;
    }

    public function choose(int $actionId): void
    {
        $tile = $this->tiles()->firstWhere('id', $actionId);
        $this->actionId = $tile?->id;
        // Always one selected: the service's default, else the first offered.
        $options = $tile?->product?->customerTypeOptions() ?? [];
        $default = (string) $tile?->product?->defaultAccountType();
        $this->accountType = isset($options[$default]) ? $default : (string) (array_key_first($options) ?? '');
        $this->reset(['number', 'contactNumber', 'amount']);
        $this->resetValidation();
        $this->step = $this->actionId ? self::NUMBER : self::SERVICE;
    }

    // ── Face (quick requests) ───────────────────────────────────────────

    /** The camera sees a new face: whose is it? Nothing changes for the customer when nobody knows it. */
    public function faceSeen(mixed $embedding, ?string $photo = null): void
    {
        if (! FaceBook::enabled() || $this->step > self::NUMBER || ! ($code = FaceBook::code($embedding))) {
            return;
        }
        $book = app(FaceBook::class);
        $match = $book->match($code);
        // The same customer in a poorer frame (light, angle) is still them: only somebody else
        // (known, or clearly not this customer) takes their name and numbers away.
        if (! $match && $this->faceProfileId && $book->scoreFor($code, $this->faceProfileId) >= FaceBook::threshold() - 0.15) {
            return;
        }
        $book->discardTemp($this->facePhoto);
        $this->faceCode = $code;
        $this->facePhoto = $book->storeTemp($photo);
        $this->faceProfileId = $match['profile_id'] ?? null;
        $this->faceScore = $match['score'] ?? null;
        $this->faceId = $match['face_id'] ?? null;
    }

    /** Nobody at the tablet for a while (on the first screen): forget the face. */
    public function faceGone(): void
    {
        if ($this->step === self::SERVICE) {
            $this->forgetFace();
        }
    }

    protected function forgetFace(bool $keepPhoto = false): void
    {
        if (! $keepPhoto) {
            app(FaceBook::class)->discardTemp($this->facePhoto);
        }
        $this->reset(['faceProfileId', 'faceScore', 'faceId', 'faceCode', 'facePhoto']);
        $this->dispatch('face-reset');
    }

    /**
     * The known customer's numbers that fit this service: the ones used with
     * it lately first, then their other numbers. With the amount they always
     * send it, when one comes up again and again.
     *
     * @return list<array{number: string, shown: string, label: ?string, amount: ?float}>
     */
    public function quickNumbers(): array
    {
        $product = $this->product();
        if (! $product || ! $this->faceProfileId) {
            return [];
        }
        $used = Transaction::where('profile_id', $this->faceProfileId)->where('product_id', $product->id)
            ->whereNotNull('customer_number')->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED])
            ->latest('id')->limit(40)->get(['customer_number', 'amount'])
            ->map(fn ($t) => ['number' => CustomerAccount::digits($t->customer_number), 'amount' => (float) $t->amount]);
        $accounts = CustomerAccount::where('profile_id', $this->faceProfileId)->whereIn('kind', CustomerBook::kindsFor($product))
            ->orderByDesc('last_used_at')->orderByDesc('use_count')->get(['number', 'label', 'relation', 'holder_name']);

        return $used->pluck('number')->concat($accounts->pluck('number'))
            ->map(fn ($n) => TransactionService::numberFor($product, (string) $n))->filter()->unique()->take(8)
            ->map(function (string $number) use ($used, $accounts) {
                $acc = $accounts->firstWhere('number', $number);
                // The amount they send this number again and again (twice or more in the last ten).
                $regular = $used->where('number', $number)->take(10)->countBy(fn ($u) => (string) $u['amount'])
                    ->filter(fn ($c) => $c >= 2)->sortDesc()->keys()->first();

                return [
                    'number' => $number,
                    'shown' => static::mask($number),
                    'label' => $acc?->label ?: ($acc && $acc->relation && $acc->relation !== 'self' ? $acc->relationLabel() : null),
                    'amount' => $regular !== null ? (float) $regular : null,
                ];
            })->values()->all();
    }

    /** A number chip: the number (→ amount), or the number with its usual amount (→ check and send). */
    public function pickNumber(int $index, bool $withAmount = false): void
    {
        $pick = $this->quickNumbers()[$index] ?? null;
        if (! $pick || $this->step !== self::NUMBER) {
            return;
        }
        $this->number = $pick['number'];
        $type = CustomerAccount::where('profile_id', $this->faceProfileId)->where('number', $pick['number'])
            ->whereNotNull('account_type')->orderByDesc('last_used_at')->value('account_type');
        if ($type && isset(($this->product()?->customerTypeOptions() ?? [])[$type])) {
            $this->accountType = $type;
        }
        $this->toAmount();
        if ($withAmount && $pick['amount'] && $this->step === self::AMOUNT) {
            $this->amount = Product::amountText($pick['amount']);
            $this->toConfirm();
        }
    }

    // ── Staff save a customer's face on this tablet (asked from the customer's page) ──

    public function enrollFace(string $token, mixed $embeddings, ?string $photo = null): void
    {
        $ask = FaceBook::tabletAsk((int) auth()->id());
        if (! $ask || ! hash_equals($ask['token'], $token) || ! is_array($embeddings) || ! ($profile = Profile::find($ask['profile_id']))) {
            return;
        }
        $book = app(FaceBook::class);
        $tmp = $book->storeTemp($photo);
        $codes = collect($embeddings)->take(5)->map(fn ($e) => FaceBook::code($e))->filter()->values();
        $by = User::find($ask['by']);
        foreach ($codes as $i => $code) {
            $book->addCode($profile, $code, 'tablet', $i === 0 ? $tmp : null, $by);
        }
        if ($codes->isEmpty() || ! $tmp) {
            $book->discardTemp($tmp);
        }
        FaceBook::cancelAsk((int) auth()->id());
        session()->flash('sent', 'চেহারা সেভ হয়েছে ✓');
    }

    public function skipAsk(string $token): void
    {
        $ask = FaceBook::tabletAsk((int) auth()->id());
        if ($ask && hash_equals($ask['token'], $token)) {
            FaceBook::cancelAsk((int) auth()->id());
        }
    }

    /** Number step → amount. Length comes from the service (DPDC 10, mobile 11, Rocket 12). */
    public function toAmount(): void
    {
        $this->tries++;
        $product = $this->product();
        if (! $product) {
            $this->clear();

            return;
        }

        $clean = TransactionService::numberFor($product, $this->number);
        if ($clean === null) {
            $this->addError('number', $product->number_length
                ? "{$product->number_length} সংখ্যার {$product->numberLabel()} লিখুন।"
                : 'সঠিক নাম্বার লিখুন।');

            return;
        }

        $this->resetValidation();
        $this->number = $clean;
        $this->step = self::AMOUNT;
    }

    public function afterContact(): void
    {
        $this->tries++;
        $product = $this->product();
        $raw = trim($this->contactNumber);

        if ($raw === '' && $product?->contactRequired()) {
            $this->addError('contactNumber', "{$product->contactLabel()} লিখুন।");

            return;
        }
        if ($raw !== '' && ($clean = TransactionService::contactFor($product, $raw)) === null) {
            $this->addError('contactNumber', "{$product->contactDigits()} সংখ্যার {$product->contactLabel()} লিখুন।");

            return;
        }

        $this->resetValidation();
        $this->contactNumber = $clean ?? '';
        $this->step = self::CONFIRM;
    }

    public function toConfirm(): void
    {
        $this->tries++;
        $this->validate(['amount' => 'required|numeric|min:1'], ['amount.required' => 'টাকার পরিমাণ লিখুন।', 'amount.numeric' => 'টাকার পরিমাণ লিখুন।', 'amount.min' => 'টাকার পরিমাণ লিখুন।']);
        $this->step = $this->product()?->asksContact() ? self::CONTACT : self::CONFIRM;
        if ($this->step === self::CONTACT && $this->contactNumber === '' && $this->faceProfileId
            && ($phone = Profile::whereKey($this->faceProfileId)->value('phone'))) {
            $this->contactNumber = (string) TransactionService::contactFor($this->product(), (string) $phone);
        }
    }

    public function back(): void
    {
        $this->resetValidation();
        $this->step = match ($this->step) {
            self::CONFIRM => $this->product()?->asksContact() ? self::CONTACT : self::AMOUNT,
            default => max(self::SERVICE, $this->step - 1),
        };
        if ($this->step === self::SERVICE) {
            $this->actionId = null;
        }
    }

    /** Start over (✕, or the tablet left idle). */
    public function clear(): void
    {
        $this->resetValidation();
        $this->reset(['step', 'actionId', 'number', 'contactNumber', 'accountType', 'amount']);
        $this->forgetFace();
    }

    public function submit(TransactionService $transactions): void
    {
        $this->tries++;
        $this->validate([
            'actionId' => 'required|integer',
            'number' => 'required|string|max:25',
            'amount' => 'required|numeric|min:1',
        ], ['actionId.required' => 'সার্ভিস বেছে নিন।'], ['number' => 'number', 'amount' => 'amount']);

        try {
            $tx = $transactions->createRequest([
                'service_action_id' => (int) $this->actionId,
                'number' => $this->number,
                'contact_number' => $this->contactNumber,
                'amount' => $this->amount,
                'account_type' => $this->accountType ?: null,
            ] + ($this->faceProfileId && Profile::whereKey($this->faceProfileId)->exists() ? ['profile_id' => $this->faceProfileId] : []), auth()->user(), 'customer');
        } catch (TransactionException $e) {
            $this->addError('submit', $e->getMessage());

            return;
        }

        if ($this->faceProfileId) {
            $tx->update(['face_score' => $this->faceScore]);
        }
        if ($this->faceCode) {
            try {
                $match = $this->faceProfileId ? ['profile_id' => $this->faceProfileId, 'score' => (float) $this->faceScore, 'face_id' => (int) $this->faceId] : null;
                app(FaceBook::class)->seen($tx, $this->faceCode, $this->facePhoto, $match, auth()->user());
            } catch (\Throwable $e) {
                report($e);   // the request is sent; a face problem never stops it
            }
        }
        $this->forgetFace(keepPhoto: true);

        $this->reset(['step', 'actionId', 'number', 'contactNumber', 'accountType', 'amount']);
        session()->flash('sent', "Request {$tx->reference} sent — ৳" . number_format((float) $tx->amount, 2) . ' to ' . static::mask($tx->customer_number));
    }

    public function logout(): mixed
    {
        $this->validate(['logoutPassword' => 'required|string'], [], ['logoutPassword' => 'password']);

        if (! Hash::check($this->logoutPassword, (string) auth()->user()->password)) {
            $this->reset('logoutPassword');
            $this->addError('logoutPassword', 'পাসওয়ার্ড ভুল।');

            return null;
        }

        Auth::guard('web')->logout();
        session()->invalidate();
        session()->regenerateToken();

        return $this->redirectRoute('login');
    }

    /** 01811222333 → 018••••2333 — other customers use the same screen. */
    public static function mask(?string $number): string
    {
        $n = (string) $number;

        return strlen($n) > 7 ? substr($n, 0, 3) . '••••' . substr($n, -4) : $n;
    }

    protected function tiles()
    {
        return ServiceAction::tiles('customer');
    }

    public function render(): mixed
    {
        $tiles = $this->tiles();
        $faceName = $this->faceProfileId ? Profile::whereKey($this->faceProfileId)->value('display_name') : null;
        if ($faceName && $this->step === self::SERVICE) {
            // The services they use most come first.
            $used = Transaction::where('profile_id', $this->faceProfileId)->where('created_at', '>=', now()->subDays(120))
                ->whereNotNull('service_action_id')->selectRaw('service_action_id, count(*) as n')->groupBy('service_action_id')
                ->pluck('n', 'service_action_id');
            $tiles = $tiles->sortByDesc(fn ($t) => (int) ($used[$t->id] ?? 0))->values();
        }

        return view('livewire.customer.panel', [
            'tiles' => $tiles,
            'faceOn' => FaceBook::enabled(),
            'faceName' => $faceName,
            'quick' => $this->step === self::NUMBER ? $this->quickNumbers() : [],
            'ask' => $this->step === self::SERVICE ? FaceBook::tabletAsk((int) auth()->id()) : null,
            'chosen' => $tiles->firstWhere('id', $this->actionId),
            // Today's last few only — this screen is shared.
            'mine' => Transaction::with(['product', 'wallet'])->where('created_by', auth()->id())
                ->where('created_at', '>=', local_today())->latest('id')->limit(10)->get(),
        ])->layout('layouts.customer');
    }
}
