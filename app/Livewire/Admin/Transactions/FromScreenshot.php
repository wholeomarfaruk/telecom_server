<?php

namespace App\Livewire\Admin\Transactions;

use App\Models\AgentSimService;
use App\Models\BalanceCheck;
use App\Models\ServiceAction;
use App\Models\SharedProof;
use App\Models\Transaction;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\BalanceChecks;
use App\Services\Transactions\ScreenshotReader;
use App\Services\Transactions\TransactionException;
use App\Services\Transactions\TransactionService;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * "Add from screenshot": something done on the wallet app (no SMS). Staff upload
 * the app's screenshot; the browser reads its text (Tesseract.js, free, nothing
 * leaves the browser but the text and the image we keep as proof); the form is
 * filled from it; staff check and save:
 *   money in  → a cash out received entry (same as "Money came in — no SMS");
 *   money out → a request done on the wallet app (same as "Done on the app").
 * A TrxID already in the list is refused, so nothing is booked twice; a wallet
 * SMS that comes later with the same TrxID joins the entry.
 *
 * A receipt shared from an agent phone (SharedProof) opens here too: its picture
 * is read the same way and kept as the entry's proof.
 *
 * Cross-match: the receipt's "new balance" against the wallet's real balance (the
 * phone checks it when a receipt is shared) and ours. When the wallet reported its
 * balance after the receipt's time, that balance already counts it: saving books the
 * entry without moving our balance again ("Already in the wallet balance").
 */
class FromScreenshot extends Component
{
    use WithFileUploads;

    public bool $open = false;

    public $shot = null;

    public string $text = '';

    /** The same picture read with English only (better at the TrxID). */
    public string $latin = '';

    public ?int $proofId = null;

    /** Shown under the form: what else the picture says. */
    public ?string $readBalance = null;

    public ?string $readAt = null;

    /** Our balance already counts this one (the wallet reported its balance after it): don't move it. */
    public bool $counted = false;

    public string $accountId = '';

    public string $direction = '-';   // - out of our account | + into it

    public string $actionId = '';

    public string $amount = '';

    public string $number = '';

    public string $trx = '';

    public string $fee = '';

    public string $payment = 'paid';   // paid | due | transfer (own, not a sale)

    public string $charged = '';

    public string $note = '';

    public string $pin = '';
    /** The shop it belongs to, when staff look at all shops. */
    public string $shopId = '';

    public ?int $checkId = null;

    #[On('open-screenshot')]
    public function start(?int $accountId = null, ?string $direction = null, ?string $amount = null, ?int $checkId = null, ?string $text = null, ?int $proofId = null): void
    {
        abort_unless(auth()->user()->can('transaction.manage'), 403);
        $this->resetValidation();
        $this->reset(['shot', 'text', 'latin', 'actionId', 'amount', 'number', 'trx', 'fee', 'charged', 'note', 'pin', 'checkId', 'proofId', 'readBalance', 'readAt', 'counted']);
        $proof = $proofId ? SharedProof::where('status', SharedProof::NEW)->find($proofId) : null;
        $accountId = $proof?->agent_sim_service_id ?? $accountId;
        $this->payment = 'paid';
        $this->shopId = (string) (\App\Services\Shops\Shops::id() ?? '');
        $this->accountId = (string) ($accountId ?? $this->accounts()->first()?->id ?? '');
        $this->direction = in_array($direction, ['+', '-'], true) ? $direction : '-';
        $this->amount = $amount ?? '';
        $this->checkId = $checkId;
        if ($text !== null && trim($text) !== '') {
            $this->text = $text;
            $this->readText();
        }
        if ($proof) {
            $this->proofId = $proof->id;
            if ($proof->path) {
                // The browser reads the picture, then calls readText().
                // The phone's ML Kit text stands in for the English-only pass (it's better at the TrxID).
                $this->dispatch('screenshot-proof', url: $proof->url(), extra: (string) $proof->text, latin: (string) $proof->ocr_text);
            } elseif ($proof->text) {
                $this->text = $proof->text;
                $this->latin = (string) $proof->ocr_text;
                $this->readText();
            }
        }
        // From a "Balance doesn't add up" card: the check already put the wallet's balance in.
        $this->counted = $this->counted || $this->countedNow(AgentSimService::find((int) $this->accountId));
        $this->open = true;
    }

    /** The browser read the screenshot (or staff pasted / fixed the text): fill the form from it. */
    public function readText(): void
    {
        $account = AgentSimService::find((int) $this->accountId);
        $read = app(ScreenshotReader::class)->read($this->text, $account, $this->latin);
        $this->resetValidation('trx');

        if ($read['direction']) {
            $this->direction = $read['direction'];
        }
        foreach (['amount' => 'amount', 'number' => 'number', 'trx_id' => 'trx', 'fee' => 'fee'] as $from => $to) {
            if ($read[$from] !== null && $read[$from] !== '') {
                $this->{$to} = is_float($read[$from]) || is_int($read[$from]) ? \App\Models\Product::amountText((float) $read[$from]) : (string) $read[$from];
            }
        }
        if ($this->direction === '-' && $read['kind'] && $account) {
            $guess = $this->actionsFor($account)->first(fn (ServiceAction $a) => ScreenshotReader::actionFits($read['kind'],
                implode(' ', [$a->code, $a->name, $a->product?->code, $a->product?->name, $a->product?->category])));
            $this->actionId = $guess ? (string) $guess->id : $this->actionId;
        }
        $this->readBalance = $read['balance'] !== null ? \App\Models\Product::amountText((float) $read['balance']) : null;
        $this->readAt = $read['at'];

        $trx = strtoupper(trim($this->trx));
        if ($trx !== '' && ($same = Transaction::where('trx_id', $trx)->first())) {
            $this->addError('trx', "TrxID {$trx} is already in the list ({$same->reference}) — nothing to add.");
        }

        $this->linkGap($account, (float) ($read['fee'] ?? 0));
        $this->counted = $this->countedNow($account);
    }

    /** The phone's balance check finished (the form asks while it runs): match again. */
    public function refreshCheck(): void
    {
        $account = AgentSimService::find((int) $this->accountId);
        $this->linkGap($account, (float) str_replace([',', '৳', ' '], '', $this->fee ?: '0'));
        $this->counted = $this->countedNow($account);
    }

    /** Is our balance already the wallet's balance after this receipt? */
    protected function countedNow(?AgentSimService $account): bool
    {
        if (! $account) {
            return false;
        }
        if ($this->readAt) {
            return $account->balanceCounts(\Illuminate\Support\Carbon::parse($this->readAt, site_timezone()));
        }
        // No time on the receipt: a balance check that found exactly this missing money counts it.
        $check = $this->checkId ? BalanceCheck::find($this->checkId) : null;

        return $check !== null && $check->real_balance !== null && $check->status === BalanceCheck::GAP;
    }

    /** Money moved without an SMS and this receipt is that amount: link it, so saving sorts the gap out. */
    protected function linkGap(?AgentSimService $account, float $fee): void
    {
        $amount = (float) str_replace([',', '৳', ' '], '', $this->amount);
        if (! $this->checkId && $account && $amount > 0) {
            // Time-wise: the gap that showed up after this receipt, with this much still missing (a ৳400 gap takes two ৳200 receipts).
            $at = $this->readAt ? \Illuminate\Support\Carbon::parse($this->readAt, site_timezone()) : null;
            $checks = app(BalanceChecks::class);
            $this->checkId = ($checks->gapFor($account, $this->direction, $amount + ($this->direction === '-' ? $fee : 0), $at)
                ?? $checks->gapFor($account, $this->direction, $amount, $at))?->id;
        }
    }

    public function save(TransactionService $transactions): void
    {
        abort_unless(auth()->user()->can('transaction.manage'), 403);
        $this->resetValidation();
        $this->validate([
            'shot' => 'nullable|image|max:8192',
            'amount' => 'required',
            'trx' => 'nullable|string|max:40',
        ], ['amount.required' => 'Enter the amount.']);

        $user = auth()->user();
        $account = AgentSimService::with('sim')->find((int) $this->accountId);
        $amount = (float) str_replace([',', '৳', ' '], '', $this->amount);
        $trx = strtoupper(trim($this->trx));
        $fee = trim($this->fee) !== '' ? (float) str_replace([',', '৳', ' '], '', $this->fee) : null;

        try {
            if (! $account) {
                throw new TransactionException('Choose the SIM / account.');
            }
            if ($amount <= 0) {
                throw new TransactionException('Enter the amount.');
            }
            if ($trx !== '' && ($same = Transaction::where('trx_id', $trx)->first())) {
                throw new TransactionException("TrxID {$trx} is already in the list ({$same->reference}).");
            }
            $proof = $this->proofId ? SharedProof::find($this->proofId) : null;
            if ($proof && $proof->status !== SharedProof::NEW) {
                throw new TransactionException('This shared receipt was already handled.');
            }
            if ($this->picksShop() && $this->shopId === '') {
                throw new TransactionException('Choose the shop it belongs to.');
            }
            app(ActionPin::class)->verify($user, $this->pin);

            // The wallet's balance already counts it: book the entry, keep our balance as it is.
            $kept = $this->counted ? ['balance' => $account->balance, 'balance_updated_at' => $account->balance_updated_at, 'balance_source' => $account->balance_source] : null;

            $book = fn () => DB::transaction(function () use ($transactions, $user, $account, $amount, $trx, $fee, $proof, $kept) {
                if ($this->direction === '+') {
                    // The service from the wallet's SMS rule (Cash In Received, Send Money Received …).
                    $rule = trim($this->text) !== '' && $account->service ? app(\App\Services\Transactions\SmsTransactions::class)->preview($account->service, $this->text)['rule'] : null;
                    $tx = $transactions->createManualMoneyIn($account, array_filter([
                        'amount' => $amount, 'number' => $this->number, 'trx_id' => $trx, 'note' => $this->note,
                        'product_id' => $rule && $rule->does === \App\Models\SmsRule::MONEY_IN ? $rule->product_id : null,
                    ], fn ($v) => $v !== null), $user, $this->pin);
                } else {
                    $action = $this->actionsFor($account)->firstWhere('id', (int) $this->actionId)
                        ?? throw new TransactionException('Choose what was done on the app (send money, cash in …).');
                    $tx = $transactions->createRequest(['service_action_id' => $action->id, 'number' => $this->number, 'amount' => $amount, 'note' => $this->note ?: null], $user, 'screenshot');
                    $charged = $this->payment === 'transfer' ? null : (trim($this->charged) !== '' ? (float) str_replace([',', '৳', ' '], '', $this->charged) : null);
                    $tx = $transactions->markDoneByHand($tx, $user, $this->pin, $this->payment, $charged, $account->id, $trx ?: null, $fee);
                }

                if ($kept !== null && $kept['balance'] !== null) {
                    AgentSimService::whereKey($account->id)->update($kept);   // the entry moved it; the wallet's balance stands
                    $now = (float) $kept['balance'];
                    $moved = $this->direction === '+' ? $amount : -($amount + (float) $fee);
                    $tx->update(['balance_before' => round($now - $moved, 2), 'balance_after' => $now]);
                }

                $path = $this->shot ? $this->shot->store('proofs/' . now()->format('Y/m'), 'public') : $proof?->path;
                if ($path) {
                    $tx->update(['proof_path' => $path]);
                }
                $transactions->addNote($tx, match (true) {
                    (bool) $this->shot => 'Made from a wallet app screenshot',
                    (bool) $proof => 'Made from a receipt shared from the phone',
                    default => 'Made from pasted wallet text',
                } . ($this->readAt ? " (time on the receipt {$this->readAt})" : '')
                  . ($kept !== null ? ' · already in the wallet balance, our balance not moved' : ''), array_filter([
                    'response' => trim($this->text) !== '' ? mb_substr($this->text, 0, 2000) : null,
                ]), $user);
                $proof?->update(['status' => SharedProof::USED, 'transaction_id' => $tx->id, 'handled_by' => $user->id, 'handled_at' => now()]);

                return $tx;
            });
            $tx = $this->picksShop() ? \App\Services\Shops\Shops::using((int) $this->shopId, $book) : $book();
        } catch (TransactionException $e) {
            $this->addError('pin', $e->getMessage());

            return;
        }

        if ($this->checkId && ($check = BalanceCheck::find($this->checkId))) {
            // Part of the gap (or all of it): sorted once every taka is found.
            app(BalanceChecks::class)->cover($check, $this->direction === '-' ? $amount + (float) $fee : $amount, "{$tx->reference} ৳" . number_format($amount, 2), $user);
        }

        $this->reset(['open', 'pin', 'shot']);
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$tx->reference} added from the screenshot"]);
        $this->dispatch('pos-refresh');
    }

    /** Looking at all shops: the form asks which shop it belongs to. */
    protected function picksShop(): bool
    {
        return \App\Services\Shops\Shops::id() === null && \App\Services\Shops\Shops::allowed(auth()->user())->count() > 1;
    }

    protected function accounts()
    {
        return AgentSimService::with(['service', 'sim.agentDevice'])->where('is_active', true)
            ->whereHas('service', fn ($q) => $q->where('is_active', true)->where('category', 'mobile_banking'))->get();
    }

    protected function actionsFor(AgentSimService $account)
    {
        return ServiceAction::with('product')->where('service_id', $account->service_id)->where('is_active', true)
            ->whereNotNull('product_id')->where('show_in_pos', true)->orderBy('name')->get();
    }

    public function render()
    {
        $account = $this->open ? AgentSimService::find((int) $this->accountId) : null;

        return view('livewire.admin.transactions.from-screenshot', [
            'accounts' => $this->open ? $this->accounts() : collect(),
            'actions' => $account ? $this->actionsFor($account) : collect(),
            'check' => $this->checkId ? BalanceCheck::find($this->checkId) : null,
            'balanceAccount' => $account,
            'proofCheck' => $this->proofId ? SharedProof::find($this->proofId)?->balanceCheck : null,
            'shops' => $this->open && $this->picksShop() ? \App\Services\Shops\Shops::allowed(auth()->user()) : collect(),
        ]);
    }
}
