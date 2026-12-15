@php
    $field = 'h-9 text-sm rounded-lg border border-gray-300 bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $tk = fn ($v) => '৳' . number_format((float) $v, 2);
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
            @php $t = $today[$s->id] ?? []; @endphp
            <div wire:key="shop-{{ $s->id }}" class="bg-white rounded-2xl border {{ $s->is_active ? 'border-gray-200' : 'border-dashed border-gray-300 opacity-70' }} p-4">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-semibold text-gray-800 truncate">
                            {{ $s->name }}
                            @if ($s->is_default) <span class="ml-1 px-1.5 rounded bg-indigo-50 text-[11px] font-medium text-indigo-600">Main</span> @endif
                            @if (! $s->is_active) <span class="ml-1 px-1.5 rounded bg-gray-100 text-[11px] text-gray-500">Off</span> @endif
                        </p>
                        <p class="text-xs text-gray-400 truncate"><span class="font-mono">{{ $s->code }}</span>{{ $s->address ? ' · ' . $s->address : '' }}{{ $s->phone ? ' · ' . $s->phone : '' }}</p>
                    </div>
                    @can('shop.manage')
                        <button type="button" wire:click="openForm({{ $s->id }})" class="shrink-0 p-1.5 rounded-md text-gray-400 hover:text-gray-700 hover:bg-gray-100" title="Edit"><i class="bx bx-edit-alt"></i></button>
                    @endcan
                </div>

                <p class="mt-3 text-xs font-medium text-gray-400 uppercase tracking-wide">Today</p>
                <dl class="mt-1 grid grid-cols-3 gap-2 text-sm">
                    <div><dt class="text-xs text-gray-400">Sold ({{ $t['soldCount'] ?? 0 }})</dt><dd class="font-semibold text-gray-800">{{ $tk($t['sold'] ?? 0) }}</dd></div>
                    <div><dt class="text-xs text-gray-400">Cash out</dt><dd class="font-semibold text-gray-800">{{ $tk($t['cashOut'] ?? 0) }}</dd></div>
                    <div><dt class="text-xs text-gray-400">Profit</dt><dd class="font-semibold {{ ($t['profit'] ?? 0) < 0 ? 'text-red-500' : 'text-emerald-600' }}">{{ $tk($t['profit'] ?? 0) }}</dd></div>
                    <div><dt class="text-xs text-gray-400">Dues (all)</dt><dd class="font-semibold text-amber-600">{{ $tk($t['due'] ?? 0) }}</dd></div>
                    <div class="col-span-2"><dt class="text-xs text-gray-400">Cash in drawer</dt><dd class="font-semibold text-gray-900">{{ $tk($t['cash'] ?? 0) }}</dd></div>
                </dl>

                <div class="mt-3 pt-3 border-t border-gray-100 flex items-center justify-between gap-2">
                    <p class="text-xs text-gray-500 truncate">
                        <i class="bx bx-group"></i>
                        {{ $s->users_count ? $s->users->pluck('name')->take(4)->implode(', ') . ($s->users_count > 4 ? ' +' . ($s->users_count - 4) : '') : 'No staff yet' }}
                    </p>
                    @can('shop.manage')
                        <button type="button" wire:click="openStaff({{ $s->id }})" class="shrink-0 text-xs font-medium text-indigo-600 hover:underline">Staff</button>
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
                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                    <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save</button>
                </div>
            </form>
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
