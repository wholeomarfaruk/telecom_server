<?php

namespace App\Livewire\Admin\Dashboard;

use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\PhoneSms;
use App\Models\Shop;
use App\Models\Transaction;
use App\Services\Agents\PhoneConnections;
use App\Services\Shops\Shops;
use App\Services\Shops\ShopStats;
use App\Services\Transactions\SmsTransactions;
use App\Services\Transactions\TodayStats;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/**
 * Admin → Dashboard, for the owner and for shop staff: today's money, what
 * needs doing on the POS, the last 7 days, recent requests, the cash drawer,
 * customer khata and the phones. Each card shows only when the user may open
 * the page behind it, so an employee sees their shop's work and the owner
 * also sees every shop.
 */
class Dashboard extends Component
{
    public function render(): mixed
    {
        $user = auth()->user();
        $shop = Shops::current();
        $canTx = $user->can('transaction.view');

        return view('livewire.admin.dashboard.dashboard', [
            'user' => $user,
            'shop' => $shop,
            'allShops' => ! $shop && Shops::count() > 1,
            'canTx' => $canTx,
            'noProfit' => Shops::hides('profit'),
            'noSms' => Shops::hides('sms'),
            'today' => $canTx ? TodayStats::summary() + ['soldCount' => TodayStats::soldSince(TodayStats::dayStart())->count()] : null,
            'queue' => $canTx ? $this->queue() : null,
            'week' => $canTx ? $this->week() : collect(),
            'recent' => $canTx
                ? Transaction::query()->inShop()->with(['product', 'wallet'])->latest('id')->limit(8)->get()
                : collect(),
            'cash' => $shop && $user->can('cash.view') ? $shop->cashBalance() : null,
            // What the shop can still send, same as on the POS.
            'fund' => $shop && $canTx && ! Shops::hides('fund') ? app(\App\Services\Shops\FundBook::class)->available($shop) : null,
            'khata' => $user->canAny(['transaction.view', 'profile.view']) ? $this->khata() : null,
            'phones' => $user->can('agent.view') || ($canTx && ! Shops::hides('phones')) ? $this->phones() : null,
            'balanceTotal' => $canTx && ! Shops::hides('balance')
                ? (float) AgentSimService::where('is_active', true)->whereHas('service', fn ($q) => $q->where('is_active', true))->sum('balance')
                : null,
            'pendingPhones' => $user->can('agent.view') ? AgentDevice::where('status', AgentDevice::PENDING)->count() : 0,
            'shops' => $user->can('shop.all') && Shops::count() > 1 ? Shop::active()->orderByDesc('is_default')->orderBy('name')->get() : collect(),
            'shopToday' => $user->can('shop.all') && Shops::count() > 1 ? ShopStats::today() : [],
            'shopFund' => $user->can('shop.all') && Shops::count() > 1
                ? Shop::active()->get()->mapWithKeys(fn ($s) => [$s->id => app(\App\Services\Shops\FundBook::class)->available($s)])->all()
                : [],
        ])->layout('layouts.admin.admin');
    }

    /** Work waiting on the POS: the same counts as its tabs. */
    protected function queue(): array
    {
        $counts = collect(['new', 'active', 'review', 'cashout', 'due'])
            ->mapWithKeys(fn ($tab) => [$tab => TodayStats::tab($tab)->count()])
            ->all();

        // Wallet SMS today that staff should look at (no match, fake …).
        $counts['sms'] = PhoneSms::query()
            ->where('received_at', '>=', TodayStats::dayStart())
            ->whereNotNull('outcome')->where('outcome', '!=', 'duplicate')
            ->where(fn ($q) => $q->whereNotNull('flag')->orWhereIn('outcome', SmsTransactions::ATTENTION))
            ->count();

        return $counts;
    }

    /**
     * Sales of the last 7 days, oldest first.
     *
     * @return Collection<int, array{day: \Carbon\CarbonInterface, sold: float, count: int}>
     */
    protected function week(): Collection
    {
        // Days in the site's timezone (Bangladesh); the query compares stored (UTC) times.
        $tz = site_timezone();
        $first = TodayStats::dayStart()->copy()->setTimezone($tz)->subDays(6);
        $byDay = TodayStats::soldSince($first->copy()->setTimezone(config('app.timezone')))
            ->get(['amount', 'completed_at'])
            ->groupBy(fn ($t) => $t->completed_at->copy()->setTimezone($tz)->toDateString());

        return collect(range(0, 6))->map(function (int $i) use ($first, $byDay) {
            $day = $first->copy()->addDays($i);
            $rows = $byDay->get($day->toDateString(), collect());

            return ['day' => $day, 'sold' => round((float) $rows->sum('amount'), 2), 'count' => $rows->count()];
        });
    }

    /** Company-wide khata: what customers owe us and what we hold for them. */
    protected function khata(): array
    {
        $totals = DB::table('customer_entries')->selectRaw('profile_id, SUM(amount) as total')->groupBy('profile_id')->get();

        return [
            'owes' => (float) $totals->where('total', '>', 0.005)->sum('total'),
            'owesCount' => $totals->where('total', '>', 0.005)->count(),
            'advance' => (float) -$totals->where('total', '<', -0.005)->sum('total'),
        ];
    }

    /** Approved phones: connected now, jobs paused, SIM problems. */
    protected function phones(): Collection
    {
        $connected = app(PhoneConnections::class)->connectedIds();

        return AgentDevice::query()
            ->where('status', AgentDevice::APPROVED)
            ->withCount(['sims as sim_alerts' => fn ($q) => $q->whereIn('match_status', AgentSim::ALERT_STATUSES)])
            ->orderBy('nickname')
            ->get(['id', 'nickname', 'last_seen_at', 'jobs_paused_at'])
            ->map(fn (AgentDevice $p) => [
                'id' => $p->id,
                'name' => $p->nickname ?: "Phone #{$p->id}",
                'online' => $connected !== null ? in_array($p->id, $connected, true) : $p->isOnline(),
                'paused' => $p->jobsPaused(),
                'alerts' => (int) $p->sim_alerts,
                'seen' => $p->last_seen_at,
            ]);
    }
}
