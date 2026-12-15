<?php

namespace App\Livewire\Admin\Services;

use App\Livewire\Admin\Agents\AgentDetail;
use App\Livewire\Traits\WithMediaPicker;
use App\Models\Product;
use App\Services\Routing\ServiceRouter;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Admin → Phones → Services: what customers buy (mobile recharge, DPDC
 * meter, send money …). No balance here — each service is done through a
 * wallet action (Wallets page). "Who can do it?" shows, for an amount, which
 * accounts are ready right now and why the others aren't.
 */
class ProductList extends Component
{
    use WithMediaPicker;

    // Service modal
    public bool $modal = false;
    public ?int $productId = null;
    public string $code = '';
    public string $name = '';
    public string $category = 'mobile_recharge';
    public string $description = '';
    public string $minAmount = '';
    public string $maxAmount = '';
    public string $defaultAccountType = '';
    public array $accountTypes = [];
    public string $numberLength = '';
    public string $numberLabel = '';
    public string $contactMode = '';
    public string $contactLabel = '';
    public string $contactLength = '';
    public string $quickAmounts = '';
    public string $chargeRules = '';
    public ?int $logo_id = null;
    public bool $isActive = true;

    // "Who can do it?" checker
    public bool $checkModal = false;
    public ?int $checkProductId = null;
    public string $checkAmount = '100';
    public string $checkOperator = '';

    protected function authorizeManage(): void
    {
        abort_unless(auth()->user()->can('service.manage'), 403);
    }

    public function open(?int $id = null): void
    {
        $this->authorizeManage();
        $this->resetValidation();
        $product = $id ? Product::findOrFail($id) : null;

        $this->productId = $product?->id;
        $this->code = (string) $product?->code;
        $this->name = (string) $product?->name;
        $this->category = $product?->category ?? 'mobile_recharge';
        $this->description = (string) $product?->description;
        $this->minAmount = $product?->min_amount !== null ? (string) (float) $product->min_amount : '';
        $this->maxAmount = $product?->max_amount !== null ? (string) (float) $product->max_amount : '';
        $this->defaultAccountType = (string) $product?->default_account_type;
        $this->accountTypes = $product?->account_types ?? [];
        $this->numberLength = $product?->number_length ? (string) $product->number_length : '';
        $this->numberLabel = (string) $product?->number_label;
        $this->contactMode = (string) $product?->contact_mode;
        $this->contactLabel = (string) $product?->contact_label;
        $this->contactLength = $product?->contact_length ? (string) $product->contact_length : '';
        $this->quickAmounts = (string) $product?->quickAmountsText();
        $this->chargeRules = (string) $product?->chargeRulesText();
        $this->logo_id = $product?->logo_id;
        $this->isActive = $product?->is_active ?? true;
        $this->modal = true;
    }

    public function save(): void
    {
        $this->authorizeManage();
        $this->validate([
            'code' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9_]+$/', Rule::unique('products', 'code')->ignore($this->productId)],
            'name' => 'required|string|max:100',
            'category' => ['required', Rule::in(array_keys(Product::CATEGORIES))],
            'description' => 'nullable|string|max:1000',
            'minAmount' => 'nullable|numeric|min:0',
            'maxAmount' => 'nullable|numeric|min:0|gte:minAmount',
            'logo_id' => 'nullable|integer|exists:files,id',
            'defaultAccountType' => ['nullable', Rule::in(array_keys(\App\Models\Transaction::ACCOUNT_TYPES))],
            'accountTypes' => 'array',
            'numberLength' => 'nullable|integer|min:4|max:20',
            'numberLabel' => 'nullable|string|max:50',
            'contactMode' => ['nullable', Rule::in(array_keys(Product::CONTACT_MODES))],
            'contactLabel' => 'nullable|string|max:50',
            'contactLength' => 'nullable|integer|min:4|max:20',
            'quickAmounts' => 'nullable|string|max:2000',
            'chargeRules' => 'nullable|string|max:2000',
            'accountTypes.*' => Rule::in(array_keys(\App\Models\Transaction::ACCOUNT_TYPES)),
        ], ['code.regex' => 'Use lowercase letters, digits and underscores.'], ['minAmount' => 'minimum', 'maxAmount' => 'maximum']);

        if ($this->defaultAccountType !== '' && $this->accountTypes && ! in_array($this->defaultAccountType, $this->accountTypes, true)) {
            $this->addError('defaultAccountType', 'Tick this type in "Shows" too, or choose another.');

            return;
        }

        try {
            $quick = Product::parseQuickAmounts($this->quickAmounts);
        } catch (\InvalidArgumentException $e) {
            $this->addError('quickAmounts', $e->getMessage());

            return;
        }
        try {
            $charges = Product::parseChargeRules($this->chargeRules);
        } catch (\InvalidArgumentException $e) {
            $this->addError('chargeRules', $e->getMessage());

            return;
        }

        $product = Product::updateOrCreate(['id' => $this->productId], [
            'code' => $this->code,
            'name' => $this->name,
            'category' => $this->category,
            'description' => $this->description ?: null,
            'min_amount' => $this->minAmount !== '' ? $this->minAmount : null,
            'max_amount' => $this->maxAmount !== '' ? $this->maxAmount : null,
            'default_account_type' => $this->defaultAccountType ?: null,
            'number_length' => $this->numberLength !== '' ? (int) $this->numberLength : null,
            'number_label' => trim($this->numberLabel) ?: null,
            'contact_mode' => $this->contactMode ?: null,
            'contact_label' => trim($this->contactLabel) ?: null,
            'quick_amounts' => $quick ?: null,
            'charge_rules' => $charges,
            'contact_length' => $this->contactMode !== '' && $this->contactLength !== '' ? (int) $this->contactLength : null,
            'account_types' => array_values(array_intersect(array_keys(\App\Models\Transaction::ACCOUNT_TYPES), $this->accountTypes)) ?: null,
            'logo_id' => $this->logo_id,
            'is_active' => $this->isActive,
            'sort_order' => $this->productId ? (Product::find($this->productId)?->sort_order ?? 0) : (Product::max('sort_order') ?? 0) + 1,
        ]);

        activity('services')->causedBy(auth()->user())->performedOn($product)->event($this->productId ? 'updated' : 'created')
            ->log("Service \"{$product->name}\" " . ($this->productId ? 'updated' : 'created'));

        $this->modal = false;
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Service saved']);
    }

    public function toggle(int $id): void
    {
        $this->authorizeManage();
        $product = Product::findOrFail($id);
        $product->update(['is_active' => ! $product->is_active]);
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$product->name} " . ($product->is_active ? 'on' : 'off')]);
    }

    public function delete(int $id): void
    {
        $this->authorizeManage();
        $product = Product::findOrFail($id);
        $product->delete();   // wallet actions stay, just unlinked (product_id → null)

        activity('services')->causedBy(auth()->user())->event('deleted')->log("Service \"{$product->name}\" deleted");
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Service deleted']);
    }

    public function openCheck(int $id): void
    {
        $this->checkProductId = Product::findOrFail($id)->id;
        $this->checkModal = true;
    }

    public function render(ServiceRouter $router): mixed
    {
        abort_unless(auth()->user()->can('service.view'), 403);

        $checkProduct = $this->checkProductId ? Product::find($this->checkProductId) : null;
        $check = $checkProduct && is_numeric($this->checkAmount)
            ? $router->candidates($checkProduct, (float) $this->checkAmount, $this->checkOperator ?: null)
            : null;

        return view('livewire.admin.services.product-list', [
            'products' => Product::with(['actions' => fn ($q) => $q->with('service:id,name,logo_id,is_active'), 'smsRules.wallets:id,name,logo_id'])->orderBy('sort_order')->orderBy('name')->get(),
            'categories' => Product::CATEGORIES,
            'operators' => AgentDetail::OPERATORS,
            'checkProduct' => $checkProduct,
            'check' => $check,
        ])->layout('layouts.admin.admin');
    }
}
