<?php

namespace App\Livewire\Admin\Transactions;

use App\Models\AgentSimService;
use App\Models\BalanceCheck;
use App\Models\ServiceAction;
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
 */
class FromScreenshot extends Component
{
    use WithFileUploads;

    public bool $open = false;

    public $shot = null;

    public string $text = '';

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

    public ?int $checkId = null;

    #[On('open-screenshot')]
    public function start(?int $accountId = null, ?string $direction = null, ?string $amount = null, ?int $checkId = null, ?string $text = null): void
    {
        abort_unless(auth()->user()->can('transaction.manage'), 403);
        $this->resetValidation();
        $this->reset(['shot', 'text', 'actionId', 'amount', 'number', 'trx', 'fee', 'charged', 'note', 'pin', 'checkId']);
        $this->payment = 'paid';
        $this->accountId = (string) ($accountId ?? $this->accounts()->first()?->id ?? '');
        $this->direction = in_array($direction, ['+', '-'], true) ? $direction : '-';
        $this->amount = $amount ?? '';
        $this->checkId = $checkId;
        if ($text !== null && trim($text) !== '') {
            $this->text = $text;
            $this->readText();
        }
        $this->open = true;
    }

    /** The browser read the screenshot (or staff pasted / fixed the text): fill the form from it. */
    public function readText(): void
    {
        $account = AgentSimService::find((int) $this->accountId);
        $read = app(ScreenshotReader::class)->read($this->text, $account);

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
            app(ActionPin::class)->verify($user, $this->pin);

            $tx = DB::transaction(function () use ($transactions, $user, $account, $amount, $trx, $fee) {
                if ($this->direction === '+') {
                    $tx = $transactions->createManualMoneyIn($account, ['amount' => $amount, 'number' => $this->number, 'trx_id' => $trx, 'note' => $this->note], $user, $this->pin);
                } else {
                    $action = $this->actionsFor($account)->firstWhere('id', (int) $this->actionId)
                        ?? throw new TransactionException('Choose what was done on the app (send money, cash in …).');
                    $tx = $transactions->createRequest(['service_action_id' => $action->id, 'number' => $this->number, 'amount' => $amount, 'note' => $this->note ?: null], $user, 'screenshot');
                    $charged = $this->payment === 'transfer' ? null : (trim($this->charged) !== '' ? (float) str_replace([',', '৳', ' '], '', $this->charged) : null);
                    $tx = $transactions->markDoneByHand($tx, $user, $this->pin, $this->payment, $charged, $account->id, $trx ?: null, $fee);
                }

                $proof = $this->shot ? $this->shot->store('proofs/' . now()->format('Y/m'), 'public') : null;
                if ($proof) {
                    $tx->update(['proof_path' => $proof]);
                }
                $transactions->addNote($tx, $proof ? 'Made from a wallet app screenshot' : 'Made from pasted wallet text', array_filter([
                    'response' => trim($this->text) !== '' ? mb_substr($this->text, 0, 2000) : null,
                ]), $user);

                return $tx;
            });
        } catch (TransactionException $e) {
            $this->addError('pin', $e->getMessage());

            return;
        }

        if ($this->checkId && ($check = BalanceCheck::find($this->checkId))) {
            app(BalanceChecks::class)->explain($check, $user, "Added {$tx->reference}");
        }

        $this->reset(['open', 'pin', 'shot']);
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$tx->reference} added from the screenshot"]);
        $this->dispatch('pos-refresh');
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
        ]);
    }
}
