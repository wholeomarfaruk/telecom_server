<?php

namespace App\Livewire\Admin\Shops;

use App\Models\CommissionAssignment;
use App\Models\CommissionEntry;
use App\Models\CommissionRule;
use App\Models\Product;
use App\Models\Service;
use App\Models\Shop;
use App\Services\Shops\CommissionBook;
use App\Services\Shops\Shops;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionException;
use Carbon\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin → Services → Commission. The owner gives rules (saved once in the
 * Library, tab Commission rules) to shops
 * for services / wallets; what a shop earns goes into its fund at once. Shop staff see
 * only their own shop's commission and its history.
 */
class Commissions extends Component
{
    use WithPagination;

    #[Url]
    public string $tab = 'shops';   // shops | given | history
    #[Url]
    public string $shopFilter = '';
    public bool $showEnded = false;

    // Give a rule to shops
    public bool $giveModal = false;
    public string $giveRule = '';
    public string $shopsMode = 'all';   // all | some
    public array $shopIds = [];
    public string $productsMode = 'all';
    public array $productIds = [];
    public string $walletsMode = 'all';
    public array $walletIds = [];
    public bool $instead = false;
    public string $startsOn = '';
    public string $endsOn = '';

    // Pay
    public bool $payModal = false;
    public ?int $payShopId = null;
    public string $payAmount = '';
    public string $payNote = '';
    public string $payPin = '';

    public function mount(): void
    {
        abort_unless(auth()->user()->canAny(['shop.manage', 'shop.all', 'cash.view']), 403);
        abort_if(! $this->isOwner() && Shops::hides('profit'), 403);
        // Library → a rule's "Give to shops"
        if (($rule = request()->integer('give')) && auth()->user()->can('shop.manage')) {
            $this->openGive($rule);
        }
    }

    protected function manage(): void
    {
        abort_unless(auth()->user()->can('shop.manage'), 403);
    }

    protected function isOwner(): bool
    {
        return auth()->user()->canAny(['shop.manage', 'shop.all']);
    }

    public function updatedShopFilter(): void
    {
        $this->resetPage();
    }

    // ── Given to shops ──────────────────────────────────────────────────

    /** @param  ?int  $from  one given before, to start from */
    public function openGive(?int $ruleId = null, ?int $from = null): void
    {
        $this->manage();
        $this->resetValidation();
        $this->reset(['giveRule', 'shopsMode', 'shopIds', 'productsMode', 'productIds', 'walletsMode', 'walletIds', 'instead', 'startsOn', 'endsOn']);
        $a = $from ? CommissionAssignment::findOrFail($from) : null;
        $rule = CommissionRule::find($a?->commission_rule_id ?? $ruleId);
        $this->giveRule = (string) $rule?->id;
        if ($a) {
            foreach (['shops' => [$a->shop_ids, 'shopIds'], 'products' => [$a->product_ids, 'productIds'], 'wallets' => [$a->service_ids, 'walletIds']] as $what => [$ids, $field]) {
                $this->{$what . 'Mode'} = $ids === null ? 'all' : 'some';
                $this->$field = array_map('strval', $ids ?? []);
            }
            $this->instead = $a->instead;
        }
        $this->giveModal = true;
    }

    public function saveGive(): void
    {
        $this->manage();
        $today = local_time(now())->toDateString();
        $this->validate([
            'giveRule' => ['required', Rule::exists('commission_rules', 'id')->whereNull('deleted_at')],
            'shopIds' => $this->shopsMode === 'some' ? 'required|array' : 'array',
            'shopIds.*' => 'exists:shops,id',
            'productIds' => $this->productsMode === 'some' ? 'required|array' : 'array',
            'productIds.*' => 'exists:products,id',
            'walletIds' => $this->walletsMode === 'some' ? 'required|array' : 'array',
            'walletIds.*' => 'exists:services,id',
            'startsOn' => 'nullable|date_format:Y-m-d|after_or_equal:' . $today,
            'endsOn' => 'nullable|date_format:Y-m-d|after_or_equal:' . ($this->startsOn ?: $today),
        ], [
            'giveRule.*' => 'Choose a rule.', 'shopIds.required' => 'Tick at least one shop.', 'productIds.required' => 'Tick at least one service.',
            'walletIds.required' => 'Tick at least one wallet.', 'startsOn.after_or_equal' => 'It can only start today or later.',
        ]);

        $midnight = fn (string $day) => Carbon::createFromFormat('!Y-m-d', $day, site_timezone());
        $ids = fn (string $mode, array $ids) => $mode === 'some' ? array_values(array_unique(array_map('intval', $ids))) : null;
        $a = CommissionAssignment::create([
            'commission_rule_id' => (int) $this->giveRule,
            'shop_ids' => $ids($this->shopsMode, $this->shopIds),
            'product_ids' => $ids($this->productsMode, $this->productIds),
            'service_ids' => $ids($this->walletsMode, $this->walletIds),
            'instead' => $this->shopsMode === 'some' && $this->instead,
            'starts_at' => $this->startsOn !== '' && $this->startsOn !== $today ? $midnight($this->startsOn)->utc() : now(),
            'ends_at' => $this->endsOn !== '' ? $midnight($this->endsOn)->addDay()->utc() : null,   // that day included
            'user_id' => auth()->id(),
        ]);
        activity()->performedOn($a)->causedBy(auth()->user())->log("Commission given: {$a->rule->name}");
        $this->giveModal = false;
        $this->tab = 'given';
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$a->rule->name} is on"]);
    }

    public function stop(int $id): void
    {
        $this->manage();
        $a = CommissionAssignment::with('rule')->findOrFail($id);
        if (! $a->ended()) {
            $a->update(['ends_at' => now()]);
            activity()->performedOn($a)->causedBy(auth()->user())->log("Commission stopped: {$a->rule->name}");
        }
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$a->rule->name} stopped — what was earned stays"]);
    }

    // ── Pay ─────────────────────────────────────────────────────────────

    public function openPay(int $shopId, CommissionBook $book): void
    {
        $this->manage();
        $this->resetValidation();
        $shop = Shop::findOrFail($shopId);
        $this->payShopId = $shop->id;
        $this->reset(['payNote', 'payPin']);
        $this->payAmount = number_format(max(0, $book->balance($shop)), 2, '.', '');
        $this->payModal = true;
    }

    public function pay(CommissionBook $book): void
    {
        $this->manage();
        $this->resetValidation();
        $shop = Shop::findOrFail($this->payShopId);
        $amount = (float) str_replace([',', '৳', ' '], '', $this->payAmount);
        try {
            $book->pay($shop, $amount, $this->payNote, auth()->user(), $this->payPin);
        } catch (TransactionException $e) {
            $this->addError('payPin', $e->getMessage());

            return;
        }
        activity()->performedOn($shop)->causedBy(auth()->user())->log("Commission ৳{$amount} paid by hand · {$shop->name}");
        $this->payModal = false;
        $this->reset(['payAmount', 'payNote', 'payPin']);
        $this->dispatch('toast', ['type' => 'success', 'message' => "Commission paid · {$shop->name}"]);
    }

    public function showHistory(int $shopId): void
    {
        $this->shopFilter = (string) $shopId;
        $this->tab = 'history';
        $this->resetPage();
    }

    public function render(CommissionBook $book): mixed
    {
        $owner = $this->isOwner();
        $tabs = $owner ? ['shops' => 'Shops', 'given' => 'Given now', 'history' => 'History'] : ['shops' => 'Commission', 'history' => 'History'];
        if (! isset($tabs[$this->tab])) {
            $this->tab = 'shops';
        }
        $shops = Shop::when(! $owner, fn ($q) => $q->whereIn('id', Shops::allowedIds()))->orderByDesc('is_default')->orderBy('name')->get();

        return view('livewire.admin.shops.commissions', [
            'tabs' => $tabs,
            'shops' => $shops,
            'shopNames' => $shops->pluck('name', 'id'),
            'balances' => $book->balances(),
            'today' => $this->tab === 'shops' ? $book->earnedSince(local_today()) : [],
            'month' => $this->tab === 'shops' ? $book->earnedSince(Carbon::now(site_timezone())->startOfMonth()->utc()) : [],
            'given' => $this->tab === 'given'
                ? CommissionAssignment::with('rule')->when(! $this->showEnded, fn ($q) => $q->notEnded())->latest('id')->limit(200)->get()
                : collect(),
            'rules' => $owner ? CommissionRule::orderBy('name')->get() : collect(),
            'products' => $owner ? Product::orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'is_active']) : collect(),
            'wallets' => $owner ? Service::orderBy('name')->get(['id', 'name', 'is_active']) : collect(),
            'entries' => $this->tab === 'history'
                ? CommissionEntry::whereNotIn('type', [CommissionEntry::COUNT, CommissionEntry::TO_FUND])->whereIn('shop_id', $shops->modelKeys())
                    ->when($this->shopFilter !== '', fn ($q) => $q->where('shop_id', (int) $this->shopFilter))
                    ->with('user:id,name')->latest('id')->simplePaginate(50)
                : null,
            'payShop' => $this->payModal ? Shop::find($this->payShopId) : null,
            'hasPin' => app(ActionPin::class)->isSet(auth()->user()),
        ])->layout('layouts.admin.admin');
    }
}
