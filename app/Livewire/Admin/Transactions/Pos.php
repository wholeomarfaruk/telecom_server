<?php

namespace App\Livewire\Admin\Transactions;

use App\Models\AgentSimService;
use App\Models\CustomerAccount;
use App\Models\PhoneSms;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Services\Shops\Shops;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionException;
use App\Services\Transactions\TodayStats;
use App\Services\Transactions\TransactionService;
use Illuminate\Support\Facades\Hash;
use Livewire\Attributes\Url;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Admin → POS: requests arrive live (customer panel or added here), staff
 * send them with their action PIN, phones run them; cash outs received by
 * SMS wait here to be settled; due payments are collected here.
 */
class Pos extends Component
{
    public const TABS = ['new', 'active', 'review', 'cashout', 'due', 'done'];

    #[Url(except: 'new')]
    public string $tab = 'new';

    #[Url(except: '')]
    public string $search = '';

    /** Quick view drawer: '' (closed) | cashout | sms | balance | gaps. */
    public string $drawer = '';

    /** Drawer SMS list: all | check | fake | money. */
    public string $smsFilter = 'all';

    /** Plays a sound when this grows. */
    public int $lastNewCount = -1;

    /** Plays a sound / flashes the cash out panel when this grows. */
    public int $lastCashOutCount = -1;

    /** Newest wallet SMS seen, to flash the SMS panel when one arrives. */
    public int $lastSmsId = -1;

    /** Wallet SMS staff must look at: nothing picked them up, or they look fake. */
    public const SMS_ATTENTION = \App\Services\Transactions\SmsTransactions::ATTENTION;

    // Add request
    public bool $addModal = false;
    public int $addStep = 1; // 1 service · 2 number · 3 amount · 4 confirm
    public string $addActionId = '';
    public string $addNumber = '';
    public string $addContact = '';   // only when the service asks (DPDC token SMS …)
    public string $addAmount = '';
    public string $addAccountType = '';
    public string $addCustomerName = '';
    public string $addNote = '';
    public bool $addSendNow = true;
    public string $addPayment = 'paid';
    public string $addPin = '';
    public string $addCharged = '';       // what the customer pays; blank = the service's charge rules
    public ?int $addProfileId = null;     // the customer (picked from a saved number / name, or matched)
    public bool $addSaveNumber = false;   // save this number under the customer, with a nickname
    public string $addSaveLabel = '';     // "1st meter", "Rasel er bKash"
    public string $addSaveRelation = 'self';

    /** An offer picked in "Offers": {check, index, text, price, number, action}. */
    #[Locked]
    public ?array $addOffer = null;

    // PIN-protected action on one transaction
    public bool $actModal = false;
    public ?int $actId = null;
    public string $actType = '';          // send | settle | paid | cancel | resolve | retry
    public string $actPayment = 'paid';
    public string $actStatus = 'successful';
    public string $actNote = '';
    public string $actPin = '';
    public string $actCharged = '';       // send / done: what the customer pays · settle: cash given
    public string $actSaid = '';          // settle: the number the customer said (last 3 digits or more)
    #[Locked]
    public ?int $actMatchedId = null;     // settle: the cash out whose number was said right
    public string $actAccountId = '';     // done by hand: which of our accounts did it
    public string $actOption = '';        // send again: the option to press on the phone's list ('' = ask then)
    public string $actRunOn = '';         // send / send again: which SIM runs it ('' = Auto)
    public string $actTrx = '';           // done by hand: TrxID from the wallet app
    public string $actReference = '';     // send: the wallet's "Reference" (blank = script default, e.g. "1")
    public string $actFee = '';           // send / done / fee: what the wallet takes from us (0 = free offer)

    // Money in by hand (no SMS came: wallet app, SMS lost)
    public bool $miModal = false;
    public string $miAccountId = '';
    public string $miAmount = '';
    public string $miNumber = '';
    public string $miTrx = '';
    public string $miNote = '';
    public string $miPin = '';

    // Balance set by hand (read on *247# / the wallet app)
    public bool $balModal = false;
    public ?int $balAccountId = null;
    public string $balValue = '';
    public string $balPin = '';

    // Customer on send / done / settle / edit (Master profile of type "Customer")
    public ?int $actProfileId = null;
    public string $customerSearch = '';
    public bool $customerAdding = false;
    public string $newCustomerName = '';
    public string $newCustomerPhone = '';

    // Save a request's number (wallet, mobile, meter) under a customer: whose it is, a nickname
    public bool $numModal = false;
    public ?int $numId = null;
    public string $numRelation = 'other';
    public string $numHolder = '';
    public string $numLabel = '';

    // Edit a request before it runs (wrong number, wrong service, chosen SIM …)
    public bool $editModal = false;
    public ?int $editId = null;
    public string $editActionId = '';
    public string $editNumber = '';
    public string $editContact = '';
    public string $editAmount = '';
    public string $editAccountType = '';
    public string $editCustomerName = '';
    public string $editNote = '';
    public string $editAccountId = '';   // '' = best ready SIM
    public string $editPin = '';

    // Details
    public ?int $detailId = null;

    // Action PIN setup
    public bool $pinModal = false;
    public string $pinPassword = '';
    public string $pinNew = '';
    public string $pinConfirm = '';

    public function mount(): void
    {
        abort_unless(auth()->user()->can('transaction.view'), 403);
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'new';
        }
    }

    protected function manage(): void
    {
        abort_unless(auth()->user()->can('transaction.manage'), 403);
    }

    protected function fail(string $field, TransactionException $e): void
    {
        $this->addError($field, $e->getMessage());
    }

    // ── Add request ─────────────────────────────────────────────────────

    public function openAdd(?int $actionId = null): void
    {
        abort_unless(auth()->user()->can('transaction.create'), 403);
        $this->resetValidation();
        $this->reset(['addNumber', 'addContact', 'addAmount', 'addAccountType', 'addCustomerName', 'addNote', 'addPin', 'addCharged',
            'addProfileId', 'addSaveNumber', 'addSaveLabel', 'addSaveRelation', 'addOffer']);
        $this->addActionId = $actionId ? (string) $actionId : '';
        $this->addStep = $actionId ? 2 : 1;
        $this->addSendNow = auth()->user()->can('transaction.manage');
        $this->addPayment = 'paid';
        $this->addModal = true;
        if ($actionId) {
            $this->addPick($actionId);   // tile on the POS screen: straight to the number, default account type set
        }
    }

    /** "Offers" → one picked: the recharge with it filled in, up to the PIN. */
    #[\Livewire\Attributes\On('offer-picked')]
    public function pickOffer(int $check, int $index): void
    {
        $this->manage();
        $row = \App\Models\OfferCheck::visible()->findOrFail($check);
        $offer = $row->offers[$index] ?? null;
        if (! $offer || ! $row->recharge_action_id) {
            return;
        }
        $this->openAdd($row->recharge_action_id);
        $this->addNumber = $row->customer_number;
        // The typed amount is the price only when the operator listed offers for it; as our filter it says nothing.
        $amount = $offer['price'] ?? ($row->askedByAmount() ? $row->amount : null);
        $this->addAmount = $amount !== null ? \App\Models\Product::amountText($amount) : '';
        $this->addOffer = ['check' => $row->id, 'index' => $index, 'text' => $offer['text'], 'price' => $offer['price'],
            'number' => $row->customer_number, 'action' => $row->recharge_action_id];
        $this->matchAddCustomer();
        $this->addStep = $amount !== null ? 4 : 3;   // no price in its text: staff type it
    }

    public function dropOffer(): void
    {
        $this->addOffer = null;
        $this->resetValidation();
    }

    /** Step 1: tap a service tile → go to the number. */
    public function addPick(int $actionId): void
    {
        if ($this->addOffer && $this->addOffer['action'] !== $actionId) {
            $this->addOffer = null;
        }
        $this->addActionId = (string) $actionId;
        $this->addAccountType = (string) \App\Models\ServiceAction::with('product')->find($actionId)?->product?->defaultAccountType();
        $this->resetValidation();
        $this->addStep = 2;
    }

    /** Validation per step: 1 service, 2 number, 3 amount. */
    protected function addRules(int $step): array
    {
        return [
            1 => ['addActionId' => 'required|integer'],
            2 => ['addNumber' => ['required', 'string', 'max:25', 'regex:/^\+?[0-9 \-]{6,25}$/']],
            3 => ['addAmount' => 'required|numeric|min:1'],
        ][$step] ?? [];
    }

    protected function validateAddStep(int $step): void
    {
        $this->validate($this->addRules($step), [], ['addActionId' => 'service', 'addNumber' => 'number', 'addAmount' => 'amount']);

        if ($step === 3 && isset($this->addOffer['price']) && abs((float) $this->addAmount - (float) $this->addOffer['price']) >= 0.01) {
            throw \Illuminate\Validation\ValidationException::withMessages(['addAmount' => 'The picked offer costs ৳' . \App\Models\Product::amountText($this->addOffer['price']) . '. Remove the offer to send another amount.']);
        }

        // Number step: the service's own rules (exact length, contact number).
        $product = $step === 2 ? \App\Models\ServiceAction::with('product')->find((int) $this->addActionId)?->product : null;
        if (! $product) {
            return;
        }

        $errors = [];
        if (($clean = TransactionService::numberFor($product, $this->addNumber)) === null) {
            $errors['addNumber'] = TransactionService::numberError($product);
        } else {
            $this->addNumber = $clean;
            if ($this->addOffer && $this->addOffer['number'] !== $clean) {
                $errors['addNumber'] = "The picked offer is for {$this->addOffer['number']}. Remove the offer, or check offers for this number.";
            }
        }
        if ($product->asksContact()) {
            $raw = trim($this->addContact);
            if ($raw === '' && $product->contactRequired()) {
                $errors['addContact'] = 'Enter the ' . strtolower($product->contactLabel()) . '.';
            } elseif ($raw !== '' && ($contact = TransactionService::contactFor($product, $raw)) === null) {
                $errors['addContact'] = TransactionService::contactError($product);
            } elseif ($raw !== '') {
                $this->addContact = $contact;
            }
        }
        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }

    public function addNext(): void
    {
        // A name / nickname / part of a saved number typed: Enter takes it only when exactly
        // one saved number fits (money must not go to a guessed number); else tap one.
        $product = $this->addStep === 2 ? $this->addProduct() : null;
        $letters = preg_match('/[^\d\s+\-]/u', $this->addNumber) === 1;
        if ($product && ($letters || TransactionService::numberFor($product, $this->addNumber) === null)) {
            $all = $this->addSuggestions();
            $saved = $all->reject(fn ($r) => $r['unsaved'] ?? false);
            if ($saved->count() === 1) {
                $this->useSuggestion($saved->first());
            } elseif ($letters || $all->isNotEmpty()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['addNumber' => $all->isEmpty()
                    ? "No saved number for \"{$this->addNumber}\" — type the number."
                    : 'Tap the right one below' . ($letters ? '' : ', or type the full number') . '.']);
            }
        }
        $this->validateAddStep($this->addStep);
        if ($this->addStep === 2) {
            $this->matchAddCustomer();
        }
        $this->addStep = min(4, $this->addStep + 1);
    }

    // ── Add request: find the number by number, name or nickname ─────────

    protected function addProduct(): ?\App\Models\Product
    {
        return ServiceAction::with('product')->find((int) $this->addActionId)?->product;
    }

    protected function addSuggestions(): \Illuminate\Support\Collection
    {
        return app(\App\Services\Customers\CustomerBook::class)->suggest($this->addNumber, $this->addProduct(),
            ServiceAction::whereKey((int) $this->addActionId)->value('service_id'));
    }

    /** Typing again after a pick: it may be another person's number now. */
    public function updatedAddNumber(): void
    {
        $this->forgetAddCustomer();
    }

    /** The picked / matched person no longer fits: their name and token number go too. */
    protected function forgetAddCustomer(): void
    {
        if ($this->addProfileId && ($p = \App\Models\Profile::find($this->addProfileId))) {
            if ($this->addCustomerName === $p->display_name) {
                $this->addCustomerName = '';
            }
            $product = $this->addProduct();
            if ($product && $p->phone && $this->addContact !== '' && $this->addContact === TransactionService::contactFor($product, $p->phone)) {
                $this->addContact = '';
            }
        }
        $this->reset(['addProfileId', 'addSaveLabel', 'addSaveNumber']);
    }

    /** Ticked "save this number": their own number, or someone else's (mother …)? */
    public function updatedAddSaveNumber(): void
    {
        $p = $this->addProfileId ? \App\Models\Profile::find($this->addProfileId) : null;
        $product = $this->addProduct();
        $this->addSaveRelation = ! $p || CustomerAccount::kindFor($product) === 'bill'
            || app(\App\Services\Customers\CustomerBook::class)->ownNumber($p, CustomerAccount::digits($this->addNumber))
            ? 'self' : 'other';
    }

    /** A saved number / own phone from the list ("a12" / "p5"). */
    public function pickSuggestion(string $key): void
    {
        $row = $this->addSuggestions()->firstWhere('key', $key);
        if (! $row) {
            return;
        }
        $this->useSuggestion($row);
        $this->addNextQuietly();
    }

    /** A recent number of this service. */
    public function pickRecent(string $number): void
    {
        $this->forgetAddCustomer();
        $this->addNumber = $number;
        $this->addNextQuietly();
    }

    protected function useSuggestion(array $row): void
    {
        $this->forgetAddCustomer();
        $product = $this->addProduct();
        $this->addNumber = $row['number'];
        $this->addProfileId = $row['profile_id'];
        $this->addCustomerName = (string) ($row['profile_name'] ?? '');
        $this->addSaveLabel = (string) ($row['label'] ?? '');
        if ($row['account_type'] && array_key_exists($row['account_type'], $product?->accountTypeOptions() ?? [])) {
            $this->addAccountType = $row['account_type'];
        }
        $this->resetValidation();
    }

    /** Next step if the number step is fine; else stay and show why. */
    protected function addNextQuietly(): void
    {
        try {
            $this->validateAddStep(2);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }
        $this->matchAddCustomer();
        $this->addStep = 3;
    }

    /** The customer this number belongs to; their phone gets the DPDC token SMS when none given. */
    protected function matchAddCustomer(): void
    {
        $product = $this->addProduct();
        $book = app(\App\Services\Customers\CustomerBook::class);
        if (! $this->addProfileId && ($p = $book->match($this->addNumber, $product, ServiceAction::whereKey((int) $this->addActionId)->value('service_id')))) {
            $this->addProfileId = $p->id;
            $this->addCustomerName = $this->addCustomerName ?: $p->display_name;
        }
        $profile = $this->addProfileId ? \App\Models\Profile::find($this->addProfileId) : null;
        if ($profile && $product?->asksContact() && trim($this->addContact) === '' && $profile->phone) {
            $this->addContact = (string) (TransactionService::contactFor($product, $profile->phone) ?? '');
        }
    }

    /** For the add form: saved / recent numbers, the customer, last amounts, a twin sent just now. */
    protected function addData(): array
    {
        if (! $this->addModal || $this->addStep < 2 || ! ($product = $this->addProduct())) {
            return [];
        }
        $book = app(\App\Services\Customers\CustomerBook::class);
        $customer = $this->addProfileId ? \App\Models\Profile::find($this->addProfileId) : null;
        $number = TransactionService::numberFor($product, $this->addNumber);

        return [
            'suggest' => $this->addStep === 2 && trim($this->addNumber) !== '' ? $this->addSuggestions() : collect(),
            'recent' => $this->addStep === 2 && trim($this->addNumber) === '' ? $book->recent($product) : collect(),
            'customer' => $customer,
            'balance' => $customer ? $book->balance($customer) : 0.0,
            'amounts' => $this->addStep === 3 && $number ? $book->lastAmounts($product, $number) : [],
            'people' => $this->addStep === 3 && ! $customer && mb_strlen(trim($this->addCustomerName)) >= 2 ? $book->search($this->addCustomerName, 5) : collect(),
            'saved' => $this->addStep === 4 && $customer && $number
                ? CustomerAccount::where('profile_id', $customer->id)->where('number', CustomerAccount::digits($number))
                    ->whereIn('kind', \App\Services\Customers\CustomerBook::kindsFor($product))->first()
                : null,
            'twin' => $this->addStep === 4 && $number && is_numeric($this->addAmount) ? $book->recentSame($product, $number, (float) $this->addAmount) : null,
            'numberLimit' => $this->addStep === 4 && $number && is_numeric($this->addAmount) && ($action = ServiceAction::with('product')->find((int) $this->addActionId))
                ? (new \App\Services\Routing\AccountLimits())->customerWarning($action, $number, (float) $this->addAmount) : null,
        ];
    }

    public function pickAddCustomer(int $id): void
    {
        $p = $this->customers()->findOrFail($id);
        $this->addProfileId = $p->id;
        $this->addCustomerName = $p->display_name;
    }

    public function clearAddCustomer(): void
    {
        $this->forgetAddCustomer();
    }

    public function addBack(): void
    {
        $this->resetValidation();
        $this->addStep = max(1, $this->addStep - 1);
    }

    /** Enter key / form submit: next step, or save on the confirm step. */
    public function submitAdd(TransactionService $transactions): void
    {
        $this->addStep < 4 ? $this->addNext() : $this->saveAdd($transactions);
    }

    public function saveAdd(TransactionService $transactions): void
    {
        abort_unless(auth()->user()->can('transaction.create'), 403);

        // Re-check every step; jump back to the first one that fails.
        foreach ([1, 2, 3] as $step) {
            try {
                $this->validateAddStep($step);
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->addStep = $step;

                throw $e;
            }
        }

        $book = app(\App\Services\Customers\CustomerBook::class);
        $product = $this->addProduct();
        $walletId = ServiceAction::whereKey((int) $this->addActionId)->value('service_id');

        // "Save this number": under the picked customer, or a new one by the typed name.
        $newCustomer = $this->addSaveNumber && ! $this->addProfileId;
        if ($newCustomer && trim($this->addCustomerName) === '') {
            $this->addStep = 3;
            $this->addError('addCustomerName', 'Whose number? Type the customer name to save it.');

            return;
        }
        if ($newCustomer) {
            abort_unless(auth()->user()->can('profile.create'), 403);
        }

        try {
            // New customer, request and saved number: all or nothing.
            $tx = \Illuminate\Support\Facades\DB::transaction(function () use ($transactions, $book, $product, $walletId, $newCustomer) {
                $profileId = $this->addProfileId;
                if ($newCustomer) {
                    $own = $this->addSaveRelation === 'self' && CustomerAccount::kindFor($product) !== 'bill';
                    $profileId = app(\App\Services\ProfileService::class)->create([
                        'first_name' => trim($this->addCustomerName),
                        'display_name' => trim($this->addCustomerName),
                        'country_code' => '+880',
                        'phone' => $own ? $this->addNumber : null,
                        'status' => 'active',
                    ], [\App\Models\ProfileType::where('slug', 'customer')->value('id') => []])->id;
                }

                $tx = $transactions->createRequest(($profileId ? ['profile_id' => $profileId] : []) + [
                'service_action_id' => (int) $this->addActionId,
                'number' => $this->addNumber,
                'contact_number' => $this->addContact,
                'amount' => $this->addAmount,
                'account_type' => $this->addAccountType ?: null,
                'customer_name' => $this->addCustomerName,
                'note' => $this->addNote,
                ] + ($this->addOffer ? ['offer' => ['check' => $this->addOffer['check'], 'index' => $this->addOffer['index']]] : []), auth()->user(), 'admin');

                if ($this->addSaveNumber && $profileId && ($profile = \App\Models\Profile::find($profileId))) {
                    $book->remember($profile, $product, $walletId, $this->addNumber, $this->addAccountType ?: null, $this->addSaveRelation, $this->addSaveLabel);
                }

                return $tx;
            });
        } catch (TransactionException $e) {
            $this->fail('addNumber', $e);

            return;
        }

        if ($this->addSendNow && auth()->user()->can('transaction.manage')) {
            try {
                $tx = $transactions->send($tx, auth()->user(), $this->addPin, $this->addPayment, $this->chargedValue($this->addCharged, 'addPin'));
            } catch (TransactionException $e) {
                // Saved as "new" — staff can send it from the list.
                $this->addModal = false;
                $this->tab = 'new';
                $this->dispatch('toast', ['type' => 'warning', 'message' => "Saved {$tx->reference} as new, not sent: " . $e->getMessage()]);

                return;
            }
        }

        $this->addModal = false;
        $this->tab = $tx->status === Transaction::REQUESTED ? 'new' : 'active';
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$tx->reference} · " . Transaction::statusLabel($tx->status)]);
    }

    // ── PIN-protected actions ───────────────────────────────────────────

    public function openAction(int $id, string $type): void
    {
        $this->manage();
        abort_unless(in_array($type, ['send', 'settle', 'paid', 'cancel', 'resolve', 'retry', 'verify', 'fake', 'done', 'fee'], true), 404);

        $this->resetValidation();
        $this->reset(['actPin', 'actNote', 'actSaid', 'actMatchedId']);
        $this->actId = Transaction::visible()->findOrFail($id)->id;
        $this->actType = $type;
        $this->actPayment = 'paid';
        $this->actStatus = 'successful';
        $this->reset(['actProfileId', 'customerSearch', 'customerAdding', 'newCustomerName', 'newCustomerPhone']);

        // Sending: the bill from the service's charge rules (staff can change it).
        $this->reset(['actCharged', 'actAccountId', 'actTrx', 'actFee', 'actReference', 'actRunOn', 'actOption']);
        $tx = Transaction::with(['product', 'action'])->visible()->find($id);
        if (in_array($type, ['send', 'done', 'fee'], true)) {
            $fee = $tx->fee !== null ? (float) $tx->fee : $tx->action?->expectedFee((float) $tx->amount);
            $this->actFee = $fee !== null ? \App\Models\Product::amountText($fee) : '';
        }
        if (in_array($type, ['send', 'done'], true) && AgentSimService::ownByNumber($tx->service_id, $tx->customer_number)) {
            $this->actPayment = Transaction::PAY_TRANSFER;   // to our own SIM: not a sale
        }
        if (in_array($type, ['send', 'done'], true)) {
            $this->actCharged = \App\Models\Product::amountText($tx->product?->chargeFor((float) $tx->amount) ?? (float) $tx->amount);
            $this->actAccountId = (string) ($tx->preferred_account_id ?? '');
        }
        if (in_array($type, ['send', 'retry'], true)) {
            $this->actRunOn = (string) ($tx->preferred_account_id ?? '');
        }
        if ($type === 'settle') {
            $this->actCharged = \App\Models\Product::amountText($tx->product?->payoutFor((float) $tx->amount) ?? (float) $tx->amount);
        }

        // The customer: already on it, else the one whose number this is (their own, mother's, meter …).
        if (in_array($type, ['send', 'done', 'settle'], true) && $this->actPayment !== Transaction::PAY_TRANSFER && ! $tx->hidesNumber()) {
            $this->fillActCustomer($tx);
        }

        $this->actModal = true;
    }

    protected function fillActCustomer(Transaction $tx): void
    {
        $this->actProfileId = $tx->profile_id
            ?? app(\App\Services\Customers\CustomerBook::class)->match($tx->customer_number, $tx->product, $tx->service_id)?->id
            ?? $this->customerByNumber($tx->customer_number)?->id;
        $this->newCustomerPhone = (string) $tx->customer_number;
    }

    /** Settle, number hidden: what the customer said matches → the confirm button comes. */
    public function checkSaid(TransactionService $transactions): void
    {
        $this->manage();
        $this->resetValidation();
        $tx = Transaction::with('product')->visible()->findOrFail($this->actId);
        try {
            $transactions->checkSaidNumber($tx, auth()->user(), $this->actSaid);
        } catch (TransactionException $e) {
            $this->actMatchedId = null;
            $this->addError('actSaid', $e->getMessage());

            return;
        }
        $this->actMatchedId = $tx->id;
        $this->fillActCustomer($tx);
    }

    // ── Customers (Master profiles of type "Customer") ──────────────────

    protected function customers()
    {
        return \App\Models\Profile::ofType('customer')->active();
    }

    /** Match by the last 10 digits, whatever format the phone was saved in. */
    protected function customerByNumber(?string $number): ?\App\Models\Profile
    {
        $digits = substr(preg_replace('/\D+/', '', (string) $number), -10);

        return strlen($digits) === 10
            // Phones may be saved as "01911-223344", "+880 1911 223344" … — compare digits only.
            ? $this->customers()->where(fn ($q) => $q
                ->whereRaw("REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), '-', ''), ' ', ''), '+', '') LIKE ?", ["%{$digits}"])
                ->orWhereRaw("REPLACE(REPLACE(REPLACE(COALESCE(alt_phone, ''), '-', ''), ' ', ''), '+', '') LIKE ?", ["%{$digits}"]))->first()
            : null;
    }

    protected function pickingCustomer(): bool
    {
        return $this->editModal || $this->numModal || ($this->actModal && in_array($this->actType, ['send', 'done', 'settle'], true));
    }

    public function pickCustomer(int $id): void
    {
        $this->actProfileId = $this->customers()->whereKey($id)->value('id');
        $this->customerSearch = '';
        $this->customerAdding = false;
    }

    public function clearCustomer(): void
    {
        $this->actProfileId = null;
    }

    public function saveCustomer(\App\Services\ProfileService $profiles): void
    {
        abort_unless(auth()->user()->can('profile.create'), 403);
        $this->validate([
            'newCustomerName' => 'required|string|max:100',
            'newCustomerPhone' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{6,20}$/'],
        ], [], ['newCustomerName' => 'name', 'newCustomerPhone' => 'phone']);

        if ($existing = $this->customerByNumber($this->newCustomerPhone)) {
            $this->addError('newCustomerPhone', "{$existing->display_name} already has this number — picked them.");
            $this->pickCustomer($existing->id);

            return;
        }

        $type = \App\Models\ProfileType::where('slug', 'customer')->firstOrFail();
        $digits = preg_replace('/\D+/', '', $this->newCustomerPhone);
        $profile = $profiles->create([
            'first_name' => trim($this->newCustomerName),
            'display_name' => trim($this->newCustomerName),
            'country_code' => '+880',
            'phone' => str_starts_with($digits, '880') ? '0' . substr($digits, 3) : $digits,
            'status' => 'active',
        ], [$type->id => []]);

        activity('profiles')->causedBy(auth()->user())->performedOn($profile)->event('created')
            ->log("Customer \"{$profile->display_name}\" added from POS");

        $this->pickCustomer($profile->id);
        $this->reset(['newCustomerName']);
    }

    public function confirmAction(TransactionService $transactions): void
    {
        $this->manage();
        $this->resetValidation();
        $tx = Transaction::visible()->findOrFail($this->actId);
        $user = auth()->user();

        try {
            $tx = match ($this->actType) {
                'send' => $transactions->send($tx, $user, $this->actPin, $this->actPayment, $this->chargedValue($this->actCharged, 'actPin'), $this->chargedValue($this->actFee, 'actPin'), $this->actProfileId ?? 0, $this->actReference, $this->actRunOn),
                'fee' => $transactions->setFee($tx, (float) ($this->chargedValue($this->actFee, 'actPin') ?? throw new TransactionException('Enter the fee (0 if free).')), $user, $this->actPin, $this->actNote),
                'settle' => $transactions->settle($tx, $user, $this->actPin, $this->actProfileId ?? 0, $this->chargedValue($this->actCharged, 'actPin'), $this->actSaid),
                'done' => $transactions->markDoneByHand($tx, $user, $this->actPin, $this->actPayment, $this->chargedValue($this->actCharged, 'actPin'),
                    $this->actAccountId !== '' ? (int) $this->actAccountId : null, $this->actTrx, $this->chargedValue($this->actFee, 'actPin'), $this->actProfileId ?? 0),
                'paid' => $transactions->markPaid($tx, $user, $this->actPin),
                'cancel' => $transactions->cancel($tx, $user, $this->actPin, $this->actNote),
                'resolve' => $transactions->resolve($tx, $user, $this->actPin, $this->actStatus, $this->actNote),
                'retry' => $transactions->retry($tx, $user, $this->actPin, $this->actRunOn, $this->actOption),
                'verify' => $transactions->verifyCashOut($tx, $user, $this->actPin),
                'fake' => $transactions->rejectCashOut($tx, $user, $this->actPin, $this->actNote),
            };
        } catch (TransactionException $e) {
            $this->fail('actPin', $e);

            return;
        }

        $this->reset(['actModal', 'actPin', 'actNote', 'actSaid', 'actMatchedId', 'actProfileId', 'customerSearch', 'customerAdding']);
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$tx->reference} · " . Transaction::statusLabel($tx->status)]);
    }

    /** Send box → "Done on the wallet app" (no phone; the customer paid the same). */
    public function switchToDone(): void
    {
        $this->actType = 'done';
        $this->resetValidation();
    }

    // ── No SMS: money in / balance by hand ──────────────────────────────

    public function openMoneyIn(?int $accountId = null): void
    {
        $this->manage();
        $this->resetValidation();
        $this->reset(['miAmount', 'miNumber', 'miTrx', 'miNote', 'miPin']);
        $this->miAccountId = (string) ($accountId ?? $this->balances()->first()?->id ?? '');
        $this->drawer = '';
        $this->miModal = true;
    }

    public function saveMoneyIn(TransactionService $transactions): void
    {
        $this->manage();
        $this->resetValidation();
        $account = AgentSimService::with('sim')->find((int) $this->miAccountId);
        if (! $account) {
            $this->addError('miPin', 'Choose the account the money came to.');

            return;
        }

        try {
            $tx = $transactions->createManualMoneyIn($account, [
                'amount' => str_replace([',', '৳'], '', $this->miAmount), 'number' => $this->miNumber, 'trx_id' => $this->miTrx, 'note' => $this->miNote,
            ], auth()->user(), $this->miPin);
        } catch (TransactionException $e) {
            $this->fail('miPin', $e);

            return;
        }

        $this->reset(['miModal', 'miPin']);
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$tx->reference} added · settle it when you give the cash"]);
    }

    // ── Balance didn't add up (wallet app, no SMS) ──────────────────────

    /** Ask the phone for the wallet's real balance again. */
    public function recheckGap(int $id): void
    {
        $this->manage();
        abort_if(Shops::hides('gaps'), 403);
        $old = \App\Models\BalanceCheck::findOrFail($id);
        $check = \App\Models\BalanceCheck::create($old->only(['agent_sim_service_id', 'phone_sms_id', 'reason', 'our_balance', 'sms_before', 'sms_balance', 'gap']) + ['status' => \App\Models\BalanceCheck::PENDING]);
        $old->update(['status' => \App\Models\BalanceCheck::EXPLAINED, 'explained_by' => auth()->id(), 'explained_note' => 'Checked again']);
        $check = app(\App\Services\Transactions\BalanceChecks::class)->dial($check);
        $this->dispatch('toast', ['type' => $check->status === 'pending' ? 'success' : 'warning',
            'message' => $check->status === 'pending' ? 'The phone is checking the balance…' : 'Could not ask the phone (not connected, or no check_balance action).']);
    }

    /** "Check now": the phone dials the wallet's check_balance action. */
    public function checkBalanceNow(int $accountId): void
    {
        $this->manage();
        abort_if(Shops::hides('balance'), 403);
        $check = app(\App\Services\Transactions\BalanceChecks::class)->checkNow(AgentSimService::findOrFail($accountId));
        $this->dispatch('toast', ['type' => $check->status === 'pending' ? 'success' : 'warning',
            'message' => $check->status === 'pending' ? 'The phone is checking the balance…' : 'Could not ask the phone (not connected, or no check_balance action).']);
    }

    /** Staff sorted it out (nothing to add). */
    public function explainGap(int $id): void
    {
        $this->manage();
        abort_if(Shops::hides('gaps'), 403);
        app(\App\Services\Transactions\BalanceChecks::class)->explain(\App\Models\BalanceCheck::findOrFail($id), auth()->user(), 'Sorted by hand');
    }

    /** A receipt shared from a phone that needs no entry (already added, not ours …). */
    public function ignoreProof(int $id): void
    {
        $this->manage();
        \App\Models\SharedProof::whereKey($id)->where('status', \App\Models\SharedProof::NEW)
            ->update(['status' => \App\Models\SharedProof::IGNORED, 'handled_by' => auth()->id(), 'handled_at' => now()]);
    }

    public function openBalance(int $accountId): void
    {
        $this->manage();
        abort_if(Shops::hides('balance'), 403);
        $account = AgentSimService::findOrFail($accountId);
        $this->resetValidation();
        $this->balAccountId = $account->id;
        $this->balValue = $account->balance !== null ? \App\Models\Product::amountText((float) $account->balance) : '';
        $this->balPin = '';
        $this->balModal = true;
    }

    public function saveBalance(TransactionService $transactions): void
    {
        $this->manage();
        abort_if(Shops::hides('balance'), 403);
        $this->resetValidation();
        $value = str_replace([',', '৳', ' '], '', $this->balValue);
        if (! is_numeric($value)) {
            $this->addError('balPin', 'Enter the balance.');

            return;
        }

        try {
            $transactions->setBalanceByHand(AgentSimService::with('service')->findOrFail($this->balAccountId), (float) $value, auth()->user(), $this->balPin);
        } catch (TransactionException $e) {
            $this->fail('balPin', $e);

            return;
        }

        $this->reset(['balModal', 'balPin']);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Balance saved']);
    }

    /** "200" → 200.0; blank → null (charge rules decide). */
    protected function chargedValue(string $text, string $field): ?float
    {
        $text = trim(str_replace([',', '৳'], '', $text));
        if ($text === '') {
            return null;
        }
        if (! is_numeric($text)) {
            throw new TransactionException('Customer paid: enter an amount.');
        }

        return (float) $text;
    }

    // ── Edit request ────────────────────────────────────────────────────

    public function openEdit(int $id): void
    {
        $this->manage();
        $tx = Transaction::visible()->findOrFail($id);
        if (! TransactionService::editable($tx)) {
            $this->dispatch('toast', ['type' => 'error', 'message' => 'A phone already has it — it can no longer be changed.']);

            return;
        }

        $this->resetValidation();
        $this->editId = $tx->id;
        $this->editActionId = (string) $tx->service_action_id;
        $this->editNumber = (string) $tx->customer_number;
        $this->editContact = (string) $tx->contact_number;
        $this->editAmount = rtrim(rtrim(number_format((float) $tx->amount, 2, '.', ''), '0'), '.');
        $this->editAccountType = (string) $tx->account_type;
        $this->editCustomerName = (string) $tx->customer_name;
        $this->editNote = (string) $tx->note;
        $this->editAccountId = (string) $tx->preferred_account_id;
        $this->editPin = '';
        $this->reset(['customerSearch', 'customerAdding', 'newCustomerName']);
        $this->actProfileId = $tx->profile_id;
        $this->newCustomerPhone = (string) $tx->customer_number;
        $this->detailId = null;
        $this->editModal = true;
    }

    /** Another service picked: its default account type; the chosen SIM must be of its wallet. */
    public function updatedEditActionId(): void
    {
        $action = ServiceAction::with('product')->find((int) $this->editActionId);
        $types = $action?->product?->accountTypeOptions() ?? [];
        if (! array_key_exists($this->editAccountType, $types)) {
            $this->editAccountType = (string) $action?->product?->defaultAccountType();
        }
        if ($this->editAccountId !== '' && AgentSimService::whereKey((int) $this->editAccountId)->value('service_id') !== $action?->service_id) {
            $this->editAccountId = '';
        }
    }

    public function saveEdit(TransactionService $transactions): void
    {
        $this->manage();
        $this->resetValidation();
        $tx = Transaction::visible()->findOrFail($this->editId);

        try {
            $tx = $transactions->updateRequest($tx, [
                'service_action_id' => (int) $this->editActionId,
                'number' => $this->editNumber,
                'contact_number' => $this->editContact,
                'amount' => $this->editAmount,
                'account_type' => $this->editAccountType ?: null,
                'customer_name' => $this->editCustomerName,
                'note' => $this->editNote,
                'preferred_account_id' => $this->editAccountId !== '' ? (int) $this->editAccountId : null,
                'profile_id' => $this->actProfileId,
            ], auth()->user(), $this->editPin);
            if ($tx->status === Transaction::PENDING) {
                $tx = $transactions->dispatch($tx);   // waiting for a phone: try right away with the new details
            }
        } catch (TransactionException $e) {
            $this->fail('editPin', $e);

            return;
        }

        $this->reset(['editModal', 'editId', 'editPin', 'actProfileId', 'customerSearch', 'customerAdding']);
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$tx->reference} updated"]);
    }

    /** For the edit form: the services and, for the picked one, which SIMs could run it. */
    /** Every SIM of the action's wallet, ready first, with why the others can't run it now. */
    protected function simRows(ServiceAction $action, float $amount, ?string $toNumber, ?string $accountType = null)
    {
        if (! $action->product) {
            return collect();
        }
        $c = app(\App\Services\Routing\ServiceRouter::class)->candidates($action->product, $amount, null, $action->id, null, $accountType, $toNumber);

        return $c['ready']->map(fn ($r) => $r + ['ok' => true])
            ->concat($c['blocked']->map(fn ($r) => $r + ['ok' => false]))
            ->unique(fn ($r) => $r['account']->id)->values();
    }

    protected function editData(): array
    {
        if (! $this->editModal || ! $this->editId) {
            return [];
        }
        $tx = Transaction::visible()->find($this->editId);
        $action = ServiceAction::with(['product', 'service'])->find((int) $this->editActionId);

        $accounts = collect();
        if ($action?->product) {
            $accounts = $this->simRows($action, (float) $this->editAmount ?: 0, $this->editNumber);
        }

        return [
            'tx' => $tx,
            'action' => $action,
            'actions' => ServiceAction::query()->usable()->with(['service', 'product'])->get()
                ->sortBy(fn ($a) => [$a->product?->name, $a->service?->name])->values(),
            'accounts' => $accounts,
        ];
    }

    // ── Details ─────────────────────────────────────────────────────────

    public function openDetail(int $id): void
    {
        $this->detailId = Transaction::visible()->findOrFail($id)->id;
    }

    public function closeDetail(): void
    {
        $this->detailId = null;
    }

    /** The request's number (send money, meter …) saved under its customer: next time it comes up by itself. */
    public function saveNumberToCustomer(int $id): void
    {
        abort_unless(auth()->user()->canAny(['transaction.manage', 'profile.edit']), 403);
        $tx = Transaction::with(['profile', 'product'])->visible()->findOrFail($id);
        $digits = CustomerAccount::digits($tx->customer_number);
        if (! $tx->profile || strlen($digits) < 4 || $tx->hidesNumber()) {
            $this->dispatch('toast', ['type' => 'warning', 'message' => 'Pick the customer first (Edit).']);

            return;
        }
        $book = app(\App\Services\Customers\CustomerBook::class);
        $book->remember($tx->profile, $tx->product, $tx->service_id, $digits, $tx->account_type, $book->ownNumber($tx->profile, $digits) ? 'self' : 'other');
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$digits} saved to {$tx->profile->display_name}"]);
    }

    /** Any request, any status: pick (or add) the customer, say whose number it is, and save it under them. */
    public function openSaveNumber(int $id): void
    {
        abort_unless(auth()->user()->canAny(['transaction.manage', 'profile.edit']), 403);
        $tx = Transaction::with('profile')->visible()->findOrFail($id);
        if (strlen(CustomerAccount::digits($tx->customer_number)) < 4 || $tx->hidesNumber()) {
            return;
        }
        $this->resetValidation();
        $this->reset(['customerSearch', 'customerAdding', 'newCustomerName', 'numHolder', 'numLabel']);
        $this->numId = $tx->id;
        // Filled in: the customer on it (the panel knew their face), else whose number this is,
        // else the one customer with the name on it.
        $named = filled($tx->customer_name) ? $this->customers()->where('display_name', trim($tx->customer_name))->limit(2)->pluck('id') : collect();
        $this->actProfileId = $tx->profile_id
            ?? app(\App\Services\Customers\CustomerBook::class)->match($tx->customer_number, $tx->product, $tx->service_id)?->id
            ?? $this->customerByNumber($tx->customer_number)?->id
            ?? ($named->count() === 1 ? $named->first() : null);
        $this->newCustomerPhone = (string) $tx->customer_number;   // "+" new customer: this number is theirs by default
        $who = $this->actProfileId ? \App\Models\Profile::find($this->actProfileId) : null;
        $saved = $who ? CustomerAccount::where('profile_id', $who->id)->where('number', CustomerAccount::digits($tx->customer_number))->first() : null;
        $this->numRelation = $saved?->relation
            ?? ($who && app(\App\Services\Customers\CustomerBook::class)->ownNumber($who, CustomerAccount::digits($tx->customer_number)) ? 'self' : 'other');
        $this->numHolder = (string) $saved?->holder_name;
        $this->numLabel = (string) $saved?->label;
        $this->numModal = true;
    }

    public function saveNumber(TransactionService $transactions): void
    {
        abort_unless(auth()->user()->canAny(['transaction.manage', 'profile.edit']), 403);
        $this->validate([
            'actProfileId' => 'required|integer',
            'numRelation' => ['required', \Illuminate\Validation\Rule::in(array_keys(CustomerAccount::RELATIONS))],
            'numHolder' => 'nullable|string|max:100',
            'numLabel' => 'nullable|string|max:100',
        ], ['actProfileId.required' => 'Pick the customer, or add one with +.'], ['numRelation' => 'whose number', 'numHolder' => 'name', 'numLabel' => 'nickname']);

        $tx = Transaction::with(['profile', 'product'])->visible()->findOrFail($this->numId);
        $profile = $this->customers()->find($this->actProfileId);
        $digits = CustomerAccount::digits($tx->customer_number);
        if (! $profile || strlen($digits) < 4 || $tx->hidesNumber()) {
            $this->addError('actProfileId', 'That customer is not found.');

            return;
        }

        $account = app(\App\Services\Customers\CustomerBook::class)->remember($profile, $tx->product, $tx->service_id, $digits, $tx->account_type, $this->numRelation, $this->numLabel, $this->numHolder);
        $account->update(['relation' => $this->numRelation, 'holder_name' => filled($this->numHolder) ? trim($this->numHolder) : null, 'label' => filled($this->numLabel) ? trim($this->numLabel) : null]);

        // A request with nobody on it now belongs to them (their khata follows it).
        if (! $tx->profile_id) {
            $tx->update(['profile_id' => $profile->id, 'customer_name' => $tx->customer_name ?: mb_substr((string) $profile->display_name, 0, 100)]);
            $transactions->addNote($tx, "Customer: {$profile->display_name} (number saved under them)", [], auth()->user());
        }

        $this->reset(['numModal', 'numId', 'actProfileId', 'customerSearch', 'customerAdding', 'numHolder', 'numLabel']);
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$digits} saved to {$profile->display_name}"]);
    }

    /** Requests with nobody on them whose number is already saved under a customer: number => their name. */
    protected function numberOwners($rows): array
    {
        $numbers = collect($rows)->whereNull('profile_id')->reject(fn ($t) => $t->hidesNumber())->pluck('customer_number')->filter()
            ->map(fn ($n) => CustomerAccount::digits($n))->filter(fn ($n) => strlen($n) >= 4)->unique();

        return $numbers->isEmpty() ? [] : CustomerAccount::with('profile:id,display_name')->whereIn('number', $numbers)
            ->orderByDesc('last_used_at')->get(['profile_id', 'number'])->filter(fn ($a) => $a->profile)
            ->unique('number')->mapWithKeys(fn ($a) => [$a->number => $a->profile->display_name])->all();
    }

    /** "profile_id|number" of these requests' numbers already saved under their customer. */
    protected function savedNumbers($rows): array
    {
        $ids = collect($rows)->pluck('profile_id')->filter()->unique();

        return $ids->isEmpty() ? [] : CustomerAccount::whereIn('profile_id', $ids)->get(['profile_id', 'number'])
            ->mapWithKeys(fn ($a) => [$a->profile_id . '|' . $a->number => true])->all();
    }

    // ── Action PIN ──────────────────────────────────────────────────────

    public function savePin(ActionPin $pins): void
    {
        $this->validate([
            'pinPassword' => 'required|string',
            'pinNew' => ['required', 'regex:/^\d{4,6}$/', 'same:pinConfirm'],
        ], ['pinNew.regex' => 'Use 4–6 digits.', 'pinNew.same' => 'The two PINs are not the same.'], ['pinPassword' => 'password', 'pinNew' => 'PIN']);

        if (! Hash::check($this->pinPassword, auth()->user()->password)) {
            $this->addError('pinPassword', 'Wrong password.');

            return;
        }

        $pins->set(auth()->user(), $this->pinNew);
        activity('transactions')->causedBy(auth()->user())->event('updated')->log('Action PIN changed');

        $this->reset(['pinModal', 'pinPassword', 'pinNew', 'pinConfirm']);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Action PIN saved']);
    }

    public function openDrawer(string $name): void
    {
        $this->drawer = in_array($name, $this->drawers(), true) ? $name : '';
    }

    /** The quick views this person may open (Shops → What they see). */
    protected function drawers(): array
    {
        return array_values(array_filter(['cashout', 'sms', 'balance', 'gaps'], fn ($d) => $d === 'cashout' || ! Shops::hides($d)));
    }

    /** Today's wallet SMS (fake ones included), newest first. */
    protected function walletSmsQuery()
    {
        return PhoneSms::query()
            ->whereNotNull('outcome')->where('outcome', '!=', 'duplicate')
            ->where('received_at', '>=', local_today())
            ->with(['agentDevice:id,nickname', 'smsRule:id,code'])
            ->latest('received_at')->latest('id');
    }

    protected function drawerData(): array
    {
        return match ($this->drawer) {
            'cashout' => [
                'waiting' => $this->tabQuery('cashout')->with(['product', 'wallet', 'smsRule', 'phone:id,nickname'])->latest('id')->limit(200)->get(),
                'closed' => Transaction::cashOuts()->inShop()->whereIn('status', [Transaction::SETTLED, Transaction::CANCELLED])
                    ->where('updated_at', '>=', local_today())->with(['wallet', 'profile'])->latest('updated_at')->limit(50)->get(),
            ],
            'sms' => ['sms' => $this->walletSmsQuery()
                ->when($this->smsFilter === 'check', fn ($q) => $q->where(fn ($w) => $w->whereNotNull('flag')->orWhereIn('outcome', self::SMS_ATTENTION)))
                ->when($this->smsFilter === 'fake', fn ($q) => $q->where(fn ($w) => $w->where('outcome', 'spoof')->orWhereIn('flag', ['suspicious', 'fake'])))
                ->when($this->smsFilter === 'money', fn ($q) => $q->whereIn('outcome', ['money_in', 'confirmed']))
                ->limit(200)->get()],
            // Balance didn't add up: every open one of the week, and what was sorted lately (time-wise).
            'gaps' => [
                'open' => \App\Models\BalanceCheck::with(['account.service', 'account.sim.agentDevice'])
                    ->whereIn('status', [...\App\Models\BalanceCheck::OPEN, \App\Models\BalanceCheck::PENDING])
                    ->where('created_at', '>=', now()->subDays(7))->latest('id')->limit(100)->get(),
                'sorted' => \App\Models\BalanceCheck::with(['account.service', 'account.sim.agentDevice', 'explainedBy:id,name'])
                    ->whereIn('status', [\App\Models\BalanceCheck::EXPLAINED, \App\Models\BalanceCheck::DONE])
                    ->where('updated_at', '>=', now()->subDays(3))->latest('updated_at')->limit(50)->get(),
            ],
            default => [],
        };
    }

    /** Approved phones and whether each is connected right now. */
    protected function phones()
    {
        $connected = app(\App\Services\Agents\PhoneConnections::class)->connectedIds();

        return \App\Models\AgentDevice::query()
            ->where('status', \App\Models\AgentDevice::APPROVED)
            ->orderBy('nickname')
            ->get(['id', 'nickname', 'last_seen_at'])
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->nickname ?: "Phone #{$p->id}",
                'online' => $connected !== null ? in_array($p->id, $connected, true) : $p->isOnline()]);
    }

    /** Every active wallet account on our SIMs, with its last known balance. */
    protected function balances()
    {
        $limits = new \App\Services\Routing\AccountLimits();

        return AgentSimService::query()
            ->where('is_active', true)
            ->whereHas('service', fn ($q) => $q->where('is_active', true))
            ->with(['service', 'sim.agentDevice:id,nickname'])
            ->get()
            ->sortBy(fn ($a) => [$a->service?->sort_order ?? 0, $a->service?->name, $a->id])
            ->values()
            // What the wallet's limits leave on each (send money 50,000/day …).
            ->each(fn (AgentSimService $a) => $a->setRelation('limitRows', collect($limits->summary($a))));
    }

    // ── Render ──────────────────────────────────────────────────────────

    protected function tabQuery(string $tab)
    {
        return TodayStats::tab($tab);
    }

    public function render(): mixed
    {
        $counts = collect(self::TABS)->mapWithKeys(fn ($t) => [$t => $this->tabQuery($t)->count()]);

        if ($this->lastNewCount >= 0 && $counts['new'] > $this->lastNewCount) {
            $this->dispatch('pos-new-request');
        }
        $this->lastNewCount = $counts['new'];

        if ($this->lastCashOutCount >= 0 && $counts['cashout'] > $this->lastCashOutCount) {
            $this->dispatch('pos-new-cashout');
        }
        $this->lastCashOutCount = $counts['cashout'];

        if (! in_array($this->drawer, $this->drawers(), true)) {
            $this->drawer = '';   // set from the browser too
        }
        $walletSms = Shops::hides('sms') ? PhoneSms::query()->whereRaw('1 = 0')->get() : $this->walletSmsQuery()->limit(20)->get();
        $newestSms = (int) ($walletSms->max('id') ?? 0);
        if ($this->lastSmsId >= 0 && $newestSms > $this->lastSmsId) {
            $fresh = $walletSms->where('id', '>', $this->lastSmsId);
            $this->dispatch('pos-new-sms',
                attention: $fresh->whereIn('outcome', self::SMS_ATTENTION)->isNotEmpty() || $fresh->whereNotNull('flag')->isNotEmpty(),
                fake: $fresh->where('outcome', 'spoof')->isNotEmpty() || $fresh->where('flag', 'suspicious')->isNotEmpty());
        }
        $this->lastSmsId = $newestSms;

        $search = trim($this->search);
        $rows = $this->tabQuery($this->tab)
            ->with(['product', 'wallet', 'phone:id,nickname', 'creator:id,name', 'profile:id,display_name'])
            ->when($search !== '', fn ($q) => $q->searchText($search))
            ->orderBy($this->tab === 'done' ? 'updated_at' : 'id', $this->tab === 'new' || $this->tab === 'active' ? 'asc' : 'desc')
            ->limit(100)
            ->get();

        return view('livewire.admin.transactions.pos', [
            'counts' => $counts,
            'rows' => $rows,
            'savedNumbers' => $this->savedNumbers($rows),
            'numberOwners' => $this->numberOwners($rows),
            'stats' => TodayStats::summary(),
            'phones' => Shops::hides('phones') ? null : $this->phones(),
            'shop' => ($shop = Shops::current()),
            'cashInDrawer' => $shop && auth()->user()->can('cash.view') ? $shop->cashBalance() : null,
            'allShops' => ! $shop && Shops::count() > 1,
            // What this shop can still send (FundBook): yellow when low, red when empty.
            'fund' => ! Shops::hides('fund') && ($fundShop = $shop ?? (Shops::count() <= 1 ? \App\Models\Shop::find(Shops::forNew()) : null))
                ? ['shop' => $fundShop, 'available' => app(\App\Services\Shops\FundBook::class)->available($fundShop), 'low' => (float) config('shops.fund_low', 5000)]
                : null,
            'tiles' => ServiceAction::tiles('pos'),
            // Recharge tiles whose operator can show its offers; none: no Offers button.
            'offerTiles' => auth()->user()->can('transaction.manage') ? \App\Services\Transactions\OfferChecks::tiles()->pluck('id')->all() : [],
            'add' => $this->addData(),
            'cashOuts' => $this->tabQuery('cashout')->with(['product', 'wallet', 'smsRule', 'phone:id,nickname'])->latest('id')->limit(30)->get(),
            'balances' => $this->balances(),
            'walletSms' => $walletSms,
            'drawers' => $this->drawers(),
            'gaps' => Shops::hides('gaps') ? collect() : \App\Models\BalanceCheck::with(['account.service', 'account.sim.agentDevice'])
                ->whereIn('status', [...\App\Models\BalanceCheck::OPEN, \App\Models\BalanceCheck::PENDING])
                ->where('created_at', '>=', now()->subDays(3))->latest('id')->limit(10)->get(),
            'shared' => auth()->user()->can('transaction.manage') && ! Shops::hides('receipts')
                ? \App\Models\SharedProof::with(['account.service', 'device:id,nickname', 'balanceCheck'])->where('status', \App\Models\SharedProof::NEW)
                    ->where('created_at', '>=', now()->subDays(7))->latest('id')->limit(10)->get()
                : collect(),
            'drawerData' => $this->drawerData(),
            'edit' => $this->editData(),
            'actAccounts' => $this->actModal && $this->actType === 'done' && $this->actId
                ? AgentSimService::with(['sim.agentDevice'])->where('service_id', Transaction::whereKey($this->actId)->value('service_id'))->where('is_active', true)->get()
                : collect(),
            'balAccount' => $this->balModal && $this->balAccountId ? AgentSimService::with(['service', 'sim.agentDevice'])->find($this->balAccountId) : null,
            'hasPin' => app(ActionPin::class)->isSet(auth()->user()),
            'act' => ($act = $this->actId ? Transaction::with(['product', 'wallet', 'action.product'])->visible()->find($this->actId) : null),
            // Settle in another shop: first the customer says the number.
            'askNumber' => $act && $this->actType === 'settle' && $act->hidesNumber() && $this->actMatchedId !== $act->id,
            'actOwn' => $this->actModal && $act && in_array($this->actType, ['send', 'done'], true)
                ? AgentSimService::ownByNumber($act->service_id, $act->customer_number)?->loadMissing('sim.agentDevice') : null,
            'actSims' => $this->actModal && $act?->action && in_array($this->actType, ['send', 'retry'], true)
                ? $this->simRows($act->action, (float) $act->amount, $act->customer_number, $act->account_type) : collect(),
            'actNumberLimit' => $this->actModal && $act?->action && in_array($this->actType, ['send', 'done'], true)
                ? (new \App\Services\Routing\AccountLimits())->customerWarning($act->action, $act->customer_number, (float) $act->amount) : null,
            'actCustomer' => ($actCustomer = ($this->actModal || $this->editModal || $this->numModal) && $this->actProfileId ? \App\Models\Profile::find($this->actProfileId) : null),
            'actCustomerBalance' => $actCustomer ? app(\App\Services\Customers\CustomerBook::class)->balance($actCustomer) : 0.0,
            'customerResults' => $this->pickingCustomer() && ! $this->customerAdding
                ? (trim($this->customerSearch) !== ''
                    ? app(\App\Services\Customers\CustomerBook::class)->search($this->customerSearch)
                    : $this->customers()->orderBy('display_name')->limit(8)->get(['id', 'display_name', 'phone']))
                : collect(),
            'detail' => $detail = ($this->detailId ? Transaction::with(['product', 'wallet', 'phone', 'creator', 'sender', 'profile', 'events.user'])->visible()->find($this->detailId) : null),
            'detailSaved' => $detail && $detail->profile_id && isset($this->savedNumbers([$detail])[$detail->profile_id . '|' . CustomerAccount::digits($detail->customer_number)]),
        ])->layout('layouts.admin.admin');
    }
}
