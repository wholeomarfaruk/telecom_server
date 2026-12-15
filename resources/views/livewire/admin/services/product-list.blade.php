@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
@endphp
<div x-data x-init="$store.pageName = { name: 'Services', slug: 'services' }">

    @can('service.manage')
        <div class="flex flex-wrap items-center justify-end gap-4 mb-6">
            <button wire:click="open" type="button"
                class="inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-xl hover:bg-indigo-700 transition shadow-sm">
                <i class="bx bx-plus"></i> Add service
            </button>
        </div>
    @endcan

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-100">
            <p class="text-sm font-medium text-gray-700">{{ $products->count() }} {{ Str::plural('service', $products->count()) }}</p>
            <p class="text-xs text-gray-400 mt-0.5">What customers buy. A service has no balance — it's done through a wallet (bKash, Rocket …). Link them on the Wallets page (wallet → actions).</p>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/40">
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Service</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Done through</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Amount</th>
                        <th class="px-5 py-3 text-center text-xs font-semibold text-gray-500 uppercase tracking-wide">Active</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wide"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($products as $product)
                        <tr wire:key="product-{{ $product->id }}" class="hover:bg-gray-50/50 transition align-top">
                            <td class="px-5 py-3">
                                <div class="flex items-center gap-3">
                                    @if ($product->logoUrl())
                                        <img src="{{ $product->logoUrl() }}" alt="" class="w-9 h-9 rounded-lg object-contain bg-white border border-gray-100 shrink-0">
                                    @else
                                        <span class="w-9 h-9 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center text-sm font-semibold shrink-0">{{ mb_strtoupper(mb_substr($product->name, 0, 1)) }}</span>
                                    @endif
                                    <span>
                                        <span class="block text-sm font-medium text-gray-800">{{ $product->name }}</span>
                                        <span class="block text-xs text-gray-400">{{ $product->categoryLabel() }} · <span class="font-mono">{{ $product->code }}</span></span>
                                    </span>
                                </div>
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex flex-wrap gap-1">
                                    @forelse ($product->actions as $action)
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium {{ $action->is_active && $action->service?->is_active ? 'bg-indigo-50 text-indigo-600' : 'bg-gray-100 text-gray-400 line-through' }}"
                                            title="{{ $action->name }}{{ $action->operators ? ' · ' . strtoupper(implode(', ', $action->operators)) . ' only' : '' }}">
                                            @if ($action->service?->logoUrl())
                                                <img src="{{ $action->service->logoUrl() }}" alt="" class="w-4 h-4 rounded object-contain">
                                            @endif
                                            {{ $action->service?->name }}
                                            @if ($action->operators) <span class="text-indigo-400">({{ strtoupper(implode(', ', $action->operators)) }})</span> @endif
                                        </span>
                                    @empty
                                        @if ($product->smsRules->isEmpty())
                                            <span class="text-xs text-amber-600">No wallet linked yet</span>
                                        @endif
                                    @endforelse
                                    @foreach ($product->smsRules as $rule)
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium {{ $rule->is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-400 line-through' }}"
                                            title="Caught from SMS: {{ $rule->name }}">
                                            <i class="bx bx-message-square-detail"></i>
                                            {{ $rule->wallets->pluck('name')->implode(', ') }} <span class="font-mono">{{ $rule->code }}</span>
                                        </span>
                                    @endforeach
                                </div>
                            </td>
                            <td class="px-5 py-3 text-sm text-gray-600 whitespace-nowrap">
                                @if ($product->min_amount !== null || $product->max_amount !== null)
                                    ৳{{ $product->min_amount !== null ? number_format((float) $product->min_amount) : '0' }} – {{ $product->max_amount !== null ? '৳' . number_format((float) $product->max_amount) : 'any' }}
                                @else
                                    <span class="text-gray-400">any</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-center">
                                @can('service.manage')
                                    <button wire:click="toggle({{ $product->id }})" type="button"
                                        class="relative inline-flex h-5 w-9 items-center rounded-full transition-colors {{ $product->is_active ? 'bg-indigo-500' : 'bg-gray-300' }}">
                                        <span class="inline-block h-3.5 w-3.5 transform rounded-full bg-white shadow transition-transform {{ $product->is_active ? 'translate-x-4.5' : 'translate-x-0.5' }}"></span>
                                    </button>
                                @else
                                    <span class="text-xs {{ $product->is_active ? 'text-emerald-600' : 'text-gray-400' }}">{{ $product->is_active ? 'Yes' : 'No' }}</span>
                                @endcan
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex items-center justify-end gap-1">
                                    <button wire:click="openCheck({{ $product->id }})" type="button" title="Who can do it now?"
                                        class="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium text-indigo-600 bg-indigo-50 rounded-lg hover:bg-indigo-100 transition">
                                        <i class="bx bx-search-alt"></i> Who can do it?
                                    </button>
                                    @can('service.manage')
                                        <button wire:click="open({{ $product->id }})" type="button" title="Edit"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                            <i class="bx bx-edit text-lg"></i>
                                        </button>
                                        <button type="button" title="Delete"
                                            @click="Swal.fire({ title: 'Delete {{ addslashes($product->name) }}?', text: 'Wallet actions linked to it stay, just unlinked.', icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Delete' })
                                                .then(r => { if (r.isConfirmed) $wire.delete({{ $product->id }}) })"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                            <i class="bx bx-trash text-lg"></i>
                                        </button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-5 py-16 text-center">
                                <i class="bx bx-store text-4xl text-gray-300"></i>
                                <p class="text-sm font-semibold text-gray-700 mt-2">No services</p>
                                <p class="text-xs text-gray-400 mt-0.5">Add mobile recharge, DPDC meter, send money …</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Add / edit --}}
    <div x-cloak x-data="{ open: @entangle('modal') }" x-show="open" x-transition
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-md max-h-[90vh] bg-white rounded-2xl shadow-2xl overflow-y-auto">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                <h2 class="text-base font-semibold text-gray-900">{{ $productId ? 'Edit service' : 'Add service' }}</h2>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 transition">
                    <i class="bx bx-x text-xl"></i>
                </button>
            </div>
            {{-- Code follows the name in the browser (no request) until it's typed by hand; an existing code is never changed. --}}
            <form wire:submit.prevent="save" class="px-6 py-5 space-y-4"
                x-data="{
                    codeTouched: false,
                    slug: v => v.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 50),
                }"
                x-init="$watch('open', v => { if (v) codeTouched = false })">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Name <span class="text-red-500">*</span></label>
                        <input wire:model="name" type="text" placeholder="DPDC prepaid meter" class="{{ $input }}"
                            @input="if (!codeTouched && !$wire.productId) $wire.code = slug($event.target.value)">
                        @error('name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Code <span class="text-red-500">*</span></label>
                        <input wire:model="code" type="text" placeholder="dpdc_prepaid" class="{{ $input }} font-mono"
                            @input="codeTouched = $event.target.value !== ''"
                            @blur="$wire.code = slug($event.target.value)">
                        @error('code') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Type <span class="text-red-500">*</span></label>
                    <select wire:model="category" class="{{ $input }}">
                        @foreach ($categories as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Min amount</label>
                        <input wire:model="minAmount" type="number" step="0.01" min="0" placeholder="—" class="{{ $input }}">
                        @error('minAmount') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Max amount</label>
                        <input wire:model="maxAmount" type="number" step="0.01" min="0" placeholder="—" class="{{ $input }}">
                        @error('maxAmount') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Suggested amounts / offers <span class="text-gray-400 font-normal">(one per line)</span></label>
                    <textarea wire:model="quickAmounts" rows="3" spellcheck="false" placeholder="500&#10;1000&#10;49 | 1GB · 7 দিন" class="{{ $input }} font-mono text-xs"></textarea>
                    <p class="text-xs text-gray-400 mt-1">Amount, or <code>amount | offer text</code>. Shown as one row of chips under the amount. Blank = 50 · 100 · 500 · 1000.</p>
                    @error('quickAmounts') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Customer pays <span class="text-gray-400 font-normal">(service charge, one rule per line)</span></label>
                    <textarea wire:model="chargeRules" rows="3" spellcheck="false" placeholder="499 | 10&#10;* | 0&#10;round 5" class="{{ $input }} font-mono text-xs"></textarea>
                    <p class="text-xs text-gray-400 mt-1">
                        <code>up-to-amount | charge</code> — <code>499 | 10</code> = up to ৳499 take ৳10 more; <code>* | 1%</code> = anything else +1%.
                        <code>round 5</code> = round the bill up (199 → 200). Suggested when sending; staff can change it. Blank = no charge.
                        <br>Money-in services (Send Money Received, Cash Out Received): what we <b>keep</b> — <code>* | 1.5%</code> = 1000 in, give ৳985.
                    </p>
                    @error('chargeRules') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="rounded-xl border border-gray-200 p-3 space-y-3">
                    <p class="text-xs font-semibold text-gray-700">Number it takes</p>
                    <div class="grid grid-cols-3 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Digits</label>
                            <input wire:model="numberLength" type="number" min="4" max="20" placeholder="any" class="{{ $input }}">
                            @error('numberLength') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div class="col-span-2">
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Label</label>
                            <input wire:model="numberLabel" type="text" placeholder="মিটার নাম্বার / মোবাইল নাম্বার" class="{{ $input }}">
                            @error('numberLabel') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <p class="text-xs text-gray-400">e.g. DPDC meter 10 · mobile recharge 11 · Rocket 12. Checked on every request; sets the placeholder and keypad.</p>
                    <div class="grid grid-cols-3 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Contact no.</label>
                            <select wire:model.live="contactMode" class="{{ $input }}">
                                <option value="">Don't ask</option>
                                @foreach (\App\Models\Product::CONTACT_MODES as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if ($contactMode !== '')
                            <div class="col-span-2">
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Contact label</label>
                                <input wire:model="contactLabel" type="text" placeholder="টোকেন SMS এর নাম্বার" class="{{ $input }}">
                                @error('contactLabel') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                        @endif
                    </div>
                    @if ($contactMode !== '')
                        <div class="grid grid-cols-3 gap-3">
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Contact digits</label>
                                <input wire:model="contactLength" type="number" min="4" max="20" placeholder="11" class="{{ $input }}">
                                @error('contactLength') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            <p class="col-span-2 self-end text-xs text-gray-400 pb-2">Blank = 11-digit mobile (01…). Checked whenever it's typed, even when optional.</p>
                        </div>
                    @endif
                    @if ($contactMode !== '')
                        <p class="text-xs text-gray-400">An extra number (e.g. where the DPDC token SMS goes). USSD steps can use @{{contact}}.</p>
                    @endif
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Account types it shows <span class="text-gray-400 font-normal">(none ticked = all)</span></label>
                    <div class="flex flex-wrap gap-x-4 gap-y-1.5">
                        @foreach (\App\Models\Transaction::ACCOUNT_TYPES as $value => $label)
                            <label class="flex items-center gap-1.5 text-sm text-gray-700">
                                <input wire:model="accountTypes" type="checkbox" value="{{ $value }}" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"> {{ $label }}
                            </label>
                        @endforeach
                    </div>
                    @error('accountTypes.*') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Default account type</label>
                    <select wire:model="defaultAccountType" class="{{ $input }}">
                        <option value="">— none —</option>
                        @foreach (\App\Models\Transaction::ACCOUNT_TYPES as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <p class="text-xs text-gray-400 mt-1">Pre-selected when this service is picked; staff can change it.</p>
                    @error('defaultAccountType') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Description</label>
                    <textarea wire:model="description" rows="2" class="{{ $input }}"></textarea>
                </div>
                <div>
                    <x-media-picker-field field="logo_id" :value="$logo_id" label="Logo" type="image" placeholder="Select logo" />
                    @if ($logo_id)
                        <button type="button" wire:click="$set('logo_id', null)" class="text-xs text-red-500 hover:text-red-600 mt-1">Remove logo</button>
                    @endif
                </div>
                <label class="flex items-center gap-2 text-sm text-gray-700">
                    <input wire:model="isActive" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"> Active
                </label>
                <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                    <button @click="open = false" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition">Cancel</button>
                    <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition">Save</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Who can do it? --}}
    <div x-cloak x-data="{ open: @entangle('checkModal') }" x-show="open" x-transition
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-3xl max-h-[90vh] bg-white rounded-2xl shadow-2xl overflow-y-auto">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                <div>
                    <h2 class="text-base font-semibold text-gray-900">Who can do {{ $checkProduct?->name }} now?</h2>
                    <p class="text-xs text-gray-400">The first ready account is the one a job would go to.</p>
                </div>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 transition">
                    <i class="bx bx-x text-xl"></i>
                </button>
            </div>
            <div class="px-6 py-4 space-y-4">
                <div class="flex flex-wrap items-end gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Amount (৳)</label>
                        <input wire:model.live.debounce.400ms="checkAmount" type="number" min="1" class="w-36 rounded-lg border border-gray-300 px-3 py-2 text-sm">
                    </div>
                    @if ($checkProduct?->isMobileRecharge())
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Customer's operator</label>
                            <select wire:model.live="checkOperator" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                <option value="">—</option>
                                @foreach ($operators as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <button type="button" wire:click="$refresh" class="px-3 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">
                        <i class="bx bx-refresh"></i> Refresh
                    </button>
                </div>

                @if ($check)
                    <div>
                        <p class="text-xs font-semibold text-emerald-600 uppercase tracking-wide mb-2">Ready ({{ $check['ready']->count() }})</p>
                        <div class="divide-y divide-gray-100 border border-gray-100 rounded-xl">
                            @forelse ($check['ready'] as $i => $row)
                                <div class="flex items-center justify-between gap-3 px-4 py-2.5 {{ $i === 0 ? 'bg-emerald-50/50' : '' }}">
                                    <div class="text-sm">
                                        <span class="font-medium text-gray-800">{{ $row['wallet']->name }}</span>
                                        <span class="text-gray-500">· {{ $row['phone']?->nickname }} · SIM {{ $row['sim']?->slot }}</span>
                                        <span class="font-mono text-xs text-gray-400">{{ $row['sim']?->msisdn }}</span>
                                        @if ($i === 0) <span class="ml-1 px-1.5 py-0.5 rounded-full text-xs font-medium bg-emerald-100 text-emerald-700">will be used</span> @endif
                                    </div>
                                    <span class="text-sm font-medium {{ $row['balance_known'] ? 'text-emerald-600' : 'text-amber-600' }}">
                                        {{ $row['balance_known'] ? '৳' . number_format((float) $row['account']->balance, 2) : 'balance unknown' }}
                                    </span>
                                </div>
                            @empty
                                <p class="px-4 py-4 text-sm text-gray-400 text-center">Nobody can do it right now.</p>
                            @endforelse
                        </div>
                    </div>

                    @if ($check['blocked']->isNotEmpty())
                        <div>
                            <p class="text-xs font-semibold text-red-500 uppercase tracking-wide mb-2">Can't ({{ $check['blocked']->count() }})</p>
                            <div class="divide-y divide-gray-100 border border-gray-100 rounded-xl">
                                @foreach ($check['blocked'] as $row)
                                    <div class="px-4 py-2.5">
                                        <div class="text-sm">
                                            <span class="font-medium text-gray-700">{{ $row['wallet']->name }}</span>
                                            <span class="text-gray-500">· {{ $row['phone']?->nickname }} · SIM {{ $row['sim']?->slot }}</span>
                                            @if ($row['balance_known']) <span class="text-xs text-gray-400">· ৳{{ number_format((float) $row['account']->balance, 2) }}</span> @endif
                                        </div>
                                        <div class="flex flex-wrap gap-1 mt-1">
                                            @foreach ($row['reasons'] as $reason)
                                                <span class="px-2 py-0.5 rounded-full text-xs bg-red-50 text-red-500">{{ $reason }}</span>
                                            @endforeach
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if ($check['ready']->isEmpty() && $check['blocked']->isEmpty())
                        <p class="text-sm text-amber-600">No wallet does this service yet. Go to Wallets → a wallet → add an action and choose this service.</p>
                    @endif
                @endif
            </div>
        </div>
    </div>
</div>
