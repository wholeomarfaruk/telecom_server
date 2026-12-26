<?php

namespace App\Livewire\Admin\Shops;

use App\Models\CashClosing;
use App\Models\CashEntry;
use App\Models\Shop;
use App\Models\Transaction;
use App\Services\Shops\CashBook;
use App\Services\Shops\CommissionBook;
use App\Services\Shops\FundBook;
use App\Services\Shops\Shops;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionException;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin → Cash: the shop's cash drawer. What should be in it, every line that
 * moved it (sales, cash out given, khata, expenses …), and "count the drawer".
 * Owners looking at all shops see each shop's drawer side by side.
 */
class CashDrawer extends Component
{
    use WithPagination;

    /** Bangladeshi notes and coins, for counting. */
    public const NOTES = [1000, 500, 200, 100, 50, 20, 10, 5, 2, 1];

    /**
     * What each line is, in the words of the counter (this page is for shop
     * staff): [name, what it means]. The books keep CashEntry::TYPES.
     */
    public const WORDS = [
        'sale' => ['Customer paid', 'Recharge, send money, cash in, bill'],
        'payout' => ['Cash out paid', 'Customer কে হাতে দেওয়া টাকা'],
        'khata' => ['Khata money', 'বাকি শোধ বা জমা'],
        'expense' => ['Shop expense', 'চা, রিকশা, ভাড়া, কাগজ'],
        'owner_in' => ['Owner added cash', 'মালিক drawer এ টাকা রাখলে'],
        'owner_out' => ['Owner took cash', 'মালিক drawer থেকে টাকা নিলে'],
        'transfer_in' => ['From another shop', 'অন্য দোকানের পাঠানো cash'],
        'transfer_out' => ['Sent to another shop', 'এই drawer থেকে অন্য দোকানে'],
        'opening' => ['Opening cash', 'হিসাব শুরুর সময় drawer এ যা ছিল'],
        'short_over' => ['Count short / extra', 'গুনে যা মেলেনি'],
        'adjust' => ['Correction', 'লিখতে ভুল হলে কমানো বা বাড়ানো'],
    ];

    #[Url(except: '')] public string $type = '';
    #[Url(except: '')] public string $date = '';

    // Entry by hand
    public bool $entryModal = false;
    public string $entryType = 'expense';
    public string $entryAmount = '';
    public string $entryNote = '';
    public string $entryPin = '';

    // Transfer to another shop
    public bool $transferModal = false;
    public string $transferTo = '';
    public string $transferAmount = '';
    public string $transferNote = '';
    public string $transferPin = '';

    // Count the drawer
    public bool $countModal = false;
    /** @var array<string, string> note => how many */
    public array $notes = [];
    public string $countTotal = '';
    public string $countNote = '';
    public string $countPin = '';

    public function mount(): void
    {
        abort_unless(auth()->user()->can('cash.view'), 403);
    }

    public function updating($property): void
    {
        if (in_array($property, ['type', 'date'], true)) {
            $this->resetPage();
        }
    }

    protected function shop(): Shop
    {
        $shop = Shops::current();
        if (! $shop) {
            throw new TransactionException('Pick a shop at the top first — you are looking at all shops.');
        }

        return $shop;
    }

    protected function manage(): void
    {
        abort_unless(auth()->user()->can('cash.manage'), 403);
    }

    /** Owner, all shops: open one shop's drawer. */
    public function openShop(int $id): mixed
    {
        Shops::choose($id);

        return $this->redirectRoute('admin.cash.index', navigate: true);
    }

    public function showType(string $type): void
    {
        $this->type = array_key_exists($type, CashEntry::TYPES) ? $type : '';
        $this->date = '';
        $this->resetPage();
    }

    /** Owner money in / out and transfers between shops: owners only. */
    protected function ownerTypes(): array
    {
        return Shops::seesAll(auth()->user()) ? ['owner_in', 'owner_out'] : [];
    }

    public function openEntry(string $type = 'expense'): void
    {
        $this->manage();
        $this->resetValidation();
        $this->reset(['entryAmount', 'entryNote', 'entryPin']);
        $this->entryType = $this->typeAllowed($type) ? $type : 'expense';
        $this->entryModal = true;
    }

    protected function typeAllowed(string $type): bool
    {
        return array_key_exists($type, CashEntry::MANUAL)
            && (! in_array($type, ['owner_in', 'owner_out'], true) || in_array($type, $this->ownerTypes(), true));
    }

    public function saveEntry(CashBook $book): void
    {
        $this->manage();
        $this->resetValidation();
        try {
            if (! $this->typeAllowed($this->entryType)) {
                throw new TransactionException('Only the owner can do that.');
            }
            $book->add($this->shop(), $this->entryType, (float) str_replace([',', '৳'], '', $this->entryAmount), $this->entryNote, auth()->user(), $this->entryPin);
        } catch (TransactionException $e) {
            $this->addError('entryPin', $e->getMessage());

            return;
        }
        $this->entryModal = false;
        $this->dispatch('toast', ['type' => 'success', 'message' => self::WORDS[$this->entryType][0] . ' · Saved']);
    }

    public function openTransfer(): void
    {
        $this->manage();
        abort_unless(Shops::seesAll(auth()->user()), 403);
        $this->resetValidation();
        $this->reset(['transferTo', 'transferAmount', 'transferNote', 'transferPin']);
        $this->transferModal = true;
    }

    public function saveTransfer(CashBook $book): void
    {
        $this->manage();
        abort_unless(Shops::seesAll(auth()->user()), 403);
        $this->resetValidation();
        try {
            $to = Shop::active()->find((int) $this->transferTo) ?? throw new TransactionException('Choose the other shop.');
            $book->transfer($this->shop(), $to, (float) str_replace([',', '৳'], '', $this->transferAmount), $this->transferNote, auth()->user(), $this->transferPin);
        } catch (TransactionException $e) {
            $this->addError('transferPin', $e->getMessage());

            return;
        }
        $this->transferModal = false;
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Sent to ' . $to->name]);
    }

    public function openCount(): void
    {
        $this->manage();
        $this->resetValidation();
        $this->reset(['countTotal', 'countNote', 'countPin']);
        $this->notes = array_fill_keys(array_map('strval', self::NOTES), '');
        $this->countModal = true;
    }

    /** Sum of the notes counted; the total box wins when typed. */
    protected function counted(): ?float
    {
        $typed = trim(str_replace([',', '৳'], '', $this->countTotal));
        if ($typed !== '') {
            return is_numeric($typed) ? (float) $typed : null;
        }
        $sum = 0;
        $any = false;
        foreach ($this->notes as $note => $n) {
            if (ctype_digit(trim((string) $n))) {
                $sum += (int) $note * (int) $n;
                $any = true;
            }
        }

        return $any ? (float) $sum : null;
    }

    public function saveCount(CashBook $book): void
    {
        $this->manage();
        $this->resetValidation();
        try {
            $counted = $this->counted() ?? throw new TransactionException('Count the notes, or type the total.');
            $notes = collect($this->notes)->filter(fn ($n) => ctype_digit(trim((string) $n)) && (int) $n > 0)->map(fn ($n) => (int) $n)->all();
            $closing = $book->close($this->shop(), $counted, $this->countNote, auth()->user(), $this->countPin, $notes);
        } catch (TransactionException $e) {
            $this->addError('countPin', $e->getMessage());

            return;
        }
        $this->countModal = false;
        $diff = (float) $closing->difference;
        $this->dispatch('toast', ['type' => abs($diff) < 0.01 ? 'success' : 'warning', 'message' => abs($diff) < 0.01
            ? 'Matched · ৳' . number_format($counted, 2)
            : 'Saved · ৳' . number_format(abs($diff), 2) . ($diff < 0 ? ' short' : ' extra')]);
    }

    protected function dayRange(): ?array
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->date)) {
            return null;
        }
        $d = Carbon::createFromFormat('Y-m-d', $this->date, site_timezone());

        return [$d->copy()->startOfDay()->setTimezone(config('app.timezone')), $d->copy()->endOfDay()->setTimezone(config('app.timezone'))];
    }

    /** Today in and out per shop (owner, all shops). */
    protected function overview(CashBook $book): array
    {
        $today = now(site_timezone())->startOfDay()->setTimezone(config('app.timezone'));

        return Shop::active()->orderByDesc('is_default')->orderBy('name')->get()->map(fn (Shop $s) => [
            'shop' => $s,
            'balance' => $s->cashBalance(),
            'in' => round((float) $s->cashEntries()->where('created_at', '>=', $today)->where('amount', '>', 0)->sum('amount'), 2),
            'out' => round((float) $s->cashEntries()->where('created_at', '>=', $today)->where('amount', '<', 0)->sum('amount'), 2),
            'last' => $s->closings()->latest('id')->first(),
        ])->all();
    }

    /** The shop's money that is not in the drawer, so the two are not mixed up. */
    protected function otherMoney(Shop $shop): array
    {
        $waiting = Transaction::cashOuts()->inShop()->where('status', Transaction::UNSETTLED);

        return [
            'fund' => app(FundBook::class)->available($shop),
            'commission' => app(CommissionBook::class)->earnedSince(Carbon::now(site_timezone())->startOfMonth()->utc())[$shop->id] ?? 0.0,
            'waiting' => (float) (clone $waiting)->sum('amount'),
            'waitingCount' => $waiting->count(),
        ];
    }

    public function render(CashBook $book): mixed
    {
        $shop = Shops::current();
        $range = $this->dayRange();

        return view('livewire.admin.shops.cash-drawer', [
            'shop' => $shop,
            'overview' => $shop ? [] : $this->overview($book),
            'balance' => $shop?->cashBalance() ?? 0.0,
            'since' => $shop ? $book->sinceLastClosing($shop) : null,
            'rows' => $shop
                ? CashEntry::where('shop_id', $shop->id)
                    ->with(['user:id,name', 'transaction:id,reference', 'profile:id,uuid,display_name', 'otherShop:id,name'])
                    ->when(array_key_exists($this->type, CashEntry::TYPES), fn ($q) => $q->where('type', $this->type))
                    ->when($range, fn ($q) => $q->whereBetween('created_at', $range))
                    ->latest('id')->paginate(40)
                : null,
            'closings' => $shop ? CashClosing::where('shop_id', $shop->id)->with('user:id,name')->latest('id')->limit(10)->get() : collect(),
            'otherShops' => $shop ? Shop::active()->whereKeyNot($shop->id)->orderBy('name')->get(['id', 'name']) : collect(),
            'manualTypes' => collect(CashEntry::MANUAL)->keys()->filter(fn ($t) => $this->typeAllowed($t))->values(),
            'today' => local_today(),
            'money' => $shop ? $this->otherMoney($shop) : null,
            'canOwner' => Shops::seesAll(auth()->user()),
            'hasPin' => app(ActionPin::class)->isSet(auth()->user()),
            'countSum' => $this->countModal ? $this->counted() : null,
        ])->layout('layouts.admin.admin');
    }
}
