{{-- Send / done / settle / edit: pick the customer from a searchable select, or add a new one with "+".
     $hint: line under it. --}}
<div>
    <div class="flex items-center justify-between mb-1.5">
        <label class="text-xs font-medium text-gray-600">Customer</label>
        @can('profile.create')
            <button type="button" wire:click="$toggle('customerAdding')" title="Add a new customer"
                class="w-6 h-6 inline-flex items-center justify-center rounded-full {{ $customerAdding ? 'bg-indigo-600 text-white' : 'bg-indigo-50 text-indigo-600 hover:bg-indigo-100' }}">
                <i class="bx {{ $customerAdding ? 'bx-minus' : 'bx-plus' }}"></i>
            </button>
        @endcan
    </div>

    @if ($customerAdding)
        <div class="rounded-xl border border-indigo-200 bg-indigo-50/40 p-3 space-y-2">
            <input wire:model="newCustomerName" type="text" placeholder="Customer name" autocomplete="off" data-lpignore="true" data-1p-ignore
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            @error('newCustomerName') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
            <input wire:model="newCustomerPhone" type="tel" inputmode="numeric" placeholder="01XXXXXXXXX" autocomplete="off" data-lpignore="true" data-1p-ignore
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm font-mono focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            @error('newCustomerPhone') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
            <div class="flex justify-end gap-2">
                <button type="button" wire:click="$set('customerAdding', false)" class="px-3 py-1.5 text-xs font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                <button type="button" wire:click="saveCustomer" class="px-3 py-1.5 text-xs font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700"><i class="bx bx-user-plus"></i> Add & select</button>
            </div>
        </div>
    @else
        {{-- Searchable select --}}
        <div class="relative" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.stop="open = false">
            <button type="button" @click="open = !open; if (open) $nextTick(() => $refs.q?.focus())"
                class="w-full flex items-center gap-2 rounded-lg border bg-white px-3 py-2 text-left text-sm focus:outline-none focus:ring-1 focus:ring-indigo-500"
                :class="open ? 'border-indigo-500 ring-1 ring-indigo-500' : 'border-gray-300'">
                @if ($actCustomer)
                    <span class="w-6 h-6 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center text-xs font-semibold shrink-0">{{ mb_strtoupper(mb_substr($actCustomer->display_name, 0, 1)) }}</span>
                    <span class="min-w-0 flex-1 truncate">
                        <span class="text-gray-800">{{ $actCustomer->display_name }}</span>
                        <span class="text-xs text-gray-400 font-mono ml-1">{{ $actCustomer->phone }}</span>
                    </span>
                    @if (abs($actCustomerBalance ?? 0) >= 0.01)
                        <span class="shrink-0 text-[11px] font-semibold px-1.5 py-0.5 rounded {{ $actCustomerBalance > 0 ? 'bg-amber-100 text-amber-700' : 'bg-emerald-100 text-emerald-700' }}"
                            title="{{ $actCustomerBalance > 0 ? 'They owe us' : 'We owe them (advance)' }}">
                            {{ $actCustomerBalance > 0 ? 'Baki' : 'Advance' }} ৳{{ number_format(abs($actCustomerBalance), 2) }}
                        </span>
                    @endif
                    <span wire:click.stop="clearCustomer" @click.stop title="Clear" class="w-5 h-5 inline-flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-600"><i class="bx bx-x"></i></span>
                @else
                    <span class="flex-1 text-gray-400">Select customer…</span>
                @endif
                <i class="bx bx-chevron-down text-gray-400 transition" :class="open && 'rotate-180'"></i>
            </button>

            <div x-show="open" x-transition.opacity x-cloak class="absolute z-20 mt-1 w-full rounded-xl border border-gray-200 bg-white shadow-lg">
                <div class="relative p-2 border-b border-gray-100">
                    <i class="bx bx-search absolute left-5 top-1/2 -translate-y-1/2 text-gray-400"></i>
                    <input x-ref="q" wire:model.live.debounce.250ms="customerSearch" type="search" name="pos_customer_lookup" placeholder="Name or any number (mother's SIM, bKash, meter…)"
                        autocomplete="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore data-form-type="other"
                        class="w-full rounded-lg border border-gray-300 pl-8 pr-3 py-1.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                </div>
                <div class="max-h-48 overflow-y-auto divide-y divide-gray-100">
                    @forelse ($customerResults as $c)
                        <button type="button" wire:key="cust-{{ $c->id }}" wire:click="pickCustomer({{ $c->id }})" @click="open = false"
                            class="w-full text-left px-3 py-2 hover:bg-indigo-50 {{ $actProfileId === $c->id ? 'bg-indigo-50' : '' }}">
                            <span class="block text-sm text-gray-800">{{ $c->display_name }}</span>
                            <span class="block text-xs text-gray-400 font-mono">{{ $c->phone }}</span>
                        </button>
                    @empty
                        <div class="px-3 py-2 text-xs text-gray-400">
                            No customer found.
                            @can('profile.create')
                                <button type="button" wire:click="$set('customerAdding', true)" class="text-indigo-600 font-medium">Add one</button>
                            @endcan
                        </div>
                    @endforelse
                </div>
            </div>
        </div>
        <p class="text-xs text-gray-400 mt-1">{{ $hint ?? 'Optional — who brought this cash out.' }}</p>
    @endif
</div>
