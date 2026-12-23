<?php

namespace App\Livewire\Admin\Services;

use App\Models\AgentSimService;
use App\Models\BalanceCheck;
use App\Models\PhoneSms;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Services\Agents\PhoneConnections;
use App\Services\Agents\WalletNotices;
use App\Services\Transactions\BalanceChecks;
use App\Services\Transactions\ResponseGuide;
use App\Services\Transactions\ScreenshotReader;
use App\Services\Transactions\SmsGuard;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * One wallet (bKash, Nagad …) in full: its money on each SIM account and their
 * ledgers, the services it sells, the USSD actions the phone runs, the SMS rules
 * that read its messages, the errors it answers with, how its app receipts are
 * read, and its settings. Read-only here: editing opens the wallets page's forms.
 */
class WalletDetail extends Component
{
    public const TABS = [
        'overview' => ['Overview', 'bx-grid-alt'],
        'accounts' => ['Accounts', 'bx-sim-card'],
        'ledger' => ['Ledger', 'bx-list-ul'],
        'services' => ['Services', 'bx-package'],
        'actions' => ['Actions', 'bx-code-block'],
        'sms' => ['SMS rules', 'bx-message-square-detail'],
        'errors' => ['Errors', 'bx-error-circle'],
        'receipts' => ['Receipt reading', 'bx-image'],
        'settings' => ['Settings', 'bx-cog'],
    ];

    /** The wallet's own colour for its mark (its brand), else indigo. */
    public const COLORS = ['bkash' => '#E2136E', 'nagad' => '#EE7322', 'rocket' => '#8C3494', 'upay' => '#0B6BB5'];

    public Service $wallet;

    #[Url]
    public string $tab = 'overview';

    /** Ledger: one account (null = all), the last N days ('all' = everything), in / out. */
    #[Url(as: 'account')]
    public ?int $ledgerAccount = null;

    #[Url(as: 'days')]
    public string $ledgerDays = '7';

    #[Url(as: 'dir')]
    public string $ledgerDir = '';

    public function mount(Service $wallet): void
    {
        abort_unless(auth()->user()->can('service.view'), 403);
        $this->wallet = $wallet;
        if (! array_key_exists($this->tab, self::TABS)) {
            $this->tab = 'overview';
        }
    }

    public function show(string $tab): void
    {
        $this->tab = array_key_exists($tab, self::TABS) ? $tab : 'overview';
    }

    /** "Ledger" on an account row: that account's ledger. */
    public function ledgerOf(?int $accountId): void
    {
        $this->ledgerAccount = $accountId;
        $this->tab = 'ledger';
    }

    /** The phone reads this account's real balance now (the wallet's check_balance action). */
    public function checkBalance(int $accountId): void
    {
        abort_unless(auth()->user()->can('transaction.manage'), 403);
        $account = $this->wallet->accounts()->findOrFail($accountId);
        $check = app(BalanceChecks::class)->checkNow($account);
        $this->dispatch('toast', ['type' => $check->status === BalanceCheck::PENDING ? 'success' : 'warning',
            'message' => $check->status === BalanceCheck::PENDING ? 'Checking the balance on the phone…' : 'Could not check: ' . ($check->response ?: 'no check balance action / phone')]);
    }

    public function toggleActive(): void
    {
        abort_unless(auth()->user()->can('service.manage'), 403);
        $this->wallet->update(['is_active' => ! $this->wallet->is_active]);
    }

    protected function accounts(): Collection
    {
        return AgentSimService::with(['sim.agentDevice:id,nickname,last_seen_at,status'])
            ->where('service_id', $this->wallet->id)
            ->orderByDesc('is_active')->orderBy('id')->get();
    }

    /** Wallet transactions: on one of its accounts, or of this wallet. */
    protected function walletTransactions()
    {
        $ids = $this->wallet->accounts()->pluck('id');

        return Transaction::query()->where(fn ($q) => $q->where('service_id', $this->wallet->id)->orWhereIn('agent_sim_service_id', $ids));
    }

    protected function overview(Collection $accounts): array
    {
        $today = local_today();
        $done = [Transaction::SUCCESSFUL, Transaction::SETTLED, Transaction::UNSETTLED];
        $base = fn () => $this->walletTransactions()->where('created_at', '>=', $today)->whereIn('status', $done);

        return [
            'in' => (float) $base()->where('direction', '+')->sum('amount'),
            'inCount' => $base()->where('direction', '+')->count(),
            'out' => (float) $base()->where('direction', '-')->sum('amount'),
            'outCount' => $base()->where('direction', '-')->count(),
            'fees' => (float) $base()->sum('fee'),
            'commission' => (float) $base()->sum('commission'),
            'failed' => $this->walletTransactions()->where('created_at', '>=', $today)->where('status', Transaction::FAILED)->count(),
            'gaps' => BalanceCheck::whereIn('agent_sim_service_id', $accounts->pluck('id'))->whereIn('status', BalanceCheck::OPEN)
                ->where('created_at', '>=', now()->subDays(7))->count(),
            'lastSms' => PhoneSms::whereIn('sender', SmsGuard::sendersOf($this->wallet) ?: ['-'])->latest('received_at')->value('received_at'),
            'recent' => $this->walletTransactions()->with(['product', 'account.sim.agentDevice:id,nickname'])->latest('id')->limit(8)->get(),
        ];
    }

    /** Time-wise: transactions and balance checks of the chosen account(s), newest first. */
    protected function ledger(Collection $accounts): array
    {
        // Only this wallet's own accounts: an id from another wallet in the link shows all of this one.
        $one = $this->ledgerAccount && $accounts->contains('id', $this->ledgerAccount);
        $ids = $one ? [$this->ledgerAccount] : $accounts->pluck('id')->all();
        $since = $this->ledgerDays === 'all' ? null : local_today()->subDays(max(0, (int) $this->ledgerDays - 1));

        $rows = Transaction::with(['product', 'action', 'account.sim'])
            ->where(fn ($q) => $q->whereIn('agent_sim_service_id', $ids)
                ->when(! $one, fn ($q) => $q->orWhere('service_id', $this->wallet->id)))
            ->whereNotIn('status', [Transaction::REQUESTED, Transaction::CANCELLED])
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->when(in_array($this->ledgerDir, ['+', '-'], true), fn ($q) => $q->where('direction', $this->ledgerDir))
            ->latest('id')->limit(300)->get();

        $checks = $this->ledgerDir === '' ? BalanceCheck::whereIn('agent_sim_service_id', $ids)
            ->whereNotNull('real_balance')
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->latest('id')->limit(100)->get() : collect();

        $done = fn (Transaction $t) => in_array($t->status, [Transaction::SUCCESSFUL, Transaction::SETTLED, Transaction::UNSETTLED], true);

        return [
            'rows' => $rows->map(fn ($t) => ['type' => 'tx', 'at' => $t->created_at, 'tx' => $t])
                ->concat($checks->map(fn ($c) => ['type' => 'check', 'at' => $c->created_at, 'check' => $c]))
                ->sortByDesc(fn ($r) => $r['at']->getTimestamp())->values(),
            'in' => (float) $rows->filter($done)->where('direction', '+')->sum('amount'),
            'out' => (float) $rows->filter($done)->where('direction', '-')->sum('amount'),
            'fees' => (float) $rows->filter($done)->sum('fee'),
            'commission' => (float) $rows->filter($done)->sum('commission'),
            'limited' => $rows->count() >= 300,
        ];
    }

    /** What went wrong lately, grouped by the wallet's answer, with what it means (Bangla). */
    protected function errors(): array
    {
        $failed = $this->walletTransactions()->whereIn('status', [Transaction::FAILED, Transaction::REVIEW])
            ->where('created_at', '>=', now()->subDays(30))->latest('id')->limit(500)
            ->get(['id', 'reference', 'status', 'response', 'status_reason', 'created_at']);

        $groups = $failed->groupBy(fn ($t) => mb_strtolower(trim(mb_substr(preg_replace('/\s+/u', ' ', (string) ($t->response ?: $t->status_reason ?: 'No answer')), 0, 120))))
            ->map(fn (Collection $g) => [
                'text' => $g->first()->response ?: $g->first()->status_reason ?: 'No answer',
                'count' => $g->count(),
                'last' => $g->max('created_at'),
                'ref' => $g->first()->reference,
                'guide' => ResponseGuide::match($g->first()->response, $g->first()->status_reason),
            ])->sortByDesc('count')->values();

        return ['recent' => $groups, 'guide' => ResponseGuide::entries()];
    }

    public function render(): mixed
    {
        $wallet = $this->wallet->fresh() ?? $this->wallet;
        $accounts = $this->accounts();
        $live = app(PhoneConnections::class)->connectedIds();
        $actions = ServiceAction::with(['product', 'script:id,name'])->where('service_id', $wallet->id)->orderBy('name')->get();
        $smsRules = $wallet->smsRules()->with('product')->orderBy('name')->get();

        $kinds = collect(AgentSimService::KINDS)->map(fn ($label, $key) => [
            'label' => $label,
            'count' => $accounts->where('account_kind', $key)->count(),
            'balance' => (float) $accounts->where('account_kind', $key)->sum('balance'),
        ]);
        $unset = $accounts->filter(fn ($a) => ! array_key_exists((string) $a->account_kind, AgentSimService::KINDS));
        if ($unset->isNotEmpty()) {
            $kinds->put('', ['label' => 'Type not set', 'count' => $unset->count(), 'balance' => (float) $unset->sum('balance')]);
        }

        return view('livewire.admin.services.wallet-detail', [
            'w' => $wallet,
            'color' => self::COLORS[$wallet->code] ?? '#4F46E5',
            'accounts' => $accounts,
            'live' => $live,
            'total' => (float) $accounts->where('is_active', true)->sum('balance'),
            'kinds' => $kinds,
            'actions' => $actions,
            'smsRules' => $smsRules,
            'senders' => SmsGuard::sendersOf($wallet),
            'packages' => WalletNotices::packagesOf($wallet),
            'checkAction' => $actions->firstWhere('code', BalanceChecks::ACTION),
            'products' => $this->tab === 'services'
                ? Product::whereIn('id', $actions->pluck('product_id')->filter()->unique())->get()->map(fn ($p) => ['product' => $p, 'actions' => $actions->where('product_id', $p->id)])
                : collect(),
            'ruleHits' => $this->tab === 'sms'
                ? PhoneSms::whereIn('sms_rule_id', $smsRules->pluck('id'))->where('received_at', '>=', now()->subDays(30))->selectRaw('sms_rule_id, count(*) as n')->groupBy('sms_rule_id')->pluck('n', 'sms_rule_id')
                : collect(),
            'overview' => $this->tab === 'overview' ? $this->overview($accounts) : null,
            'ledger' => $this->tab === 'ledger' ? $this->ledger($accounts) : null,
            'errorList' => $this->tab === 'errors' ? $this->errors() : null,
            'receiptKinds' => ScreenshotReader::KINDS,
            'moneyLabels' => ScreenshotReader::MONEY_LABELS,
        ])->layout('layouts.admin.admin');
    }
}
