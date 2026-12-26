<?php

namespace App\Livewire\Admin\Shops;

use App\Models\FundEntry;
use App\Models\Shop;
use App\Models\User;
use App\Services\Shops\FundBook;
use App\Services\Shops\Shops;
use App\Services\Shops\ShopStats;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionException;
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
    public bool $ownShop = false;

    /** Fund: add | take_back | move; cash: give_cash | take_cash (the drawer), for one shop. */
    public bool $fundModal = false;
    public ?int $fundShopId = null;
    public string $fundAction = 'add';
    public string $fundAmount = '';
    public string $fundTo = '';
    public string $fundNote = '';
    public string $fundPin = '';

    /** What the shop's people see (Shops::VISIBILITY). */
    public bool $seesModal = false;
    public ?int $seesShopId = null;
    /** @var array<string, bool> */
    public array $sees = [];

    public bool $ledgerModal = false;
    public ?int $ledgerShopId = null;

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
        $this->ownShop = FundBook::isOwnShop($shop);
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
                // The admin's own shop: no fund, sends from what the other shops don't have. Only one.
                'settings' => array_merge($shop->settings ?? [], ['own_shop' => $this->ownShop]),
            ])->save();
            if ($this->ownShop) {
                Shop::whereKeyNot($shop->id)->get()->filter(fn ($o) => FundBook::isOwnShop($o))
                    ->each(fn ($o) => $o->update(['settings' => array_merge($o->settings ?? [], ['own_shop' => false])]));
            }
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

    // ── What they see ───────────────────────────────────────────────────

    public function openSees(int $id): void
    {
        $this->manage();
        $shop = Shop::findOrFail($id);
        $this->seesShopId = $shop->id;
        $this->sees = array_map(fn ($v) => $v[2], Shops::visibility($shop));
        $this->seesModal = true;
    }

    public function saveSees(): void
    {
        $this->manage();
        $shop = Shop::findOrFail($this->seesShopId);
        $before = Shops::visibility($shop);
        $new = [];
        $changed = [];
        foreach ($before as $key => [$label, , $shown]) {
            $new[$key] = (bool) ($this->sees[$key] ?? $shown);
            if ($new[$key] !== $shown) {
                $changed[] = $label . ($new[$key] ? ' shown' : ' hidden');
            }
        }
        $settings = $shop->settings ?? [];
        $shop->update(['settings' => array_merge($settings, ['sees' => array_merge($settings['sees'] ?? [], $new)])]);
        if ($changed) {
            activity()->performedOn($shop)->causedBy(auth()->user())->log("What {$shop->name} sees: " . implode(', ', $changed));
        }
        $this->seesModal = false;
        $this->dispatch('toast', ['type' => 'success', 'message' => "What {$shop->name} sees: saved"]);
    }

    // ── Fund ────────────────────────────────────────────────────────────

    public function openFund(int $id, string $action = 'add'): void
    {
        $this->manage();
        $this->resetValidation();
        $this->fundShopId = Shop::findOrFail($id)->id;
        $this->fundAction = in_array($action, ['add', 'take_back', 'move', 'give_cash', 'take_cash'], true) ? $action : 'add';
        $this->reset(['fundAmount', 'fundTo', 'fundNote', 'fundPin']);
        $this->fundModal = true;
    }

    public function saveFund(FundBook $book): void
    {
        $this->manage();
        $this->resetValidation();
        $shop = Shop::findOrFail($this->fundShopId);
        $amount = (float) str_replace([',', '৳', ' '], '', $this->fundAmount);
        try {
            match ($this->fundAction) {
                'take_back' => $book->takeBack($shop, $amount, $this->fundNote, auth()->user(), $this->fundPin),
                // Cash the owner gives to / takes from the shop's drawer (Cash page: Owner put in / took).
                'give_cash' => app(\App\Services\Shops\CashBook::class)->add($shop, 'owner_in', $amount, $this->fundNote, auth()->user(), $this->fundPin),
                'take_cash' => app(\App\Services\Shops\CashBook::class)->add($shop, 'owner_out', $amount, $this->fundNote, auth()->user(), $this->fundPin),
                'move' => $book->move($shop, Shop::find((int) $this->fundTo) ?? throw new TransactionException('Choose the other shop.'),
                    $amount, $this->fundNote, auth()->user(), $this->fundPin),
                default => $book->add($shop, $amount, $this->fundNote, auth()->user(), $this->fundPin),
            };
        } catch (TransactionException $e) {
            $this->addError('fundPin', $e->getMessage());

            return;
        }
        activity()->performedOn($shop)->causedBy(auth()->user())
            ->log((str_contains($this->fundAction, 'cash') ? 'Cash ' : 'Fund ') . str_replace('_', ' ', $this->fundAction) . " ৳{$amount} · {$shop->name}");
        $this->fundModal = false;
        $this->reset(['fundAmount', 'fundTo', 'fundNote', 'fundPin']);
        $this->dispatch('toast', ['type' => 'success', 'message' => match ($this->fundAction) {
            'take_back' => 'Fund taken back', 'move' => 'Fund moved', 'give_cash' => 'Cash given', 'take_cash' => 'Cash taken', default => 'Fund added',
        } . " · {$shop->name}"]);
    }

    /** The shop's cash page (its drawer and history): that shop chosen at the top. */
    public function openCash(int $id): mixed
    {
        Shops::choose(Shop::findOrFail($id)->id);

        return $this->redirectRoute('admin.cash.index', navigate: true);
    }

    public function openLedger(int $id): void
    {
        $this->ledgerShopId = Shop::findOrFail($id)->id;
        $this->ledgerModal = true;
    }

    /** @return array<int, array{fund: float, available: float, own: bool}> */
    protected function fundView(): array
    {
        $book = app(FundBook::class);
        $balances = $book->balances();

        return Shop::all()->mapWithKeys(fn (Shop $s) => [$s->id => [
            'fund' => $balances[$s->id] ?? 0.0,
            'available' => FundBook::isOwnShop($s) ? $book->available($s) : ($balances[$s->id] ?? 0.0),
            'own' => FundBook::isOwnShop($s),
        ]])->all();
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
            'seesShop' => $seesShop = $this->seesModal ? Shop::find($this->seesShopId) : null,
            'seesItems' => $seesShop ? Shops::visibility($seesShop) : [],
            'fund' => $this->fundView(),
            'commission' => app(\App\Services\Shops\CommissionBook::class)->earnedSince(\Carbon\Carbon::now(site_timezone())->startOfMonth()->utc()),
            'fundShop' => $this->fundModal ? Shop::find($this->fundShopId) : null,
            'ledgerShop' => $this->ledgerModal ? Shop::find($this->ledgerShopId) : null,
            'ledger' => $this->ledgerModal
                ? FundEntry::where('shop_id', $this->ledgerShopId)->with(['user:id,name', 'transaction:id,reference'])->latest('id')->limit(200)->get()
                : collect(),
            'hasPin' => app(ActionPin::class)->isSet(auth()->user()),
        ])->layout('layouts.admin.admin');
    }
}
