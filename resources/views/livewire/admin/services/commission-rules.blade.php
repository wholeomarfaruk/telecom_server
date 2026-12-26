@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $box = 'rounded border-gray-300 text-indigo-600';
    $primary = 'px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700';
    $cancel = 'px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg';
    $small = 'h-7 px-2.5 rounded-md text-xs font-medium text-gray-700 bg-white border border-gray-300 hover:bg-gray-50';
    $tk = fn ($v) => ((float) $v < 0 ? '−' : '') . '৳' . number_format(abs((float) $v), 2);
@endphp
<div>
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
        <p class="text-sm text-gray-500">Give one rule to as many shops and services as you like, on the <a href="{{ route('admin.shops.commission') }}" wire:navigate class="text-indigo-600 hover:underline">Commission</a> page.</p>
        @can('shop.manage')
            <button type="button" wire:click="openRule" class="h-9 px-4 rounded-lg text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700"><i class="bx bx-plus"></i> New commission rule</button>
        @endcan
    </div>

    {{-- ── Saved rules ── --}}
        <div class="bg-white rounded-2xl border border-gray-200 divide-y divide-gray-100">
            @forelse ($rules as $r)
                <div wire:key="cr-{{ $r->id }}" class="flex flex-wrap items-center justify-between gap-3 p-4">
                    <div class="min-w-0">
                        <p class="font-semibold text-gray-800">{{ $r->name }} @if ($r->running) <span class="ml-1 px-1.5 rounded bg-emerald-50 text-[11px] text-emerald-700">In use: {{ $r->running }}</span> @endif</p>
                        <p class="text-sm text-gray-600">{{ $r->describe() }}</p>
                    </div>
                    @can('shop.manage')
                        <div class="flex flex-wrap gap-1.5">
                            <a href="{{ route('admin.shops.commission', ['tab' => 'given', 'give' => $r->id]) }}" class="h-7 inline-flex items-center px-2.5 rounded-md text-xs font-medium text-white bg-indigo-600 hover:bg-indigo-700">Give to shops</a>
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
                        @foreach (\App\Livewire\Admin\Services\CommissionRules::EXAMPLES as $key => $ex)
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
    @endcan
</div>
