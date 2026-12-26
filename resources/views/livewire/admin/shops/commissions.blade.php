@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $box = 'rounded border-gray-300 text-indigo-600';
    $primary = 'px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700';
    $cancel = 'px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg';
    $small = 'h-7 px-2.5 rounded-md text-xs font-medium text-gray-700 bg-white border border-gray-300 hover:bg-gray-50';
    $tk = fn ($v) => ((float) $v < 0 ? '−' : '') . '৳' . number_format(abs((float) $v), 2);
    $names = fn (?array $ids, $all, string $any) => $ids === null ? $any : (collect($ids)->map(fn ($id) => $all[$id] ?? null)->filter()->implode(', ') ?: '—');
    $productNames = $products->pluck('name', 'id');
    $walletNames = $wallets->pluck('name', 'id');
@endphp
<div x-data x-init="$store.pageName = { name: 'Shop commission', slug: 'shop-commission' }">

    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
        <div class="flex flex-wrap gap-1 p-1 rounded-xl bg-gray-100">
            @foreach ($tabs as $key => $label)
                <button type="button" wire:click="$set('tab', '{{ $key }}')" class="h-8 px-3 rounded-lg text-sm font-medium {{ $tab === $key ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500 hover:text-gray-800' }}">{{ $label }}</button>
            @endforeach
        </div>
        @can('shop.manage')
            <div class="flex gap-2">
                <button type="button" wire:click="openRule" class="h-9 px-4 rounded-lg text-sm font-medium text-gray-700 bg-white border border-gray-300 hover:bg-gray-50"><i class="bx bx-plus"></i> New rule</button>
                @if ($rules->isNotEmpty())
                    <button type="button" wire:click="openGive" class="h-9 px-4 rounded-lg text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700">Give to shops</button>
                @endif
            </div>
        @endcan
    </div>

    {{-- ── Shops: what each earned ── --}}
    @if ($tab === 'shops')
        <p class="mb-3 text-sm text-gray-500">Commission goes into the shop's fund by itself. The admin's own shop has no fund: pay it by hand.</p>
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($shops as $s)
                @php $due = $balances[$s->id] ?? 0; @endphp
                <div wire:key="cs-{{ $s->id }}" class="bg-white rounded-2xl border border-gray-200 p-4">
                    <p class="font-semibold text-gray-800 truncate">{{ $s->name }}</p>
                    @if (abs($due) >= 0.01)
                        <p class="mt-2 text-xs text-gray-500">Not paid yet <span class="font-semibold {{ $due < 0 ? 'text-red-600' : 'text-gray-900' }}">{{ $tk($due) }}</span></p>
                    @endif
                    <dl class="mt-2 grid grid-cols-2 gap-2 text-sm">
                        <div><dt class="text-xs text-gray-400">Earned today</dt><dd class="font-semibold text-gray-800">{{ $tk($today[$s->id] ?? 0) }}</dd></div>
                        <div><dt class="text-xs text-gray-400">This month</dt><dd class="font-semibold text-gray-800">{{ $tk($month[$s->id] ?? 0) }}</dd></div>
                    </dl>
                    <div class="mt-3 flex gap-1.5">
                        @can('shop.manage')
                            @if ($due > 0)
                                <button type="button" wire:click="openPay({{ $s->id }})" class="h-7 px-2.5 rounded-md text-xs font-medium text-white bg-indigo-600 hover:bg-indigo-700">Pay</button>
                            @endif
                        @endcan
                        <button type="button" wire:click="showHistory({{ $s->id }})" class="{{ $small }}">History</button>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    {{-- ── Given now ── --}}
    @if ($tab === 'given')
        <label class="flex items-center gap-2 mb-3 text-sm text-gray-600"><input wire:model.live="showEnded" type="checkbox" class="{{ $box }}"> Show stopped ones too</label>
        <div class="bg-white rounded-2xl border border-gray-200 divide-y divide-gray-100">
            @forelse ($given as $a)
                <div wire:key="ga-{{ $a->id }}" class="flex flex-wrap items-start justify-between gap-3 p-4 {{ $a->ended() ? 'opacity-60' : '' }}">
                    <div class="min-w-0">
                        <p class="font-semibold text-gray-800">
                            {{ $a->rule->name }}
                            @if ($a->ended()) <span class="ml-1 px-1.5 rounded bg-gray-100 text-[11px] text-gray-500">Stopped</span>
                            @elseif ($a->starts_at->isFuture()) <span class="ml-1 px-1.5 rounded bg-amber-50 text-[11px] text-amber-700">Starts later</span> @endif
                        </p>
                        <p class="text-sm text-gray-600">{{ $a->rule->describe() }}</p>
                        <p class="mt-1 text-xs text-gray-500">
                            {{ $names($a->shop_ids, $shopNames, 'All shops') }} · {{ $names($a->product_ids, $productNames, 'All services') }} · {{ $names($a->service_ids, $walletNames, 'All wallets') }}
                        </p>
                        <p class="text-xs text-gray-400">
                            From {{ local_time($a->starts_at)->format('d M Y, h:i A') }}{{ $a->ends_at ? ' until ' . local_time($a->ends_at)->subSecond()->format('d M Y, h:i A') : '' }}{{ $a->instead ? ' · instead of the all-shops commission' : '' }}
                        </p>
                    </div>
                    @can('shop.manage')
                        <div class="flex gap-1.5">
                            @unless ($a->rule->trashed())
                                <button type="button" wire:click="openGive(null, {{ $a->id }})" class="{{ $small }}" title="Give the same again, with changes">Copy</button>
                            @endunless
                            @unless ($a->ended())
                                <button type="button" wire:click="stop({{ $a->id }})" wire:confirm="Stop this commission? What was earned stays." class="h-7 px-2.5 rounded-md text-xs font-medium text-red-600 bg-white border border-gray-300 hover:bg-red-50">Stop</button>
                            @endunless
                        </div>
                    @endcan
                </div>
            @empty
                <p class="p-8 text-center text-sm text-gray-400">{{ $rules->isEmpty() ? 'Make a rule first, then give it to shops.' : 'No commission is on. Press "Give to shops".' }}</p>
            @endforelse
        </div>
    @endif

    {{-- ── Saved rules ── --}}
    @if ($tab === 'rules')
        <div class="bg-white rounded-2xl border border-gray-200 divide-y divide-gray-100">
            @forelse ($rules as $r)
                <div wire:key="cr-{{ $r->id }}" class="flex flex-wrap items-center justify-between gap-3 p-4">
                    <div class="min-w-0">
                        <p class="font-semibold text-gray-800">{{ $r->name }} @if ($r->running) <span class="ml-1 px-1.5 rounded bg-emerald-50 text-[11px] text-emerald-700">In use: {{ $r->running }}</span> @endif</p>
                        <p class="text-sm text-gray-600">{{ $r->describe() }}</p>
                    </div>
                    @can('shop.manage')
                        <div class="flex flex-wrap gap-1.5">
                            <button type="button" wire:click="openGive({{ $r->id }})" class="h-7 px-2.5 rounded-md text-xs font-medium text-white bg-indigo-600 hover:bg-indigo-700">Give to shops</button>
                            <button type="button" wire:click="openRule({{ $r->id }})" class="{{ $small }}">Edit</button>
                            <button type="button" wire:click="openRule({{ $r->id }}, true)" class="{{ $small }}">Copy</button>
                            <button type="button" wire:click="deleteRule({{ $r->id }})" wire:confirm="Delete this rule?" class="h-7 px-2.5 rounded-md text-xs font-medium text-red-600 bg-white border border-gray-300 hover:bg-red-50">Delete</button>
                        </div>
                    @endcan
                </div>
            @empty
                <p class="p-8 text-center text-sm text-gray-400">No rules yet. Press "New rule": you save it once and use it for any shop or service.</p>
            @endforelse
        </div>
    @endif

    {{-- ── History ── --}}
    @if ($tab === 'history')
        @if ($shops->count() > 1)
            <select wire:model.live="shopFilter" class="{{ $input }} mb-3 max-w-xs">
                <option value="">All shops</option>
                @foreach ($shops as $s) <option value="{{ $s->id }}">{{ $s->name }}</option> @endforeach
            </select>
        @endif
        <div class="bg-white rounded-2xl border border-gray-200 overflow-x-auto">
            <table class="w-full text-sm">
                <tbody class="divide-y divide-gray-100">
                    @forelse ($entries as $e)
                        <tr wire:key="ce-{{ $e->id }}">
                            <td class="px-4 py-2 whitespace-nowrap text-xs text-gray-400">{{ local_time($e->created_at)->format('d M, h:i A') }}</td>
                            <td class="px-2 py-2 whitespace-nowrap text-gray-600">{{ $shopNames[$e->shop_id] ?? '' }}</td>
                            <td class="px-2 py-2">
                                <p class="text-gray-800">{{ \App\Models\CommissionEntry::TYPES[$e->type] ?? $e->type }}{{ $e->base != 0 ? ' on ' . $tk(abs((float) $e->base)) : '' }}</p>
                                <p class="text-xs text-gray-400">{{ $e->note }}{{ $e->user ? ' · ' . $e->user->name : '' }}</p>
                            </td>
                            <td class="px-4 py-2 text-right whitespace-nowrap font-semibold {{ $e->amount < 0 ? 'text-red-600' : 'text-emerald-600' }}">{{ $e->amount < 0 ? '' : '+' }}{{ $tk($e->amount) }}</td>
                        </tr>
                    @empty
                        <tr><td class="px-6 py-8 text-center text-sm text-gray-400">No commission yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $entries->links() }}</div>
    @endif

    @can('shop.manage')
    {{-- ── Rule ── --}}
    <div x-cloak x-data="{ open: @entangle('ruleModal') }" x-show="open" x-transition @keydown.escape.window="open = false" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-lg bg-white rounded-2xl shadow-xl max-h-[90vh] overflow-y-auto">
            <div class="px-6 pt-5 pb-2">
                <h2 class="text-base font-semibold text-gray-900">{{ $ruleId ? 'Edit rule' : 'New rule' }}</h2>
                @if ($ruleId)
                    <p class="text-xs text-gray-500">A change counts from now on. What was earned stays.</p>
                @else
                    <div class="mt-2 flex flex-wrap items-center gap-1.5">
                        <span class="text-xs text-gray-500">Start from:</span>
                        @foreach (\App\Livewire\Admin\Shops\Commissions::EXAMPLES as $key => $ex)
                            <button type="button" wire:click="example('{{ $key }}')" class="{{ $small }}">{{ $ex['label'] }}</button>
                        @endforeach
                    </div>
                @endif
            </div>
            <form wire:submit.prevent="saveRule" class="px-6 pb-5 space-y-3">
                <div>
                    <input wire:model="name" type="text" placeholder="Name (৳2 per 1,000)" autocomplete="off" class="{{ $input }}">
                    @error('name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <select wire:model.live="basis" class="{{ $input }}">
                    @foreach (\App\Models\CommissionRule::BASES as $v => $l) <option value="{{ $v }}">{{ $l }}</option> @endforeach
                </select>
                <div class="grid grid-cols-2 gap-2">
                    <label class="text-xs text-gray-500">Commission
                        <input wire:model.live.debounce.400ms="value" type="text" inputmode="decimal" placeholder="2" autocomplete="off" class="{{ $input }} mt-1">
                    </label>
                    @if ($basis === 'each')
                        <label class="text-xs text-gray-500">In
                            <select wire:model.live="unit" class="{{ $input }} mt-1"><option value="taka">৳ (fixed)</option><option value="percent">% of the amount</option></select>
                        </label>
                    @else
                        <label class="text-xs text-gray-500">{{ $basis === 'total' ? 'For every ৳ of total' : 'Per ৳' }}
                            <input wire:model.live.debounce.400ms="step" type="text" inputmode="decimal" autocomplete="off" class="{{ $input }} mt-1">
                        </label>
                    @endif
                </div>
                @error('value') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
                @error('step') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
                @if ($basis === 'per')
                    <label class="flex items-center gap-2 text-sm text-gray-700"><input wire:model.live="fullSteps" type="checkbox" class="{{ $box }}"> Only full ones count (৳1,500 is paid as ৳1,000)</label>
                @elseif ($basis === 'total')
                    <label class="block text-xs text-gray-500">Total of
                        <select wire:model.live="period" class="{{ $input }} mt-1">
                            <option value="day">Each day (starts again every day)</option>
                            <option value="month">Each month (starts again every month)</option>
                            <option value="always">All time (never starts again)</option>
                        </select>
                    </label>
                @endif

                <p class="pt-1 text-xs font-medium text-gray-500">Conditions (leave empty for none)</p>
                <div class="grid {{ $basis === 'total' ? 'grid-cols-2' : 'grid-cols-3' }} gap-2">
                    <label class="text-xs text-gray-500">Amount from ৳ <input wire:model.live.debounce.400ms="min" type="text" inputmode="decimal" autocomplete="off" class="{{ $input }} mt-1"></label>
                    <label class="text-xs text-gray-500">Up to ৳ <input wire:model.live.debounce.400ms="max" type="text" inputmode="decimal" autocomplete="off" class="{{ $input }} mt-1"></label>
                    @if ($basis !== 'total')
                        <label class="text-xs text-gray-500">Most per one ৳ <input wire:model.live.debounce.400ms="maxEach" type="text" inputmode="decimal" autocomplete="off" class="{{ $input }} mt-1"></label>
                    @endif
                </div>
                @foreach (['min', 'max', 'maxEach'] as $f) @error($f) <p class="text-xs text-red-500">{{ $message }}</p> @enderror @endforeach
                <div class="flex flex-wrap gap-x-4 gap-y-1.5 text-sm text-gray-700">
                    @foreach ($operatorNames as $v => $l) <label class="flex items-center gap-1.5"><input wire:model.live="operators" type="checkbox" value="{{ $v }}" class="{{ $box }}"> {{ $l }}</label> @endforeach
                </div>
                <div class="flex flex-wrap gap-x-4 gap-y-1.5 text-sm text-gray-700">
                    @foreach (\App\Models\Transaction::ACCOUNT_TYPES as $v => $l) <label class="flex items-center gap-1.5"><input wire:model.live="accountTypes" type="checkbox" value="{{ $v }}" class="{{ $box }}"> {{ $l }}</label> @endforeach
                </div>

                @if ($formRule)
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 text-xs text-gray-600">
                        <p class="font-medium text-gray-800">{{ $formRule->describe() }}</p>
                        <p class="mt-1">
                            @if ($formRule->isTotal())
                                Total {{ $tk($formRule->step * 2.5) }} → {{ $tk($formRule->value * 2) }}
                            @else
                                @foreach ([500, 1000, 2500, 10000] as $sample)
                                    <span class="mr-3 whitespace-nowrap">৳{{ number_format($sample) }} → {{ $formRule->takes($sample, $operators[0] ?? null, $accountTypes[0] ?? null) ? $tk($formRule->commissionFor($sample)) : 'none' }}</span>
                                @endforeach
                            @endif
                        </p>
                    </div>
                @endif
                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" @click="open = false" class="{{ $cancel }}">Cancel</button>
                    <button type="submit" class="{{ $primary }}">Save rule</button>
                </div>
            </form>
        </div>
    </div>

    {{-- ── Give to shops ── --}}
    <div x-cloak x-data="{ open: @entangle('giveModal') }" x-show="open" x-transition @keydown.escape.window="open = false" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-lg bg-white rounded-2xl shadow-xl max-h-[90vh] overflow-y-auto">
            <div class="px-6 pt-5 pb-2">
                <h2 class="text-base font-semibold text-gray-900">Give commission to shops</h2>
                <p class="text-xs text-gray-500">When more than one fits a transaction, the shop gets all of them.</p>
            </div>
            <form wire:submit.prevent="saveGive" class="px-6 pb-5 space-y-4">
                <div>
                    <select wire:model="giveRule" class="{{ $input }}">
                        <option value="">Which rule?</option>
                        @foreach ($rules as $r) <option value="{{ $r->id }}">{{ $r->name }} — {{ $r->describe() }}</option> @endforeach
                    </select>
                    @error('giveRule') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                @foreach ([
                    ['Shops', 'shopsMode', $shopsMode, 'shopIds', $shops, 'All shops'],
                    ['Services', 'productsMode', $productsMode, 'productIds', $products, 'All services'],
                    ['Wallets', 'walletsMode', $walletsMode, 'walletIds', $wallets, 'All wallets'],
                ] as [$title, $modeField, $mode, $idsField, $list, $any])
                    <div wire:key="give-{{ $idsField }}">
                        <div class="flex items-center gap-4 text-sm text-gray-700">
                            <span class="w-16 text-xs font-medium text-gray-500">{{ $title }}</span>
                            <label class="flex items-center gap-1.5"><input wire:model.live="{{ $modeField }}" type="radio" value="all" class="border-gray-300 text-indigo-600"> {{ $any }}</label>
                            <label class="flex items-center gap-1.5"><input wire:model.live="{{ $modeField }}" type="radio" value="some" class="border-gray-300 text-indigo-600"> Choose</label>
                        </div>
                        @if ($mode === 'some')
                            <div class="mt-2 grid grid-cols-2 gap-1.5 max-h-40 overflow-y-auto rounded-lg border border-gray-200 p-3 text-sm text-gray-700">
                                @foreach ($list as $row)
                                    <label class="flex items-center gap-1.5"><input wire:model="{{ $idsField }}" type="checkbox" value="{{ $row->id }}" class="{{ $box }}"> {{ $row->name }}</label>
                                @endforeach
                            </div>
                        @endif
                        @error($idsField) <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                @endforeach
                @if ($shopsMode === 'some')
                    <label class="flex items-start gap-2 text-sm text-gray-700"><input wire:model="instead" type="checkbox" class="mt-0.5 {{ $box }}"> <span>Instead of the all-shops commission <span class="block text-xs text-gray-400">These shops get this rate only, not the all-shops one on top.</span></span></label>
                @endif
                <div class="grid grid-cols-2 gap-2">
                    <label class="text-xs text-gray-500">Starts (empty: now) <input wire:model="startsOn" type="date" class="{{ $input }} mt-1"></label>
                    <label class="text-xs text-gray-500">Last day (empty: no end) <input wire:model="endsOn" type="date" class="{{ $input }} mt-1"></label>
                </div>
                @error('startsOn') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
                @error('endsOn') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
                <div class="flex justify-end gap-2">
                    <button type="button" @click="open = false" class="{{ $cancel }}">Cancel</button>
                    <button type="submit" wire:loading.attr="disabled" wire:target="saveGive" class="{{ $primary }}">Give</button>
                </div>
            </form>
        </div>
    </div>

    {{-- ── Pay ── --}}
    <div x-cloak x-data="{ open: @entangle('payModal') }" x-show="open" x-transition @keydown.escape.window="open = false" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-sm bg-white rounded-2xl shadow-xl">
            <div class="px-6 pt-5 pb-2">
                <h2 class="text-base font-semibold text-gray-900">Pay commission · {{ $payShop?->name }}</h2>
                @if ($payShop) <p class="text-xs text-gray-500">Paid by hand (cash, bKash …) · not paid yet {{ $tk($balances[$payShop->id] ?? 0) }}</p> @endif
            </div>
            <form wire:submit.prevent="pay" class="px-6 pb-5 space-y-3">
                <input wire:model="payAmount" type="text" inputmode="decimal" placeholder="Amount (৳)" autocomplete="off" class="{{ $input }}">
                <input wire:model="payNote" type="text" placeholder="Note (optional)" autocomplete="off" class="{{ $input }}">
                <input wire:model="payPin" type="password" inputmode="numeric" placeholder="{{ $hasPin ? 'Action PIN' : 'Set an action PIN on the POS first' }}" autocomplete="off" data-lpignore="true" data-1p-ignore class="{{ $input }} text-center tracking-widest">
                @error('payPin') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" @click="open = false" class="{{ $cancel }}">Cancel</button>
                    <button type="submit" wire:loading.attr="disabled" wire:target="pay" class="{{ $primary }}">Pay</button>
                </div>
            </form>
        </div>
    </div>
    @endcan
</div>
