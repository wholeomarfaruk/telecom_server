{{-- One wallet in full. The one bold element is the balance bar (money per account type, in the wallet's own colour); the rest stays quiet. --}}
@php
    $tk = fn ($v) => '৳' . number_format((float) $v, 2);
    $canManage = auth()->user()->can('service.manage');
    $canMoney = auth()->user()->can('transaction.manage');
    $shade = ['personal' => 1, 'agent' => 0.62, 'merchant' => 0.34, '' => 0.15];
    $kindBadge = ['personal' => 'bg-sky-50 text-sky-700', 'agent' => 'bg-violet-50 text-violet-700', 'merchant' => 'bg-amber-50 text-amber-700'];
    $counts = ['accounts' => $accounts->count(), 'actions' => $actions->count(), 'sms' => $smsRules->count()];
    $editUrl = route('admin.wallets.index', ['edit' => $w->id]);
    $actionsUrl = fn (?int $action = null) => route('admin.wallets.index', array_filter(['actions' => $w->id, 'action' => $action]));
    $smsUrl = route('admin.wallets.index', ['actions' => $w->id, 'tab' => 'sms']);
    $th = 'px-4 py-2.5 text-left text-xs font-semibold text-gray-500';
@endphp
<div x-data x-init="$store.pageName = { name: 'Wallet: {{ addslashes($w->name) }}', slug: 'wallet-detail' }">

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-4 mb-5">
        <div class="flex items-center gap-3 min-w-0">
            <a href="{{ route('admin.wallets.index') }}" wire:navigate title="All wallets"
                class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-500 bg-white border border-gray-200 hover:bg-gray-50 transition shrink-0">
                <i class="bx bx-arrow-back"></i>
            </a>
            @if ($w->logoUrl())
                <img src="{{ $w->logoUrl() }}" alt="" class="w-12 h-12 rounded-xl object-contain bg-white border border-gray-200 shrink-0">
            @else
                <span class="w-12 h-12 rounded-xl flex items-center justify-center text-lg font-bold text-white shrink-0" style="background: {{ $color }}">{{ mb_strtoupper(mb_substr($w->name, 0, 1)) }}</span>
            @endif
            <div class="min-w-0">
                <h1 class="text-xl font-semibold text-gray-900 truncate">{{ $w->name }}</h1>
                <p class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500">
                    <span class="px-1.5 py-0.5 rounded font-mono bg-gray-100 text-gray-600">{{ $w->code }}</span>
                    <span>{{ $w->categoryLabel() }}</span>
                    <span><i class="bx bx-lock-alt"></i> {{ $w->pinHint() }}</span>
                    @if ($w->provider) <span>{{ $w->provider }}</span> @endif
                </p>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($canManage)
                <button type="button" wire:click="toggleActive"
                    class="inline-flex items-center gap-2 px-3 py-2 text-sm font-medium rounded-lg border transition {{ $w->is_active ? 'border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100' : 'border-gray-200 bg-white text-gray-500 hover:bg-gray-50' }}"
                    title="{{ $w->is_active ? 'Turn this wallet off: no service runs with it' : 'Turn this wallet on' }}">
                    <span class="w-2 h-2 rounded-full {{ $w->is_active ? 'bg-emerald-500' : 'bg-gray-300' }}"></span> {{ $w->is_active ? 'On' : 'Off' }}
                </button>
                <a href="{{ $actionsUrl() }}" wire:navigate class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-200 rounded-lg hover:bg-gray-50 transition"><i class="bx bx-code-block"></i> Edit actions</a>
                <a href="{{ $editUrl }}" wire:navigate class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition"><i class="bx bx-edit"></i> Edit wallet</a>
            @else
                <span class="inline-flex items-center gap-2 px-3 py-1 text-xs font-medium rounded-full {{ $w->is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-500' }}">{{ $w->is_active ? 'On' : 'Off' }}</span>
            @endif
        </div>
    </div>

    {{-- Balance: total, and how it splits by account type --}}
    <div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden mb-5">
        <div class="h-1" style="background: {{ $color }}"></div>
        <div class="grid lg:grid-cols-[minmax(0,18rem)_1fr] gap-6 p-5">
            <div>
                <p class="text-sm text-gray-500">Balance on our SIMs</p>
                <p class="mt-1 text-3xl font-bold tracking-tight text-gray-900 tabular-nums">{{ $tk($total) }}</p>
                <p class="mt-1 text-xs text-gray-400">{{ $accounts->where('is_active', true)->count() }} active {{ \Illuminate\Support\Str::plural('account', $accounts->where('is_active', true)->count()) }}
                    @if ($last = $accounts->max('balance_updated_at')) · last update {{ local_time($last)->diffForHumans() }} @endif</p>
            </div>
            <div class="min-w-0">
                @php $sum = max(0.01, $kinds->sum('balance')); @endphp
                <div class="flex h-3 rounded-full overflow-hidden bg-gray-100" role="img" aria-label="Balance by account type">
                    @foreach ($kinds as $key => $k)
                        @if ($k['balance'] > 0)
                            <span style="width: {{ round($k['balance'] / $sum * 100, 2) }}%; background: {{ $color }}; opacity: {{ $shade[$key] ?? 0.2 }}" title="{{ $k['label'] }}: {{ $tk($k['balance']) }}"></span>
                        @endif
                    @endforeach
                </div>
                <div class="mt-4 grid grid-cols-2 {{ $kinds->count() > 3 ? 'sm:grid-cols-4' : 'sm:grid-cols-3' }} gap-3">
                    @foreach ($kinds as $key => $k)
                        <div class="rounded-xl border border-gray-100 px-3 py-2.5 {{ $k['count'] ? '' : 'opacity-60' }}">
                            <p class="flex items-center gap-1.5 text-xs text-gray-500">
                                <span class="w-2.5 h-2.5 rounded-sm" style="background: {{ $color }}; opacity: {{ $shade[$key] ?? 0.2 }}"></span> {{ $k['label'] }}
                            </p>
                            <p class="mt-1 text-base font-semibold text-gray-900 tabular-nums">{{ $tk($k['balance']) }}</p>
                            <p class="text-xs text-gray-400">{{ $k['count'] }} {{ \Illuminate\Support\Str::plural('account', $k['count']) }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>

    {{-- Tabs --}}
    <nav class="flex gap-1 overflow-x-auto pb-1 mb-4 border-b border-gray-200" aria-label="Wallet sections">
        @foreach (\App\Livewire\Admin\Services\WalletDetail::TABS as $key => [$name, $icon])
            <button type="button" wire:click="show('{{ $key }}')" aria-current="{{ $tab === $key ? 'page' : 'false' }}"
                class="shrink-0 inline-flex items-center gap-1.5 px-3 py-2.5 -mb-px text-sm font-medium border-b-2 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 rounded-t-lg
                    {{ $tab === $key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-800 hover:border-gray-300' }}">
                <i class="bx {{ $icon }}"></i> {{ $name }}
                @if (isset($counts[$key])) <span class="px-1.5 rounded-full text-xs {{ $tab === $key ? 'bg-indigo-100 text-indigo-700' : 'bg-gray-100 text-gray-500' }}">{{ $counts[$key] }}</span> @endif
            </button>
        @endforeach
    </nav>

    <div wire:loading.class="opacity-60" wire:target="show,ledgerOf" class="transition-opacity">

    {{-- ── Overview ── --}}
    @if ($tab === 'overview')
        <div class="grid sm:grid-cols-2 xl:grid-cols-4 gap-3 mb-5">
            <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
                <p class="text-xs text-gray-500">Came in today</p>
                <p class="mt-1 text-lg font-semibold text-emerald-700 tabular-nums">{{ $tk($overview['in']) }}</p>
                <p class="text-xs text-gray-400">{{ $overview['inCount'] }} {{ \Illuminate\Support\Str::plural('entry', $overview['inCount']) }}</p>
            </div>
            <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
                <p class="text-xs text-gray-500">Went out today</p>
                <p class="mt-1 text-lg font-semibold text-gray-900 tabular-nums">{{ $tk($overview['out']) }}</p>
                <p class="text-xs text-gray-400">{{ $overview['outCount'] }} {{ \Illuminate\Support\Str::plural('entry', $overview['outCount']) }} · fees {{ $tk($overview['fees']) }}</p>
            </div>
            <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
                <p class="text-xs text-gray-500">Commission today</p>
                <p class="mt-1 text-lg font-semibold text-gray-900 tabular-nums">{{ $tk($overview['commission']) }}</p>
                <p class="text-xs text-gray-400">{{ $overview['failed'] }} failed today</p>
            </div>
            <button type="button" wire:click="{{ $overview['gaps'] ? 'ledgerOf(null)' : "show('sms')" }}" class="text-left bg-white rounded-xl border px-4 py-3 hover:bg-gray-50 transition {{ $overview['gaps'] ? 'border-amber-300' : 'border-gray-200' }}">
                <p class="text-xs text-gray-500">{{ $overview['gaps'] ? 'Balance gaps (7 days)' : 'Last wallet SMS' }}</p>
                @if ($overview['gaps'])
                    <p class="mt-1 text-lg font-semibold text-amber-700">{{ $overview['gaps'] }} open</p>
                    <p class="text-xs text-gray-400">Money moved without an SMS</p>
                @else
                    <p class="mt-1 text-lg font-semibold text-gray-900">{{ $overview['lastSms'] ? local_time($overview['lastSms'])->diffForHumans() : 'None yet' }}</p>
                    <p class="text-xs text-gray-400">{{ $senders ? 'From ' . implode(', ', $senders) : 'No SMS sender set' }}</p>
                @endif
            </button>
        </div>

        <div class="grid xl:grid-cols-3 gap-5">
            <div class="xl:col-span-2 bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
                <div class="flex items-center justify-between px-4 py-3 border-b border-gray-100">
                    <h2 class="text-sm font-semibold text-gray-800">Latest entries</h2>
                    <button type="button" wire:click="ledgerOf(null)" class="text-xs font-medium text-indigo-600 hover:text-indigo-800">Open ledger</button>
                </div>
                <div class="divide-y divide-gray-100">
                    @forelse ($overview['recent'] as $t)
                        <div wire:key="ov-{{ $t->id }}" class="flex items-center gap-3 px-4 py-2.5">
                            <span class="w-8 h-8 rounded-lg flex items-center justify-center shrink-0 {{ $t->direction === '+' ? 'bg-emerald-50 text-emerald-600' : 'bg-gray-100 text-gray-500' }}"><i class="bx {{ $t->direction === '+' ? 'bx-down-arrow-alt' : 'bx-up-arrow-alt' }}"></i></span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm text-gray-800 truncate">{{ $t->product?->name ?? ($t->kind === 'cash_out_received' ? 'Money in' : 'Request') }} <span class="font-mono text-xs text-gray-500">{{ $t->customer_number }}</span></span>
                                <span class="block text-xs text-gray-400 truncate">{{ local_time($t->created_at)?->format('d M, h:i A') }} · {{ $t->reference }}{{ $t->account ? ' · ' . $t->account->sim?->agentDevice?->nickname : '' }}</span>
                            </span>
                            <span class="text-sm font-semibold tabular-nums {{ $t->direction === '+' ? 'text-emerald-700' : 'text-gray-900' }}">{{ $t->direction }}{{ $tk($t->amount) }}</span>
                            <span class="hidden sm:inline px-2 py-0.5 rounded-full text-xs font-medium {{ \App\Models\Transaction::statusColor($t->status) }}">{{ \App\Models\Transaction::statusLabel($t->status) }}</span>
                        </div>
                    @empty
                        <p class="px-4 py-10 text-center text-sm text-gray-400">Nothing done with {{ $w->name }} yet.</p>
                    @endforelse
                </div>
            </div>

            <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-4 space-y-3 text-sm">
                <h2 class="text-sm font-semibold text-gray-800">Set-up at a glance</h2>
                @php
                    $checks = [
                        [$accounts->where('is_active', true)->isNotEmpty(), 'A SIM holds an account', 'Give a SIM a ' . $w->name . ' account on its phone page'],
                        [$actions->where('is_active', true)->whereNotNull('product_id')->isNotEmpty(), 'Services the phone can run', 'Add actions (cash in, send money …)'],
                        [$smsRules->where('is_active', true)->isNotEmpty(), 'SMS rules read its messages', 'Add SMS rules'],
                        [$senders !== [], 'SMS sender set (' . (implode(', ', $senders) ?: '—') . ')', 'Set the SMS sender in Edit wallet'],
                        [(bool) ($checkAction?->is_active), 'Balance check on (*' . ltrim((string) $checkAction?->ussd_code, '*') . ')', 'Add a check_balance action so gaps are checked'],
                        [$packages !== [], 'Wallet app notices read', 'Set the app package in Edit wallet'],
                    ];
                @endphp
                @foreach ($checks as [$ok, $yes, $no])
                    <p class="flex items-start gap-2 {{ $ok ? 'text-gray-700' : 'text-amber-700' }}">
                        <i class="bx {{ $ok ? 'bx-check-circle text-emerald-500' : 'bx-error-circle text-amber-500' }} text-lg leading-5"></i>
                        <span>{{ $ok ? $yes : $no }}</span>
                    </p>
                @endforeach
            </div>
        </div>
    @endif

    {{-- ── Accounts (SIM-wise) ── --}}
    @if ($tab === 'accounts')
        <div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[760px]">
                    <thead><tr class="border-b border-gray-100 bg-gray-50/60">
                        <th class="{{ $th }}">Account</th><th class="{{ $th }}">Type</th><th class="{{ $th }} text-right">Balance</th>
                        <th class="{{ $th }}">Limits</th><th class="{{ $th }}">PIN</th><th class="{{ $th }}">Phone</th><th class="{{ $th }}"></th>
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($accounts as $acc)
                            @php
                                $phone = $acc->sim?->agentDevice;
                                $online = $phone && ($live !== null ? in_array($phone->id, $live, true) : $phone->isOnline());
                            @endphp
                            <tr wire:key="acc-{{ $acc->id }}" class="{{ $acc->is_active ? '' : 'opacity-50' }}">
                                <td class="px-4 py-3">
                                    <p class="text-sm font-medium text-gray-800 font-mono">{{ $acc->account_number ?? $acc->sim?->msisdn ?? '—' }}</p>
                                    <p class="text-xs text-gray-400">SIM {{ $acc->sim?->slot }}{{ $acc->is_active ? '' : ' · off' }}</p>
                                </td>
                                <td class="px-4 py-3">
                                    <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ $kindBadge[$acc->account_kind] ?? 'bg-gray-100 text-gray-500' }}">{{ \App\Models\AgentSimService::KINDS[$acc->account_kind] ?? 'Not set' }}</span>
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <p class="text-sm font-semibold text-gray-900 tabular-nums">{{ $acc->balance !== null ? $tk($acc->balance) : '—' }}</p>
                                    <p class="text-xs text-gray-400">{{ $acc->balance_updated_at ? local_time($acc->balance_updated_at)->diffForHumans() . ' · ' . ($acc->balance_source === 'ussd' ? 'USSD check' : ($acc->balance_source ?? '')) : 'never' }}</p>
                                </td>
                                <td class="px-4 py-3 text-xs text-gray-600">
                                    {{ $acc->daily_limit !== null ? $tk($acc->daily_limit) . '/day' : 'No daily limit' }}
                                    @if ($acc->limits) <span class="block text-gray-400">+ own limits</span> @endif
                                </td>
                                <td class="px-4 py-3 text-xs">{!! $acc->hasPin() ? '<span class="text-emerald-700"><i class="bx bx-check"></i> Saved</span>' : ($w->pin_required ? '<span class="text-red-600">Missing</span>' : '<span class="text-gray-400">Not needed</span>') !!}</td>
                                <td class="px-4 py-3">
                                    @if ($phone)
                                        <a href="{{ route('admin.agents.show', $phone) }}" wire:navigate class="text-sm text-gray-700 hover:text-indigo-600">{{ $phone->nickname }}</a>
                                        <p class="text-xs {{ $online ? 'text-emerald-600' : 'text-gray-400' }}">{{ $online ? '● Online' : 'Offline' }}</p>
                                    @else
                                        <span class="text-xs text-gray-400">—</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex justify-end gap-1">
                                        @if ($canMoney && $checkAction?->is_active && $online)
                                            <button type="button" wire:click="checkBalance({{ $acc->id }})" title="Check the real balance on the phone now"
                                                class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600"><i class="bx bx-refresh text-lg"></i></button>
                                        @endif
                                        <button type="button" wire:click="ledgerOf({{ $acc->id }})" class="px-2.5 py-1.5 text-xs font-medium text-indigo-700 bg-indigo-50 rounded-lg hover:bg-indigo-100">Ledger</button>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-12 text-center text-sm text-gray-400">No SIM has a {{ $w->name }} account yet. Add one on the phone's page (Phones → a phone → Services).</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- ── Ledger ── --}}
    @if ($tab === 'ledger')
        <div class="flex flex-wrap items-center gap-2 mb-3">
            <select wire:model.live="ledgerAccount" class="rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                <option value="">All accounts</option>
                @foreach ($accounts as $acc)
                    <option value="{{ $acc->id }}">{{ $acc->account_number ?? $acc->sim?->msisdn }} · {{ \App\Models\AgentSimService::KINDS[$acc->account_kind] ?? 'type not set' }} · {{ $acc->sim?->agentDevice?->nickname }}</option>
                @endforeach
            </select>
            <div class="inline-flex rounded-lg border border-gray-300 overflow-hidden text-sm">
                @foreach (['1' => 'Today', '7' => '7 days', '30' => '30 days', 'all' => 'All'] as $d => $name)
                    <button type="button" wire:click="$set('ledgerDays', '{{ $d }}')" class="px-3 py-2 {{ $ledgerDays === $d ? 'bg-gray-900 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">{{ $name }}</button>
                @endforeach
            </div>
            <div class="inline-flex rounded-lg border border-gray-300 overflow-hidden text-sm">
                @foreach (['' => 'In & out', '+' => 'In', '-' => 'Out'] as $d => $name)
                    <button type="button" wire:click="$set('ledgerDir', '{{ $d }}')" class="px-3 py-2 {{ $ledgerDir === $d ? 'bg-gray-900 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">{{ $name }}</button>
                @endforeach
            </div>
        </div>

        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-3">
            @foreach ([['In', $ledger['in'], 'text-emerald-700'], ['Out', $ledger['out'], 'text-gray-900'], ['Fees paid', $ledger['fees'], 'text-gray-900'], ['Commission', $ledger['commission'], 'text-gray-900']] as [$name, $v, $cls])
                <div class="bg-white rounded-xl border border-gray-200 px-4 py-2.5">
                    <p class="text-xs text-gray-500">{{ $name }}</p>
                    <p class="text-base font-semibold tabular-nums {{ $cls }}">{{ $tk($v) }}</p>
                </div>
            @endforeach
        </div>

        <div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[860px]">
                    <thead><tr class="border-b border-gray-100 bg-gray-50/60">
                        <th class="{{ $th }}">Time</th><th class="{{ $th }}">What</th><th class="{{ $th }}">Number · TrxID</th>
                        <th class="{{ $th }} text-right">In</th><th class="{{ $th }} text-right">Out</th><th class="{{ $th }} text-right">Fee / comm.</th>
                        <th class="{{ $th }} text-right">Balance after</th><th class="{{ $th }}">Status</th>
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($ledger['rows'] as $row)
                            @if ($row['type'] === 'check')
                                @php $c = $row['check']; @endphp
                                <tr wire:key="lc-{{ $c->id }}" class="bg-indigo-50/40">
                                    <td class="px-4 py-2 text-xs text-gray-500 whitespace-nowrap">{{ local_time($c->created_at)?->format('d M, h:i A') }}</td>
                                    <td class="px-4 py-2 text-xs text-indigo-800" colspan="5" lang="bn">
                                        <i class="bx bx-shield-quarter"></i> ওয়ালেটের ব্যালেন্স চেক: {{ $tk($c->real_balance) }}
                                        @if (abs((float) $c->gap) >= 1)
                                            · <span class="{{ $c->status === 'explained' ? 'text-emerald-700' : 'text-amber-700' }}">{{ $tk(abs((float) $c->gap)) }} {{ (float) $c->gap < 0 ? 'কম' : 'বেশি' }} ছিল{{ (float) $c->covered > 0 ? ', ' . $tk($c->covered) . ' পাওয়া গেছে' : '' }}{{ $c->status === 'explained' ? ' — মিটেছে' : '' }}</span>
                                        @else
                                            · <span class="text-emerald-700">মিলেছে</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-right text-sm font-semibold text-indigo-800 tabular-nums">{{ $tk($c->real_balance) }}</td>
                                    <td class="px-4 py-2 text-xs text-gray-400">Check</td>
                                </tr>
                            @else
                                @php $t = $row['tx']; $in = $t->direction === '+'; @endphp
                                <tr wire:key="lt-{{ $t->id }}" class="hover:bg-gray-50/60">
                                    <td class="px-4 py-2.5 text-xs text-gray-500 whitespace-nowrap">{{ local_time($t->created_at)?->format('d M, h:i A') }}</td>
                                    <td class="px-4 py-2.5">
                                        <p class="text-sm text-gray-800">{{ $t->product?->name ?? ($t->kind === 'cash_out_received' ? 'Money in' : ($t->action?->name ?? 'Request')) }}</p>
                                        <p class="text-xs text-gray-400">{{ $t->reference }}{{ ! $ledgerAccount && $t->account ? ' · ' . ($t->account->account_number ?? $t->account->sim?->msisdn) : '' }}{{ $t->manual ? ' · by hand' : '' }}</p>
                                    </td>
                                    <td class="px-4 py-2.5">
                                        <p class="text-sm font-mono text-gray-700">{{ $t->customer_number ?: '—' }}</p>
                                        <p class="text-xs font-mono text-gray-400">{{ $t->trx_id }}</p>
                                    </td>
                                    <td class="px-4 py-2.5 text-right text-sm font-semibold text-emerald-700 tabular-nums">{{ $in ? $tk($t->amount) : '' }}</td>
                                    <td class="px-4 py-2.5 text-right text-sm font-semibold text-gray-900 tabular-nums">{{ $in ? '' : $tk($t->amount) }}</td>
                                    <td class="px-4 py-2.5 text-right text-xs text-gray-500 tabular-nums">
                                        @if ((float) $t->fee) −{{ $tk($t->fee) }} @endif
                                        @if ((float) $t->commission) <span class="text-emerald-700">+{{ $tk($t->commission) }}</span> @endif
                                    </td>
                                    <td class="px-4 py-2.5 text-right text-sm tabular-nums text-gray-700">{{ $t->balance_after !== null ? $tk($t->balance_after) : '—' }}</td>
                                    <td class="px-4 py-2.5"><span class="px-2 py-0.5 rounded-full text-xs font-medium {{ \App\Models\Transaction::statusColor($t->status) }}">{{ \App\Models\Transaction::statusLabel($t->status) }}</span></td>
                                </tr>
                            @endif
                        @empty
                            <tr><td colspan="8" class="px-4 py-12 text-center text-sm text-gray-400">No entries in this period. Try a longer range.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($ledger['limited'])
                <p class="px-4 py-2.5 border-t border-gray-100 text-xs text-gray-500">Showing the latest 300 entries. Pick one account or a shorter range to see the rest.</p>
            @endif
        </div>
    @endif

    {{-- ── Services (what customers buy with this wallet) ── --}}
    @if ($tab === 'services')
        <div class="grid sm:grid-cols-2 xl:grid-cols-3 gap-3">
            @forelse ($products as $p)
                <div wire:key="pr-{{ $p['product']->id }}" class="bg-white rounded-2xl border border-gray-200 p-4 {{ $p['product']->is_active ? '' : 'opacity-60' }}">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-gray-900">{{ $p['product']->name }}</p>
                            <p class="text-xs text-gray-400 font-mono">{{ $p['product']->code }}</p>
                        </div>
                        <span class="px-2 py-0.5 rounded-full text-xs {{ $p['product']->is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-500' }}">{{ $p['product']->is_active ? 'On' : 'Off' }}</span>
                    </div>
                    <p class="mt-2 text-xs text-gray-500">
                        {{ $p['product']->min_amount !== null ? $tk($p['product']->min_amount) : '৳0' }} – {{ $p['product']->max_amount !== null ? $tk($p['product']->max_amount) : 'any amount' }}
                        <span class="text-gray-400">(minimum on the customer panel only)</span>
                    </p>
                    <div class="mt-3 flex flex-wrap gap-1.5">
                        @foreach ($p['actions'] as $a)
                            <span class="inline-flex items-center gap-1 px-2 py-1 rounded-lg text-xs {{ $a->is_active ? 'bg-gray-100 text-gray-700' : 'bg-gray-50 text-gray-400 line-through' }}">
                                <i class="bx bx-code-block"></i> {{ $a->name }}{{ $a->account_kind ? ' · ' . (\App\Models\AgentSimService::KINDS[$a->account_kind] ?? $a->account_kind) : '' }}
                                @if ($a->show_in_pos) <i class="bx bx-store text-gray-400" title="On POS"></i> @endif
                                @if ($a->show_in_customer) <i class="bx bx-user text-gray-400" title="On the customer panel"></i> @endif
                            </span>
                        @endforeach
                    </div>
                </div>
            @empty
                <p class="sm:col-span-2 xl:col-span-3 bg-white rounded-2xl border border-gray-200 px-4 py-12 text-center text-sm text-gray-400">No service runs with {{ $w->name }} yet. An action linked to a service (cash in, send money …) puts it here.</p>
            @endforelse
        </div>
    @endif

    {{-- ── Actions (USSD the phone runs) ── --}}
    @if ($tab === 'actions')
        <div class="bg-white rounded-2xl border border-gray-200 shadow-sm divide-y divide-gray-100">
            @forelse ($actions as $a)
                @php $steps = $a->stepsFor(null); $rules = $a->allRules(); @endphp
                <div wire:key="ac-{{ $a->id }}" class="px-4 py-3.5 {{ $a->is_active ? '' : 'opacity-60' }}">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-gray-900">{{ $a->name }}
                                <span class="ml-1 px-1.5 py-0.5 rounded font-mono text-xs font-normal bg-gray-100 text-gray-600">{{ $a->code }}</span>
                                @unless ($a->is_active) <span class="ml-1 text-xs font-normal text-gray-500">off</span> @endunless
                            </p>
                            <p class="mt-0.5 text-xs text-gray-500">
                                {{ $a->product?->name ?? 'No service (internal)' }}
                                · {{ $a->account_kind ? (\App\Models\AgentSimService::KINDS[$a->account_kind] ?? $a->account_kind) . ' accounts' : 'any account' }}
                                · {{ $a->requires_pin ? 'PIN' : 'no PIN' }} · {{ $a->timeout_seconds }}s
                                @if ($a->show_in_pos) · POS @endif @if ($a->show_in_customer) · customer panel @endif
                            </p>
                        </div>
                        @if ($canManage)
                            <a href="{{ $actionsUrl($a->id) }}" wire:navigate class="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium text-indigo-700 bg-indigo-50 rounded-lg hover:bg-indigo-100"><i class="bx bx-edit"></i> Edit</a>
                        @endif
                    </div>
                    <div class="mt-2 flex flex-wrap items-center gap-1 text-xs">
                        @forelse ($steps as $i => $s)
                            @if ($i) <i class="bx bx-chevron-right text-gray-300"></i> @endif
                            @php $v = (string) ($s['value'] ?? ''); @endphp
                            <span class="px-2 py-1 rounded-md font-mono {{ str_contains($v, 'PIN') ? 'bg-amber-50 text-amber-800' : 'bg-gray-100 text-gray-700' }}" title="{{ $s['action'] ?? '' }}{{ isset($s['expect']) ? ' · expects ' . $s['expect'] : '' }}">
                                {{ str_contains($v, 'PIN') ? 'PIN' : preg_replace('/\{\{\s*([a-z_]+)[^}]*\}\}/i', '‹$1›', $v) }}
                            </span>
                        @empty
                            <span class="text-gray-400">No steps</span>
                        @endforelse
                        @if ($rules)
                            <span class="ml-2 text-gray-400">· {{ count($rules) }} screen {{ \Illuminate\Support\Str::plural('rule', count($rules)) }}</span>
                        @endif
                        @if ($a->script) <span class="ml-2 text-gray-400">· script “{{ $a->script->name }}”</span> @endif
                    </div>
                </div>
            @empty
                <p class="px-4 py-12 text-center text-sm text-gray-400">No actions yet. Add how the phone does cash in, send money … with USSD.</p>
            @endforelse
        </div>
    @endif

    {{-- ── SMS rules ── --}}
    @if ($tab === 'sms')
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2 text-sm text-gray-600">
            <p>SMS from <b>{{ implode(', ', $senders) ?: 'no sender set' }}</b> are read with these rules, first match first.</p>
            @if ($canManage) <a href="{{ $smsUrl }}" wire:navigate class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-indigo-700 bg-indigo-50 rounded-lg hover:bg-indigo-100"><i class="bx bx-edit"></i> Edit SMS rules</a> @endif
        </div>
        <div class="bg-white rounded-2xl border border-gray-200 shadow-sm divide-y divide-gray-100">
            @forelse ($smsRules as $r)
                <div wire:key="sr-{{ $r->id }}" x-data="{ more: false }" class="px-4 py-3 {{ $r->is_active ? '' : 'opacity-60' }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="text-sm font-semibold text-gray-900">{{ $r->name }}</p>
                        <span class="px-1.5 py-0.5 rounded font-mono text-xs bg-gray-100 text-gray-600">{{ $r->code }}</span>
                        <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-sky-50 text-sky-700">{{ $r->doesLabel() }}</span>
                        @if ($r->product) <span class="text-xs text-gray-500">{{ $r->product->name }}</span> @endif
                        @unless ($r->is_active) <span class="text-xs text-gray-500">off</span> @endunless
                        <span class="ml-auto text-xs text-gray-400">{{ (int) ($ruleHits[$r->id] ?? 0) }} SMS in 30 days</span>
                    </div>
                    <button type="button" @click="more = ! more" class="mt-1.5 block w-full text-left">
                        <code class="block text-xs text-gray-600 bg-gray-50 rounded-md px-2 py-1.5 break-all" :class="more ? '' : 'truncate'">{{ $r->pattern }}</code>
                    </button>
                </div>
            @empty
                <p class="px-4 py-12 text-center text-sm text-gray-400">No SMS rules: {{ $w->name }}'s messages only update the balance.</p>
            @endforelse
        </div>
    @endif

    {{-- ── Errors ── --}}
    @if ($tab === 'errors')
        <div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden mb-5">
            <div class="px-4 py-3 border-b border-gray-100">
                <h2 class="text-sm font-semibold text-gray-800">What went wrong in the last 30 days</h2>
                <p class="text-xs text-gray-400">Failed or to-check requests, grouped by the wallet's answer.</p>
            </div>
            <div class="divide-y divide-gray-100">
                @forelse ($errorList['recent'] as $i => $e)
                    <div wire:key="er-{{ $i }}" class="px-4 py-3">
                        <div class="flex items-start gap-3">
                            <span class="shrink-0 min-w-8 h-8 px-2 rounded-lg bg-red-50 text-red-700 text-sm font-semibold flex items-center justify-center tabular-nums" title="Times">{{ $e['count'] }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="text-sm text-gray-800 break-words">{{ \Illuminate\Support\Str::limit($e['text'], 220) }}</p>
                                <p class="text-xs text-gray-400">Last {{ local_time($e['last'])?->diffForHumans() }} · e.g. {{ $e['ref'] }}</p>
                                @if ($e['guide'])
                                    <div class="mt-2 rounded-lg bg-amber-50 border border-amber-100 px-3 py-2 text-xs text-amber-900 space-y-0.5" lang="bn">
                                        <p><b>কী হয়েছে:</b> {{ $e['guide']['what'] }}</p>
                                        <p><b>কী করবেন:</b> {{ $e['guide']['todo'] }}</p>
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                @empty
                    <p class="px-4 py-10 text-center text-sm text-gray-400">No failed requests in 30 days.</p>
                @endforelse
            </div>
        </div>

        <details class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
            <summary class="px-4 py-3 cursor-pointer select-none text-sm font-semibold text-gray-800">Every answer the system knows ({{ count($errorList['guide']) }}) — checked in this order</summary>
            <div class="divide-y divide-gray-100 border-t border-gray-100">
                @foreach ($errorList['guide'] as $g)
                    <div class="px-4 py-2.5 text-xs" lang="bn">
                        <p class="font-mono text-gray-500 break-all">{{ $g['key'] }} · <span class="text-gray-400">{{ $g['pattern'] }}</span></p>
                        <p class="mt-0.5 text-gray-800">{{ $g['what'] }}</p>
                        <p class="text-gray-500">→ {{ $g['todo'] }}</p>
                    </div>
                @endforeach
            </div>
        </details>
    @endif

    {{-- ── Receipt reading (app screenshots, shared receipts, app notices) ── --}}
    @if ($tab === 'receipts')
        <div class="grid xl:grid-cols-3 gap-5">
            <div class="xl:col-span-2 bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
                <div class="px-4 py-3 border-b border-gray-100">
                    <h2 class="text-sm font-semibold text-gray-800">What a receipt says it was</h2>
                    <p class="text-xs text-gray-400">Checked top to bottom; the first that fits wins. Bangla and English words both count.</p>
                </div>
                <table class="w-full">
                    <thead><tr class="border-b border-gray-100 bg-gray-50/60"><th class="{{ $th }}">Kind</th><th class="{{ $th }}">Money</th><th class="{{ $th }}">Words on the receipt</th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($receiptKinds as $kind => [$dir, $words])
                            @php $list = collect(explode('|', $words))->map(fn ($x) => trim(preg_replace(['/\\\\[bs]\*?/', '/[()?:\\\\^$]/'], [' ', ''], $x)))->filter()->unique()->take(8); @endphp
                            <tr>
                                <td class="px-4 py-2.5 text-sm text-gray-800 whitespace-nowrap">{{ ucfirst(str_replace('_', ' ', $kind)) }}</td>
                                <td class="px-4 py-2.5 text-xs whitespace-nowrap">{{ $dir === '-' ? 'Goes out' : ($dir === '+' ? 'Comes in' : 'Agent: in for cash out, out for cash in') }}</td>
                                <td class="px-4 py-2.5"><div class="flex flex-wrap gap-1">@foreach ($list as $word)<span class="px-1.5 py-0.5 rounded bg-gray-100 text-xs text-gray-600">{{ $word }}</span>@endforeach</div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="space-y-5">
                <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-4 text-sm space-y-2">
                    <h2 class="text-sm font-semibold text-gray-800">Money boxes</h2>
                    <p class="text-xs text-gray-500">A label line, then its values on the line below, left to right.</p>
                    @foreach ($moneyLabels as $field => $words)
                        <p class="text-xs"><b class="text-gray-700">{{ ['amount' => 'Amount', 'balance' => 'New balance', 'fee' => 'Charge'][$field] ?? $field }}:</b>
                            <span class="text-gray-600">{{ collect(explode('|', $words))->map(fn ($x) => trim(preg_replace(['/\\\\[bs]\*?/', '/[()?:\\\\]/'], [' ', ''], $x)))->filter()->unique()->implode(', ') }}</span></p>
                    @endforeach
                </div>
                <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-4 text-sm space-y-2">
                    <h2 class="text-sm font-semibold text-gray-800">Where receipts come from</h2>
                    <p class="text-xs text-gray-600"><b>Wallet app notices:</b> {{ $packages ? implode(', ', $packages) : 'no app package set' }}</p>
                    <p class="text-xs text-gray-600"><b>Shared to the phone app:</b> read on the phone (ML Kit: TrxID, numbers), then in the browser (Bangla words).</p>
                    <p class="text-xs text-gray-600"><b>Uploaded screenshot:</b> read twice in the browser — Bangla + English for words and money, English alone for the TrxID.</p>
                    <p class="text-xs text-gray-600"><b>Balance check after a share:</b> {{ $checkAction?->is_active ? 'on' : 'off — add a check_balance action' }}</p>
                </div>
            </div>
        </div>
    @endif

    {{-- ── Settings ── --}}
    @if ($tab === 'settings')
        <div class="grid xl:grid-cols-2 gap-5">
            <div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
                <div class="flex items-center justify-between px-4 py-3 border-b border-gray-100">
                    <h2 class="text-sm font-semibold text-gray-800">Wallet</h2>
                    @if ($canManage) <a href="{{ $editUrl }}" wire:navigate class="text-xs font-medium text-indigo-600 hover:text-indigo-800">Edit</a> @endif
                </div>
                <dl class="divide-y divide-gray-100 text-sm">
                    @foreach ([
                        'Name' => $w->name, 'Code' => $w->code, 'Provider' => $w->provider ?: '—', 'Category' => $w->categoryLabel(),
                        'PIN' => $w->pinHint(), 'SMS sender' => implode(', ', $senders) ?: '—', 'Wallet app' => implode(', ', $packages) ?: '—',
                        'Account types' => implode(', ', \App\Models\AgentSimService::KINDS), 'Order in lists' => (string) $w->sort_order,
                        'Status' => $w->is_active ? 'On' : 'Off', 'Description' => $w->description ?: '—',
                    ] as $k => $v)
                        <div class="grid grid-cols-3 gap-3 px-4 py-2.5">
                            <dt class="text-gray-500">{{ $k }}</dt>
                            <dd class="col-span-2 text-gray-800 break-words">{{ $v }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>
            <div class="space-y-5">
                <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-4 text-sm space-y-2">
                    <h2 class="text-sm font-semibold text-gray-800">Balance check</h2>
                    @if ($checkAction)
                        <p class="text-gray-700">{{ $checkAction->is_active ? 'On' : 'Off' }} · {{ $checkAction->ussd_code }} ·
                            {{ collect($checkAction->stepsFor(null))->pluck('value')->map(fn ($v) => str_contains((string) $v, 'PIN') ? 'PIN' : $v)->implode(' → ') }}</p>
                        <p class="text-xs text-gray-500">Runs when an SMS balance doesn't add up, after a shared receipt, and on "Check now".</p>
                    @else
                        <p class="text-amber-700">Not set up. Add an action with the code <span class="font-mono">check_balance</span>.</p>
                    @endif
                </div>
                <div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
                    <div class="px-4 py-3 border-b border-gray-100"><h2 class="text-sm font-semibold text-gray-800">Stored config</h2></div>
                    <pre class="px-4 py-3 text-xs text-gray-700 bg-gray-50 overflow-x-auto">{{ json_encode($w->settings ?: (object) [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                </div>
            </div>
        </div>
    @endif

    </div>
</div>
