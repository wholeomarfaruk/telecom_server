@php
    $field = 'h-10 text-sm rounded-lg border border-gray-300 bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $tk = fn ($v) => ((float) $v < 0 ? '−' : '') . '৳' . number_format(abs((float) $v), 2);
    $signed = fn ($v) => ((float) $v < 0 ? '−' : '+') . '৳' . number_format(abs((float) $v), 2);
    $words = \App\Livewire\Admin\Shops\CashDrawer::WORDS;
    $word = fn ($t) => $words[$t][0] ?? (\App\Models\CashEntry::TYPES[$t] ?? $t);
    $pinBox = fn ($model) => '<input wire:model="' . $model . '" type="password" inputmode="numeric" placeholder="' . ($hasPin ? 'Action PIN' : 'আগে POS এ Action PIN set করুন') . '" autocomplete="off" data-lpignore="true" data-1p-ignore class="' . $input . ' text-center tracking-widest">';
    $cancel = 'px-4 py-2.5 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50';
    $save = 'px-4 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700';
@endphp
<div x-data x-init="$store.pageName = { name: 'Cash drawer', slug: 'cash' }">

    @if (! $shop)
        {{-- ── Owner, all shops ── --}}
        <div class="mb-4">
            <p class="text-sm text-gray-600">Cash in all shops</p>
            <p class="text-3xl font-semibold text-gray-900">{{ $tk(collect($overview)->sum('balance')) }}</p>
            <p class="mt-1 text-sm text-gray-500">এটা drawer এর cash, bKash বা Nagad wallet এর টাকা নয়।</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($overview as $o)
                @php $last = $o['last']; $d = (float) $last?->difference; @endphp
                <div wire:key="ov-{{ $o['shop']->id }}" class="flex flex-col bg-white rounded-2xl border border-gray-200 p-5">
                    <p class="font-semibold text-gray-800">{{ $o['shop']->name }}</p>
                    <p class="mt-3 text-sm text-gray-500">Cash in drawer</p>
                    <p class="text-2xl font-semibold {{ $o['balance'] < 0 ? 'text-red-600' : 'text-gray-900' }}">{{ $tk($o['balance']) }}</p>
                    <div class="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-sm">
                        <span class="text-gray-500">In today <b class="font-semibold text-emerald-700">{{ $tk($o['in']) }}</b></span>
                        <span class="text-gray-500">Out today <b class="font-semibold text-red-600">{{ $tk(abs($o['out'])) }}</b></span>
                    </div>
                    <p class="mt-3 mb-4 text-sm {{ ! $last || $last->created_at->lt($today) ? 'text-amber-700' : 'text-gray-600' }}">
                        @if (! $last)
                            Never counted
                        @else
                            {{ $last->created_at->gte($today) ? 'Counted today' : 'Last count' }} {{ local_time($last->created_at)?->format('d M, h:i A') }} ·
                            @if (abs($d) < 0.01) Matched @else <b class="{{ $d < 0 ? 'text-red-600' : 'text-amber-700' }}">{{ $tk(abs($d)) }} {{ $d < 0 ? 'short' : 'extra' }}</b> @endif
                        @endif
                    </p>
                    <button type="button" wire:click="openShop({{ $o['shop']->id }})" class="mt-auto h-10 rounded-lg text-sm font-medium text-indigo-700 bg-indigo-50 hover:bg-indigo-100">Open this shop</button>
                </div>
            @endforeach
        </div>
    @else
        @php
            // By kind, so both sides add up to the same figure as the drawer.
            $came = collect($since['types'])->filter(fn ($v) => $v >= 0.01)->sortDesc();
            $went = collect($since['types'])->filter(fn ($v) => $v <= -0.01)->sort();
            $last = $closings->first();
            $countedToday = $last && $last->created_at->gte($today);
            $lastDiff = (float) $last?->difference;
        @endphp

        {{-- ── What this page is for ── --}}
        <div x-data="{ help: false }" class="mb-4 rounded-2xl border border-indigo-100 bg-indigo-50/60 px-5 py-3">
            <button type="button" @click="help = ! help" :aria-expanded="help" class="w-full flex items-center justify-between gap-3 text-left text-sm font-semibold text-indigo-900">
                What is this page for? <i class="bx bx-chevron-down text-xl" :class="help && 'rotate-180'"></i>
            </button>
            <div x-cloak x-show="help" class="mt-2 pb-1 space-y-1 text-sm text-gray-700 leading-relaxed">
                <p>দোকানের drawer এ এখন কত <b>cash</b> থাকার কথা, সেটা এখানে দেখা যায়। bKash বা Nagad wallet এর টাকা এখানে নেই।</p>
                <p>Customer টাকা দিলে বা cash out এ টাকা দিলে হিসাব <b>auto</b> হয়। আপনি শুধু expense লিখবেন, আর দিন শেষে Count cash করবেন।</p>
                <p>টাকা কম বা বেশি হলে সাথে সাথে ধরা পড়বে।</p>
            </div>
        </div>

        {{-- ── The drawer now, and how it came to that ── --}}
        <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
            <div class="flex flex-wrap items-end justify-between gap-4 p-5">
                <div>
                    <p class="text-sm text-gray-600">{{ $shop->name }} · Cash in drawer now</p>
                    <p class="mt-1 text-4xl font-semibold {{ $balance < 0 ? 'text-red-600' : 'text-gray-900' }}">{{ $tk($balance) }}</p>
                    <p class="mt-2 text-sm">
                        @if ($countedToday)
                            <span class="{{ abs($lastDiff) < 0.01 ? 'text-emerald-700' : ($lastDiff < 0 ? 'text-red-600' : 'text-amber-700') }}">
                                <i class="bx bx-check-circle"></i> Counted today {{ local_time($last->created_at)?->format('h:i A') }} · {{ abs($lastDiff) < 0.01 ? 'Matched' : $tk(abs($lastDiff)) . ($lastDiff < 0 ? ' short' : ' extra') }}
                            </span>
                        @else
                            <span class="text-amber-700"><i class="bx bx-time-five"></i> Not counted today{{ $last ? ' · Last count ' . local_time($last->created_at)?->format('d M, h:i A') : '' }}</span>
                        @endif
                    </p>
                </div>
                @can('cash.manage')
                    <button type="button" wire:click="openCount" class="w-full sm:w-auto h-12 inline-flex items-center justify-center gap-2 px-6 rounded-xl text-base font-semibold text-white bg-indigo-600 hover:bg-indigo-700"><i class="bx bx-calculator text-xl"></i> Count cash</button>
                @endcan
            </div>

            @if ($balance < 0)
                <div class="mx-5 mb-4 flex flex-wrap items-center gap-3 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-700">
                    <p class="flex-1 min-w-[14rem]">Balance মাইনাসে গেছে। বেশিরভাগ সময় এর মানে, drawer এ আগে থেকে যে টাকা ছিল সেটা লেখা হয়নি।</p>
                    @can('cash.manage')
                        <button type="button" wire:click="openEntry('opening')" class="h-9 px-4 rounded-lg text-sm font-medium text-white bg-red-600 hover:bg-red-700">Add opening cash</button>
                    @endcan
                </div>
            @endif

            {{-- was + came in − went out = should be --}}
            <div class="grid grid-cols-1 sm:grid-cols-[1fr_auto_1fr_auto_1fr_auto_1fr] items-center gap-x-3 gap-y-2 border-t border-gray-100 bg-gray-50 px-5 py-4">
                @foreach ([
                    [$last ? 'Last count' : 'Start', $tk($since['opening']), 'text-gray-900', null],
                    ['Money in', $signed($came->sum()), 'text-emerald-700', '+'],
                    ['Money out', '−৳' . number_format(abs($went->sum()), 2), 'text-red-600', '−'],
                    ['Should be', $tk($since['expected']), 'text-gray-900', '='],
                ] as [$label, $value, $color, $sign])
                    @if ($sign) <span class="hidden sm:block text-xl text-gray-400" aria-hidden="true">{{ $sign }}</span> @endif
                    <div class="flex sm:block items-baseline justify-between gap-3 {{ $sign === '=' ? 'border-t border-gray-300 pt-2 sm:border-0 sm:pt-0' : '' }}">
                        <p class="text-sm text-gray-500">{{ $label }}</p>
                        <p class="text-lg font-semibold whitespace-nowrap {{ $color }}">{{ $value }}</p>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- ── The shop's other money: not in the drawer ── --}}
        <h2 class="mt-6 mb-2 text-base font-semibold text-gray-800">Not in the drawer</h2>
        <div class="grid gap-3 md:grid-cols-3">
            @unless (\App\Services\Shops\Shops::hides('fund'))
            <div class="rounded-xl border border-gray-200 bg-white px-4 py-3">
                <p class="text-sm font-medium text-gray-700">Fund</p>
                <p class="text-xl font-semibold {{ $money['fund'] <= 0 ? 'text-red-600' : 'text-gray-900' }}">{{ $tk($money['fund']) }}</p>
                <p class="text-sm text-gray-500">আর এত টাকা send করা যাবে। Send করলে fund কমে, drawer এ cash বাড়ে।</p>
            </div>
            @endunless
            <div class="rounded-xl border border-gray-200 bg-white px-4 py-3">
                <p class="text-sm font-medium text-gray-700">Unsettled cash out ({{ $money['waitingCount'] }})</p>
                <p class="text-xl font-semibold {{ $money['waiting'] > 0 ? 'text-amber-700' : 'text-gray-900' }}">{{ $tk($money['waiting']) }}</p>
                <p class="text-sm text-gray-500">যে দোকান settle করে টাকা দেবে, তার drawer থেকে কমবে।
                    @can('transaction.view') <a href="{{ route('admin.transactions.pos') }}" wire:navigate class="font-medium text-indigo-600 hover:underline">Open POS</a> @endcan
                </p>
            </div>
            @unless (\App\Services\Shops\Shops::hides('profit'))
            <div class="rounded-xl border border-gray-200 bg-white px-4 py-3">
                <p class="text-sm font-medium text-gray-700">Commission this month</p>
                <p class="text-xl font-semibold text-gray-900">{{ $tk($money['commission']) }}</p>
                <p class="text-sm text-gray-500">{{ \App\Services\Shops\FundBook::isOwnShop($shop) ? 'নিজের দোকান, তাই fund এ যায় না।' : 'Auto fund এ যোগ হয়েছে, cash নয়।' }}
                    <a href="{{ route('admin.shops.commission') }}" wire:navigate class="font-medium text-indigo-600 hover:underline">View</a>
                </p>
            </div>
            @endunless
        </div>

        {{-- ── What do you want to do ── --}}
        @can('cash.manage')
            <h2 class="mt-6 mb-2 text-base font-semibold text-gray-800">Add an entry</h2>
            <div class="grid gap-3 grid-cols-1 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ([
                    ['expense', 'Expense', 'bx-receipt', true],
                    ['owner_out', 'Owner took cash', 'bx-up-arrow-circle', $canOwner],
                    ['owner_in', 'Owner added cash', 'bx-down-arrow-circle', $canOwner],
                    ['transfer', 'Send to another shop', 'bx-transfer', $canOwner && $otherShops->isNotEmpty()],
                    ['opening', 'Opening cash', 'bx-wallet', true],
                    ['adjust', 'Fix a mistake', 'bx-edit-alt', true],
                ] as [$key, $label, $icon, $show])
                    @if ($show)
                        <button type="button" wire:click="{{ $key === 'transfer' ? 'openTransfer' : "openEntry('{$key}')" }}" class="flex items-center gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 text-left hover:border-indigo-300 hover:bg-indigo-50/40">
                            <i class="bx {{ $icon }} text-2xl text-indigo-600"></i>
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-gray-800">{{ $label }}</span>
                                <span class="block text-sm text-gray-500">{{ $words[$key === 'transfer' ? 'transfer_out' : $key][1] }}</span>
                            </span>
                        </button>
                    @endif
                @endforeach
            </div>
        @endcan

        {{-- ── Where it came from, where it went ── --}}
        @if ($came->isNotEmpty() || $went->isNotEmpty())
            <h2 class="mt-6 mb-2 text-base font-semibold text-gray-800">Where the money came from and went {{ $last ? '(since last count)' : '(since the start)' }}</h2>
            <div class="grid gap-3 md:grid-cols-2">
                @foreach ([['Money in', $came, 'text-emerald-700'], ['Money out', $went, 'text-red-600']] as [$title, $list, $color])
                    <div class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
                        <p class="px-4 py-3 border-b border-gray-100 text-sm font-semibold {{ $color }}">{{ $title }}</p>
                        @forelse ($list as $t => $v)
                            <button type="button" wire:key="ty-{{ $t }}" wire:click="showType('{{ $t }}')" class="w-full flex items-center justify-between gap-3 px-4 py-2.5 text-left text-sm hover:bg-gray-50">
                                <span class="text-gray-700">{{ $word($t) }}</span>
                                <span class="font-semibold whitespace-nowrap {{ $color }}">{{ $signed($v) }}</span>
                            </button>
                        @empty
                            <p class="px-4 py-4 text-sm text-gray-400">Nothing yet</p>
                        @endforelse
                    </div>
                @endforeach
            </div>
        @endif

        <div class="mt-6 grid grid-cols-1 gap-5 lg:grid-cols-3">
            {{-- ── Every line ── --}}
            <section class="lg:col-span-2">
                <div class="flex flex-wrap items-center gap-2 mb-2">
                    <h2 class="mr-auto text-base font-semibold text-gray-800">History</h2>
                    <select wire:model.live="type" aria-label="Type" class="{{ $field }}">
                        <option value="">All types</option>
                        @foreach ($words as $v => [$l]) <option value="{{ $v }}">{{ $l }}</option> @endforeach
                    </select>
                    <input wire:model.live="date" type="date" aria-label="Date" class="{{ $field }}">
                    @if ($type !== '' || $date !== '')
                        <button type="button" wire:click="showType('')" class="text-sm font-medium text-indigo-600 hover:underline">Show all</button>
                    @endif
                </div>
                <div class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
                    @forelse ($rows->groupBy(fn ($e) => local_time($e->created_at)->format('Y-m-d')) as $day => $lines)
                        <p wire:key="day-{{ $day }}" class="px-4 py-2 bg-gray-50 text-sm font-medium text-gray-500">{{ $day === local_time(now())->format('Y-m-d') ? 'Today' : local_time($lines->first()->created_at)->format('d M Y') }}</p>
                        <div wire:key="lines-{{ $day }}" class="divide-y divide-gray-100">
                            @foreach ($lines as $e)
                                <div wire:key="ce-{{ $e->id }}" class="flex items-center gap-3 px-4 py-2.5 text-sm">
                                    <div class="min-w-0 flex-1">
                                        <p class="text-gray-800">
                                            {{ $word($e->type) }}
                                            @if ($e->profile)
                                                · <a href="{{ route('admin.customers.show', $e->profile) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $e->profile->display_name }}</a>
                                            @endif
                                        </p>
                                        <p class="text-xs text-gray-500 truncate">{{ local_time($e->created_at)?->format('h:i A') }}{{ $e->user ? ' · ' . $e->user->name : '' }}{{ $e->note ? ' · ' . $e->note : '' }}</p>
                                    </div>
                                    <span class="font-semibold whitespace-nowrap {{ (float) $e->amount < 0 ? 'text-red-600' : 'text-emerald-700' }}">{{ $signed($e->amount) }}</span>
                                </div>
                            @endforeach
                        </div>
                    @empty
                        <p class="px-5 py-12 text-center text-sm text-gray-500">{{ $type !== '' || $date !== '' ? 'এই filter এ কিছু নেই।' : 'এখনো কোনো entry নেই। আগে "Opening cash" দিয়ে শুরু করুন।' }}</p>
                    @endforelse
                    @if ($rows->hasPages())
                        <div class="px-4 py-3 border-t border-gray-100">{{ $rows->links() }}</div>
                    @endif
                </div>
            </section>

            {{-- ── Counts ── --}}
            <section>
                <h2 class="flex items-center h-10 mb-2 text-base font-semibold text-gray-800">Past counts</h2>
                <div class="bg-white rounded-2xl border border-gray-200 divide-y divide-gray-100">
                    @forelse ($closings as $c)
                        @php $d = (float) $c->difference; @endphp
                        <div wire:key="cc-{{ $c->id }}" class="px-4 py-3 text-sm">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-gray-700">{{ local_time($c->created_at)?->format('d M, h:i A') }}</span>
                                <span class="font-semibold {{ abs($d) < 0.01 ? 'text-emerald-700' : ($d < 0 ? 'text-red-600' : 'text-amber-700') }}">{{ abs($d) < 0.01 ? 'Matched' : $tk(abs($d)) . ($d < 0 ? ' short' : ' extra') }}</span>
                            </div>
                            <p class="text-xs text-gray-500">Counted {{ $tk($c->counted) }}, should be {{ $tk($c->expected) }}{{ $c->user ? ' · ' . $c->user->name : '' }}</p>
                            @if ($c->note) <p class="mt-0.5 text-xs text-gray-600">{{ $c->note }}</p> @endif
                        </div>
                    @empty
                        <p class="px-4 py-8 text-center text-sm text-gray-500">এখনো count হয়নি। দিন শেষে "Count cash" চাপুন।</p>
                    @endforelse
                </div>
            </section>
        </div>

        {{-- ── Entry by hand ── --}}
        <div x-cloak x-data="{ open: @entangle('entryModal') }" x-show="open" x-transition @keydown.escape.window="open = false" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
            <div @click.outside="open = false" class="w-full max-w-sm bg-white rounded-2xl shadow-xl">
                <div class="px-6 pt-5 pb-3">
                    <h2 class="text-lg font-semibold text-gray-900">{{ $word($entryType) }}</h2>
                    <p class="text-sm text-gray-500">{{ $words[$entryType][1] ?? '' }}</p>
                    <p class="mt-1 text-sm {{ in_array($entryType, ['expense', 'owner_out'], true) ? 'text-red-600' : 'text-emerald-700' }}">
                        {{ match ($entryType) { 'expense', 'owner_out' => 'Drawer থেকে কমবে', 'adjust' => 'বাড়াতে শুধু amount, কমাতে আগে − দিন (যেমন -50)', default => 'Drawer এ যোগ হবে' } }}
                    </p>
                </div>
                <form wire:submit.prevent="saveEntry" class="px-6 pb-5 space-y-3">
                    <input wire:model="entryAmount" type="text" @if ($entryType !== 'adjust') inputmode="decimal" @endif placeholder="Amount" aria-label="Amount" autocomplete="off" class="{{ $input }} text-center text-xl font-semibold">
                    <input wire:model="entryNote" type="text" placeholder="{{ match ($entryType) { 'expense' => 'কীসের খরচ (required)', 'adjust' => 'কেন ঠিক করছেন (required)', default => 'Note (optional)' } }}" autocomplete="off" class="{{ $input }}">
                    <div>
                        {!! $pinBox('entryPin') !!}
                        @error('entryPin') <p class="text-sm text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-2 pt-1">
                        <button type="button" @click="open = false" class="{{ $cancel }}">Cancel</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveEntry" class="{{ $save }}">Save</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- ── Transfer ── --}}
        <div x-cloak x-data="{ open: @entangle('transferModal') }" x-show="open" x-transition @keydown.escape.window="open = false" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
            <div @click.outside="open = false" class="w-full max-w-sm bg-white rounded-2xl shadow-xl">
                <div class="px-6 pt-5 pb-3">
                    <h2 class="text-lg font-semibold text-gray-900">Send cash to another shop</h2>
                    <p class="text-sm text-gray-500">{{ $shop->name }} এর drawer থেকে কমবে, ওই দোকানের drawer এ যোগ হবে।</p>
                </div>
                <form wire:submit.prevent="saveTransfer" class="px-6 pb-5 space-y-3">
                    <select wire:model="transferTo" aria-label="Shop" class="{{ $input }}">
                        <option value="">Which shop?</option>
                        @foreach ($otherShops as $s) <option value="{{ $s->id }}">{{ $s->name }}</option> @endforeach
                    </select>
                    <input wire:model="transferAmount" type="text" inputmode="decimal" placeholder="Amount" aria-label="Amount" autocomplete="off" class="{{ $input }} text-center text-xl font-semibold">
                    <input wire:model="transferNote" type="text" placeholder="কে নিয়ে গেল (optional)" autocomplete="off" class="{{ $input }}">
                    <div>
                        {!! $pinBox('transferPin') !!}
                        @error('transferPin') <p class="text-sm text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-2 pt-1">
                        <button type="button" @click="open = false" class="{{ $cancel }}">Cancel</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveTransfer" class="{{ $save }}">Send</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- ── Count the drawer ── --}}
        <div x-cloak x-data="{ open: @entangle('countModal') }" x-show="open" x-transition @keydown.escape.window="open = false" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
            <div @click.outside="open = false" class="w-full max-w-md bg-white rounded-2xl shadow-xl max-h-[95vh] overflow-y-auto">
                <div class="px-6 pt-5 pb-3">
                    <h2 class="text-lg font-semibold text-gray-900">Count cash</h2>
                    <p class="text-sm text-gray-500">কোন নোট কয়টা আছে লিখুন, অথবা নিচে total লিখুন।</p>
                </div>
                <form wire:submit.prevent="saveCount" class="px-6 pb-5 space-y-3">
                    <div class="grid grid-cols-2 gap-x-4 gap-y-2">
                        @foreach (\App\Livewire\Admin\Shops\CashDrawer::NOTES as $n)
                            <label class="flex items-center gap-2 text-sm">
                                <span class="w-16 text-right font-medium text-gray-600">৳{{ $n }} ×</span>
                                <input wire:model.live.debounce.300ms="notes.{{ $n }}" type="text" inputmode="numeric" placeholder="0" autocomplete="off" class="w-full h-9 rounded-md border border-gray-300 px-2 text-sm text-center">
                            </label>
                        @endforeach
                    </div>
                    <input wire:model.live.debounce.300ms="countTotal" type="text" inputmode="decimal" placeholder="{{ $countSum !== null ? '৳' . number_format($countSum, 2) : 'Or total amount' }}" aria-label="Total amount" autocomplete="off" class="{{ $input }} text-center text-xl font-semibold">
                    @php $diff = $countSum !== null ? round($countSum - $since['expected'], 2) : null; @endphp
                    <div class="rounded-xl px-4 py-3 text-sm {{ $diff === null ? 'bg-gray-50' : (abs($diff) < 0.01 ? 'bg-emerald-50' : ($diff < 0 ? 'bg-red-50' : 'bg-amber-50')) }}">
                        <div class="flex justify-between text-gray-600"><span>Should be</span><span class="font-semibold text-gray-900">{{ $tk($since['expected']) }}</span></div>
                        @if ($diff !== null)
                            <div class="flex justify-between text-gray-600"><span>Counted</span><span class="font-semibold text-gray-900">{{ $tk($countSum) }}</span></div>
                            <p class="mt-1.5 text-base font-semibold {{ abs($diff) < 0.01 ? 'text-emerald-700' : ($diff < 0 ? 'text-red-600' : 'text-amber-700') }}">
                                {{ abs($diff) < 0.01 ? 'Matched' : $tk(abs($diff)) . ($diff < 0 ? ' short' : ' extra') }}
                            </p>
                        @endif
                    </div>
                    <input wire:model="countNote" type="text" placeholder="{{ $diff !== null && abs($diff) >= 0.01 ? 'কেন short / extra (required)' : 'Note (optional)' }}" autocomplete="off" class="{{ $input }}">
                    <div>
                        {!! $pinBox('countPin') !!}
                        @error('countPin') <p class="text-sm text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-2 pt-1">
                        <button type="button" @click="open = false" class="{{ $cancel }}">Cancel</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveCount" class="{{ $save }}">Save count</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
