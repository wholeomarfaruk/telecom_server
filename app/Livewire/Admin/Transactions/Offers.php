<?php

namespace App\Livewire\Admin\Transactions;

use App\Models\OfferCheck;
use App\Services\Transactions\OfferChecks;
use App\Services\Transactions\TransactionException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * POS → "Offers": the phone reads the operator's offers for a customer number (all
 * pages), staff pick one, and POS opens the recharge with it filled in.
 */
class Offers extends Component
{
    public bool $open = false;
    public string $actionId = '';
    public string $number = '';
    public string $amount = '';
    public string $find = '';

    #[Locked]
    public ?int $checkId = null;

    #[On('open-offers')]
    public function show(?int $action = null, string $number = '', string $amount = ''): void
    {
        abort_unless(auth()->user()->can('transaction.manage'), 403);
        $this->resetValidation();
        $this->reset(['number', 'amount', 'find', 'checkId']);
        $tiles = OfferChecks::tiles();
        $this->actionId = (string) ($tiles->firstWhere('id', $action)?->id ?? ($tiles->count() === 1 ? $tiles->first()->id : ''));
        $this->number = $number;
        $this->amount = $amount;
        $this->open = true;
    }

    public function check(OfferChecks $offers): void
    {
        abort_unless(auth()->user()->can('transaction.manage'), 403);
        $this->resetValidation();
        $this->validate(['actionId' => 'required|integer', 'number' => 'required|string|max:25', 'amount' => 'nullable|numeric|min:1'],
            ['actionId.required' => 'Choose the operator.'], ['actionId' => 'operator']);

        try {
            $check = $offers->start((int) $this->actionId, $this->number, $this->amount, auth()->user());
        } catch (TransactionException $e) {
            $this->addError('number', $e->getMessage());

            return;
        }
        $this->checkId = $check->id;
        $this->number = $check->customer_number;
        $this->find = '';
    }

    public function again(): void
    {
        $this->reset(['checkId', 'find']);
    }

    public function pick(int $index): void
    {
        abort_unless(auth()->user()->can('transaction.manage'), 403);
        if (! $this->checkId) {
            return;
        }
        $this->open = false;
        $this->dispatch('offer-picked', check: $this->checkId, index: $index);
    }

    public function render()
    {
        $check = $this->open && $this->checkId ? OfferCheck::visible()->with(['rechargeAction.product', 'action'])->find($this->checkId) : null;
        $find = mb_strtolower(trim($this->find));
        // The code took no amount, but one was asked for: only the offers of that price (or with no readable price).
        $amount = $check?->amount !== null && ! $check->askedByAmount() ? (float) $check->amount : null;
        $all = collect($check?->offers ?? []);

        return view('livewire.admin.transactions.offers', [
            'tiles' => $this->open ? OfferChecks::tiles() : collect(),
            'check' => $check,
            'offers' => $all->filter(fn ($o) => ($find === '' || str_contains(mb_strtolower($o['text']), $find))
                && ($amount === null || $o['price'] === null || abs($o['price'] - $amount) < 0.01)),
            'total' => $all->count(),
        ]);
    }
}
