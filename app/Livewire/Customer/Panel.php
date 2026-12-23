<?php

namespace App\Livewire\Customer;

use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Services\Transactions\TransactionException;
use App\Services\Transactions\TransactionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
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
            ], auth()->user(), 'customer');
        } catch (TransactionException $e) {
            $this->addError('submit', $e->getMessage());

            return;
        }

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

        return view('livewire.customer.panel', [
            'tiles' => $tiles,
            'chosen' => $tiles->firstWhere('id', $this->actionId),
            // Today's last few only — this screen is shared.
            'mine' => Transaction::with(['product', 'wallet'])->where('created_by', auth()->id())
                ->where('created_at', '>=', local_today())->latest('id')->limit(10)->get(),
        ])->layout('layouts.customer');
    }
}
