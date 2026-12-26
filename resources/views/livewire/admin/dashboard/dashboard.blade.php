@php
    $tk = fn ($v) => '৳' . number_format((float) $v, 2);
    $hour = (int) now(site_timezone())->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
    $card = 'bg-white rounded-2xl shadow-sm border border-gray-200';
@endphp
<div x-data x-init="$store.pageName = { name: 'Dashboard', slug: 'dashboard' }" wire:poll.15s.visible>

    {{-- ── Hello · shop · shortcuts ── --}}
    <div class="flex flex-wrap items-end justify-between gap-3 mb-4">
        <div class="min-w-0">
            <h2 class="text-lg sm:text-xl font-semibold text-gray-900 truncate">{{ $greeting }}, {{ $user->name }}</h2>
            <p class="text-sm text-gray-500 flex flex-wrap items-center gap-x-2">
                <span>{{ now(site_timezone())->format('l, d M Y') }}</span>
                @if ($shop)
                    <span class="inline-flex items-center gap-1 text-gray-600"><i class="bx bx-store"></i> {{ $shop->name }}</span>
                @elseif ($allShops)
                    <span class="inline-flex items-center gap-1 text-amber-700"><i class="bx bx-store"></i> All shops</span>
                @endif
            </p>
        </div>
        <div class="flex flex-wrap gap-2">
            @can('transaction.view')
                <a href="{{ route('admin.transactions.pos') }}" wire:navigate
                    class="h-10 inline-flex items-center gap-1.5 px-4 rounded-xl text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm">
                    <i class="bx bx-calculator"></i> Open POS
                </a>
                <a href="{{ route('admin.transactions.history') }}" wire:navigate
                    class="h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border border-gray-200 bg-white text-sm font-medium text-gray-600 hover:bg-gray-50">
                    <i class="bx bx-history"></i> History
                </a>
            @endcan
            @if ($cash !== null)
                <a href="{{ route('admin.cash.index') }}" wire:navigate
                    class="h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border border-gray-200 bg-white text-sm font-medium text-gray-600 hover:bg-gray-50">
                    <i class="bx bx-wallet"></i> Cash drawer
                </a>
            @endif
            @canany(['transaction.view', 'profile.view'])
                <a href="{{ route('admin.customers.index') }}" wire:navigate
                    class="h-10 inline-flex items-center gap-1.5 px-3 rounded-xl border border-gray-200 bg-white text-sm font-medium text-gray-600 hover:bg-gray-50">
                    <i class="bx bx-book-open"></i> Customers
                </a>
            @endcanany
        </div>
    </div>

    @if ($canTx)
        {{-- ── Today ── --}}
        <div class="grid grid-cols-2 {{ [3 => 'lg:grid-cols-3', 4 => 'lg:grid-cols-4', 5 => 'lg:grid-cols-5', 6 => 'lg:grid-cols-3 xl:grid-cols-6'][($noProfit ? 3 : 4) + ($cash !== null ? 1 : 0) + ($fund !== null ? 1 : 0)] }} gap-2 sm:gap-3 mb-4">
            @foreach (array_filter([
                ['Sale today', $tk($today['sold']), 'text-gray-900', 'bx-up-arrow-alt', $today['soldCount'] . ' ' . \Illuminate\Support\Str::plural('request', $today['soldCount']), null],
                ['Cash out received', $tk($today['received']), 'text-emerald-600', 'bx-down-arrow-alt', $today['unsettled'] > 0 ? $tk($today['unsettled']) . ' not settled' : 'All settled', null],
                $noProfit ? null : ['Profit today', $tk($today['profit']), $today['profit'] < 0 ? 'text-red-500' : 'text-indigo-600', 'bx-gift', 'Charges ' . $tk($today['charges']) . ' + commission ' . $tk($today['commission']) . ' − fees ' . $tk($today['fees']), null],
                ['Due (baki)', $tk($today['due']), 'text-red-500', 'bx-error-circle', 'Requests not paid yet', route('admin.transactions.pos', ['tab' => 'due'])],
                $fund !== null ? ['Fund', $tk($fund), $fund <= 0 ? 'text-red-500' : ($fund < (float) config('shops.fund_low', 5000) ? 'text-amber-600' : 'text-gray-900'), 'bx-coin-stack', 'Can still be sent', $user->can('shop.manage') ? route('admin.shops.index') : null] : null,
                $cash !== null ? ['Cash in drawer', $tk($cash), $cash < 0 ? 'text-red-500' : 'text-gray-900', 'bx-wallet', 'Should be in the drawer', route('admin.cash.index')] : null,
            ]) as [$label, $value, $color, $icon, $hint, $link])
                <{{ $link ? 'a' : 'div' }} @if ($link) href="{{ $link }}" wire:navigate @endif
                    class="min-w-0 {{ $card }} px-3 sm:px-4 py-3 {{ $link ? 'hover:border-indigo-300 transition' : '' }} {{ $loop->last && $loop->count % 2 ? 'col-span-2 lg:col-span-1' : '' }}">
                    <p class="flex items-center gap-1 text-xs text-gray-400"><i class="bx {{ $icon }}"></i> {{ $label }}</p>
                    <p class="text-[17px] sm:text-xl font-semibold leading-tight mt-0.5 {{ $color }}">{{ $value }}</p>
                    <p class="text-[11px] text-gray-400 mt-0.5 truncate" title="{{ $hint }}">{{ $hint }}</p>
                </{{ $link ? 'a' : 'div' }}>
            @endforeach
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-3 sm:gap-4 mb-4">
            {{-- ── Needs attention: the POS tabs ── --}}
            @php
                $todo = [
                    ['new', 'New requests', 'Waiting to be sent', 'bx-bell', 'bg-indigo-50 text-indigo-600'],
                    ['active', 'Sending', 'On a phone now', 'bx-loader-circle', 'bg-sky-50 text-sky-600'],
                    ['review', 'Check', 'Result not clear — check the wallet', 'bx-error', 'bg-orange-50 text-orange-600'],
                    ['cashout', 'Cash outs to settle', 'Money came in, pay the customer', 'bx-down-arrow-circle', 'bg-emerald-50 text-emerald-600'],
                    ['due', 'Due', 'Requests not paid yet', 'bx-time', 'bg-red-50 text-red-500'],
                ];
                $waiting = collect($queue)->except('due')->sum();
            @endphp
            <div class="{{ $card }} overflow-hidden">
                <div class="flex items-center gap-2 px-4 py-3 border-b border-gray-100">
                    <i class="bx bx-task text-lg text-gray-400"></i>
                    <h3 class="text-sm font-semibold text-gray-800">Needs attention</h3>
                    @if ($waiting)
                        <span class="ml-auto px-2 rounded-full text-xs font-semibold bg-orange-500 text-white">{{ $waiting }}</span>
                    @else
                        <span class="ml-auto text-xs text-emerald-600 inline-flex items-center gap-1"><i class="bx bx-check-circle"></i> All clear</span>
                    @endif
                </div>
                <div class="divide-y divide-gray-100">
                    @foreach ($todo as [$tab, $label, $hint, $icon, $tone])
                        <a href="{{ route('admin.transactions.pos', ['tab' => $tab]) }}" wire:navigate
                            class="flex items-center gap-3 px-4 py-2.5 hover:bg-gray-50">
                            <span class="w-9 h-9 rounded-lg flex items-center justify-center shrink-0 {{ $queue[$tab] ? $tone : 'bg-gray-50 text-gray-300' }}"><i class="bx {{ $icon }} text-lg"></i></span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium {{ $queue[$tab] ? 'text-gray-800' : 'text-gray-400' }}">{{ $label }}</span>
                                <span class="block text-[11px] text-gray-400 truncate">{{ $hint }}</span>
                            </span>
                            <span class="text-base font-semibold {{ $queue[$tab] ? 'text-gray-900' : 'text-gray-300' }}">{{ $queue[$tab] }}</span>
                            <i class="bx bx-chevron-right text-gray-300"></i>
                        </a>
                    @endforeach
                    @unless ($noSms)
                    <a href="{{ route('admin.transactions.pos') }}" wire:navigate class="flex items-center gap-3 px-4 py-2.5 hover:bg-gray-50">
                        <span class="w-9 h-9 rounded-lg flex items-center justify-center shrink-0 {{ $queue['sms'] ? 'bg-amber-50 text-amber-600' : 'bg-gray-50 text-gray-300' }}"><i class="bx bx-message-square-error text-lg"></i></span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-sm font-medium {{ $queue['sms'] ? 'text-gray-800' : 'text-gray-400' }}">Wallet SMS to check</span>
                            <span class="block text-[11px] text-gray-400 truncate">Today · no match, unreadable or fake</span>
                        </span>
                        <span class="text-base font-semibold {{ $queue['sms'] ? 'text-gray-900' : 'text-gray-300' }}">{{ $queue['sms'] }}</span>
                        <i class="bx bx-chevron-right text-gray-300"></i>
                    </a>
                    @endunless
                </div>
            </div>

            {{-- ── Last 7 days (one series: sales) ── --}}
            @php $max = max(1, (float) $week->max('sold')); @endphp
            <div class="lg:col-span-2 {{ $card }} p-4" x-data="{ hover: null }">
                <div class="flex flex-wrap items-baseline justify-between gap-2 mb-1">
                    <h3 class="text-sm font-semibold text-gray-800">Sales · last 7 days</h3>
                    <p class="text-xs text-gray-500">{{ $tk($week->sum('sold')) }} · {{ $week->sum('count') }} {{ \Illuminate\Support\Str::plural('request', $week->sum('count')) }}</p>
                </div>
                <div class="relative h-48 lg:h-64 flex items-end gap-1.5 sm:gap-3 pt-10 border-b border-gray-200" @mouseleave="hover = null">
                    @foreach ($week as $i => $d)
                        @php $pct = $d['sold'] > 0 ? max(2, round($d['sold'] / $max * 100, 1)) : 0; @endphp
                        <div class="relative flex-1 h-full flex items-end justify-center cursor-default"
                            @mouseenter="hover = {{ $i }}" @click="hover = hover === {{ $i }} ? null : {{ $i }}">
                            <div class="w-full max-w-[3rem] rounded-t transition-opacity {{ $loop->last ? 'bg-indigo-600' : 'bg-indigo-400' }}"
                                :class="hover !== null && hover !== {{ $i }} ? 'opacity-40' : ''"
                                style="height: {{ $pct }}%"></div>
                            <div x-cloak x-show="hover === {{ $i }}" x-transition.opacity
                                class="absolute mb-1 {{ $i < 2 ? 'left-0' : ($i > 4 ? 'right-0' : 'left-1/2 -translate-x-1/2') }} z-10 whitespace-nowrap rounded-lg bg-gray-900 px-2.5 py-1.5 text-xs text-white shadow-lg"
                                style="bottom: {{ $pct }}%">
                                <span class="block text-gray-300">{{ $d['day']->format('D, d M') }}</span>
                                <span class="block font-semibold">{{ $tk($d['sold']) }}</span>
                                <span class="block text-gray-300">{{ $d['count'] }} {{ \Illuminate\Support\Str::plural('request', $d['count']) }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="flex gap-1.5 sm:gap-3 mt-1.5">
                    @foreach ($week as $d)
                        <span class="flex-1 text-center text-[11px] {{ $loop->last ? 'font-semibold text-gray-700' : 'text-gray-400' }}">{{ $loop->last ? 'Today' : $d['day']->format('D') }}</span>
                    @endforeach
                </div>
                <table class="sr-only">
                    <caption>Sales in the last 7 days</caption>
                    <thead><tr><th>Day</th><th>Sales</th><th>Requests</th></tr></thead>
                    <tbody>
                        @foreach ($week as $d)
                            <tr><td>{{ $d['day']->format('D, d M') }}</td><td>{{ $tk($d['sold']) }}</td><td>{{ $d['count'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-3 sm:gap-4 mb-4">
        {{-- ── Recent requests ── --}}
        @if ($canTx)
            <div class="lg:col-span-2 {{ $card }} overflow-hidden">
                <div class="flex items-center gap-2 px-4 py-3 border-b border-gray-100">
                    <i class="bx bx-list-ul text-lg text-gray-400"></i>
                    <h3 class="text-sm font-semibold text-gray-800">Recent</h3>
                    <a href="{{ route('admin.transactions.history') }}" wire:navigate class="ml-auto text-xs font-medium text-indigo-600 hover:underline">All history</a>
                </div>
                <div class="divide-y divide-gray-100">
                    @forelse ($recent as $tx)
                        <div wire:key="dr-{{ $tx->id }}" class="flex items-center gap-2 sm:gap-3 px-4 py-2.5">
                            @if ($tx->logoUrl())
                                <img src="{{ $tx->logoUrl() }}" alt="" class="w-9 h-9 rounded-lg object-contain bg-white border border-gray-100 shrink-0">
                            @else
                                <span class="w-9 h-9 rounded-lg {{ $tx->direction === '+' ? 'bg-emerald-50 text-emerald-600' : 'bg-indigo-50 text-indigo-600' }} flex items-center justify-center shrink-0">
                                    <i class="bx {{ $tx->direction === '+' ? 'bx-down-arrow-alt' : 'bx-up-arrow-alt' }} text-lg"></i>
                                </span>
                            @endif
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium text-gray-800 truncate">{{ $tx->title() }}</span>
                                <span class="block text-[11px] text-gray-400 truncate">
                                    <span class="font-mono text-gray-500">{{ $tx->shownNumber() ?? '—' }}</span>
                                    · {{ local_time($tx->created_at)?->format('d M, h:i A') }}
                                    @if ($tx->customer_name && ! $tx->hidesNumber()) · {{ $tx->customer_name }} @endif
                                </span>
                            </span>
                            <span class="shrink-0 text-right">
                                <span class="block text-sm font-semibold {{ $tx->direction === '+' ? 'text-emerald-600' : 'text-gray-900' }}">{{ $tx->direction }}{{ $tk($tx->amount) }}</span>
                                <span class="inline-block px-1.5 py-px rounded-full text-[11px] font-medium {{ \App\Models\Transaction::statusColor($tx->status) }}">{{ \App\Models\Transaction::statusLabel($tx->status) }}</span>
                            </span>
                        </div>
                    @empty
                        <div class="px-5 py-12 text-center">
                            <i class="bx bx-receipt text-4xl text-gray-300"></i>
                            <p class="text-sm text-gray-400 mt-2">No requests yet.</p>
                        </div>
                    @endforelse
                </div>
            </div>
        @endif

        <div class="flex flex-col gap-3 sm:gap-4 {{ $canTx ? '' : 'lg:col-span-3 lg:grid lg:grid-cols-3' }}">
            {{-- ── Phones ── --}}
            @if ($phones !== null)
                @php $online = $phones->where('online', true)->count(); @endphp
                <div class="{{ $card }} overflow-hidden">
                    <div class="flex items-center gap-2 px-4 py-3 border-b border-gray-100">
                        <i class="bx bx-mobile-alt text-lg text-gray-400"></i>
                        <h3 class="text-sm font-semibold text-gray-800">Phones</h3>
                        <span class="text-xs text-gray-400">{{ $online }}/{{ $phones->count() }} online</span>
                        @can('agent.view')
                            <a href="{{ route('admin.agents.index') }}" wire:navigate class="ml-auto text-xs font-medium text-indigo-600 hover:underline">Manage</a>
                        @endcan
                    </div>
                    @if ($pendingPhones)
                        <a href="{{ route('admin.agents.index') }}" wire:navigate class="flex items-center gap-2 px-4 py-2 bg-amber-50 text-xs font-medium text-amber-700 hover:bg-amber-100">
                            <i class="bx bx-time-five"></i> {{ $pendingPhones }} {{ \Illuminate\Support\Str::plural('phone', $pendingPhones) }} waiting for approval
                        </a>
                    @endif
                    <div class="divide-y divide-gray-100 max-h-64 overflow-y-auto">
                        @forelse ($phones as $p)
                            <div wire:key="dp-{{ $p['id'] }}" class="flex items-center gap-2 px-4 py-2.5">
                                <span class="w-2.5 h-2.5 rounded-full shrink-0 {{ $p['online'] ? 'bg-emerald-500' : 'bg-red-500' }}"></span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-medium text-gray-800 truncate">{{ $p['name'] }}</span>
                                    <span class="block text-[11px] {{ $p['online'] ? 'text-emerald-600' : 'text-gray-400' }}">
                                        {{ $p['online'] ? 'Online' : 'Offline' . ($p['seen'] ? ' · seen ' . $p['seen']->diffForHumans() : '') }}
                                    </span>
                                </span>
                                @if ($p['paused'])
                                    <span class="shrink-0 px-1.5 py-px rounded-full text-[11px] font-medium bg-amber-50 text-amber-700"><i class="bx bx-pause"></i> Paused</span>
                                @endif
                                @if ($p['alerts'])
                                    <span class="shrink-0 px-1.5 py-px rounded-full text-[11px] font-medium bg-red-50 text-red-600"><i class="bx bx-error"></i> SIM</span>
                                @endif
                            </div>
                        @empty
                            <p class="px-4 py-6 text-center text-sm text-amber-600">No phone yet — requests can't be sent.</p>
                        @endforelse
                    </div>
                    @if ($balanceTotal !== null)
                        <div class="flex items-center justify-between gap-2 px-4 py-2.5 border-t border-gray-100 bg-gray-50/60 text-sm">
                            <span class="text-gray-500 inline-flex items-center gap-1.5"><i class="bx bx-wallet"></i> Wallet balance</span>
                            <span class="font-semibold text-gray-900">{{ $tk($balanceTotal) }}</span>
                        </div>
                    @endif
                </div>
            @elseif ($balanceTotal !== null)
                <div class="{{ $card }} flex items-center justify-between gap-2 px-4 py-3 text-sm">
                    <span class="text-gray-500 inline-flex items-center gap-1.5"><i class="bx bx-wallet"></i> Wallet balance</span>
                    <span class="font-semibold text-gray-900">{{ $tk($balanceTotal) }}</span>
                </div>
            @endif

            {{-- ── Customer khata ── --}}
            @if ($khata !== null)
                <a href="{{ route('admin.customers.index', ['show' => 'owes']) }}" wire:navigate class="{{ $card }} p-4 block hover:border-indigo-300 transition">
                    <div class="flex items-center gap-2 mb-2">
                        <i class="bx bx-book-open text-lg text-gray-400"></i>
                        <h3 class="text-sm font-semibold text-gray-800">Customer khata</h3>
                        <i class="bx bx-chevron-right ml-auto text-gray-300"></i>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div class="min-w-0">
                            <p class="text-[11px] text-gray-400">They owe us</p>
                            <p class="text-base font-semibold text-amber-600">{{ $tk($khata['owes']) }}</p>
                            <p class="text-[11px] text-gray-400">{{ $khata['owesCount'] }} {{ \Illuminate\Support\Str::plural('customer', $khata['owesCount']) }}</p>
                        </div>
                        <div class="min-w-0">
                            <p class="text-[11px] text-gray-400">We owe them (advance)</p>
                            <p class="text-base font-semibold text-emerald-600">{{ $tk($khata['advance']) }}</p>
                        </div>
                    </div>
                </a>
            @endif
        </div>
    </div>

    {{-- ── Owner: every shop today ── --}}
    @if ($shops->isNotEmpty())
        <div class="{{ $card }} overflow-hidden mb-4">
            <div class="flex items-center gap-2 px-4 py-3 border-b border-gray-100">
                <i class="bx bx-store text-lg text-gray-400"></i>
                <h3 class="text-sm font-semibold text-gray-800">Shops today</h3>
                @canany(['shop.manage', 'shop.all'])
                    <a href="{{ route('admin.shops.index') }}" wire:navigate class="ml-auto text-xs font-medium text-indigo-600 hover:underline">Shops</a>
                @endcanany
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-100 bg-gray-50/40 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">
                            <th class="px-4 py-2.5">Shop</th>
                            <th class="px-4 py-2.5 text-right">Sale</th>
                            <th class="px-4 py-2.5 text-right">Cash out</th>
                            <th class="px-4 py-2.5 text-right">Profit</th>
                            <th class="px-4 py-2.5 text-right">Due</th>
                            <th class="px-4 py-2.5 text-right">Fund</th>
                            <th class="px-4 py-2.5 text-right">Drawer</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($shops as $s)
                            @php $t = $shopToday[$s->id] ?? ['sold' => 0, 'soldCount' => 0, 'cashOut' => 0, 'profit' => 0, 'due' => 0, 'cash' => 0]; @endphp
                            <tr wire:key="ds-{{ $s->id }}" class="whitespace-nowrap">
                                <td class="px-4 py-2.5">
                                    <span class="font-medium text-gray-800">{{ $s->name }}</span>
                                    @if ($s->is_default) <span class="ml-1 px-1.5 py-px rounded text-[10px] font-medium bg-indigo-50 text-indigo-600">Main</span> @endif
                                </td>
                                <td class="px-4 py-2.5 text-right text-gray-900">{{ $tk($t['sold']) }} <span class="text-xs text-gray-400">({{ $t['soldCount'] }})</span></td>
                                <td class="px-4 py-2.5 text-right text-emerald-600">{{ $tk($t['cashOut']) }}</td>
                                <td class="px-4 py-2.5 text-right {{ $t['profit'] < 0 ? 'text-red-500' : 'text-indigo-600' }}">{{ $tk($t['profit']) }}</td>
                                <td class="px-4 py-2.5 text-right text-red-500">{{ $tk($t['due']) }}</td>
                                <td class="px-4 py-2.5 text-right {{ ($shopFund[$s->id] ?? 0) <= 0 ? 'text-red-500' : 'text-gray-900' }}">{{ $tk($shopFund[$s->id] ?? 0) }}</td>
                                <td class="px-4 py-2.5 text-right {{ $t['cash'] < 0 ? 'text-red-500' : 'text-gray-900' }}">{{ $tk($t['cash']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if (! $canTx && $phones === null && $khata === null && $cash === null)
        <div class="{{ $card }} px-5 py-16 text-center">
            <i class="bx bx-home-smile text-4xl text-gray-300"></i>
            <p class="text-sm text-gray-500 mt-2">Welcome! Use the menu to get started.</p>
        </div>
    @endif
</div>
