<?php

namespace App\Livewire\Admin\Transactions;

use App\Models\Transaction;
use App\Services\Transactions\TransactionException;
use App\Services\Transactions\TransactionService;
use Livewire\Component;

/**
 * On every admin page (layout): when a phone stops at a USSD list (an offer list
 * instead of the recharge), a popup asks which option to press. Everyone who may
 * manage that shop's transactions gets it; the first answer goes to the phone.
 */
class AskStaff extends Component
{
    /** Typed by hand, per question. */
    public array $typed = [];

    public function answer(int $id, string $askId, string $value, TransactionService $transactions): void
    {
        $this->reply($id, $askId, $value, $transactions);
    }

    public function answerTyped(int $id, string $askId, TransactionService $transactions): void
    {
        $value = $this->typed[$id] ?? '';
        $this->reply($id, $askId, is_scalar($value) ? (string) $value : '', $transactions);
    }

    /** Close the USSD without choosing: the request goes to Check (or Failed when nothing was sent). */
    public function cancel(int $id, string $askId, TransactionService $transactions): void
    {
        $this->reply($id, $askId, null, $transactions);
    }

    protected function reply(int $id, string $askId, ?string $value, TransactionService $transactions): void
    {
        abort_unless(auth()->user()?->can('transaction.manage'), 403);
        $tx = Transaction::visible()->findOrFail($id);

        try {
            $transactions->answerPhone($tx, auth()->user(), $askId, $value);
        } catch (TransactionException $e) {
            $this->dispatch('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return;
        }

        unset($this->typed[$id]);
        $this->dispatch('toast', ['type' => 'success', 'message' => $value === null ? 'The phone closes the USSD.' : "Sent to the phone: {$value}"]);
    }

    public function render()
    {
        $asks = auth()->user()?->can('transaction.manage')
            ? Transaction::with('product:id,name')->visible()->askingStaff()->orderBy('ask_until')->limit(5)->get()
            : collect();

        return view('livewire.admin.transactions.ask-staff', ['asks' => $asks]);
    }
}
