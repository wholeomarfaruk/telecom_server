@php
    $field = 'h-9 text-sm rounded-lg border border-gray-300 bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $tk = fn ($v) => '৳' . number_format((float) $v, 2);
    $pinBox = fn ($model) => '<input wire:model="' . $model . '" type="password" inputmode="numeric" placeholder="' . ($hasPin ? 'Action PIN' : 'Set an action PIN on the POS first') . '" autocomplete="off" data-lpignore="true" data-1p-ignore class="' . $input . ' text-center tracking-widest">';
@endphp
<div x-data x-init="$store.pageName = { name: 'Shops', slug: 'shops' }">

    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
        <p class="text-sm text-gray-500">Each shop has its own staff, requests and cash drawer. Phones, SIMs and wallets are shared by every shop.</p>
        @can('shop.manage')
            <button type="button" wire:click="openForm" class="h-9 inline-flex items-center gap-1.5 px-4 rounded-lg text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700">
                <i class="bx bx-plus"></i> Add shop
            </button>
        @endcan
    </div>

    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        @foreach ($shops as $s)
            @php $t = $today[$s->id] ?? []; $f = $fund[$s->id] ?? ['fund' => 0, 'available' => 0, 'own' => false]; @endphp
            <div wire:key="shop-{{ $s->id }}" class="bg-white rounded-2xl border {{ $s->is_active ? 'border-gray-200' : 'border-dashed border-gray-300 opacity-70' }} p-4">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-semibold text-gray-800 truncate">
                            {{ $s->name }}
                            @if ($s->is_default) <span class="ml-1 px-1.5 rounded bg-indigo-50 text-[11px] font-medium text-indigo-600">Main</span> @endif
                            @if (! $s->is_active) <span class="ml-1 px-1.5 rounded bg-gray-100 text-[11px] text-gray-500">Off</span> @endif
                            @if ($f['own']) <span class="ml-1 px-1.5 rounded bg-emerald-50 text-[11px] font-medium text-emerald-700">Admin's own</span> @endif
                        </p>
                        <p class="text-xs text-gray-400 truncate"><span class="font-mono">{{ $s->code }}</span>{{ $s->address ? ' · ' . $s->address : '' }}{{ $s->phone ? ' · ' . $s->phone : '' }}</p>
                    </div>
                    @can('shop.manage')
                        <button type="button" wire:click="openForm({{ $s->id }})" class="shrink-0 p-1.5 rounded-md text-gray-400 hover:text-gray-700 hover:bg-gray-100" title="Edit"><i class="bx bx-edit-alt"></i></button>
                    @endcan
                </div>

                {{-- Fund: what the shop may send from the wallets --}}
                <div class="mt-3 rounded-xl px-3 py-2.5 {{ $f['available'] <= 0 ? 'bg-red-50' : 'bg-gray-50' }}">
                    <div class="flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <p class="text-xs text-gray-500">{{ $f['own'] ? 'Can send (wallets less other shops\' fund)' : 'Fund' }}</p>
                            <p class="text-lg font-semibold {{ $f['available'] <= 0 ? 'text-red-600' : 'text-gray-900' }}">{{ $tk($f['available']) }}</p>
                        </div>
                        <button type="button" wire:click="openLedger({{ $s->id }})" class="shrink-0 text-xs font-medium text-gray-500 hover:text-gray-800 hover:underline">History</button>
                    </div>
                    @can('shop.manage')
                        <div class="mt-2 flex flex-wrap gap-1.5">
                            @unless ($f['own'])
                                <button type="button" wire:click="openFund({{ $s->id }}, 'add')" class="h-7 px-2.5 rounded-md text-xs font-medium text-white bg-indigo-600 hover:bg-indigo-700"><i class="bx bx-plus"></i> Add fund</button>
                            @endunless
                            @if ($f['fund'] > 0)
                                <button type="button" wire:click="openFund({{ $s->id }}, 'take_back')" class="h-7 px-2.5 rounded-md text-xs font-medium text-gray-700 bg-white border border-gray-300 hover:bg-gray-50">Take back</button>
                                @if ($shops->count() > 1)
                                    <button type="button" wire:click="openFund({{ $s->id }}, 'move')" class="h-7 px-2.5 rounded-md text-xs font-medium text-gray-700 bg-white border border-gray-300 hover:bg-gray-50">Move</button>
                                @endif
                            @endif
                        </div>
                    @endcan
                </div>

                <p class="mt-3 text-xs font-medium text-gray-400 uppercase tracking-wide">Today</p>
                <dl class="mt-1 grid grid-cols-3 gap-2 text-sm">
                    <div><dt class="text-xs text-gray-400">Sale ({{ $t['soldCount'] ?? 0 }})</dt><dd class="font-semibold text-gray-800">{{ $tk($t['sold'] ?? 0) }}</dd></div>
                    <div><dt class="text-xs text-gray-400">Cash out</dt><dd class="font-semibold text-gray-800">{{ $tk($t['cashOut'] ?? 0) }}</dd></div>
                    <div><dt class="text-xs text-gray-400">Profit</dt><dd class="font-semibold {{ ($t['profit'] ?? 0) < 0 ? 'text-red-500' : 'text-emerald-600' }}">{{ $tk($t['profit'] ?? 0) }}</dd></div>
                    <div><dt class="text-xs text-gray-400">Dues (all)</dt><dd class="font-semibold text-amber-600">{{ $tk($t['due'] ?? 0) }}</dd></div>
                    <div class="col-span-2">
                        <dt class="text-xs text-gray-400">Cash in drawer <button type="button" wire:click="openCash({{ $s->id }})" class="ml-1 font-medium text-gray-500 hover:text-gray-800 hover:underline">History</button></dt>
                        <dd class="font-semibold text-gray-900">{{ $tk($t['cash'] ?? 0) }}</dd>
                    </div>
                    <div class="col-span-3">
                        <dt class="text-xs text-gray-400">Commission this month <a href="{{ route('admin.shops.commission') }}" wire:navigate class="ml-1 font-medium text-gray-500 hover:text-gray-800 hover:underline">Open</a></dt>
                        <dd class="font-semibold text-gray-900">{{ $tk($commission[$s->id] ?? 0) }}</dd>
                    </div>
                </dl>
                @can('shop.manage')
                    <div class="mt-2 flex flex-wrap gap-1.5">
                        <button type="button" wire:click="openFund({{ $s->id }}, 'give_cash')" class="h-7 px-2.5 rounded-md text-xs font-medium text-emerald-700 bg-emerald-50 hover:bg-emerald-100"><i class="bx bx-plus"></i> Give cash</button>
                        <button type="button" wire:click="openFund({{ $s->id }}, 'take_cash')" class="h-7 px-2.5 rounded-md text-xs font-medium text-gray-700 bg-white border border-gray-300 hover:bg-gray-50">Take cash</button>
                    </div>
                @endcan

                <div class="mt-3 pt-3 border-t border-gray-100 flex items-center justify-between gap-2">
                    <p class="text-xs text-gray-500 truncate">
                        <i class="bx bx-group"></i>
                        {{ $s->users_count ? $s->users->pluck('name')->take(4)->implode(', ') . ($s->users_count > 4 ? ' +' . ($s->users_count - 4) : '') : 'No staff yet' }}
                    </p>
                    @can('shop.manage')
                        <span class="shrink-0 flex items-center gap-3">
                            <button type="button" wire:click="openSees({{ $s->id }})" class="text-xs font-medium text-indigo-600 hover:underline">What they see</button>
                            <button type="button" wire:click="openStaff({{ $s->id }})" class="text-xs font-medium text-indigo-600 hover:underline">Staff</button>
                        </span>
                    @endcan
                </div>
            </div>
        @endforeach
    </div>

    {{-- ── Add / edit ── --}}
    <div x-cloak x-data="{ open: @entangle('formModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-md bg-white rounded-2xl shadow-xl">
            <div class="px-6 pt-5 pb-2">
                <h2 class="text-base font-semibold text-gray-900">{{ $editId ? 'Edit shop' : 'Add shop' }}</h2>
            </div>
            <form wire:submit.prevent="save" class="px-6 pb-5 space-y-3">
                <div class="grid grid-cols-3 gap-2">
                    <div>
                        <input wire:model="code" type="text" placeholder="Code" autocomplete="off" class="{{ $input }} uppercase font-mono">
                        @error('code') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="col-span-2">
                        <input wire:model="name" type="text" placeholder="Name (Mirpur 10 shop)" autocomplete="off" class="{{ $input }}">
                        @error('name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>
                <input wire:model="address" type="text" placeholder="Address (optional)" autocomplete="off" class="{{ $input }}">
                <input wire:model="phone" type="text" placeholder="Phone (optional)" autocomplete="off" class="{{ $input }}">
                <label class="flex items-center gap-2 text-sm text-gray-700"><input wire:model="isActive" type="checkbox" class="rounded border-gray-300 text-indigo-600"> Open (staff can work in it)</label>
                @error('isActive') <p class="text-xs text-red-500 -mt-2">{{ $message }}</p> @enderror
                <label class="flex items-center gap-2 text-sm text-gray-700"><input wire:model="isDefault" type="checkbox" class="rounded border-gray-300 text-indigo-600"> Main shop (customer-panel requests and people with no shop go here)</label>
                <label class="flex items-start gap-2 text-sm text-gray-700"><input wire:model="ownShop" type="checkbox" class="mt-0.5 rounded border-gray-300 text-indigo-600"> <span>Admin's own shop <span class="block text-xs text-gray-400">No fund to add: it sends from what is in the wallets, less the other shops' fund. Only one shop.</span></span></label>
                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                    <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save</button>
                </div>
            </form>
        </div>
    </div>

    {{-- ── What the shop's people see ── --}}
    <div x-cloak x-data="{ open: @entangle('seesModal') }" x-show="open" x-transition @keydown.escape.window="open = false" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-md max-h-[92vh] flex flex-col bg-white rounded-2xl shadow-xl">
            <div class="px-6 pt-5 pb-3 border-b border-gray-100">
                <h2 class="text-base font-semibold text-gray-900">What they see{{ $seesShop ? ' · ' . $seesShop->name : '' }}</h2>
                <p class="mt-0.5 text-xs text-gray-500">For this shop's manager and staff. ON = দেখবে, OFF = দেখবে না। You always see everything.</p>
            </div>
            <form wire:submit.prevent="saveSees" class="flex-1 min-h-0 flex flex-col">
                <div class="flex-1 min-h-0 overflow-y-auto divide-y divide-gray-100 px-6">
                    @foreach ($seesItems as $key => [$label, $hint])
                        <label wire:key="see-{{ $seesShop->id }}-{{ $key }}" class="flex items-center gap-3 py-2.5 cursor-pointer">
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium text-gray-800">{{ $label }}</span>
                                <span class="block text-xs text-gray-400">{{ $hint }}</span>
                            </span>
                            <input wire:model="sees.{{ $key }}" type="checkbox" class="peer sr-only">
                            <span class="shrink-0 relative w-10 h-6 rounded-full bg-gray-300 transition peer-checked:bg-indigo-600 peer-focus-visible:ring-2 peer-focus-visible:ring-indigo-300 after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:w-5 after:h-5 after:rounded-full after:bg-white after:shadow after:transition peer-checked:after:translate-x-4"></span>
                        </label>
                    @endforeach
                </div>
                <div class="px-6 py-4 border-t border-gray-100">
                    <p class="mb-3 text-xs text-gray-400">{{ $seesShop && ($seesShop->is_default || \App\Services\Shops\FundBook::isOwnShop($seesShop)) ? 'The rest is always shown to the main shop and your own shop.' : 'Company commission is never shown to this shop.' }}</p>
                    <div class="flex justify-end gap-2">
                        <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                        <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    {{-- ── Fund: add / take back / move ── --}}
    <div x-cloak x-data="{ open: @entangle('fundModal') }" x-show="open" x-transition @keydown.escape.window="open = false" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-sm bg-white rounded-2xl shadow-xl">
            <div class="px-6 pt-5 pb-2">
                <h2 class="text-base font-semibold text-gray-900">
                    {{ ['add' => 'Add fund', 'take_back' => 'Take back fund', 'move' => 'Move fund', 'give_cash' => 'Give cash', 'take_cash' => 'Take cash'][$fundAction] ?? 'Fund' }} · {{ $fundShop?->name }}
                </h2>
                @if ($fundShop)
                    <p class="text-xs text-gray-500">
                        @if (in_array($fundAction, ['give_cash', 'take_cash'], true))
                            Cash in drawer now {{ $tk($today[$fundShop->id]['cash'] ?? 0) }} · {{ $fundAction === 'give_cash' ? 'cash you hand to the shop' : 'cash you take from the shop' }}
                        @else
                            Fund now {{ $tk($fund[$fundShop->id]['fund'] ?? 0) }}
                        @endif
                    </p>
                @endif
            </div>
            <form wire:submit.prevent="saveFund" class="px-6 pb-5 space-y-3">
                @if ($fundAction === 'move')
                    <select wire:model="fundTo" class="{{ $input }}">
                        <option value="">To which shop?</option>
                        @foreach ($shops as $o)
                            @if ($o->id !== $fundShopId && ! ($fund[$o->id]['own'] ?? false)) <option value="{{ $o->id }}">{{ $o->name }}</option> @endif
                        @endforeach
                    </select>
                @endif
                <input wire:model="fundAmount" type="text" inputmode="decimal" placeholder="Amount (৳)" autocomplete="off" class="{{ $input }}">
                <input wire:model="fundNote" type="text" placeholder="Note (optional)" autocomplete="off" class="{{ $input }}">
                {!! $pinBox('fundPin') !!}
                @error('fundPin') <p class="text-xs text-red-500 -mt-1">{{ $message }}</p> @enderror
                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                    <button type="submit" wire:loading.attr="disabled" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">
                        {{ ['add' => 'Add fund', 'take_back' => 'Take back', 'move' => 'Move fund', 'give_cash' => 'Give cash', 'take_cash' => 'Take cash'][$fundAction] ?? 'Save' }}
                    </button>
                </div>
            </form>
        </div>
    </div>

    {{-- ── Fund history ── --}}
    <div x-cloak x-data="{ open: @entangle('ledgerModal') }" x-show="open" x-transition @keydown.escape.window="open = false" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-2xl bg-white rounded-2xl shadow-xl max-h-[90vh] flex flex-col">
            <div class="px-6 pt-5 pb-3 flex items-start justify-between gap-2">
                <div>
                    <h2 class="text-base font-semibold text-gray-900">Fund history · {{ $ledgerShop?->name }}</h2>
                    @if ($ledgerShop)
                        <p class="text-xs text-gray-500">Fund now {{ $tk($fund[$ledgerShop->id]['fund'] ?? 0) }} · last 200 lines</p>
                    @endif
                </div>
                <button type="button" @click="open = false" class="p-1.5 rounded-md text-gray-400 hover:text-gray-700 hover:bg-gray-100"><i class="bx bx-x text-lg"></i></button>
            </div>
            <div class="flex-1 overflow-y-auto border-t border-gray-100">
                <table class="w-full text-sm">
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($ledger as $e)
                            <tr wire:key="fe-{{ $e->id }}">
                                <td class="px-6 py-2 whitespace-nowrap text-xs text-gray-400">{{ $e->created_at?->format('d M, h:i A') }}</td>
                                <td class="py-2 pr-3">
                                    <p class="text-gray-800">{{ \App\Models\FundEntry::TYPES[$e->type] ?? $e->type }}</p>
                                    <p class="text-xs text-gray-400 truncate max-w-xs">{{ $e->note }}{{ $e->user ? ' · ' . $e->user->name : '' }}</p>
                                </td>
                                <td class="px-6 py-2 text-right whitespace-nowrap font-semibold {{ $e->amount < 0 ? 'text-red-600' : 'text-emerald-600' }}">{{ $e->amount < 0 ? '−' : '+' }}{{ $tk(abs((float) $e->amount)) }}</td>
                            </tr>
                        @empty
                            <tr><td class="px-6 py-8 text-center text-sm text-gray-400">No fund yet. Add fund so the shop can send.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- ── Staff ── --}}
    <div x-cloak x-data="{ open: @entangle('staffModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-lg bg-white rounded-2xl shadow-xl max-h-[90vh] flex flex-col">
            <div class="px-6 pt-5 pb-3">
                <h2 class="text-base font-semibold text-gray-900">Staff · {{ $staffShop?->name }}</h2>
                <p class="text-xs text-gray-500">They see this shop's requests and cash. Owners see every shop anyway. Someone can work in more than one shop.</p>
                <input wire:model.live.debounce.300ms="staffSearch" type="search" placeholder="Search name, email, phone" autocomplete="off" class="{{ $field }} w-full px-3 mt-3">
            </div>
            <div class="flex-1 overflow-y-auto divide-y divide-gray-100 border-y border-gray-100">
                @forelse ($people as $p)
                    <div wire:key="st-{{ $p->id }}" class="flex items-center gap-3 px-6 py-2.5">
                        <div class="min-w-0 flex-1">
                            <p class="text-sm text-gray-800 truncate">{{ $p->name }}</p>
                            <p class="text-xs text-gray-400 truncate">{{ $p->email }}{{ $p->roles->isNotEmpty() ? ' · ' . $p->roles->pluck('name')->implode(', ') : '' }}</p>
                        </div>
                        <select wire:model="staff.{{ $p->id }}" class="{{ $field }} w-32">
                            <option value="">Not here</option>
                            @foreach (\App\Models\Shop::ROLES as $v => $l) <option value="{{ $v }}">{{ $l }}</option> @endforeach
                        </select>
                    </div>
                @empty
                    <p class="px-6 py-8 text-center text-sm text-gray-400">No one found.</p>
                @endforelse
            </div>
            <div class="flex justify-end gap-2 px-6 py-4">
                <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                <button type="button" wire:click="saveStaff" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save staff</button>
            </div>
        </div>
    </div>
</div>
