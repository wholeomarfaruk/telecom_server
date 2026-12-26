<?php

namespace App\Livewire\Admin\Transactions;

use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceAction;
use App\Models\SmsRule;
use App\Models\Transaction;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Admin → Transactions → History: every request and cash out, with filters and totals. */
class History extends Component
{
    use WithPagination;

    #[Url(except: '')] public string $search = '';
    #[Url(except: '')] public string $kind = '';
    #[Url(except: '')] public string $status = '';
    #[Url(except: '')] public string $payment = '';
    #[Url(except: '')] public string $wallet = '';
    #[Url(except: '')] public string $product = '';
    #[Url(except: '')] public string $type = '';   // a:{action id} (bkci) | r:{SMS rule id} (bkacr)
    #[Url(except: '')] public string $channel = '';
    #[Url(except: '')] public string $dateFrom = '';
    #[Url(except: '')] public string $dateTo = '';

    public ?int $detailId = null;

    public function mount(): void
    {
        abort_unless(auth()->user()->can('transaction.view'), 403);
    }

    public function updating($property): void
    {
        if ($property !== 'detailId') {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'kind', 'status', 'payment', 'wallet', 'product', 'type', 'channel', 'dateFrom', 'dateTo']);
        $this->resetPage();
    }

    public function openDetail(int $id): void
    {
        $this->detailId = Transaction::visible()->findOrFail($id)->id;
    }

    public function closeDetail(): void
    {
        $this->detailId = null;
    }

    protected function day(string $date, bool $end): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        $d = Carbon::createFromFormat('Y-m-d', $date, site_timezone());

        return ($end ? $d->endOfDay() : $d->startOfDay())->setTimezone(config('app.timezone'));
    }

    protected function filtered()
    {
        $search = trim($this->search);
        $from = $this->day($this->dateFrom, false);
        $to = $this->day($this->dateTo, true);

        return Transaction::query()->inShop()->visible()   // the shop picked at the top (owner: all)
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s
                ->where(fn ($t) => $t->searchText($search))
                ->orWhere('account_number', 'like', "%{$search}%")))
            ->when(in_array($this->kind, [Transaction::KIND_REQUEST, Transaction::KIND_CASH_OUT], true), fn ($q) => $q->where('kind', $this->kind))
            ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->when($this->payment !== '', fn ($q) => $q->where('payment_status', $this->payment))
            ->when(ctype_digit($this->wallet), fn ($q) => $q->where('service_id', (int) $this->wallet))
            ->when(ctype_digit($this->product), fn ($q) => $q->where('product_id', (int) $this->product))
            ->when(preg_match('/^a:\d+$/', $this->type) === 1, fn ($q) => $q->where('service_action_id', (int) substr($this->type, 2)))
            ->when(preg_match('/^r:\d+$/', $this->type) === 1,fn ($q) => $q->where('sms_rule_id', (int) substr($this->type, 2)))
            ->when($this->channel !== '', fn ($q) => $q->where('channel', $this->channel))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to));
    }

    public function render(): mixed
    {
        $shopOnly = \App\Services\Shops\Shops::walletProfitHidden();   // the other shops: what the admin gave them

        return view('livewire.admin.transactions.history', [
            'shopOnly' => $shopOnly,
            'showShop' => \App\Services\Shops\Shops::id() === null && \App\Services\Shops\Shops::count() > 1,
            'shopNames' => \App\Services\Shops\Shops::names(),
            'rows' => $this->filtered()->with(['product', 'wallet', 'action:id,code', 'smsRule:id,code,name', 'phone:id,nickname', 'shopCommissions'])->orderByDesc('id')->paginate(30),
            'totals' => [
                'out' => (float) $this->filtered()->where('direction', '-')->where('status', Transaction::SUCCESSFUL)->sum('amount'),
                'in' => (float) $this->filtered()->where('direction', '+')->sum('amount'),
                'commission' => $shopOnly
                    ? (float) \App\Models\CommissionEntry::where('type', \App\Models\CommissionEntry::EARN)->where('shop_id', \App\Services\Shops\Shops::id())
                        ->whereIn('transaction_id', $this->filtered()->select('transactions.id'))->sum('amount')
                    : (float) $this->filtered()->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED])->sum('commission'),
                'due' => (float) $this->filtered()->where('payment_status', Transaction::PAY_DUE)->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED])->sum('amount'),
                'count' => $this->filtered()->count(),
            ],
            'statuses' => [Transaction::REQUESTED, Transaction::PENDING, Transaction::PROCESSING, Transaction::WAITING, Transaction::SUCCESSFUL, Transaction::FAILED, Transaction::REVIEW, Transaction::CANCELLED, Transaction::UNSETTLED, Transaction::SETTLED],
            'wallets' => Service::orderBy('sort_order')->get(['id', 'name']),
            'products' => Product::orderBy('sort_order')->get(['id', 'name']),
            'actionTypes' => ServiceAction::with('service:id,name')->orderBy('code')->get(['id', 'service_id', 'code', 'name']),
            'ruleTypes' => SmsRule::with('wallets:id,name')->where('does', SmsRule::MONEY_IN)->orderBy('code')->get(['id', 'code', 'name']),
            'detail' => $this->detailId ? Transaction::with(['product', 'wallet', 'action', 'smsRule', 'phone', 'creator', 'sender', 'events.user', 'shop'])->visible()->find($this->detailId) : null,
        ])->layout('layouts.admin.admin');
    }
}
