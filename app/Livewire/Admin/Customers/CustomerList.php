<?php

namespace App\Livewire\Admin\Customers;

use App\Models\CustomerAccount;
use App\Models\Profile;
use App\Models\ProfileType;
use App\Services\Customers\CustomerBook;
use App\Services\ProfileService;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin → Customers: every customer with their numbers and khata. Search
 * finds them by any number they use (own SIM, mother's number, bKash,
 * DPDC meter …).
 */
class CustomerList extends Component
{
    use WithPagination;

    #[Url(except: '')] public string $search = '';
    #[Url(except: '')] public string $show = '';   // owes | advance

    public bool $addModal = false;
    public string $name = '';
    public string $phone = '';

    public function mount(): void
    {
        abort_unless(auth()->user()->canAny(['transaction.view', 'profile.view']), 403);
    }

    public function updating($property): void
    {
        if (in_array($property, ['search', 'show'], true)) {
            $this->resetPage();
        }
    }

    public function openAdd(): void
    {
        abort_unless(auth()->user()->can('profile.create'), 403);
        $this->resetValidation();
        $this->reset(['name', 'phone']);
        $this->addModal = true;
    }

    public function saveAdd(ProfileService $profiles)
    {
        abort_unless(auth()->user()->can('profile.create'), 403);
        $this->validate([
            'name' => 'required|string|max:100',
            'phone' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{6,20}$/'],
        ]);
        $digits = CustomerAccount::digits($this->phone);
        $tail = substr($digits, -10);
        if (strlen($digits) >= 10 && ($existing = CustomerBook::byPhone(Profile::ofType('customer'), $tail)->first())) {
            $this->addError('phone', "{$existing->display_name} already has this number.");

            return null;
        }

        $type = ProfileType::where('slug', 'customer')->firstOrFail();
        $profile = $profiles->create([
            'first_name' => trim($this->name),
            'display_name' => trim($this->name),
            'country_code' => '+880',
            'phone' => $digits,
            'status' => 'active',
        ], [$type->id => []]);
        activity('profiles')->causedBy(auth()->user())->performedOn($profile)->event('created')
            ->log("Customer \"{$profile->display_name}\" added");

        return $this->redirectRoute('admin.customers.show', $profile, navigate: true);
    }

    protected function query()
    {
        $search = trim($this->search);
        $digits = preg_replace('/\D+/', '', $search);
        $balance = '(SELECT COALESCE(SUM(amount), 0) FROM customer_entries WHERE customer_entries.profile_id = profiles.id)';

        return Profile::ofType('customer')
            ->when($search !== '', fn ($q) => $q->where(function ($q) use ($search, $digits) {
                $q->where('display_name', 'like', "%{$search}%");
                if (strlen($digits) >= 3) {
                    $q->orWhere(fn ($q) => CustomerBook::byPhone($q, $digits, true))
                        ->orWhereIn('id', CustomerAccount::where('number', 'like', "%{$digits}%")->select('profile_id'));
                }
                $q->orWhereIn('id', CustomerAccount::where('label', 'like', "%{$search}%")->orWhere('holder_name', 'like', "%{$search}%")->select('profile_id'));
            }))
            ->when($this->show === 'owes', fn ($q) => $q->whereRaw("{$balance} > 0.005"))
            ->when($this->show === 'advance', fn ($q) => $q->whereRaw("{$balance} < -0.005"));
    }

    public function render(): mixed
    {
        $rows = $this->query()
            ->withCount('customerAccounts')
            ->withSum('customerEntries as balance', 'amount')
            ->withMax('transactions as last_tx_at', 'created_at')
            ->orderByDesc('last_tx_at')->orderBy('display_name')
            ->paginate(30);

        $totals = DB::table('customer_entries')->selectRaw('profile_id, SUM(amount) as total')->groupBy('profile_id')->get();

        return view('livewire.admin.customers.customer-list', [
            'rows' => $rows,
            'owes' => (float) $totals->where('total', '>', 0.005)->sum('total'),
            'advance' => (float) -$totals->where('total', '<', -0.005)->sum('total'),
            'count' => Profile::ofType('customer')->count(),
        ])->layout('layouts.admin.admin');
    }
}
