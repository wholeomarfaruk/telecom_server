@php
    $field = 'h-9 text-sm rounded-lg border border-gray-300 bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $tk = fn ($v) => '৳' . number_format((float) $v, 2);
    $signed = fn ($v) => ((float) $v < 0 ? '−' : '+') . '৳' . number_format(abs((float) $v), 2);
    $pinBox = fn ($model) => '<input wire:model="' . $model . '" type="password" inputmode="numeric" placeholder="' . ($hasPin ? 'Action PIN' : 'Set an action PIN on the POS first') . '" autocomplete="off" data-lpignore="true" data-1p-ignore class="' . $input . ' text-center tracking-widest">';
@endphp
<div x-data x-init="$store.pageName = { name: 'Cash drawer', slug: 'cash' }">

    @if (! $shop)
        {{-- Owner, all shops: every drawer side by side --}}
        <div class="mb-3 text-sm text-gray-500">Pick a shop at the top to count its drawer or add an expense.</div>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($overview as $o)
                <div wire:key="ov-{{ $o['shop']->id }}" class="bg-white rounded-xl border border-gray-200 p-4">
                    <div class="flex items-center justify-between">
                        <p class="font-semibold text-gray-800">{{ $o['shop']->name }}</p>
                        <span class="text-xs font-mono text-gray-400">{{ $o['shop']->code }}</span>
                    </div>
                    <p class="mt-2 text-2xl font-semibold {{ $o['balance'] < 0 ? 'text-red-600' : 'text-gray-900' }}">{{ $tk($o['balance']) }}</p>
                    <p class="text-xs text-gray-400">should be in the drawer</p>
                    <div class="mt-3 flex gap-4 text-sm">
                        <span class="text-emerald-600">In today {{ $tk($o['in']) }}</span>
                        <span class="text-red-500">Out {{ $tk(abs($o['out'])) }}</span>
                    </div>
                    <p class="mt-2 text-xs text-gray-400">
                        @if ($o['last'])
                            Last counted {{ local_time($o['last']->created_at)?->format('d M, h:i A') }}
                            @if (abs((float) $o['last']->difference) >= 0.01)
                                · <span class="{{ (float) $o['last']->difference < 0 ? 'text-red-500' : 'text-amber-600' }}">{{ (float) $o['last']->difference < 0 ? 'short' : 'over' }} {{ $tk(abs((float) $o['last']->difference)) }}</span>
                            @endif
                        @else
                            Never counted
                        @endif
                    </p>
                </div>
            @endforeach
        </div>
    @else
        <div class="grid gap-3 lg:grid-cols-3 mb-5">
            <div class="bg-white rounded-xl border border-gray-200 p-4 lg:col-span-1">
                <p class="text-xs text-gray-400">{{ $shop->name }} · should be in the drawer</p>
                <p class="mt-1 text-3xl font-semibold {{ $balance < 0 ? 'text-red-600' : 'text-gray-900' }}">{{ $tk($balance) }}</p>
                @can('cash.manage')
                    <div class="mt-4 grid grid-cols-2 gap-2">
                        <button type="button" wire:click="openCount" class="h-9 inline-flex items-center justify-center gap-1 rounded-lg text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700"><i class="bx bx-calculator"></i> Count drawer</button>
                        <button type="button" wire:click="openEntry('expense')" class="h-9 inline-flex items-center justify-center gap-1 rounded-lg text-sm font-medium text-red-600 bg-red-50 hover:bg-red-100"><i class="bx bx-receipt"></i> Expense</button>
                        @if ($canOwner)
                            <button type="button" wire:click="openEntry('owner_out')" class="h-9 inline-flex items-center justify-center gap-1 rounded-lg text-sm font-medium text-gray-700 bg-gray-100 hover:bg-gray-200">Owner took</button>
                            <button type="button" wire:click="openEntry('owner_in')" class="h-9 inline-flex items-center justify-center gap-1 rounded-lg text-sm font-medium text-gray-700 bg-gray-100 hover:bg-gray-200">Owner put in</button>
                            @if ($otherShops->isNotEmpty())
                                <button type="button" wire:click="openTransfer" class="h-9 inline-flex items-center justify-center gap-1 rounded-lg text-sm font-medium text-gray-700 bg-gray-100 hover:bg-gray-200"><i class="bx bx-transfer"></i> To other shop</button>
                            @endif
                        @endif
                        <button type="button" wire:click="openEntry('opening')" class="h-9 inline-flex items-center justify-center gap-1 rounded-lg text-sm font-medium text-gray-700 bg-gray-100 hover:bg-gray-200">More…</button>
                    </div>
                @endcan
            </div>

            <div class="bg-white rounded-xl border border-gray-200 p-4 lg:col-span-2">
                <div class="flex items-center justify-between">
                    <p class="text-sm font-semibold text-gray-800">Since the last count</p>
                    <p class="text-xs text-gray-400">{{ $since['from'] ? 'from ' . local_time($since['from'])?->format('d M, h:i A') : 'from the start' }}</p>
                </div>
                <dl class="mt-3 grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                    <div><dt class="text-xs text-gray-400">Opening</dt><dd class="font-semibold text-gray-800">{{ $tk($since['opening']) }}</dd></div>
                    <div><dt class="text-xs text-gray-400">Came in</dt><dd class="font-semibold text-emerald-600">{{ $tk($since['in']) }}</dd></div>
                    <div><dt class="text-xs text-gray-400">Went out</dt><dd class="font-semibold text-red-500">{{ $tk(abs($since['out'])) }}</dd></div>
                    <div><dt class="text-xs text-gray-400">Should be</dt><dd class="font-semibold text-gray-900">{{ $tk($since['expected']) }}</dd></div>
                </dl>
                @if ($since['types'])
                    <div class="mt-3 flex flex-wrap gap-2">
                        @foreach ($since['types'] as $t => $v)
                            <button type="button" wire:click="$set('type', '{{ $t }}')" class="px-2 py-1 rounded-md text-xs {{ $v < 0 ? 'bg-red-50 text-red-600' : 'bg-emerald-50 text-emerald-700' }}">
                                {{ \App\Models\CashEntry::TYPES[$t] ?? $t }} {{ $signed($v) }}
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>

        <div class="grid gap-5 lg:grid-cols-3">
            <div class="lg:col-span-2 bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
                <div class="flex flex-wrap items-center gap-2 px-4 py-3 border-b border-gray-100">
                    <select wire:model.live="type" class="{{ $field }}">
                        <option value="">Every kind</option>
                        @foreach (\App\Models\CashEntry::TYPES as $v => $l) <option value="{{ $v }}">{{ $l }}</option> @endforeach
                    </select>
                    <input wire:model.live="date" type="date" class="{{ $field }}">
                    @if ($type !== '' || $date !== '')
                        <button type="button" wire:click="$set('type', ''); $set('date', '')" class="text-xs text-gray-500 hover:text-gray-700">Clear</button>
                    @endif
                </div>
                <div class="divide-y divide-gray-100">
                    @forelse ($rows as $e)
                        <div wire:key="ce-{{ $e->id }}" class="flex items-center gap-3 px-4 py-2.5 text-sm">
                            <div class="min-w-0 flex-1">
                                <p class="text-gray-800">
                                    {{ $e->typeLabel() }}
                                    @if ($e->profile)
                                        · <a href="{{ route('admin.customers.show', $e->profile) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $e->profile->display_name }}</a>
                                    @endif
                                </p>
                                <p class="text-xs text-gray-400 truncate">
                                    {{ local_time($e->created_at)?->format('d M, h:i A') }}
                                    @if ($e->user) · {{ $e->user->name }} @endif
                                    @if ($e->note) · {{ $e->note }} @endif
                                </p>
                            </div>
                            <span class="font-semibold whitespace-nowrap {{ (float) $e->amount < 0 ? 'text-red-500' : 'text-emerald-600' }}">{{ $signed($e->amount) }}</span>
                        </div>
                    @empty
                        <p class="px-5 py-16 text-center text-sm text-gray-400">No cash moved{{ $type !== '' || $date !== '' ? ' for this filter' : ' yet' }}.</p>
                    @endforelse
                </div>
                @if ($rows->hasPages())
                    <div class="px-4 py-3 border-t border-gray-100">{{ $rows->links() }}</div>
                @endif
            </div>

            <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden self-start">
                <p class="px-4 py-3 border-b border-gray-100 text-sm font-semibold text-gray-800">Counts</p>
                <div class="divide-y divide-gray-100">
                    @forelse ($closings as $c)
                        @php $d = (float) $c->difference; @endphp
                        <div wire:key="cc-{{ $c->id }}" class="px-4 py-2.5 text-sm">
                            <div class="flex items-center justify-between">
                                <span class="text-gray-700">{{ local_time($c->created_at)?->format('d M, h:i A') }}</span>
                                <span class="font-semibold text-gray-900">{{ $tk($c->counted) }}</span>
                            </div>
                            <p class="text-xs text-gray-400">
                                {{ $c->user?->name }} · should be {{ $tk($c->expected) }}
                                @if (abs($d) >= 0.01)
                                    · <span class="{{ $d < 0 ? 'text-red-500' : 'text-amber-600' }}">{{ $d < 0 ? 'short' : 'over' }} {{ $tk(abs($d)) }}</span>
                                @else
                                    · <span class="text-emerald-600">matched</span>
                                @endif
                            </p>
                            @if ($c->note) <p class="text-xs text-gray-500">{{ $c->note }}</p> @endif
                        </div>
                    @empty
                        <p class="px-4 py-8 text-center text-sm text-gray-400">Not counted yet.</p>
                    @endforelse
                </div>
            </div>
        </div>

        {{-- ── Entry by hand ── --}}
        <div x-cloak x-data="{ open: @entangle('entryModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
            <div @click.outside="open = false" class="w-full max-w-sm bg-white rounded-2xl shadow-xl">
                <div class="px-6 pt-5 pb-2">
                    <h2 class="text-base font-semibold text-gray-900">Cash entry · {{ $shop->name }}</h2>
                </div>
                <form wire:submit.prevent="saveEntry" class="px-6 pb-5 space-y-3">
                    <select wire:model.live="entryType" class="{{ $input }}">
                        @foreach ($manualTypes as $t) <option value="{{ $t }}">{{ \App\Models\CashEntry::TYPES[$t] }}</option> @endforeach
                    </select>
                    <input wire:model="entryAmount" type="text" inputmode="decimal" placeholder="{{ $entryType === 'adjust' ? '+ more cash / − less cash' : 'Amount' }}" autocomplete="off" class="{{ $input }} text-center text-xl font-semibold">
                    <input wire:model="entryNote" type="text" placeholder="{{ in_array($entryType, ['expense', 'adjust'], true) ? 'What for (needed)' : 'Note (optional)' }}" autocomplete="off" class="{{ $input }}">
                    <div>
                        {!! $pinBox('entryPin') !!}
                        @error('entryPin') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex justify-end gap-2 pt-1">
                        <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                        <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- ── Transfer ── --}}
        <div x-cloak x-data="{ open: @entangle('transferModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
            <div @click.outside="open = false" class="w-full max-w-sm bg-white rounded-2xl shadow-xl">
                <div class="px-6 pt-5 pb-2">
                    <h2 class="text-base font-semibold text-gray-900">Cash to another shop</h2>
                    <p class="text-xs text-gray-500">Goes out of {{ $shop->name }}'s drawer, into theirs.</p>
                </div>
                <form wire:submit.prevent="saveTransfer" class="px-6 pb-5 space-y-3">
                    <select wire:model="transferTo" class="{{ $input }}">
                        <option value="">To which shop?</option>
                        @foreach ($otherShops as $s) <option value="{{ $s->id }}">{{ $s->name }}</option> @endforeach
                    </select>
                    <input wire:model="transferAmount" type="text" inputmode="decimal" placeholder="Amount" autocomplete="off" class="{{ $input }} text-center text-xl font-semibold">
                    <input wire:model="transferNote" type="text" placeholder="Note (who carried it…)" autocomplete="off" class="{{ $input }}">
                    <div>
                        {!! $pinBox('transferPin') !!}
                        @error('transferPin') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex justify-end gap-2 pt-1">
                        <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                        <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Send cash</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- ── Count the drawer ── --}}
        <div x-cloak x-data="{ open: @entangle('countModal') }" x-show="open" x-transition class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
            <div @click.outside="open = false" class="w-full max-w-md bg-white rounded-2xl shadow-xl max-h-[95vh] overflow-y-auto">
                <div class="px-6 pt-5 pb-2">
                    <h2 class="text-base font-semibold text-gray-900">Count the drawer · {{ $shop->name }}</h2>
                    <p class="text-xs text-gray-500">Should be <span class="font-semibold text-gray-800">{{ $tk($since['expected']) }}</span>. Count each note, or type the total.</p>
                </div>
                <form wire:submit.prevent="saveCount" class="px-6 pb-5 space-y-3">
                    <div class="grid grid-cols-2 gap-x-4 gap-y-2">
                        @foreach (\App\Livewire\Admin\Shops\CashDrawer::NOTES as $n)
                            <label class="flex items-center gap-2 text-sm">
                                <span class="w-14 text-right font-medium text-gray-600">৳{{ $n }} ×</span>
                                <input wire:model.live.debounce.300ms="notes.{{ $n }}" type="text" inputmode="numeric" autocomplete="off" class="w-full h-8 rounded-md border border-gray-300 px-2 text-sm text-center">
                            </label>
                        @endforeach
                    </div>
                    <input wire:model.live.debounce.300ms="countTotal" type="text" inputmode="decimal" placeholder="{{ $countSum !== null ? '৳' . number_format($countSum, 2) . ' (from notes)' : 'Or type the total' }}" autocomplete="off" class="{{ $input }} text-center text-xl font-semibold">
                    @if ($countSum !== null)
                        @php $diff = round($countSum - $since['expected'], 2); @endphp
                        <p class="text-center text-sm {{ abs($diff) < 0.01 ? 'text-emerald-600' : ($diff < 0 ? 'text-red-500' : 'text-amber-600') }}">
                            {{ abs($diff) < 0.01 ? 'Matches' : ($diff < 0 ? 'Short ' : 'Over ') . $tk(abs($diff)) }}
                        </p>
                    @endif
                    <input wire:model="countNote" type="text" placeholder="Note (needed when short / over)" autocomplete="off" class="{{ $input }}">
                    <div>
                        {!! $pinBox('countPin') !!}
                        @error('countPin') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex justify-end gap-2 pt-1">
                        <button type="button" @click="open = false" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg">Cancel</button>
                        <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Save count</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
