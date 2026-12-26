<?php

namespace App\Livewire\Admin\Shops;

use App\Livewire\Admin\Agents\AgentDetail;
use App\Models\CommissionAssignment;
use App\Models\CommissionEntry;
use App\Models\CommissionRule;
use App\Models\Product;
use App\Models\Service;
use App\Models\Shop;
use App\Models\Transaction;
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
 * Admin → Shop commission. The owner saves rules once, gives them to shops
 * for services / wallets; what a shop earns goes into its fund at once. Shop staff see
 * only their own shop's commission and its history.
 */
class Commissions extends Component
{
    use WithPagination;

    #[Url]
    public string $tab = 'shops';   // shops | given | rules | history
    #[Url]
    public string $shopFilter = '';
    public bool $showEnded = false;

    // Rule
    public bool $ruleModal = false;
    public ?int $ruleId = null;
    public string $name = '';
    public string $basis = 'per';
    public string $value = '';
    public string $unit = 'taka';
    public string $step = '1000';
    public bool $fullSteps = false;
    public string $period = 'month';
    public string $min = '';
    public string $max = '';
    public string $maxEach = '';
    public array $operators = [];
    public array $accountTypes = [];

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

    // ── Rules ───────────────────────────────────────────────────────────

    /** Common ones to start from. */
    public const EXAMPLES = [
        'per' => ['label' => '৳2 per 1,000', 'name' => '৳2 per 1,000', 'basis' => 'per', 'value' => '2', 'step' => '1000'],
        'percent' => ['label' => '0.2%', 'name' => '0.2%', 'basis' => 'each', 'value' => '0.2', 'unit' => 'percent'],
        'fixed' => ['label' => '৳5 each', 'name' => '৳5 each transaction', 'basis' => 'each', 'value' => '5'],
        'bonus' => ['label' => 'Bonus from ৳1,000', 'name' => '৳1,000+ bonus', 'basis' => 'each', 'value' => '5', 'min' => '1000'],
        'lac' => ['label' => 'Every 1 lac', 'name' => 'Every 1 lac', 'basis' => 'total', 'value' => '100', 'step' => '100000'],
    ];

    protected const RULE_FIELDS = ['name', 'basis', 'value', 'unit', 'step', 'fullSteps', 'period', 'min', 'max', 'maxEach', 'operators', 'accountTypes'];

    public function example(string $key): void
    {
        $this->manage();
        $this->resetValidation();
        $this->reset(self::RULE_FIELDS);
        $this->fill(collect(self::EXAMPLES[$key] ?? [])->except('label')->all());
    }

    public function openRule(?int $id = null, bool $copy = false): void
    {
        $this->manage();
        $this->resetValidation();
        $this->reset(self::RULE_FIELDS);
        $rule = $id ? CommissionRule::findOrFail($id) : null;
        $this->ruleId = $copy ? null : $rule?->id;
        if ($rule) {
            $text = fn ($v) => $v === null ? '' : str_replace(',', '', CommissionRule::number($v));
            $this->name = $rule->name . ($copy ? ' (copy)' : '');
            $this->basis = $rule->basis;
            $this->value = $text($rule->value);
            $this->unit = $rule->unit;
            $this->step = $text($rule->step) ?: '1000';
            $this->fullSteps = $rule->full_steps;
            $this->period = $rule->period ?? 'month';
            $this->min = $text($rule->conditions['min'] ?? null);
            $this->max = $text($rule->conditions['max'] ?? null);
            $this->maxEach = $text($rule->max_each);
            $this->operators = $rule->conditions['operators'] ?? [];
            $this->accountTypes = $rule->conditions['account_types'] ?? [];
        }
        $this->ruleModal = true;
    }

    public function updatedBasis(string $basis): void
    {
        $this->step = $basis === 'total' ? '100000' : '1000';
        if ($basis !== 'each') {
            $this->unit = 'taka';
        }
    }

    /** The form as a rule (not saved), null while the numbers are not there yet. */
    protected function ruleFromForm(): ?CommissionRule
    {
        $n = fn (string $v) => is_numeric($v = str_replace([',', '৳', ' '], '', $v)) ? (float) $v : null;
        $stepped = in_array($this->basis, ['per', 'total'], true);
        if (! $n($this->value) || ($stepped && ! $n($this->step))) {
            return null;
        }

        return new CommissionRule([
            'name' => trim($this->name),
            'basis' => $this->basis,
            'value' => $n($this->value),
            'unit' => $this->basis === 'each' ? $this->unit : 'taka',
            'step' => $stepped ? $n($this->step) : null,
            'full_steps' => $this->basis === 'per' && $this->fullSteps,
            'period' => $this->basis === 'total' ? $this->period : null,
            'max_each' => $this->basis === 'total' ? null : ($n($this->maxEach) ?: null),
            'conditions' => array_filter([
                'min' => $n($this->min) ?: null,
                'max' => $n($this->max) ?: null,
                'operators' => array_values($this->operators),
                'account_types' => array_values($this->accountTypes),
            ]) ?: null,
        ]);
    }

    public function saveRule(): void
    {
        $this->manage();
        foreach (['value', 'step', 'min', 'max', 'maxEach'] as $f) {
            $this->$f = str_replace([',', '৳', ' '], '', $this->$f);
        }
        $this->validate([
            'name' => 'required|string|max:100',
            'basis' => ['required', Rule::in(array_keys(CommissionRule::BASES))],
            'value' => 'required|numeric|gt:0|max:' . ($this->basis === 'each' && $this->unit === 'percent' ? '100' : '1000000'),
            'unit' => 'required|in:taka,percent',
            'step' => $this->basis === 'each' ? 'nullable' : 'required|numeric|min:1|max:1000000000',
            'period' => ['required', Rule::in(array_keys(CommissionRule::PERIODS))],
            'min' => 'nullable|numeric|min:0|max:1000000000',
            'max' => 'nullable|numeric|min:0|max:1000000000' . ($this->min !== '' ? '|gte:min' : ''),
            'maxEach' => 'nullable|numeric|min:0|max:1000000000',
            'operators.*' => Rule::in(array_keys(AgentDetail::OPERATORS)),
            'accountTypes.*' => Rule::in(array_keys(Transaction::ACCOUNT_TYPES)),
        ], [], ['value' => 'commission', 'step' => 'amount', 'min' => 'from', 'max' => 'up to', 'maxEach' => 'most']);

        $rule = $this->ruleId ? CommissionRule::findOrFail($this->ruleId) : new CommissionRule();
        $new = $this->ruleFromForm();
        // A running target counts sales towards its step; another step or period would re-count old sales.
        if ($rule->exists && ($rule->isTotal() || $new->isTotal())
            && [$rule->basis, $rule->step, $rule->period] != [$new->basis, $new->step, $new->period]
            && CommissionEntry::whereIn('commission_assignment_id', $rule->assignments()->select('id'))->exists()) {
            $this->addError('step', 'This rule has already counted sales. Only the commission and conditions can change — for another target make a copy.');

            return;
        }
        $rule->fill($new->only($rule->getFillable()))->save();
        activity()->performedOn($rule)->causedBy(auth()->user())->log("Commission rule {$rule->name}: {$rule->describe()}");
        $this->ruleModal = false;
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$rule->name} saved"]);
    }

    public function deleteRule(int $id): void
    {
        $this->manage();
        $rule = CommissionRule::findOrFail($id);
        if ($rule->assignments()->notEnded()->exists()) {
            $this->dispatch('toast', ['type' => 'error', 'message' => "{$rule->name} is given to shops now — stop it there first."]);

            return;
        }
        $rule->delete();
        activity()->performedOn($rule)->causedBy(auth()->user())->log("Commission rule {$rule->name} deleted");
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$rule->name} deleted"]);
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
        $tabs = $owner ? ['shops' => 'Shops', 'given' => 'Given now', 'rules' => 'Saved rules', 'history' => 'History'] : ['shops' => 'Commission', 'history' => 'History'];
        if (! isset($tabs[$this->tab])) {
            $this->tab = 'shops';
        }
        $shops = Shop::when(! $owner, fn ($q) => $q->whereIn('id', Shops::allowedIds()))->orderByDesc('is_default')->orderBy('name')->get();
        $formRule = $this->ruleModal ? $this->ruleFromForm() : null;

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
            'rules' => $owner ? CommissionRule::withCount(['assignments as running' => fn ($q) => $q->notEnded()])->orderBy('name')->get() : collect(),
            'products' => $owner ? Product::orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'is_active']) : collect(),
            'wallets' => $owner ? Service::orderBy('name')->get(['id', 'name', 'is_active']) : collect(),
            'entries' => $this->tab === 'history'
                ? CommissionEntry::whereNotIn('type', [CommissionEntry::COUNT, CommissionEntry::TO_FUND])->whereIn('shop_id', $shops->modelKeys())
                    ->when($this->shopFilter !== '', fn ($q) => $q->where('shop_id', (int) $this->shopFilter))
                    ->with('user:id,name')->latest('id')->simplePaginate(50)
                : null,
            'formRule' => $formRule,
            'payShop' => $this->payModal ? Shop::find($this->payShopId) : null,
            'operatorNames' => AgentDetail::OPERATORS,
            'hasPin' => app(ActionPin::class)->isSet(auth()->user()),
        ])->layout('layouts.admin.admin');
    }
}
