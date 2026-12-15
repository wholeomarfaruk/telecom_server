<div x-data x-init="$store.pageName = { name: 'Service display', slug: 'service-display' }">

    <div class="grid grid-cols-2 sm:grid-cols-3 gap-3 mb-5">
        <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
            <p class="text-xs text-gray-400">Service items</p>
            <p class="text-xl font-semibold mt-0.5 text-gray-800">{{ $tiles->count() }}</p>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
            <p class="text-xs text-gray-400">On POS</p>
            <p class="text-xl font-semibold mt-0.5 text-indigo-600">{{ $counts['pos'] }}</p>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
            <p class="text-xs text-gray-400">On customer panel</p>
            <p class="text-xl font-semibold mt-0.5 text-emerald-600">{{ $counts['customer'] }}</p>
        </div>
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-100">
            <p class="text-sm font-medium text-gray-700">Where each service shows</p>
            <p class="text-xs text-gray-400 mt-0.5">Turn a tile off for POS or the customer panel — it is hidden there and can't be requested from there. Arrows set the order on both.</p>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/40 text-xs font-semibold text-gray-500 uppercase tracking-wide">
                        <th class="px-5 py-3 text-left w-20">Order</th>
                        <th class="px-5 py-3 text-left">Service</th>
                        @foreach (['pos' => 'POS', 'customer' => 'Customer panel'] as $place => $label)
                            <th class="px-5 py-3 text-center">
                                <span class="block">{{ $label }}</span>
                                @can('service.manage')
                                    <span class="flex justify-center gap-2 mt-1 normal-case font-normal tracking-normal">
                                        <button type="button" wire:click="setAll('{{ $place }}', true)" class="text-indigo-600 hover:underline">all on</button>
                                        <button type="button" wire:click="setAll('{{ $place }}', false)" class="text-gray-400 hover:underline">all off</button>
                                    </span>
                                @endcan
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($tiles as $i => $tile)
                        <tr wire:key="tile-{{ $tile->id }}" class="hover:bg-gray-50/50">
                            <td class="px-5 py-3">
                                <div class="flex items-center gap-1">
                                    <span class="w-5 text-xs text-gray-400">{{ $i + 1 }}</span>
                                    @can('service.manage')
                                        <button type="button" wire:click="move({{ $tile->id }}, -1)" @disabled($loop->first) title="Up"
                                            class="w-7 h-7 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-700 disabled:opacity-30"><i class="bx bx-chevron-up text-lg"></i></button>
                                        <button type="button" wire:click="move({{ $tile->id }}, 1)" @disabled($loop->last) title="Down"
                                            class="w-7 h-7 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-700 disabled:opacity-30"><i class="bx bx-chevron-down text-lg"></i></button>
                                    @endcan
                                </div>
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex items-center gap-3">
                                    @if ($tile->logoUrl())
                                        <img src="{{ $tile->logoUrl() }}" alt="" class="w-9 h-9 rounded-lg object-contain bg-white border border-gray-100 shrink-0">
                                    @else
                                        <span class="w-9 h-9 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center text-sm font-semibold shrink-0">{{ mb_substr($tile->product->name, 0, 1) }}</span>
                                    @endif
                                    <span>
                                        <span class="block text-sm font-semibold text-gray-800">{{ $tile->product->name }}</span>
                                        <span class="block text-xs text-gray-400">{{ $tile->service->name }} · {{ $tile->name }} <span class="font-mono">{{ $tile->code }}</span></span>
                                    </span>
                                </div>
                            </td>
                            @foreach (['pos', 'customer'] as $place)
                                @php $on = $tile->shownIn($place); @endphp
                                <td class="px-5 py-3 text-center">
                                    @can('service.manage')
                                        <button wire:click="toggle({{ $tile->id }}, '{{ $place }}')" type="button" title="{{ $on ? 'Shown — click to hide' : 'Hidden — click to show' }}"
                                            class="relative inline-flex h-5 w-9 items-center rounded-full transition-colors {{ $on ? ($place === 'pos' ? 'bg-indigo-500' : 'bg-emerald-500') : 'bg-gray-300' }}">
                                            <span class="inline-block h-3.5 w-3.5 transform rounded-full bg-white shadow transition-transform {{ $on ? 'translate-x-4.5' : 'translate-x-0.5' }}"></span>
                                        </button>
                                    @else
                                        <span class="text-xs {{ $on ? 'text-emerald-600' : 'text-gray-400' }}">{{ $on ? 'Shown' : 'Hidden' }}</span>
                                    @endcan
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-5 py-16 text-center">
                                <i class="bx bx-grid-alt text-4xl text-gray-300"></i>
                                <p class="text-sm font-semibold text-gray-700 mt-2">No service items</p>
                                <p class="text-xs text-gray-400 mt-0.5">Link a wallet action to a service (Wallets → actions → "Does which service?").</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($off->isNotEmpty())
        <div class="mt-5 bg-white rounded-2xl border border-gray-200 px-5 py-4">
            <p class="text-sm font-medium text-gray-700">Not showing anywhere ({{ $off->count() }})</p>
            <p class="text-xs text-gray-400 mb-2">Linked, but something is turned off.</p>
            <ul class="space-y-1 text-sm">
                @foreach ($off as $a)
                    <li class="text-gray-600">
                        {{ $a->product?->name }} <span class="text-xs text-gray-400">· {{ $a->service?->name }} · {{ $a->name }}</span>
                        <span class="text-xs text-amber-600">—
                            {{ collect([! $a->is_active ? 'action off' : null, $a->service && ! $a->service->is_active ? 'wallet off' : null, $a->product && ! $a->product->is_active ? 'service off' : null])->filter()->implode(', ') }}
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
