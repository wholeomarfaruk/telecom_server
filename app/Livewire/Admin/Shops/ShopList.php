<?php

namespace App\Livewire\Admin\Shops;

use App\Models\Shop;
use App\Models\User;
use App\Services\Shops\Shops;
use App\Services\Shops\ShopStats;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Admin → Shops (owner): the branches, who works in each, and how each did
 * today (sales, cash out, profit, dues, cash in the drawer). Phones, SIMs and
 * wallets are shared by every shop, so they are not set here.
 */
class ShopList extends Component
{
    public bool $formModal = false;
    public ?int $editId = null;
    public string $code = '';
    public string $name = '';
    public string $address = '';
    public string $phone = '';
    public bool $isActive = true;
    public bool $isDefault = false;

    public bool $staffModal = false;
    public ?int $staffShopId = null;
    /** @var array<int|string, string> user id => '' | manager | staff */
    public array $staff = [];
    public string $staffSearch = '';

    public function mount(): void
    {
        abort_unless(auth()->user()->canAny(['shop.manage', 'shop.all']), 403);
    }

    protected function manage(): void
    {
        abort_unless(auth()->user()->can('shop.manage'), 403);
    }

    public function openForm(?int $id = null): void
    {
        $this->manage();
        $this->resetValidation();
        $shop = $id ? Shop::findOrFail($id) : null;
        $this->editId = $shop?->id;
        $this->code = $shop->code ?? '';
        $this->name = $shop->name ?? '';
        $this->address = $shop->address ?? '';
        $this->phone = $shop->phone ?? '';
        $this->isActive = $shop->is_active ?? true;
        $this->isDefault = $shop->is_default ?? false;
        $this->formModal = true;
    }

    public function save(): void
    {
        $this->manage();
        $this->code = strtoupper(trim($this->code));
        $this->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('shops', 'code')->ignore($this->editId)],
            'name' => 'required|string|max:100',
            'address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:30',
        ], ['code.regex' => 'Letters, numbers, - and _ only (e.g. MIRPUR).']);

        $shop = $this->editId ? Shop::findOrFail($this->editId) : new Shop();
        if ($shop->is_default && ! $this->isActive) {
            $this->addError('isActive', 'The main shop can\'t be turned off — make another shop the main one first.');

            return;
        }
        DB::transaction(function () use ($shop) {
            $shop->fill([
                'code' => $this->code,
                'name' => trim($this->name),
                'address' => trim($this->address) ?: null,
                'phone' => trim($this->phone) ?: null,
                'is_active' => $this->isActive,
            ])->save();
            if ($this->isDefault && ! $shop->is_default) {
                Shop::whereKeyNot($shop->id)->update(['is_default' => false]);
                $shop->update(['is_default' => true]);
            }
        });
        Shops::flush();
        $this->formModal = false;
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$shop->name} saved"]);
    }

    public function openStaff(int $id): void
    {
        $this->manage();
        $shop = Shop::with('users:id')->findOrFail($id);
        $this->staffShopId = $shop->id;
        $this->staffSearch = '';
        $this->staff = $shop->users->mapWithKeys(fn ($u) => [$u->id => $u->pivot->role])->all();
        $this->staffModal = true;
    }

    public function saveStaff(): void
    {
        $this->manage();
        $shop = Shop::findOrFail($this->staffShopId);
        $sync = collect($this->staff)
            ->filter(fn ($role) => array_key_exists((string) $role, Shop::ROLES))
            ->mapWithKeys(fn ($role, $userId) => [(int) $userId => ['role' => $role]])
            ->filter(fn ($v, $userId) => User::whereKey($userId)->exists())
            ->all();
        $shop->users()->sync($sync);
        Shops::flush();
        activity()->performedOn($shop)->causedBy(auth()->user())->log("Staff of {$shop->name}: " . count($sync));
        $this->staffModal = false;
        $this->dispatch('toast', ['type' => 'success', 'message' => "Staff of {$shop->name} saved"]);
    }

    public function render(): mixed
    {
        $search = trim($this->staffSearch);

        return view('livewire.admin.shops.shop-list', [
            'shops' => Shop::withCount('users')->with(['users:id,name'])->orderByDesc('is_default')->orderBy('name')->get(),
            'today' => ShopStats::today(),
            // Staff to choose from: people who can sign in to the admin panel.
            'people' => $this->staffModal
                ? User::whereHas('panels')
                    ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")))
                    ->with('roles:id,name')->orderBy('name')->limit(100)->get(['id', 'name', 'email', 'phone'])
                : collect(),
            'staffShop' => $this->staffModal ? Shop::find($this->staffShopId) : null,
        ])->layout('layouts.admin.admin');
    }
}
