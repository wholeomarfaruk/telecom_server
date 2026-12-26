<?php

namespace App\Services\Transactions;

use App\Services\Shops\Shops;
use App\Services\Shops\FundBook;
use App\Models\AgentDevice;
use App\Models\AgentMessage;
use App\Models\AgentSim;
use App\Models\Product;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Models\TransactionEvent;
use App\Models\User;
use App\Services\Agents\AgentMessenger;
use App\Services\Routing\ServiceRouter;
use App\Support\UssdMenu;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Every transaction status change goes through here (and is written to
 * transaction_events).
 *
 *  createRequest()   customer panel / POS → requested
 *  send()            staff + action PIN → pending, then dispatch()
 *  dispatch()        pick a ready SIM account (ServiceRouter) and push a
 *                    "job.assign" to its phone; nobody ready → stays pending
 *                    (transactions:tick retries)
 *  markProcessing()  the phone answered app-received for the job
 *  applyResult()     the phone's USSD result: successful | failed | waiting
 *  confirmFromSms()  a wallet SMS proves it (TrxID, balance) → successful
 *  createCashOut()   wallet SMS "cash out received" → unsettled
 *  settle()          staff + PIN → settled
 *  markPaid / cancel / resolve  staff + PIN
 *
 * Money safety: once a phone may have run the USSD, a request is NEVER sent
 * again automatically — unclear cases go to "review" for a human.
 */
class TransactionService
{
    public function __construct(
        protected ActionPin $pin,
        protected ServiceRouter $router,
        protected AgentMessenger $messenger,
    ) {
    }

    // ── Create ──────────────────────────────────────────────────────────

    /**
     * @param  array{service_action_id: int, number: string, amount: float|string, account_type?: ?string, customer_name?: ?string, note?: ?string}  $data
     */
    public function createRequest(array $data, ?User $by, string $channel = 'admin'): Transaction
    {
        $action = ServiceAction::with(['service', 'product'])->find($data['service_action_id'] ?? 0);
        if (! $action || ! $action->product || ! $action->is_active || ! $action->service?->is_active || ! $action->product->is_active) {
            throw new TransactionException('This service is not available right now.');
        }
        // Hidden from this screen (Admin → Services → Display) = not offered there.
        $place = $channel === 'customer' ? 'customer' : 'pos';
        if (! $action->shownIn($place)) {
            throw new TransactionException('This service is not available right now.');
        }

        Shops::mustPick();
        // The customer: chosen by staff, else the one this number belongs to.
        $profile = $this->customerFor($data, $action->product, $action->service_id);
        if ($profile && $action->product->asksContact() && blank($data['contact_number'] ?? null) && filled($profile->phone)) {
            // Token / receipt SMS goes to their own number when none is given.
            $data['contact_number'] = static::contactFor($action->product, (string) $profile->phone) ?? null;
        }
        $fields = array_merge($this->requestFields($action, $data, $channel), $this->customerFields($profile, $data));
        // An offer picked from the operator's list (OfferChecks): staff only.
        if (isset($data['offer']) && $channel !== 'customer') {
            $fields['offer'] = app(OfferChecks::class)->forRequest((int) ($data['offer']['check'] ?? 0), (int) ($data['offer']['index'] ?? -1), $action, $fields['customer_number'], (float) $fields['amount']);
        }

        return DB::transaction(function () use ($action, $fields, $channel, $by) {
            $tx = Transaction::create([
                'reference' => $this->newReference(),
                'kind' => Transaction::KIND_REQUEST,
                'direction' => '-',
                'status' => Transaction::REQUESTED,
                'payment_status' => Transaction::PAY_UNPAID,
                'channel' => $channel,
                'created_by' => $by?->id,
            ] + $fields);
            $this->event($tx, null, Transaction::REQUESTED, $by, "Created from {$channel}" . ($tx->offer ? ' · offer: ' . $tx->offer['text'] : ''));

            return $tx;
        });
    }

    /** Statuses a request can still be edited in: nothing has been sent to a phone. */
    public static function editable(Transaction $tx): bool
    {
        return $tx->kind === Transaction::KIND_REQUEST && (
            in_array($tx->status, [Transaction::REQUESTED, Transaction::FAILED], true)
            || ($tx->status === Transaction::PENDING && $tx->job_msg_id === null)
        );
    }

    /**
     * Fix a request before it runs: the customer typed a wrong number, picked
     * "Agent cashout" for a personal number (→ Cash in), the wrong operator,
     * or staff want it on a particular SIM. Every change is written to its
     * history. Once sent (to the counter) it needs the action PIN.
     *
     * @param  array{service_action_id: int, number: string, amount: mixed, contact_number?: ?string, account_type?: ?string,
     *               customer_name?: ?string, note?: ?string, preferred_account_id?: ?int}  $data
     */
    public function updateRequest(Transaction $tx, array $data, User $by, ?string $pin = null): Transaction
    {
        if ($tx->status !== Transaction::REQUESTED) {
            $this->pin->verify($by, $pin);
        }

        $action = ServiceAction::with(['service', 'product'])->find($data['service_action_id'] ?? 0);
        if (! $action || ! $action->product || ! $action->is_active || ! $action->service?->is_active || ! $action->product->is_active) {
            throw new TransactionException('This service is not available right now.');
        }
        $fields = $this->requestFields($action, $data);
        if (array_key_exists('profile_id', $data)) {
            $fields['profile_id'] = $this->customerFor($data, $action->product, $action->service_id)?->id;
        }

        $fields['preferred_account_id'] = ! empty($data['preferred_account_id'])
            ? $this->simFor((int) $data['preferred_account_id'], $action->service_id, $fields['customer_number'])->id : null;

        // Sent (pending) already holds the shop's fund: a bigger amount needs more of it.
        $need = $tx->status === Transaction::PENDING && ! $tx->isOwnTransfer()
            ? FundBook::need($tx, $tx->fee !== null ? (float) $tx->fee : ($action->expectedFee((float) $fields['amount']) ?? 0.0), (float) $fields['amount']) : 0;

        return $this->fund()->guard($tx, $need, fn () => DB::transaction(function () use ($tx, $fields, $by) {
            $fresh = Transaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();
            if (! static::editable($fresh)) {
                throw new TransactionException('A phone already has it — it can no longer be changed.');
            }

            if ($fresh->offer && ((int) $fields['service_action_id'] !== (int) $fresh->service_action_id || $fields['customer_number'] !== $fresh->customer_number || abs((float) $fields['amount'] - (float) $fresh->amount) >= 0.01)) {
                throw new TransactionException('This is an offer for that number and price. Cancel it and check offers again.');
            }

            $changes = [];
            foreach ($fields as $key => $value) {
                $old = $fresh->getAttribute($key);
                $same = is_numeric($old) && is_numeric($value) ? abs((float) $old - (float) $value) < 0.001 : (string) $old === (string) $value;
                if (! $same) {
                    $changes[$key] = ['from' => static::editLabel($key, $old), 'to' => static::editLabel($key, $value)];
                }
            }
            if (! $changes) {
                return $fresh;
            }

            $fresh->update($fields);
            $this->event($fresh, $fresh->status, $fresh->status, $by,
                'Edited: ' . collect($changes)->map(fn ($c, $k) => static::EDIT_NAMES[$k] . " {$c['from']} → {$c['to']}")->implode('; '),
                ['changes' => $changes]);

            return $fresh->refresh();
        }));
    }

    protected const EDIT_NAMES = [
        'product_id' => 'service', 'service_id' => 'wallet', 'service_action_id' => 'action', 'customer_number' => 'number',
        'contact_number' => 'contact', 'operator' => 'operator', 'account_type' => 'type', 'amount' => 'amount',
        'customer_name' => 'name', 'note' => 'note', 'preferred_account_id' => 'SIM', 'profile_id' => 'customer',
    ];

    /**
     * The customer for a new / edited entry: profile_id given (0 / null =
     * none), else the one customer this number belongs to.
     */
    protected function customerFor(array $data, ?Product $product, ?int $walletId): ?\App\Models\Profile
    {
        if (array_key_exists('profile_id', $data)) {
            if (empty($data['profile_id'])) {
                return null;
            }

            return \App\Models\Profile::find($data['profile_id']) ?? throw new TransactionException('That customer is not found.');
        }
        $number = $product ? static::numberFor($product, (string) ($data['number'] ?? '')) : null;

        return $number ? app(\App\Services\Customers\CustomerBook::class)->match($number, $product, $walletId) : null;
    }

    /** Send / done: the customer picked (null = keep, 0 = take them off). @return array<string, mixed> */
    protected function customerChange(Transaction $tx, ?int $profileId, ?\App\Models\Profile $profile): array
    {
        if ($profileId === 0) {
            return ['profile_id' => null];
        }

        return $profile ? ['profile_id' => $profile->id, 'customer_name' => $tx->profile_id === $profile->id && $tx->customer_name
            ? $tx->customer_name : mb_substr((string) $profile->display_name, 0, 100)] : [];
    }

    /** @return array<string, mixed> */
    protected function customerFields(?\App\Models\Profile $profile, array $data = []): array
    {
        if (! $profile) {
            return [];
        }

        return ['profile_id' => $profile->id]
            + (blank($data['customer_name'] ?? null) ? ['customer_name' => mb_substr((string) $profile->display_name, 0, 100)] : []);
    }

    protected static function editLabel(string $key, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return match ($key) {
            'product_id' => (string) (\App\Models\Product::find($value)?->name ?? $value),
            'service_id' => (string) (\App\Models\Service::find($value)?->name ?? $value),
            'service_action_id' => (string) (ServiceAction::find($value)?->name ?? $value),
            'profile_id' => (string) (\App\Models\Profile::find($value)?->display_name ?? $value),
            'preferred_account_id' => static::accountLabel(\App\Models\AgentSimService::with('sim.agentDevice')->find($value)) ?? (string) $value,
            'amount' => '৳' . number_format((float) $value, 2),
            default => mb_strimwidth((string) $value, 0, 40, '…'),
        };
    }

    public static function accountLabel(?\App\Models\AgentSimService $account): ?string
    {
        if (! $account) {
            return null;
        }
        $sim = $account->sim;

        return trim(($sim?->agentDevice?->nickname ?? 'Phone') . ($sim?->slot ? " · SIM {$sim->slot}" : '')
            . ($account->account_number ?? $sim?->msisdn ? ' (' . ($account->account_number ?? $sim?->msisdn) . ')' : ''));
    }

    /**
     * A request's checked fields from what was typed (create and edit).
     * The product's minimum is for the customer panel only (user's rule): staff may
     * send / book less. Something already done on the wallet app (screenshot) is
     * booked whatever its amount.
     *
     * @return array<string, mixed>
     */
    protected function requestFields(ServiceAction $action, array $data, string $channel = 'admin'): array
    {
        $product = $action->product;
        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw new TransactionException('Enter an amount.');
        }
        if ($channel === 'customer' && $product->min_amount !== null && $amount < (float) $product->min_amount) {
            throw new TransactionException("Minimum amount is ৳" . number_format((float) $product->min_amount));
        }
        if ($channel !== 'screenshot' && $product->max_amount !== null && $amount > (float) $product->max_amount) {
            throw new TransactionException("Maximum amount is ৳" . number_format((float) $product->max_amount, 2));
        }

        $number = static::numberFor($product, (string) $data['number']);
        if ($number === null) {
            throw new TransactionException(static::numberError($product));
        }

        // Contact number (e.g. where the DPDC token SMS goes).
        $contact = null;
        if ($product->asksContact()) {
            $raw = trim((string) ($data['contact_number'] ?? ''));
            if ($raw === '' && $product->contactRequired()) {
                throw new TransactionException('Enter the ' . strtolower($product->contactLabel()) . '.');
            }
            if ($raw !== '' && ($contact = static::contactFor($product, $raw)) === null) {
                throw new TransactionException(static::contactError($product));
            }
        }

        // Operator: never judged from the number — with MNP (number porting) 016… can be on GP.
        // The tile the customer picked says it (an action for one operator); else only a guess.
        $operator = $product->isMobileRecharge() ? static::operatorFor($action, $number) : null;

        return [
            'product_id' => $product->id,
            'service_id' => $action->service_id,
            'service_action_id' => $action->id,
            'customer_number' => $number,
            'contact_number' => $contact,
            'operator' => $operator,
            'account_type' => isset($data['account_type']) && array_key_exists($data['account_type'], $product->accountTypeOptions()) ? $data['account_type'] : null,
            'amount' => $amount,
            'customer_name' => filled($data['customer_name'] ?? null) ? mb_substr(trim($data['customer_name']), 0, 100) : null,
            'note' => filled($data['note'] ?? null) ? mb_substr(trim($data['note']), 0, 1000) : null,
        ];
    }

    // ── Send (staff) ────────────────────────────────────────────────────

    /**
     * @param  float|null  $charged  what the customer pays (199 sent, ৳200 taken); null = the service's charge rules
     */
    /** @param  int|null  $profileId  the customer; null = keep as it is, 0 = none */
    /** @param  string|null  $reference  the wallet's "Reference" (bKash Send Money); empty = the script's default */
    /** @param  string|null  $runOn  which SIM runs it: an account id, '' = Auto, null = keep as it is */
    public function send(Transaction $tx, User $by, ?string $pin, string $payment, ?float $charged = null, ?float $fee = null, ?int $profileId = null, ?string $reference = null, ?string $runOn = null): Transaction
    {
        $reference = static::cleanReference($reference);
        $profile = $profileId ? (\App\Models\Profile::find($profileId) ?? throw new TransactionException('That customer is not found.')) : null;
        if ($fee !== null && $fee < 0) {
            throw new TransactionException('Fee can\'t be below zero.');
        }
        $this->pin->verify($by, $pin);
        [$payment, $own] = $this->paymentFor($tx, $payment);
        if ($runOn !== null) {
            $tx = $this->chooseSim($tx, $runOn, $by);
        }
        if ($charged !== null && $charged < 0) {
            throw new TransactionException('Customer paid can\'t be below zero.');
        }
        // To our own SIM: nobody pays, no customer.
        $charged = $own ? null : round($charged ?? ($tx->product?->chargeFor((float) $tx->amount) ?? (float) $tx->amount), 2);
        if ($own) {
            [$profileId, $profile] = [0, null];
        }

        // The shop's fund pays for it (own transfer: nobody's fund).
        $tx = $this->fund()->guard($tx, $own ? 0 : FundBook::need($tx, $fee !== null ? round($fee, 2) : null), fn () => $this->transition($tx, [Transaction::REQUESTED], Transaction::PENDING, $by,
            $own ? 'Sent · own transfer to our SIM ' . static::accountLabel($own->loadMissing('sim.agentDevice')) . ' — not a sale'
                : 'Sent (' . $payment . ') · customer ' . ($payment === Transaction::PAY_DUE ? 'owes' : 'paid') . ' ৳' . number_format($charged, 2), [
            'charged' => $charged,
            // What staff expect the wallet to take (0 = free offer). The SMS / balance, if they come, tell the real one.
            'fee' => $fee !== null ? round($fee, 2) : $tx->fee,
            'payment_status' => $payment,
            'sent_by' => $by->id,
            'sent_at' => now(),
            'send_reference' => $reference,
        ] + $this->customerChange($tx, $profileId, $profile) + [
            'status_reason' => null,
        ]));

        return $this->dispatch($tx);
    }

    /** Push a pending request to a phone, if a ready account exists. */
    public function dispatch(Transaction $tx): Transaction
    {
        $tx->refresh();
        if ($tx->status !== Transaction::PENDING || $tx->job_msg_id !== null) {
            return $tx;
        }

        // One at a time per number and amount, or two staff sending at the same second both pass.
        $key = 'job-twin:' . md5($tx->product_id . '|' . $tx->customer_number . '|' . static::amountText($tx->amount));
        $lock = \Illuminate\Support\Facades\Cache::lock($key, 30);
        if (! $lock->get()) {
            return $tx;   // the next tick sends it
        }
        try {
            return $this->dispatchLocked($tx);
        } finally {
            $lock->release();
        }
    }

    protected function dispatchLocked(Transaction $tx): Transaction
    {
        // The same number and amount is on a phone now: one after the other, or the operator
        // refuses it as a repeat and nobody can tell which one the wallet's SMS is for.
        if ($twin = $this->twinRunning($tx)) {
            $reason = "Waiting: the same number and amount is still running ({$twin->reference})";
            if ($tx->status_reason !== $reason) {
                $this->event($tx, $tx->status, $tx->status, null, $reason);
                $tx->update(['status_reason' => $reason]);
            }

            return $tx;
        }

        $pick = $tx->product ? $this->router->pick($tx->product, (float) $tx->amount, $tx->operator, $tx->service_action_id, $tx->preferred_account_id, $tx->account_type, $tx->customer_number) : null;
        if (! $pick) {
            $reason = 'Waiting for a ready phone / SIM (connected, enough balance, limit left).';
            if ($tx->product) {
                $blocked = $this->router->candidates($tx->product, (float) $tx->amount, $tx->operator, $tx->service_action_id, $tx->preferred_account_id, $tx->account_type, $tx->customer_number)['blocked'];
                if ($tx->preferred_account_id) {
                    $why = $blocked->first()['reasons'] ?? [];
                    $reason = 'Waiting for the chosen SIM' . ($why ? ': ' . implode(', ', $why) : '') . '. Edit to change it.';
                } elseif ($blocked->isNotEmpty()) {
                    // Why each SIM can't: "SIM 1: Send money daily limit … · SIM 2: Phone not connected"
                    $reason = 'Waiting for a ready phone / SIM — ' . $blocked->take(3)->map(fn ($r) => static::accountLabel($r['account']) . ': ' . implode(', ', $r['reasons']))->implode(' · ');
                }
            }
            $reason = mb_substr($reason, 0, 250);
            if ($tx->status_reason !== $reason) {   // only when it changes: dispatch runs every tick
                $this->event($tx, $tx->status, $tx->status, null, $reason);
            }
            $tx->update(['status_reason' => $reason]);

            return $tx;
        }

        // A picked offer: the offer list's code runs instead of the plain recharge.
        $offerAction = $tx->offer ? $tx->runAction() : null;
        if ($tx->offer && ! $offerAction?->is_active) {
            $tx->update(['status_reason' => 'The offer check of this operator is off or removed. Turn it on, or cancel this and recharge without the offer.']);

            return $tx;
        }

        $account = $pick['account'];
        $sim = $pick['sim'];
        $action = $pick['action'];
        $vars = [
            'msisdn' => $tx->customer_number,
            'number' => $tx->customer_number,
            'account' => $tx->customer_number,
            'contact' => (string) $tx->contact_number,   // e.g. where the DPDC token SMS goes
            'amount' => static::amountText($tx->amount),
            'type' => (string) $tx->account_type,   // prepaid / postpaid / personal / agent
            'reference' => (string) $tx->send_reference,   // staff's wallet reference; use {{reference|1}}
        ];
        $fill = fn (array $list) => collect($list)->map(fn ($s) => isset($s['value']) && is_string($s['value']) ? ['value' => static::render($s['value'], $vars)] + $s : $s)->all();

        // Claim it first (with the job's message id) so two dispatchers can't
        // both send it, and the phone's quick "app-received" finds it.
        $msgId = (string) Str::uuid();
        $claimed = Transaction::whereKey($tx->id)->where('status', Transaction::PENDING)->whereNull('job_msg_id')
            ->update([
                'job_msg_id' => $msgId,
                'agent_sim_service_id' => $account->id,
                'agent_device_id' => $pick['phone']->id,
                'slot' => $sim->slot,
                'account_number' => $account->account_number ?? $sim->msisdn,
                'balance_before' => $account->balance,   // commission = after − (before − amount)
            ]);
        if (! $claimed) {
            return $tx->refresh();
        }

        // On the timeline before it goes out: the phone may answer "received" at once.
        $this->event($tx, Transaction::PENDING, Transaction::PENDING, null, 'Job sent to phone', [
            'phone' => $pick['phone']->nickname, 'slot' => $sim->slot, 'wallet' => $pick['wallet']->code, 'msg_id' => $msgId,
        ]);

        $message = $this->messenger->send($pick['phone'], 'job.assign', [
            'transaction' => $tx->reference,
            'transaction_id' => $tx->id,
            'slot' => $sim->slot,
            'wallet' => $pick['wallet']->code,
            'service' => $tx->product?->code,
            'action' => $action->code,
            'ussd_code' => static::render((string) $action->ussd_code, $vars),
            'account_type' => $tx->account_type,
            // The customer type's own script (GP postpaid …), else the usual steps.
            'steps' => $fill($action->stepsFor($tx->account_type)),
            'rules' => $fill($action->allRules()),   // own + library issue rules, values filled like the steps
            'timeout_seconds' => $action->timeout_seconds,
            'requires_pin' => $action->usesPin($tx->account_type),
            'number' => $tx->customer_number,
            'amount' => (float) $tx->amount,
            ...static::jobGuards(),
            // An "ask_user" rule: how long the phone keeps the USSD open for staff's answer,
            // and the answer they chose already (Send again).
            'ask_seconds' => (int) config('agents.jobs.ask_seconds', 90),
            'ask_reply' => $tx->ask_reply,
            ...($offerAction ? OfferChecks::jobFor($tx, $offerAction) : []),
            // The PIN is NOT stored here — AgentMessenger adds it only to the broadcast.
        ], $msgId);

        Transaction::whereKey($tx->id)->where('status', Transaction::PENDING)->update([   // not over a quick "The phone got it"
            'status_reason' => $message->error ? 'Phone not reached yet — will retry delivery.' : 'Sent to ' . $pick['phone']->nickname . ' · SIM ' . $sim->slot,
        ]);

        return $tx->refresh();
    }

    /** How long the phone waits for a silent USSD, and that it must ask before it dials (startJob). */
    public static function jobGuards(): array
    {
        return [
            'step_wait_seconds' => (int) config('agents.jobs.step_wait_seconds', 25),
            'final_wait_seconds' => (int) config('agents.jobs.final_wait_seconds', 45),
            'confirm_start' => true,
        ];
    }

    /** Surely not dialed yet: still on its way, or in the line of a phone that asks before it dials. */
    public function notDialed(Transaction $tx): bool
    {
        if ($tx->job_tries > 0 || ! in_array($tx->status, [Transaction::PENDING, Transaction::PROCESSING], true)) {
            return false;
        }

        // An older app never asks: with it, "not asked" says nothing.
        return $tx->job_msg_id === null || Transaction::where('agent_device_id', $tx->agent_device_id)
            ->where('job_tries', '>', 0)->where('created_at', '>=', now()->subDays(7))->exists();
    }

    protected function twinRunning(Transaction $tx): ?Transaction
    {
        return Transaction::where('kind', Transaction::KIND_REQUEST)->whereKeyNot($tx->id)
            ->where('product_id', $tx->product_id)->where('customer_number', $tx->customer_number)->where('amount', $tx->amount)
            ->where('created_at', '>=', now()->subDay())->whereNotNull('job_msg_id')
            ->whereIn('status', [Transaction::PENDING, Transaction::PROCESSING, Transaction::WAITING])
            ->orderBy('id')->first();
    }

    // ── From the phone ──────────────────────────────────────────────────

    /**
     * "May I dial this now?" — asked by the phone right before every dial. No when the
     * job isn't ours to run any more (sent again as another job, resolved, cancelled,
     * confirmed by its SMS), is too old, or had its two tries. Asking twice for the
     * same try (a lost answer) is fine: it hasn't dialed yet.
     *
     * @return array{go: bool, reason: ?string}|null null: no such job for this phone
     */
    public function startJob(AgentDevice $phone, string $msgId, int $attempt = 0): ?array
    {
        $no = fn (string $why) => ['go' => false, 'reason' => $why];
        $job = AgentMessage::where('msg_id', $msgId)->where('agent_device_id', $phone->id)->where('type', 'job.assign')->first();
        if (! $job) {
            return null;
        }
        if ($check = \App\Models\BalanceCheck::where('msg_id', $msgId)->first()) {
            return $check->status === \App\Models\BalanceCheck::PENDING ? ['go' => true, 'reason' => null] : $no('The balance check is over');
        }

        if ($offers = OfferChecks::find($phone, ['msg_id' => $msgId])) {
            return app(OfferChecks::class)->mayDial($offers, $attempt);
        }

        return DB::transaction(function () use ($phone, $msgId, $attempt, $job, $no) {
            $tx = Transaction::where('job_msg_id', $msgId)->where('agent_device_id', $phone->id)->lockForUpdate()->first();
            if (! $tx) {
                return $no('It was sent again or cancelled meanwhile');
            }
            if (! in_array($tx->status, [Transaction::PENDING, Transaction::PROCESSING, Transaction::REVIEW], true)) {
                return $no('It is already ' . Transaction::statusLabel($tx->status));
            }
            if ($attempt > 1 || $attempt + 1 < $tx->job_tries) {
                return $no('It was tried already');
            }
            if ($job->created_at->lt(now()->subSeconds((int) config('agents.jobs.max_running_seconds', 900)))) {
                return $no('It waited too long, the customer may be gone');
            }

            $from = $tx->status;
            $again = $tx->job_tries === $attempt + 1;
            $tx->update([
                'status' => Transaction::PROCESSING,
                'processing_at' => $tx->processing_at ?? now(),
                'job_started_at' => now(), 'job_tries' => $attempt + 1,
                'job_asked_at' => null, 'job_alive_at' => now(),
                'status_reason' => 'USSD action running on the phone',
            ]);
            if (! $again) {
                $this->event($tx, $from, $tx->status, null, $attempt === 0 ? 'The phone dials now' : 'The phone dials again (second and last try)');
            }

            return ['go' => true, 'reason' => null];
        });
    }

    /**
     * The phone has the job: app-received, or anything later it says about it. Also when that
     * came late and the request already went to Check as "not confirmed" (never processed yet).
     */
    public function markProcessing(AgentMessage $jobMessage): void
    {
        $tx = Transaction::where('job_msg_id', $jobMessage->msg_id)->first();
        if (! $tx || ! static::notTakenYet($tx)) {
            return;
        }
        try {
            $this->transition($tx, [$tx->status], Transaction::PROCESSING, null, 'Phone received the job', [
                'processing_at' => now(), 'job_asked_at' => null, 'job_alive_at' => null,
                'status_reason' => 'The phone got it',
            ]);
        } catch (TransactionException) {
            // It moved on in the same moment (its result came).
        }
    }

    protected static function notTakenYet(Transaction $tx): bool
    {
        return $tx->status === Transaction::PENDING || ($tx->status === Transaction::REVIEW && $tx->processing_at === null);
    }

    /**
     * "app-job-status" { msg_id | transaction, state: queued|running|done|unknown, position?, note? }:
     * the phone's answer to "job.status", or sent by itself when a job waits in its
     * line or starts running. Queued / running keeps the job alive (POS shows it);
     * unknown (the phone has no such job) sends it to Check. A note says why it waits
     * ("Connection problem — trying again in 5 s (1/1)": put back in its line).
     */
    public function applyJobStatus(AgentDevice $phone, array $data): ?Transaction
    {
        $msgId = is_string($data['msg_id'] ?? null) ? $data['msg_id'] : null;
        $tx = Transaction::where('agent_device_id', $phone->id)
            ->when($msgId, fn ($q) => $q->where('job_msg_id', $msgId),
                fn ($q) => $q->where('reference', (string) ($data['transaction'] ?? '-')))
            ->first();

        if (! $tx && ($offers = OfferChecks::find($phone, $data))) {
            app(OfferChecks::class)->progress($offers, $data);

            return null;
        }

        $state = $data['state'] ?? null;
        if (! $tx || ! in_array($state, ['queued', 'running', 'done', 'unknown'], true)) {
            return $tx;
        }

        // It queues / runs the job, so it has it, even if its app-received got lost on the way.
        // Only by the job's own id: a reference alone may mean an earlier try.
        if ($state !== 'unknown' && $msgId && static::notTakenYet($tx)) {
            $this->messenger->ack($phone, $msgId, 'status');
            $tx->refresh();
        }

        // The phone has no such job (app reinstalled, data cleared …): staff check.
        if ($state === 'unknown') {
            if ($tx->status === Transaction::PROCESSING) {
                return $this->transition($tx, [Transaction::PROCESSING], Transaction::REVIEW, null, 'Phone has no record of the job', [
                    'job_asked_at' => null,
                    'status_reason' => 'The phone has no record of this job. Check the wallet, then Resolve, or Send again if the money did not go.',
                ]);
            }

            return $tx;
        }

        $position = (int) ($data['position'] ?? 0);
        $note = is_string($data['note'] ?? null) ? trim(mb_substr($data['note'], 0, 120)) : '';
        $reason = match ($state) {
            'queued' => 'Waiting in the phone\'s line' . ($position > 0 ? " (#{$position})" : '') . ($note !== '' ? " — {$note}" : ''),
            'running' => 'USSD action running on the phone',
            default => 'The phone finished it, its result is on the way',
        };
        $alive = ['job_asked_at' => null, 'job_alive_at' => now(), 'status_reason' => $reason];
        // A try put back in the line ("retry" rule) sends its USSD screens once: keep them.
        $tried = array_intersect_key(static::phoneSaid(['screens' => $data['screens'] ?? null]), ['screens' => 1]);

        // Lost connection sent it to Check, but it is still on the phone: back to processing.
        if ($tx->status === Transaction::REVIEW && $tx->processing_at) {
            try {
                return $this->transition($tx, [Transaction::REVIEW], Transaction::PROCESSING, null, $reason, $alive, $tried);
            } catch (TransactionException) {
                return $tx->fresh();
            }
        }

        if ($tx->status === Transaction::PROCESSING) {
            if ($tx->status_reason !== $reason || $tried) {
                $this->event($tx, $tx->status, $tx->status, null, $reason, $tried);
            }
            $tx->update($alive);
        }

        return $tx;
    }

    /**
     * "app-need-input" { msg_id, input_id, screen, seconds }: an "ask_user" rule fits
     * the screen (an offer list instead of the recharge). The phone keeps the USSD
     * open; the popup (Livewire AskStaff) asks staff. Sent again with the same
     * input_id until it is answered, so a repeat changes nothing.
     */
    public function askStaff(AgentDevice $phone, array $data): ?Transaction
    {
        $msgId = $data['msg_id'] ?? null;
        $askId = $data['input_id'] ?? null;
        $screen = $data['screen'] ?? null;
        if (! is_string($msgId) || ! is_string($askId) || $askId === '' || strlen($askId) > 64 || ! is_string($screen) || trim($screen) === '') {
            return null;
        }

        return DB::transaction(function () use ($phone, $msgId, $askId, $screen, $data) {
            $tx = Transaction::where('agent_device_id', $phone->id)->where('job_msg_id', $msgId)->lockForUpdate()->first();
            if (! $tx || ! in_array($tx->status, [Transaction::PENDING, Transaction::PROCESSING, Transaction::REVIEW], true)) {
                return $tx;
            }
            // The same question again. Lost connection may have put it in Check: it is alive.
            if ($tx->ask_id === $askId && $tx->status === Transaction::PROCESSING) {
                return $tx;
            }

            $from = $tx->status;
            $new = $tx->ask_id !== $askId;
            $tx->update([
                'status' => Transaction::PROCESSING,
                'processing_at' => $tx->processing_at ?? now(),
                'job_asked_at' => null, 'job_alive_at' => now(),
                'status_reason' => 'The phone shows a list: choose an option',
            ] + ($new ? [
                'ask_id' => $askId,
                'ask_screen' => mb_substr($screen, 0, 2000),
                'ask_until' => now()->addSeconds(max(10, min(300, (int) ($data['seconds'] ?? 90)))),
                'ask_answer' => null,
            ] : []));
            $this->event($tx, $from, $tx->status, null, 'The phone shows a list and asks staff', ['response' => mb_substr($screen, 0, 2000)]);

            return $tx;
        });
    }

    /** Staff's answer to the phone's question; null = choose nothing, close the USSD. The first one counts. */
    public function answerPhone(Transaction $tx, User $by, string $askId, ?string $value): Transaction
    {
        if ($value !== null && ($value = UssdMenu::clean($value)) === null) {
            throw new TransactionException('Type the option\'s number.');
        }

        $tx = DB::transaction(function () use ($tx, $by, $askId, $value) {
            $fresh = Transaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();
            if ($fresh->ask_id !== $askId || $fresh->status !== Transaction::PROCESSING || $fresh->ask_until?->isPast()) {
                throw new TransactionException('Too late: the phone is not waiting any more. Use Send again and choose the option there.');
            }
            if ($fresh->ask_answer !== null) {
                throw new TransactionException('Someone answered it already.');
            }

            $label = $value !== null ? (UssdMenu::options($fresh->ask_screen)[$value] ?? null) : null;
            $fresh->update(['ask_answer' => (string) $value, 'status_reason' => $value === null ? 'Closing the USSD on the phone' : "Option {$value} sent to the phone"]);
            $this->event($fresh, $fresh->status, $fresh->status, $by, $value === null
                ? 'Chose nothing: the phone closes the USSD'
                : "Chose option {$value}" . ($label ? ": {$label}" : ''));

            return $fresh;
        });

        if ($phone = AgentDevice::find($tx->agent_device_id)) {
            $this->messenger->send($phone, 'job.input', ['job_msg_id' => $tx->job_msg_id, 'input_id' => $askId, 'value' => $value]);
        }

        return $tx;
    }

    /** The job could not be delivered (no app-received after retries). */
    public function deliveryFailed(AgentMessage $jobMessage): void
    {
        app(OfferChecks::class)->deliveryFailed($jobMessage->msg_id);
        $tx = Transaction::where('job_msg_id', $jobMessage->msg_id)->first();
        if ($tx && $tx->status === Transaction::PENDING) {
            // The phone *might* have it — never send it to another SIM by itself.
            $this->transition($tx, [Transaction::PENDING], Transaction::REVIEW, null, 'Phone did not confirm the job', [
                'status_reason' => 'The phone did not confirm it got the job. Check the phone, then mark successful / failed or send again.',
            ]);
        }
    }

    /**
     * USSD result from the phone.
     *
     * @param  array{msg_id?: string, transaction?: string, status: string, response?: string, trx_id?: string, balance?: mixed, reason?: string}  $data
     */
    public function applyResult(AgentDevice $phone, array $data): ?Transaction
    {
        // A "check balance" job (BalanceChecks), not a request.
        if (app(BalanceChecks::class)->applyResult($data)) {
            return null;
        }
        if ($offers = OfferChecks::find($phone, $data)) {
            app(OfferChecks::class)->applyResult($offers, $data);

            return null;
        }

        // By the job's own id: after Send again an older job's late answer must not end the new one.
        $msgId = is_string($data['msg_id'] ?? null) ? $data['msg_id'] : null;
        $tx = Transaction::query()
            ->where('agent_device_id', $phone->id)
            ->when($msgId, fn ($q) => $q->where('job_msg_id', $msgId),
                fn ($q) => $q->where('reference', (string) ($data['transaction'] ?? '-')))
            ->first();
        if (! $tx && $msgId) {
            return $this->olderResult($phone, $msgId, $data);
        }

        $status = match ($data['status'] ?? null) {
            'success', 'successful' => Transaction::SUCCESSFUL,
            'failed', 'fail' => Transaction::FAILED,
            'waiting', 'pending', 'underprocess' => Transaction::WAITING,
            default => null,
        };

        // It ended at a list nobody answered (older apps say it in the reason): no SMS will
        // come, so not "waiting" but Check, where Send again can carry the option.
        $unanswered = ! empty($data['asked']) || str_starts_with((string) ($data['reason'] ?? ''), 'Needs staff input');
        if ($unanswered && $status === Transaction::WAITING) {
            $status = Transaction::REVIEW;
        }

        // Everything the phone said goes on the timeline, also a result that comes too late to count.
        $said = static::phoneSaid($data);

        if (! $tx) {
            return null;
        }
        if (! $status || ! in_array($tx->status, [Transaction::PENDING, Transaction::PROCESSING, Transaction::WAITING, Transaction::REVIEW], true)) {
            $this->event($tx, $tx->status, $tx->status, null,
                'Phone result "' . mb_substr((string) ($data['status'] ?? '?'), 0, 20) . '" came, not used: this is already ' . Transaction::statusLabel($tx->status), $said);

            return $tx;
        }

        $changes = [
            'response' => isset($data['response']) ? mb_substr((string) $data['response'], 0, 2000) : $tx->response,
            'status_reason' => isset($data['reason']) ? mb_substr((string) $data['reason'], 0, 250) : null,
            'processing_at' => $tx->processing_at ?? now(),
            'job_started_at' => null,   // it reported: no longer running
        ];
        if ($unanswered && filled($data['response'] ?? null)) {
            $changes['ask_screen'] = mb_substr((string) $data['response'], 0, 2000);
        }
        if (! empty($data['trx_id'])) {
            $changes['trx_id'] = mb_substr((string) $data['trx_id'], 0, 40);
        }
        $expectedFee = $tx->fee !== null ? (float) $tx->fee : $tx->action?->expectedFee((float) $tx->amount);
        // The fee the wallet wrote on the last USSD screen ("… Fee Tk 5.00 …"): the phone's, else read here.
        $screenFee = isset($data['fee']) && is_numeric($data['fee']) ? (float) $data['fee'] : null;
        if ($screenFee === null && isset($data['response'])) {
            $screenFee = app(WalletSmsParser::class)->parse((string) $data['response'])['fee'] ?? null;
        }
        if (isset($data['balance']) && is_numeric($data['balance'])) {
            $changes['balance_after'] = round((float) $data['balance'], 2);
            [$changes['commission'], $fee] = Transaction::splitChange($tx->balance_before, $data['balance'], $tx->amount, $tx->direction, $screenFee, null, $expectedFee);
            if (! $tx->fee_manual) {
                $changes['fee'] = $fee;
            }
            $tx->account?->setBalance($data['balance'], 'app');
        } elseif ($status === Transaction::SUCCESSFUL && $tx->fee === null && ($screenFee ?? $expectedFee)) {
            $changes['fee'] = $screenFee ?? $expectedFee;   // no balance: the screen's fee, else the one we know it takes
        }
        if (! in_array($status, [Transaction::WAITING, Transaction::REVIEW], true)) {
            $changes['completed_at'] = now();
        }

        try {
            $note = $unanswered ? 'No option was chosen on the phone\'s list' : 'Phone result: ' . $status;

            return $this->transition($tx, [$tx->status], $status, null, $note, $changes, $said);
        } catch (TransactionException) {
            // It moved on meanwhile (an SMS confirmed it): keep what the phone said anyway.
            $tx = $tx->fresh();
            $this->event($tx, $tx->status, $tx->status, null, 'Phone result "' . $status . '" came, not used: this is already ' . Transaction::statusLabel($tx->status), $said);

            return $tx;
        }
    }

    /**
     * The answer of an earlier try, after the request was sent again. It never ends the
     * new try. When it says the money went, the new one is stopped if it can still be:
     * marked successful, so the phone is refused when it asks to dial.
     */
    protected function olderResult(AgentDevice $phone, string $msgId, array $data): ?Transaction
    {
        $job = AgentMessage::where('msg_id', $msgId)->where('agent_device_id', $phone->id)->where('type', 'job.assign')->first();
        $tx = $job ? Transaction::find($job->payload['transaction_id'] ?? 0) : null;
        if (! $tx) {
            return null;
        }

        // The phone sends a result again when our reply got lost: once is enough.
        if ($tx->events()->where('created_at', '>=', $job->created_at)->get()->contains(fn ($e) => ($e->data['older_job'] ?? null) === $msgId)) {
            return $tx;
        }

        $said = ['older_job' => $msgId] + static::phoneSaid($data);
        if (! in_array($data['status'] ?? null, ['success', 'successful'], true)) {
            $this->event($tx, $tx->status, $tx->status, null, 'An earlier try answered late: "' . mb_substr((string) ($data['status'] ?? '?'), 0, 20) . '"', $said);

            return $tx;
        }

        $running = $tx->job_started_at !== null;
        try {
            if ($running) {
                throw new TransactionException('running');
            }
            $tx = $this->transition($tx, [Transaction::PENDING, Transaction::PROCESSING, Transaction::WAITING, Transaction::REVIEW, Transaction::FAILED], Transaction::SUCCESSFUL, null, 'An earlier try had gone through', [
                'response' => isset($data['response']) ? mb_substr((string) $data['response'], 0, 2000) : $tx->response,
                'trx_id' => filled($data['trx_id'] ?? null) ? mb_substr((string) $data['trx_id'], 0, 40) : $tx->trx_id,
                'status_reason' => null, 'completed_at' => now(),
            ], $said);
        } catch (TransactionException) {
            $tx = $tx->fresh();
            $this->event($tx, $tx->status, $tx->status, null, 'An earlier try had gone through too', $said);
        }
        $this->alertStaff("{$tx->reference} (৳" . static::amountText($tx->amount) . '): an earlier try had gone through after it was sent again. Check the wallet that it did not go twice.');

        return $tx;
    }

    protected function alertStaff(string $message): void
    {
        try {
            \App\Notifications\AdminAlert::toHoldersOf('transaction.manage', mb_substr($message, 0, 250), route('admin.transactions.pos'), 'warning');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * The phone said "failed", then the wallet's SMS says it went. Back to Check with the
     * SMS on it: staff may have told the customer already, so a person decides.
     */
    public function failedButPaid(Transaction $tx, array $parsed, int $phoneSmsId, string $body): Transaction
    {
        $tx = $this->transition($tx, [Transaction::FAILED], Transaction::REVIEW, null, 'The wallet SMS says it went', [
            'trx_id' => $parsed['trx_id'] ?? $tx->trx_id,
            'sms_body' => mb_substr($body, 0, 2000), 'phone_sms_id' => $phoneSmsId, 'completed_at' => null,
            'status_reason' => 'It was marked failed, but the wallet SMS says the money went. Do not send again. Mark it successful, or failed if the SMS is not for this.',
        ], ['sms' => mb_substr($body, 0, 2000), 'sms_id' => $phoneSmsId]);
        $this->alertStaff("{$tx->reference} (৳" . static::amountText($tx->amount) . ') was marked failed, but the wallet SMS says it went. Check it, do not send it again.');

        return $tx;
    }

    /**
     * The phone's whole answer, for the timeline: the last screen, the reason,
     * every USSD screen of the session (PIN never in it) and what it read.
     */
    protected static function phoneSaid(array $data): array
    {
        $screens = collect(is_array($data['screens'] ?? null) ? $data['screens'] : [])
            ->filter(fn ($s) => is_string($s) && trim($s) !== '')
            ->take(30)->map(fn ($s) => mb_substr($s, 0, 500))->values()->all();

        return array_filter([
            'phone_status' => isset($data['status']) ? mb_substr((string) $data['status'], 0, 20) : null,
            'response' => isset($data['response']) ? mb_substr((string) $data['response'], 0, 2000) : null,
            'reason' => isset($data['reason']) ? mb_substr((string) $data['reason'], 0, 250) : null,
            'screens' => $screens ?: null,
            'trx_id' => isset($data['trx_id']) ? mb_substr((string) $data['trx_id'], 0, 40) : null,
            'balance' => isset($data['balance']) && is_numeric($data['balance']) ? (float) $data['balance'] : null,
            'fee' => isset($data['fee']) && is_numeric($data['fee']) ? (float) $data['fee'] : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    // ── From SMS ────────────────────────────────────────────────────────

    /**
     * $accountBefore: the account's balance just before this SMS. If the
     * phone already reported this same balance (job result), the SMS adds
     * nothing new, so the balance taken when the job was sent is used.
     */
    public function confirmFromSms(Transaction $tx, array $parsed, int $phoneSmsId, string $body, ?int $smsRuleId = null, ?float $accountBefore = null): Transaction
    {
        $before = $accountBefore !== null && ($parsed['balance'] === null || round($accountBefore, 2) !== round((float) $parsed['balance'], 2))
            ? $accountBefore
            : $tx->balance_before;
        [$commission, $fee] = Transaction::splitChange($before, $parsed['balance'] ?? $tx->balance_after, $tx->amount, $tx->direction,
            $parsed['fee'] ?? null, $parsed['commission'] ?? null, $tx->fee !== null ? (float) $tx->fee : $tx->action?->expectedFee((float) $tx->amount));
        if ($tx->fee_manual) {
            $fee = $tx->fee;
        }

        // A late SMS (the wallet told a newer balance since) never takes the balance back.
        if (! empty($parsed['balance']) && empty($parsed['late'])) {
            $tx->account?->setBalance($parsed['balance'], 'sms', \App\Models\PhoneSms::find($phoneSmsId)?->received_at);
        }

        return $this->transition($tx, [Transaction::PENDING, Transaction::PROCESSING, Transaction::WAITING, Transaction::REVIEW], Transaction::SUCCESSFUL, null, 'Confirmed by SMS', [
            'trx_id' => $parsed['trx_id'] ?? $tx->trx_id,
            'balance_before' => $before,
            'balance_after' => $parsed['balance'] ?? $tx->balance_after,
            'commission' => $commission ?? $tx->commission,
            'fee' => $fee ?? $tx->fee,
            'sms_body' => mb_substr($body, 0, 2000),
            'phone_sms_id' => $phoneSmsId,
            'sms_rule_id' => $smsRuleId ?? $tx->sms_rule_id,
            'completed_at' => now(),
            'status_reason' => null,
        ], ['sms' => mb_substr($body, 0, 2000), 'sms_id' => $phoneSmsId]);
    }

    /**
     * The wallet SMS of a request the phone already finished (its USSD said
     * "successful" first). Nothing changes status: the SMS is linked, and fills
     * what the USSD screen didn't give (fee, TrxID, balance).
     */
    /**
     * The operator gave the money back for this request (refund SMS): it failed.
     * Not yet final → Check, for staff to mark failed. Already successful → kept
     * (its money and khata are booked) but flagged, so staff see it.
     */
    public function refundedBySms(Transaction $tx, array $parsed, string $body): Transaction
    {
        $reason = 'Operator refunded it — the recharge failed' . (! empty($parsed['trx_id']) ? " ({$parsed['trx_id']})" : '') . '. Check, then mark it failed.';

        $sms = ['sms' => mb_substr($body, 0, 2000)] + array_filter(['trx_id' => $parsed['trx_id'] ?? null]);
        if ($tx->status !== Transaction::SUCCESSFUL && $this->toCheck($tx, 'Refund SMS from the operator', mb_substr($reason, 0, 250), $sms)) {
            return $tx->fresh();
        }

        $tx = $tx->fresh();
        $tx->update(['flag_reason' => mb_substr($reason, 0, 500)]);
        $this->event($tx, $tx->status, $tx->status, null, 'Refund SMS from the operator', $sms);

        return $tx;
    }

    public function attachSmsToDone(Transaction $tx, array $parsed, int $phoneSmsId, string $body, ?int $smsRuleId = null): Transaction
    {
        $changes = [
            'sms_body' => mb_substr($body, 0, 2000),
            'phone_sms_id' => $phoneSmsId,
            'sms_rule_id' => $smsRuleId ?? $tx->sms_rule_id,
        ];
        if ($tx->trx_id === null && ! empty($parsed['trx_id'])) {
            $changes['trx_id'] = $parsed['trx_id'];
        }
        if ($tx->balance_after === null && isset($parsed['balance'])) {
            $changes['balance_after'] = $parsed['balance'];
        }
        // The wallet's own word on the fee beats an estimate; a fee staff typed stays.
        if (! $tx->fee_manual && isset($parsed['fee']) && $parsed['fee'] !== null) {
            $changes['fee'] = round((float) $parsed['fee'], 2) ?: null;
        }

        $tx->update($changes);
        $this->event($tx, $tx->status, $tx->status, null, 'Wallet SMS matched', array_filter([
            'sms' => mb_substr($body, 0, 2000),
            'sms_id' => $phoneSmsId,
            'fee' => $changes['fee'] ?? null,
            'trx_id' => $parsed['trx_id'] ?? null,
        ], fn ($v) => $v !== null));

        return $tx->refresh();
    }

    /** Money came into one of our wallet accounts ("cash out received" …), caught by an SMS rule. */
    public function createCashOut(array $parsed, ?\App\Models\AgentSimService $account, ?int $walletId, int $phoneSmsId, string $body, ?\App\Models\SmsRule $rule = null, ?string $flagReason = null): ?Transaction
    {
        if (! empty($parsed['trx_id']) && Transaction::where('kind', Transaction::KIND_CASH_OUT)->where('trx_id', $parsed['trx_id'])->exists()) {
            return null;   // same SMS seen before
        }

        [$commission, $fee] = Transaction::splitChange($parsed['balance_before'] ?? null, $parsed['balance'] ?? null, $parsed['amount'], '+',
            $parsed['fee'] ?? null, $parsed['commission'] ?? null);

        // Staff added it by hand (no SMS came in time): the SMS completes that entry.
        if ($manual = $this->manualMatch($account, $walletId, $parsed)) {
            [$commission, $fee] = Transaction::splitChange($manual->balance_before, $parsed['balance'] ?? null, $parsed['amount'], '+',
                $parsed['fee'] ?? null, $parsed['commission'] ?? null);
            $manual->update(array_filter([
                'trx_id' => $parsed['trx_id'] ?? null,
                'customer_number' => $manual->customer_number ?? ($parsed['number'] ?? null),
                'profile_id' => $manual->profile_id ?? (! empty($parsed['number'])
                    ? app(\App\Services\Customers\CustomerBook::class)->match($parsed['number'], $rule?->product, $walletId)?->id : null),
                'balance_after' => $parsed['balance'] ?? null,
                'commission' => $commission,
                'fee' => $manual->fee_manual ? null : $fee,
                'sms_body' => mb_substr($body, 0, 2000),
                'phone_sms_id' => $phoneSmsId,
                'sms_rule_id' => $rule?->id,
                'flag_reason' => $flagReason ? mb_substr($flagReason, 0, 500) : null,
            ], fn ($v) => $v !== null));
            $this->event($manual, $manual->status, $manual->status, null, 'SMS arrived for this hand entry' . ($flagReason ? " · CHECK: {$flagReason}" : ''));

            return $manual;
        }

        // Who sent it: the customer whose wallet number this is.
        $profile = ! empty($parsed['number']) ? app(\App\Services\Customers\CustomerBook::class)->match($parsed['number'], $rule?->product, $walletId) : null;

        return DB::transaction(function () use ($parsed, $account, $walletId, $phoneSmsId, $body, $rule, $flagReason, $commission, $fee, $profile) {
            $sim = $account?->sim;
            $tx = Transaction::create([
                'reference' => $this->newReference(),
                'kind' => Transaction::KIND_CASH_OUT,
                'direction' => '+',
                'status' => Transaction::UNSETTLED,
                'service_id' => $walletId,
                'customer_number' => $parsed['number'] ?? null,
                'amount' => $parsed['amount'],
                'agent_sim_service_id' => $account?->id,
                'agent_device_id' => $sim?->agent_device_id,
                'slot' => $sim?->slot,
                'account_number' => $account?->account_number ?? $sim?->msisdn,
                'trx_id' => $parsed['trx_id'] ?? null,
                'balance_before' => $parsed['balance_before'] ?? null,
                'balance_after' => $parsed['balance'] ?? null,
                'commission' => $commission,
                'fee' => $fee,
                'sms_body' => mb_substr($body, 0, 2000),
                'phone_sms_id' => $phoneSmsId,
                'sms_rule_id' => $rule?->id,
                'product_id' => $rule?->product_id,
                'channel' => 'sms',
                'flag_reason' => $flagReason ? mb_substr($flagReason, 0, 500) : null,
            ] + $this->customerFields($profile));
            $this->event($tx, null, Transaction::UNSETTLED, null, ($rule ? "{$rule->name} [{$rule->code}]" : 'Cash out received') . ' (SMS)'
                . ($flagReason ? " · CHECK: {$flagReason}" : ''));

            return $tx;
        });
    }

    /**
     * Money that came in from another of our own SIMs (staff moved balance):
     * a money-in row, settled at once with no cash given — no customer to pay,
     * no shop, so the cash drawer doesn't move. Null when already recorded.
     */
    public function createOwnTransferIn(array $parsed, ?\App\Models\AgentSimService $account, int $walletId, int $phoneSmsId, string $body,
        ?\App\Models\SmsRule $rule, \App\Models\AgentSimService $from, ?string $flagReason = null, ?\DateTimeInterface $at = null): ?Transaction
    {
        if (! empty($parsed['trx_id']) && Transaction::where('kind', Transaction::KIND_CASH_OUT)->where('trx_id', $parsed['trx_id'])->exists()) {
            return null;   // same SMS seen before
        }
        [$commission, $fee] = Transaction::splitChange($parsed['balance_before'] ?? null, $parsed['balance'] ?? null, $parsed['amount'], '+',
            $parsed['fee'] ?? null, $parsed['commission'] ?? null);
        $note = 'From our own SIM ' . static::accountLabel($from->loadMissing('sim.agentDevice')) . ' — no cash given';
        $at = $at ? \Illuminate\Support\Carbon::instance($at) : now();

        return DB::transaction(function () use ($parsed, $account, $walletId, $phoneSmsId, $body, $rule, $flagReason, $commission, $fee, $note, $at) {
            $sim = $account?->sim;
            $tx = Transaction::create([
                'reference' => $this->newReference(),
                'kind' => Transaction::KIND_CASH_OUT,
                'direction' => '+',
                'status' => Transaction::SETTLED,
                'status_reason' => mb_substr($note, 0, 250),
                'service_id' => $walletId,
                'customer_number' => $parsed['number'] ?? null,
                'amount' => $parsed['amount'],
                'agent_sim_service_id' => $account?->id,
                'agent_device_id' => $sim?->agent_device_id,
                'slot' => $sim?->slot,
                'account_number' => $account?->account_number ?? $sim?->msisdn,
                'trx_id' => $parsed['trx_id'] ?? null,
                'balance_before' => $parsed['balance_before'] ?? null,
                'balance_after' => $parsed['balance'] ?? null,
                'commission' => $commission,
                'fee' => $fee,
                'sms_body' => mb_substr($body, 0, 2000),
                'phone_sms_id' => $phoneSmsId,
                'sms_rule_id' => $rule?->id,
                'product_id' => $rule?->product_id,
                'channel' => 'sms',
                'flag_reason' => $flagReason ? mb_substr($flagReason, 0, 500) : null,
                'settled_at' => $at,
            ]);
            $tx->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
            $this->event($tx, null, Transaction::SETTLED, null, $note . ($flagReason ? " · CHECK: {$flagReason}" : ''));

            return $tx;
        });
    }

    /**
     * Staff choose which SIM runs it (Send, Send again): an account id, or
     * '' = Auto (the best ready SIM). Only while no phone has it.
     */
    public function chooseSim(Transaction $tx, string $runOn, ?User $by = null): Transaction
    {
        $tx = $tx->fresh();
        if (! in_array($tx->status, [Transaction::REQUESTED, Transaction::FAILED, Transaction::REVIEW], true)
            && ! ($tx->status === Transaction::PENDING && $tx->job_msg_id === null)) {
            throw new TransactionException('A phone already has it — the SIM can no longer be changed.');
        }
        $id = $runOn === '' ? null : $this->simFor((int) $runOn, $tx->service_id, $tx->customer_number)->id;
        if ($id === $tx->preferred_account_id) {
            return $tx;
        }
        $label = fn (?int $accountId) => $accountId ? static::accountLabel(\App\Models\AgentSimService::with('sim.agentDevice')->find($accountId)) : 'Auto';
        $this->event($tx, $tx->status, $tx->status, $by, 'Run on: ' . $label($tx->preferred_account_id) . ' → ' . $label($id));
        $tx->update(['preferred_account_id' => $id]);

        return $tx;
    }

    /** An account of this wallet that may send to this number (not the number itself). */
    protected function simFor(int $accountId, ?int $walletId, ?string $toNumber): \App\Models\AgentSimService
    {
        $account = \App\Models\AgentSimService::with('service')->find($accountId);
        if (! $account || $account->service_id !== $walletId) {
            throw new TransactionException('That SIM has no ' . (\App\Models\Service::find($walletId)?->name ?? 'such') . ' account.');
        }
        if (\App\Models\AgentSimService::ownByNumber($walletId, $toNumber)?->id === $account->id) {
            throw new TransactionException('That SIM is the number it goes to — choose another SIM.');
        }

        return $account;
    }

    /**
     * Paid / Due — or, when the number is one of our own SIMs of this wallet,
     * always "own transfer": balance moved between our SIMs is not a sale.
     *
     * @return array{0: string, 1: ?\App\Models\AgentSimService} [payment, our receiving account]
     */
    protected function paymentFor(Transaction $tx, string $payment): array
    {
        $own = $tx->isRequest() ? \App\Models\AgentSimService::ownByNumber($tx->service_id, $tx->customer_number) : null;
        if ($own) {
            return [Transaction::PAY_TRANSFER, $own];
        }
        if ($payment === Transaction::PAY_TRANSFER) {
            throw new TransactionException('Own transfer is only for a number that is one of our own SIMs.');
        }
        if (! in_array($payment, [Transaction::PAY_PAID, Transaction::PAY_DUE], true)) {
            throw new TransactionException('Choose Paid or Due.');
        }

        return [$payment, null];
    }

    /** Our own send money arrived on another of our SIMs (its "received" SMS): noted on the request. */
    public function noteReceivedOnOwnSim(Transaction $tx, ?\App\Models\AgentSimService $to, array $parsed): void
    {
        if ($tx->trx_id === null && ! empty($parsed['trx_id'])) {
            $tx->update(['trx_id' => $parsed['trx_id']]);
        }
        $this->event($tx, $tx->status, $tx->status, null, 'Received on our own SIM'
            . ($to ? ' ' . static::accountLabel($to->loadMissing('sim.agentDevice')) : '')
            . (! empty($parsed['trx_id']) ? " · TrxID {$parsed['trx_id']}" : ''));
    }

    // ── Staff actions (all need the action PIN) ─────────────────────────

    /** Optionally records who the customer was (Master profile). */
    /**
     * @param  float|null  $paidOut  cash given to the customer (1000 in, ৳985 given); null = the service's rules
     * @param  string|null  $said  the number the customer said (last 3 digits or more), where it is hidden
     */
    public function settle(Transaction $tx, User $by, ?string $pin, ?int $profileId = null, ?float $paidOut = null, ?string $said = null): Transaction
    {
        $this->pin->verify($by, $pin);
        $this->checkSaidNumber($tx, $by, $said);
        if ($tx->fresh()->needsCheck()) {
            throw new TransactionException('Check this cash out first (*247# balance) — mark it Genuine or Fake.');
        }
        if (! $tx->shop_id) {
            Shops::mustPick();   // the shop giving the cash takes it
        }
        $profile = $profileId ? \App\Models\Profile::find($profileId) : null;   // 0 = none

        if ($paidOut !== null && $paidOut < 0) {
            throw new TransactionException('Cash given can\'t be below zero.');
        }
        $paidOut = round($paidOut ?? ($tx->product?->payoutFor((float) $tx->amount) ?? (float) $tx->amount), 2);

        return $this->transition($tx, [Transaction::UNSETTLED], Transaction::SETTLED, $by,
            'Settled · gave ৳' . number_format($paidOut, 2) . ($profile ? " · {$profile->display_name}" : ''), [
            'charged' => $paidOut,
            'settled_by' => $by->id, 'settled_at' => now(),
        ] + ($profile ? ['profile_id' => $profile->id, 'customer_name' => mb_substr($profile->display_name, 0, 100)] : [])
          + ($profileId === 0 ? ['profile_id' => null] : [])
          + ($tx->shop_id ? [] : ['shop_id' => Shops::forNew()]));   // came by SMS: the shop that gave the cash takes it
    }

    /**
     * The other shops don't see the number of a cash out: the customer must say
     * it. A few wrong tries stop it for a while, so it can't be guessed.
     *
     * @throws TransactionException when it doesn't match
     */
    public function checkSaidNumber(Transaction $tx, User $by, ?string $said): void
    {
        if (! $tx->hidesNumber($by)) {
            return;
        }
        if (strlen(preg_replace('/\D+/', '', (string) $said)) < 3) {
            throw new TransactionException('Enter the customer\'s number: at least the last 3 digits.');
        }
        $key = "cash-out-number:{$tx->id}:{$by->id}";
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new TransactionException('Too many wrong numbers. Try again in ' . (int) ceil(RateLimiter::availableIn($key) / 60) . ' minutes.');
        }
        if (! $tx->numberMatches((string) $said)) {
            RateLimiter::hit($key, 600);
            throw new TransactionException('This number does not match. Don\'t give the cash — ask the customer again.');
        }
        RateLimiter::clear($key);
    }

    /**
     * A doubtful cash out (SmsGuard) was checked on the wallet (*247#) and
     * the money is really there: it can be settled now, and its balance
     * becomes our balance again.
     */
    public function verifyCashOut(Transaction $tx, User $by, ?string $pin): Transaction
    {
        $this->pin->verify($by, $pin);

        return DB::transaction(function () use ($tx, $by) {
            $fresh = Transaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();
            if ($fresh->status !== Transaction::UNSETTLED || ! $fresh->needsCheck()) {
                throw new TransactionException('Nothing to check on this one.');
            }

            $fresh->update(['verified_by' => $by->id, 'verified_at' => now()]);
            $this->event($fresh, $fresh->status, $fresh->status, $by, 'Checked: genuine');

            $account = $fresh->agent_sim_service_id ? \App\Models\AgentSimService::find($fresh->agent_sim_service_id) : null;
            if ($account && $fresh->balance_after !== null && (! $account->balance_updated_at || $account->balance_updated_at->lte($fresh->created_at))) {
                $account->setBalance($fresh->balance_after, 'sms');
            }
            $sms = $fresh->phone_sms_id ? \App\Models\PhoneSms::find($fresh->phone_sms_id) : null;
            if ($sms) {
                $sms->forceFill(['flag' => null])->saveQuietly();
                app(SmsGuard::class)->learnSmsc($account, $sms->smsc);
            }

            return $fresh;
        });
    }

    /** A doubtful cash out was a fake SMS: no money came, it is closed. */
    public function rejectCashOut(Transaction $tx, User $by, ?string $pin, ?string $note = null): Transaction
    {
        $this->pin->verify($by, $pin);
        $tx = $this->transition($tx, [Transaction::UNSETTLED], Transaction::CANCELLED, $by, 'Fake SMS' . ($note ? " · {$note}" : ''), [
            'status_reason' => 'Fake SMS — no money came',
        ]);
        if ($tx->phone_sms_id) {
            \App\Models\PhoneSms::whereKey($tx->phone_sms_id)->update(['flag' => 'fake']);
        }

        return $tx;
    }

    // ── No SMS (wallet app, SMS lost): staff enter it by hand ───────────

    /**
     * Money came into one of our accounts but no SMS came (sent from the
     * wallet app …). A later SMS for it completes this entry (manualMatch).
     * Our balance moves with it, so the next SMS still adds up.
     */
    public function createManualMoneyIn(\App\Models\AgentSimService $account, array $data, User $by, ?string $pin): Transaction
    {
        $this->pin->verify($by, $pin);
        Shops::mustPick();
        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw new TransactionException('Enter the amount that came in.');
        }
        $number = trim((string) ($data['number'] ?? ''));
        if ($number !== '' && ($number = static::cleanNumber($number, true)) === null) {
            throw new TransactionException('Check the sender number.');
        }
        $trx = strtoupper(trim((string) ($data['trx_id'] ?? '')));
        if ($trx !== '' && Transaction::where('kind', Transaction::KIND_CASH_OUT)->where('trx_id', $trx)->exists()) {
            throw new TransactionException("TrxID {$trx} is already in the list.");
        }

        $code = $account->account_kind === 'agent' ? 'cash_out_received' : 'send_money_received';
        $product = Product::find($data['product_id'] ?? 0) ?? Product::where('code', $code)->first();
        $profile = array_key_exists('profile_id', $data)
            ? $this->customerFor($data, $product, $account->service_id)
            : ($number ? app(\App\Services\Customers\CustomerBook::class)->match($number, $product, $account->service_id) : null);

        return DB::transaction(function () use ($account, $amount, $number, $trx, $product, $data, $by, $profile) {
            $sim = $account->sim;
            $before = $account->balance;
            $tx = Transaction::create([
                'reference' => $this->newReference(),
                'kind' => Transaction::KIND_CASH_OUT,
                'direction' => '+',
                'status' => Transaction::UNSETTLED,
                'service_id' => $account->service_id,
                'product_id' => $product?->id,
                'customer_number' => $number ?: null,
                'amount' => $amount,
                'agent_sim_service_id' => $account->id,
                'agent_device_id' => $sim?->agent_device_id,
                'slot' => $sim?->slot,
                'account_number' => $account->account_number ?? $sim?->msisdn,
                'trx_id' => $trx ?: null,
                'balance_before' => $before,
                'balance_after' => $before !== null ? round((float) $before + $amount, 2) : null,
                'note' => filled($data['note'] ?? null) ? mb_substr(trim($data['note']), 0, 1000) : null,
                'channel' => 'manual',
                'manual' => true,
                'created_by' => $by->id,
            ] + $this->customerFields($profile));
            if ($before !== null) {
                $account->setBalance((float) $before + $amount, 'manual');
            }
            $this->event($tx, null, Transaction::UNSETTLED, $by, 'Added by hand (no SMS)');

            return $tx;
        });
    }

    /**
     * Staff did it on the wallet app themselves (no phone job, maybe no SMS
     * ever): it is done. The fee is the action's expected fee, our balance
     * goes down by amount + fee.
     */
    public function markDoneByHand(Transaction $tx, User $by, ?string $pin, string $payment, ?float $charged = null, ?int $accountId = null, ?string $trxId = null, ?float $fee = null, ?int $profileId = null): Transaction
    {
        // $profileId: null = keep, 0 = none
        $profile = $profileId ? (\App\Models\Profile::find($profileId) ?? throw new TransactionException('That customer is not found.')) : null;
        if ($fee !== null && $fee < 0) {
            throw new TransactionException('Fee can\'t be below zero.');
        }
        $feeByHand = $fee !== null;
        $this->pin->verify($by, $pin);
        [$payment, $own] = $this->paymentFor($tx, $payment);
        if ($own) {
            [$profileId, $profile] = [0, null];
        }
        $account = $accountId ? \App\Models\AgentSimService::with('sim')->find($accountId) : null;
        if ($accountId && (! $account || $account->service_id !== $tx->service_id)) {
            throw new TransactionException("That SIM has no {$tx->wallet?->name} account.");
        }
        $charged = $own ? null : round($charged ?? ($tx->product?->chargeFor((float) $tx->amount) ?? (float) $tx->amount), 2);
        $fee = $feeByHand ? round($fee, 2) : $tx->action?->expectedFee((float) $tx->amount);
        $trxId = $trxId !== null && trim($trxId) !== '' ? mb_substr(strtoupper(trim($trxId)), 0, 40) : null;

        return $this->fund()->guard($tx, $own ? 0 : FundBook::need($tx, (float) ($fee ?? 0)), fn () => DB::transaction(function () use ($tx, $by, $payment, $charged, $account, $fee, $trxId, $feeByHand, $profile, $profileId) {
            $fresh = Transaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();
            if (! static::editable($fresh)) {
                throw new TransactionException('A phone already has it — wait for its result, or resolve it.');
            }

            $before = $account?->balance;
            $after = $before !== null ? round((float) $before - (float) $fresh->amount - (float) $fee, 2) : null;
            $old = $fresh->status;
            $fresh->update([
                'status' => Transaction::SUCCESSFUL,
                'payment_status' => $payment,
                'charged' => $charged,
                'fee' => $fee,
                'fee_manual' => $feeByHand,
                'manual' => true,
                'agent_sim_service_id' => $account?->id,
                'agent_device_id' => $account?->sim?->agent_device_id,
                'slot' => $account?->sim?->slot,
                'account_number' => $account ? ($account->account_number ?? $account->sim?->msisdn) : null,
                'balance_before' => $before,
                'balance_after' => $after,
                'trx_id' => $trxId ?? $fresh->trx_id,
                'sent_by' => $by->id,
                'sent_at' => $fresh->sent_at ?? now(),
                'completed_at' => now(),
                'status_reason' => 'Done on the wallet app by ' . $by->name,
            ] + $this->customerChange($fresh, $profileId, $profile));
            if ($after !== null) {
                $account->setBalance($after, 'manual');
            }
            $this->event($fresh, $old, Transaction::SUCCESSFUL, $by, 'Done by hand on the wallet app ' . ($charged === null ? '· own transfer — not a sale' : '(' . $payment . ') · customer paid ৳' . number_format($charged, 2)));

            return $fresh;
        }));
    }

    /**
     * The wallet took a different fee than counted — free offers (first
     * transactions free, priyo number …) or a wrong guess. Final: no SMS or
     * phone result changes it afterwards.
     */
    public function setFee(Transaction $tx, float $fee, User $by, ?string $pin, ?string $note = null): Transaction
    {
        $this->pin->verify($by, $pin);
        if ($fee < 0) {
            throw new TransactionException('Fee can\'t be below zero.');
        }
        if (in_array($tx->status, [Transaction::CANCELLED], true)) {
            throw new TransactionException('It was cancelled.');
        }

        $old = $tx->fee;
        $tx->update(['fee' => round($fee, 2), 'fee_manual' => true]);
        $this->event($tx, $tx->status, $tx->status, $by, 'Fee set by hand: '
            . ($old !== null ? '৳' . number_format((float) $old, 2) : '—') . ' → ৳' . number_format($fee, 2) . (filled($note) ? " · {$note}" : ''));

        return $tx->refresh();
    }

    /** The real balance read on the wallet (*247#, app): the SMS check counts from it again. */
    public function setBalanceByHand(\App\Models\AgentSimService $account, float $balance, User $by, ?string $pin): void
    {
        $this->pin->verify($by, $pin);
        if ($balance < 0) {
            throw new TransactionException('Balance can\'t be below zero.');
        }
        $old = $account->balance;
        $account->setBalance($balance, 'manual');
        activity('transactions')->causedBy($by)->performedOn($account)->event('updated')
            ->log("Balance of {$account->service?->name} " . static::accountLabel($account->loadMissing('sim.agentDevice')) . ' set by hand: '
                . ($old !== null ? '৳' . number_format((float) $old, 2) : '—') . ' → ৳' . number_format($balance, 2));
    }

    /** A hand-made money-in entry this SMS is about: same account, amount and sender (or TrxID), still open, recent. */
    public function manualMatch(?\App\Models\AgentSimService $account, ?int $walletId, array $parsed): ?Transaction
    {
        $candidates = Transaction::query()
            ->where('kind', Transaction::KIND_CASH_OUT)->where('manual', true)->whereNull('phone_sms_id')
            ->where('status', '!=', Transaction::CANCELLED)
            ->where('service_id', $walletId)
            ->when($account, fn ($q) => $q->where('agent_sim_service_id', $account->id))
            ->where('amount', $parsed['amount'])
            ->where('created_at', '>=', now()->subDay())
            ->orderBy('id')->get();

        if (! empty($parsed['trx_id']) && ($byTrx = $candidates->firstWhere('trx_id', $parsed['trx_id']))) {
            return $byTrx;
        }
        // Same number when both have one (the SMS may hide part of it: "0163XXXX901").
        return $candidates->first(fn (Transaction $t) => $t->trx_id === null
            && ($t->customer_number === null || WalletSmsParser::numberFits($parsed, $t->customer_number) !== false));
    }

    public function markPaid(Transaction $tx, User $by, ?string $pin): Transaction
    {
        $this->pin->verify($by, $pin);
        if ($tx->payment_status !== Transaction::PAY_DUE) {
            throw new TransactionException('This one is not due.');
        }

        $tx->update(['payment_status' => Transaction::PAY_PAID]);
        $this->event($tx, $tx->status, $tx->status, $by, 'Due paid');

        return $tx;
    }

    /** Only before any phone got it. Paid money is marked refunded. */
    public function cancel(Transaction $tx, User $by, ?string $pin, ?string $reason = null): Transaction
    {
        $this->pin->verify($by, $pin);
        if (! ($tx->status === Transaction::REQUESTED || ($tx->status === Transaction::PENDING && $tx->job_msg_id === null))) {
            throw new TransactionException('A phone may already be working on it — it can no longer be cancelled.');
        }

        return $this->transition($tx, [Transaction::REQUESTED, Transaction::PENDING], Transaction::CANCELLED, $by, 'Cancelled', [
            'payment_status' => $tx->payment_status === Transaction::PAY_PAID ? Transaction::PAY_REFUNDED : $tx->payment_status,
            'status_reason' => filled($reason) ? mb_substr($reason, 0, 250) : 'Cancelled by staff',
            'completed_at' => now(),
        ]);
    }

    /** Staff decide an unclear one (checked on the phone / with the customer). */
    public function resolve(Transaction $tx, User $by, ?string $pin, string $status, ?string $note = null): Transaction
    {
        $this->pin->verify($by, $pin);
        if (! in_array($status, [Transaction::SUCCESSFUL, Transaction::FAILED], true)) {
            throw new TransactionException('Choose successful or failed.');
        }

        return $this->transition($tx, [Transaction::PROCESSING, Transaction::WAITING, Transaction::REVIEW], $status, $by, 'Resolved by staff', [
            'status_reason' => filled($note) ? mb_substr($note, 0, 250) : 'Checked by staff',
            'completed_at' => now(),
        ]);
    }

    /** Send a "review" one again — staff checked the phone did NOT do it. */
    /**
     * @param  string|null  $runOn  which SIM runs it now: an account id, '' = Auto, null = keep as it is
     * @param  string|null  $option  the option to press when the phone shows its list again; blank = ask then
     */
    public function retry(Transaction $tx, User $by, ?string $pin, ?string $runOn = null, ?string $option = null): Transaction
    {
        $this->pin->verify($by, $pin);
        // Let to dial, and no answer yet (connection lost …): it may be typing the PIN right now.
        $busyUntil = $tx->job_started_at?->copy()->addSeconds(($tx->runAction()?->timeout_seconds ?? 120) + 60);
        if ($busyUntil?->isFuture()) {
            throw new TransactionException('The phone may still be doing it. Wait ' . max(1, (int) ceil(now()->diffInSeconds($busyUntil))) . ' seconds, or until it reports.');
        }
        $reply = null;
        if (filled($option)) {
            $value = UssdMenu::clean($option) ?? throw new TransactionException('Type the option\'s number.');
            // With its text: the phone looks for the same offer, wherever it stands in the list now.
            $reply = ['value' => $value, 'label' => UssdMenu::options($tx->ask_screen)[$value] ?? null];
        }
        if ($runOn !== null) {
            $tx = $this->chooseSim($tx, $runOn, $by);
        }

        // The last answer is cleared on the row, but stays on the timeline.
        // Failed gave the fund back, so it is taken again; from Check it is still held.
        $tx = $this->fund()->guard($tx, $tx->isOwnTransfer() ? 0 : FundBook::need($tx), fn () => $this->transition($tx, [Transaction::REVIEW, Transaction::FAILED], Transaction::PENDING, $by, 'Sent again', [
            'job_msg_id' => null, 'agent_sim_service_id' => null, 'agent_device_id' => null, 'slot' => null,
            'response' => null, 'status_reason' => null, 'completed_at' => null, 'processing_at' => null,
            'job_started_at' => null, 'job_tries' => 0,
            'ask_id' => null, 'ask_until' => null, 'ask_answer' => null, 'ask_reply' => $reply,   // ask_screen stays for a next time
        ], array_filter([
            'previous_response' => $tx->response, 'previous_reason' => $tx->status_reason,
            'option' => $reply ? trim($reply['value'] . '. ' . $reply['label'], ' .') : null,
        ])));

        return $this->dispatch($tx);
    }

    /**
     * The phone's WebSocket dropped (network lost, app closed). A job it was running
     * may or may not have gone through, so it goes to Check straight away rather than
     * after the timeout. If the phone comes back and reports the result, applyResult()
     * still completes it from Check. Never sent again by itself: staff check first.
     * ("waiting" ones only wait for the wallet's SMS, which the phone forwards later.)
     */
    public function phoneLost(AgentDevice $phone): int
    {
        $moved = 0;
        Transaction::where('agent_device_id', $phone->id)->where('status', Transaction::PROCESSING)->get()
            ->each(function (Transaction $tx) use (&$moved) {
                try {
                    $this->transition($tx, [Transaction::PROCESSING], Transaction::REVIEW, null, 'Phone lost connection', [
                        'status_reason' => 'The phone lost connection while running this. If it comes back and reports, this completes by itself. Otherwise check the wallet: then Resolve, or Send again if the money did not go.',
                    ]);
                    $moved++;
                } catch (TransactionException) {
                    // It moved on meanwhile (the result came in): nothing to do.
                }
            });

        return $moved;
    }

    // ── Background (transactions:tick) ──────────────────────────────────

    /** Dispatch waiting ones; move stuck ones to review. Returns [dispatched, reviewed]. */
    public function tick(): array
    {
        $dispatched = 0;
        Transaction::where('status', Transaction::PENDING)->whereNull('job_msg_id')->orderBy('id')->limit(50)->get()
            ->each(function (Transaction $tx) use (&$dispatched) {
                if ($this->dispatch($tx)->job_msg_id) {
                    $dispatched++;
                }
            });

        $reviewed = 0;
        Transaction::with('action')->where('status', Transaction::WAITING)->get()
            ->each(function (Transaction $tx) use (&$reviewed) {
                $limit = ($tx->runAction()?->timeout_seconds ?? 120) + 600;
                if (($tx->processing_at ?? $tx->sent_at)?->lt(now()->subSeconds($limit))) {
                    $this->toCheck($tx, 'No answer in time', 'No confirmation SMS came. Check the wallet, then mark successful / failed.');
                    $reviewed++;
                }
            });

        Transaction::with('action')->where('status', Transaction::PROCESSING)->get()
            ->each(function (Transaction $tx) use (&$reviewed) {
                if ($this->checkRunning($tx)) {
                    $reviewed++;
                }
            });

        app(BalanceChecks::class)->expire();
        app(OfferChecks::class)->expire();

        return [$dispatched, $reviewed];
    }

    /**
     * A job on the phone past its time. The phone runs jobs one by one, so it may
     * still be in its line: ask it ("job.status") before Check. Returns true when
     * the job went to Check.
     */
    protected function checkRunning(Transaction $tx): bool
    {
        $started = $tx->processing_at ?? $tx->sent_at;
        if (! $started) {
            return false;
        }

        if ($started->lt(now()->subSeconds((int) config('agents.jobs.max_running_seconds', 900)))) {
            return $this->toCheck($tx, 'Ran too long', 'The phone has had this too long without a result. Check the wallet, then Resolve, or Send again if the money did not go.');
        }

        // Asked already: the answer (queued / running) clears job_asked_at.
        if ($tx->job_asked_at) {
            return $tx->job_asked_at->lt(now()->subSeconds((int) config('agents.jobs.answer_seconds', 30)))
                && $this->toCheck($tx, 'Phone did not answer', 'The phone gave no result and did not answer when asked. Check the phone / wallet, then Resolve or Send again.');
        }

        $due = $tx->job_alive_at
            ? $tx->job_alive_at->lt(now()->subSeconds((int) config('agents.jobs.recheck_seconds', 60)))
            : $started->lt(now()->subSeconds(($tx->runAction()?->timeout_seconds ?? 120) + 120));
        if (! $due) {
            return false;
        }

        $phone = $tx->agent_device_id ? AgentDevice::find($tx->agent_device_id) : null;
        if (! $phone || app(\App\Services\Agents\PhoneConnections::class)->isConnected($phone->id) !== true) {
            return $this->toCheck($tx, 'No answer in time', 'The phone gave no result and is not connected. Check the phone / wallet, then Resolve or Send again.');
        }

        $this->messenger->send($phone, 'job.status', ['transaction' => $tx->reference, 'job_msg_id' => $tx->job_msg_id]);
        $tx->update(['job_asked_at' => now()]);
        $this->event($tx, $tx->status, $tx->status, null, 'Asked the phone if it is still running');

        return false;
    }

    protected function toCheck(Transaction $tx, string $note, string $reason, array $data = []): bool
    {
        try {
            $this->transition($tx, [$tx->status], Transaction::REVIEW, null, $note, ['job_asked_at' => null, 'status_reason' => $reason], $data + ['reason' => $reason]);

            return true;
        } catch (TransactionException) {
            return false;   // moved on meanwhile (the result came in)
        }
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    protected function fund(): FundBook
    {
        return app(FundBook::class);
    }

    protected function transition(Transaction $tx, array $from, string $to, ?User $by, string $note, array $changes = [], array $data = []): Transaction
    {
        return DB::transaction(function () use ($tx, $from, $to, $by, $note, $changes, $data) {
            $fresh = Transaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();
            if (! in_array($fresh->status, $from, true)) {
                throw new TransactionException('This transaction is now "' . Transaction::statusLabel($fresh->status) . '" — refresh and try again.');
            }

            $old = $fresh->status;
            $fresh->update(['status' => $to] + $changes);
            $this->event($fresh, $old, $to, $by, $note, $data);

            return $fresh;
        });
    }

    /** A line on the timeline that changes nothing else. */
    public function addNote(Transaction $tx, string $note, array $data = [], ?User $by = null): void
    {
        $this->event($tx, $tx->status, $tx->status, $by, $note, $data);
    }

    /**
     * One line of the timeline. A request's line also keeps, in Bangla, what the
     * answer means and what to do (data.bn), as it was at that moment.
     */
    protected function event(Transaction $tx, ?string $from, string $to, ?User $by, ?string $note = null, array $data = []): void
    {
        $becameSuccess = $to === Transaction::SUCCESSFUL && $from !== Transaction::SUCCESSFUL;
        if ($tx->kind === 'request' && ! $becameSuccess && ! isset($data['bn'])) {
            $stuck = $from !== $to && in_array($to, [Transaction::FAILED, Transaction::REVIEW], true) ? $to : null;
            if ($bn = ResponseGuide::explain($stuck, $note, $data['reason'] ?? null, $data['response'] ?? null)) {
                $data['bn'] = ['what' => $bn['what'], 'todo' => $bn['todo']];
            }
        }

        TransactionEvent::create([
            'transaction_id' => $tx->id,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note ? mb_substr($note, 0, 250) : null,
            'data' => $data ?: null,
            'user_id' => $by?->id,
            'created_at' => now(),
        ]);
    }

    protected function newReference(): string
    {
        do {
            $ref = 'TX' . now()->format('ymd') . strtoupper(Str::random(5));
        } while (Transaction::where('reference', $ref)->exists());

        return $ref;
    }

    public static function needsMobileNumber(Product $product): bool
    {
        return $product->takesMobileNumber();
    }

    /**
     * The number for this service, cleaned, or null when it's wrong.
     * A fixed length (Services → edit) wins: DPDC 10, mobile 11, Rocket 12 digits.
     */
    public static function numberFor(Product $product, string $input): ?string
    {
        if (! $product->number_length) {
            return static::cleanNumber($input, $product->takesMobileNumber());
        }

        $digits = preg_replace('/\D+/', '', $input);
        if ($product->takesMobileNumber() && str_starts_with($digits, '880') && strlen($digits) === $product->number_length + 2) {
            $digits = '0' . substr($digits, 3);   // +8801711… → 01711…
        }
        if (strlen($digits) !== $product->number_length) {
            return null;
        }
        // An 11-digit mobile number must look like one; longer wallet numbers (Rocket 12) only by length.
        if ($product->takesMobileNumber() && $product->number_length === 11 && ! preg_match('/^01[3-9]\d{8}$/', $digits)) {
            return null;
        }

        return $digits;
    }

    /**
     * The contact number (optional or required — once typed it must be right):
     * exactly the service's contact digits; 11 digits must look like a mobile number.
     */
    public static function contactFor(Product $product, string $input): ?string
    {
        $digits = preg_replace('/\D+/', '', $input);
        $length = $product->contactDigits();
        if ($length === 11 && str_starts_with($digits, '880') && strlen($digits) === 13) {
            $digits = '0' . substr($digits, 3);
        }
        if (strlen($digits) !== $length) {
            return null;
        }

        return $length === 11 && ! preg_match('/^01[3-9]\d{8}$/', $digits) ? null : $digits;
    }

    public static function contactError(Product $product): string
    {
        return "Enter the {$product->contactDigits()}-digit " . strtolower($product->contactLabel())
            . ($product->contactDigits() === 11 ? ' (01…).' : '.');
    }

    public static function numberError(Product $product): string
    {
        $label = strtolower($product->numberLabel());

        return $product->number_length
            ? "Enter the {$product->number_length}-digit {$label}."
            : ($product->takesMobileNumber() ? 'Enter a valid 11-digit mobile number (01…).' : "Enter a valid {$label}.");
    }

    /** "+8801711…", "8801711…", "01711-…" → "01711…"; meter / account numbers: digits only. */
    public static function cleanNumber(string $input, bool $mobile): ?string
    {
        $digits = preg_replace('/\D+/', '', $input);
        if ($mobile) {
            if (str_starts_with($digits, '880')) {
                $digits = '0' . substr($digits, 3);
            }

            return preg_match('/^01[3-9]\d{8}$/', $digits) ? $digits : null;
        }

        return preg_match('/^\d{3,20}$/', $digits) ? $digits : null;
    }

    /** The action's own operator when it serves exactly one; else a guess from the prefix (may be wrong after MNP). */
    public static function operatorFor(ServiceAction $action, string $number): ?string
    {
        $ops = $action->operators ?? [];

        return count($ops) === 1 ? $ops[0] : static::operatorOf($number);
    }

    /** Prefix guess only — a ported number keeps its old prefix. */
    public static function operatorOf(string $number): ?string
    {
        return match (substr($number, 0, 3)) {
            '017', '013' => 'gp',
            '018' => 'robi',
            '016' => 'airtel',
            '019', '014' => 'banglalink',
            '015' => 'teletalk',
            default => null,
        };
    }

    public static function amountText(float|string $amount): string
    {
        $value = (float) $amount;

        return floor($value) == $value ? (string) (int) $value : number_format($value, 2, '.', '');
    }

    /** {{msisdn}} {{amount}} … → values. {{PIN}} stays for the phone to fill. */
    /** Wallet reference as typed: one line, ≤ 50 characters, no {{ }}; blank = none. */
    public static function cleanReference(?string $reference): ?string
    {
        $reference = trim((string) preg_replace('/\s+/u', ' ', str_replace(['{', '}'], '', (string) $reference)));

        return $reference === '' ? null : mb_substr($reference, 0, 50);
    }

    /**
     * Fills {{name}} from the job; {{name|default}} uses the default when the
     * job has no value for it ({{reference|1}} → staff's reference, else "1").
     * {{PIN}} is left for the phone. An unknown name without a default stays as it is.
     */
    public static function render(string $template, array $vars): string
    {
        return preg_replace_callback('/\{\{\s*(\w+)\s*(?:\|([^}]*))?\}\}/', function ($m) use ($vars) {
            if (strtoupper($m[1]) === 'PIN') {
                return $m[0];
            }
            $value = $vars[strtolower($m[1])] ?? null;
            if (($value === null || $value === '') && isset($m[2])) {
                return trim($m[2]);
            }

            return $value === null ? $m[0] : (string) $value;
        }, $template);
    }
}
