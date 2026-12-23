@php
    $field = 'h-9 text-sm rounded-lg border border-gray-300 bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $tk = fn ($v) => '৳' . number_format((float) $v, 2);
@endphp
<div x-data x-init="$store.pageName = { name: 'Customers', slug: 'customers' }">

    <div class="grid grid-cols-3 gap-2 sm:gap-3 mb-5">
        <button type="button" wire:click="$set('show', '')" class="min-w-0 text-left bg-white rounded-xl border px-3 sm:px-4 py-3 {{ $show === '' ? 'border-indigo-400 ring-1 ring-indigo-400' : 'border-gray-200' }}">
            <p class="text-xs text-gray-400">Customers</p>
            <p class="text-[15px] sm:text-lg font-semibold text-gray-800">{{ number_format($count) }}</p>
        </button>
        <button type="button" wire:click="$set('show', 'owes')" class="min-w-0 text-left bg-white rounded-xl border px-3 sm:px-4 py-3 {{ $show === 'owes' ? 'border-amber-400 ring-1 ring-amber-400' : 'border-gray-200' }}">
            <p class="text-xs text-gray-400">They owe us (baki)</p>
            <p class="text-[15px] sm:text-lg font-semibold text-amber-600">{{ $tk($owes) }}</p>
        </button>
        <button type="button" wire:click="$set('show', 'advance')" class="min-w-0 text-left bg-white rounded-xl border px-3 sm:px-4 py-3 {{ $show === 'advance' ? 'border-emerald-400 ring-1 ring-emerald-400' : 'border-gray-200' }}">
            <p class="text-xs text-gray-400">We owe them (advance)</p>
            <p class="text-[15px] sm:text-lg font-semibold text-emerald-600">{{ $tk($advance) }}</p>
        </button>
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="flex flex-wrap items-center gap-2 px-4 py-3 border-b border-gray-100">
            <div class="relative w-full sm:flex-1">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input wire:model.live.debounce.300ms="search" type="search" placeholder="Name, nickname (1st meter, Rasel) or any number — own SIM, mother's number, bKash, meter…"
                    autocomplete="off" data-lpignore="true" data-1p-ignore class="{{ $field }} w-full pl-9 pr-3">
            </div>
            @php $newFaces = \App\Models\CustomerFace::where('status', 'pending')->count(); @endphp
            <a href="{{ route('admin.customers.faces') }}" wire:navigate class="h-9 inline-flex items-center gap-1.5 px-3 rounded-lg text-sm font-medium border {{ $newFaces ? 'border-amber-300 bg-amber-50 text-amber-800' : 'border-gray-200 bg-white text-gray-600' }} hover:bg-gray-50">
                <i class="bx bx-face"></i> Faces @if ($newFaces) <span class="px-1.5 rounded-full text-xs bg-amber-500 text-white">{{ $newFaces }} new</span> @endif
            </a>
            @can('profile.create')
                <button type="button" wire:click="openAdd" class="h-9 inline-flex items-center gap-1.5 px-4 rounded-lg text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700">
                    <i class="bx bx-user-plus"></i> Add customer
                </button>
            @endcan
        </div>

        <div class="divide-y divide-gray-100">
            @forelse ($rows as $c)
                @php $bal = round((float) $c->balance, 2); @endphp
                <a href="{{ route('admin.customers.show', $c) }}" wire:navigate wire:key="c-{{ $c->id }}" class="flex items-center gap-3 px-4 py-3 hover:bg-gray-50">
                    <span class="w-9 h-9 rounded-full bg-indigo-50 text-indigo-600 flex items-center justify-center text-sm font-semibold shrink-0">{{ mb_strtoupper(mb_substr($c->display_name, 0, 1)) }}</span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-medium text-gray-800 truncate">{{ $c->display_name }}</span>
                        <span class="block text-xs text-gray-400 truncate">
                            <span class="font-mono">{{ $c->phone ?: '—' }}</span>
                            · {{ $c->customer_accounts_count }} {{ \Illuminate\Support\Str::plural('number', $c->customer_accounts_count) }}
                            @if ($c->last_tx_at) · last {{ local_time(\Illuminate\Support\Carbon::parse($c->last_tx_at))?->diffForHumans() }} @endif
                        </span>
                    </span>
                    @if (abs($bal) >= 0.01)
                        <span class="shrink-0 text-right">
                            <span class="block text-sm font-semibold {{ $bal > 0 ? 'text-amber-600' : 'text-emerald-600' }}">{{ $tk(abs($bal)) }}</span>
                            <span class="block text-[11px] text-gray-400">{{ $bal > 0 ? 'baki' : 'advance' }}</span>
                        </span>
                    @endif
                    <i class="bx bx-chevron-right text-gray-300"></i>
                </a>
            @empty
                <p class="px-4 py-10 text-center text-sm text-gray-400">No customer found.</p>
            @endforelse
        </div>
        @if ($rows->hasPages())
            <div class="px-4 py-3 border-t border-gray-100">{{ $rows->links() }}</div>
        @endif
    </div>

    {{-- Add customer --}}
    <div x-cloak x-data="{ open: @entangle('addModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div @click.outside="open = false" class="w-full max-w-sm bg-white rounded-2xl shadow-xl">
            <div class="px-6 pt-5 pb-2">
                <h2 class="text-base font-semibold text-gray-900">Add customer</h2>
                <p class="text-xs text-gray-500">Their own number — SMS always go here. Add their family's numbers, wallets and meters after.</p>
            </div>
            <form wire:submit.prevent="saveAdd" class="px-6 pb-5 space-y-3">
                <div>
                    <input wire:model="name" type="text" placeholder="Name" autocomplete="off" data-lpignore="true" data-1p-ignore class="{{ $input }}">
                    @error('name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <input wire:model="phone" type="tel" inputmode="numeric" placeholder="Primary number 01XXXXXXXXX" autocomplete="off" data-lpignore="true" data-1p-ignore class="{{ $input }} font-mono">
                    @error('phone') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                    <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Add</button>
                </div>
            </form>
        </div>
    </div>
</div>
