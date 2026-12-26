{{-- Wallet modal → "SMS rules" tab (ServiceList). --}}
@php
    $doesColor = [
        'money_in' => 'bg-emerald-50 text-emerald-700',
        'confirm' => 'bg-indigo-50 text-indigo-700',
        'balance' => 'bg-sky-50 text-sky-700',
        'ignore' => 'bg-gray-100 text-gray-500',
    ];
@endphp
<div class="px-6 py-4 space-y-5">
    @if (empty($actionsService?->settings['sms_sender']))
        <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-700">
            <i class="bx bx-error"></i> This wallet has no <b>SMS sender</b> set (Edit wallet), so its SMS are never read.
        </p>
    @endif

    <div class="divide-y divide-gray-100 border border-gray-100 rounded-xl">
        @forelse ($actionsService?->smsRules ?? [] as $rule)
            <div wire:key="rule-{{ $rule->id }}" class="flex items-center justify-between gap-3 px-4 py-3 {{ $ruleId === $rule->id ? 'bg-indigo-50/50' : '' }} {{ $rule->is_active ? '' : 'opacity-60' }}">
                <div class="min-w-0">
                    <p class="text-sm font-medium text-gray-800">
                        <span class="text-xs text-gray-400 font-normal mr-1">#{{ $rule->pivot->sort_order }}</span>
                        {{ $rule->name }}
                        <span class="ml-1 px-1.5 py-0.5 rounded text-xs font-mono bg-gray-100 text-gray-600">{{ $rule->code }}</span>
                        @unless ($rule->is_active) <span class="text-xs text-gray-400 font-normal">(off)</span> @endunless
                        @php $others = $rule->wallets->where('id', '!=', $actionsService->id); @endphp
                        @if ($others->isNotEmpty())
                            <span class="ml-1 inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-xs font-normal bg-amber-50 text-amber-700" title="Shared: editing it changes it for these wallets too">
                                <i class="bx bx-link"></i> also {{ $others->pluck('name')->implode(', ') }}
                            </span>
                        @endif
                    </p>
                    <p class="text-xs text-gray-400 mt-0.5 flex flex-wrap items-center gap-x-1.5 gap-y-1">
                        <span class="px-1.5 py-0.5 rounded font-medium {{ $doesColor[$rule->does] ?? '' }}">{{ $rule->doesLabel() }}</span>
                        @if ($rule->product) · <span class="text-indigo-600">→ {{ $rule->product->name }}</span> @endif
                        @if ($rule->does === 'money_in') · {{ $rule->needs_account ? 'only SIMs with this wallet' : 'any SIM' }} @endif
                        · <span wire:ignore wire:key="words-{{ $rule->id }}-{{ md5($rule->pattern) }}" x-data x-text="$smsWords(@js($rule->pattern))" class="text-gray-600 break-words">{{ $rule->pattern }}</span>
                    </p>
                </div>
                @can('service.manage')
                    <div class="flex items-center gap-1 shrink-0">
                        <button wire:click="toggleRule({{ $rule->id }})" type="button" title="{{ $rule->is_active ? 'Turn off' : 'Turn on' }}"
                            class="relative inline-flex h-5 w-9 items-center rounded-full transition-colors {{ $rule->is_active ? 'bg-indigo-500' : 'bg-gray-300' }}">
                            <span class="inline-block h-3.5 w-3.5 transform rounded-full bg-white shadow transition-transform {{ $rule->is_active ? 'translate-x-4.5' : 'translate-x-0.5' }}"></span>
                        </button>
                        <button wire:click="editRule({{ $rule->id }})" type="button" title="Edit"
                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                            <i class="bx bx-edit text-lg"></i>
                        </button>
                        <button wire:click="duplicateRule({{ $rule->id }})" type="button" title="Duplicate — own copy for this wallet (others keep the original)"
                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                            <i class="bx bx-copy text-lg"></i>
                        </button>
                        <button wire:click="deleteRule({{ $rule->id }})" wire:confirm="{{ $others->isNotEmpty() ? 'Remove this rule from this wallet? Other wallets keep it.' : 'Delete this SMS rule?' }}" type="button" title="{{ $others->isNotEmpty() ? 'Remove from this wallet' : 'Delete' }}"
                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                            <i class="bx bx-trash text-lg"></i>
                        </button>
                    </div>
                @endcan
            </div>
        @empty
            <p class="px-4 py-6 text-center text-sm text-gray-400">No SMS rules — this wallet's SMS only update the balance.</p>
        @endforelse
    </div>

    {{-- Library: use a rule another wallet already has (linked) --}}
    @can('service.manage')
        @if ($libraryRules->isNotEmpty())
            <div class="flex flex-wrap items-end gap-2 rounded-xl border border-gray-200 p-4">
                <div class="flex-1 min-w-[240px]">
                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><i class="bx bx-link text-gray-400"></i> Use a saved rule</label>
                    <select wire:model="linkRuleId" class="{{ $input }}">
                        <option value="">— choose —</option>
                        @foreach ($libraryRules as $lib)
                            <option value="{{ $lib->id }}">{{ $lib->name }} ({{ $lib->code }}){{ $lib->wallets->isNotEmpty() ? ' · ' . $lib->wallets->pluck('name')->implode(', ') : '' }}</option>
                        @endforeach
                    </select>
                    @error('linkRuleId') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <button wire:click="linkRule" type="button" class="px-4 py-2 text-sm font-medium text-indigo-600 bg-white border border-indigo-200 rounded-lg hover:bg-indigo-50 transition">Use here</button>
                <p class="w-full text-xs text-gray-400">Linked, not copied: fix it once and every wallet using it gets the fix. Need it different here? Use <i class="bx bx-copy"></i> Duplicate.</p>
            </div>
        @endif
    @endcan

    {{-- Test an SMS --}}
    <div class="rounded-xl border border-dashed border-gray-300 p-4 space-y-3">
        <p class="text-sm font-semibold text-gray-800"><i class="bx bx-test-tube text-gray-400"></i> Test an SMS</p>
        <textarea wire:model="testSms" rows="2" placeholder="Paste a real SMS, e.g. Cash Out Tk 500.00 from 01711000000 successful. Fee Tk 0.00. Balance Tk 10,500.00. TrxID 9BG3QL7YNM at 07/12/2026 10:00"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500"></textarea>
        @error('testSms') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
        <div class="flex items-start justify-between gap-3">
            <div class="text-xs text-gray-600 space-y-1">
                @if ($testResult)
                    <p>
                        @if ($testResult['rule'])
                            Caught by <b>{{ $testResult['rule']['name'] }}</b> <span class="px-1.5 py-0.5 rounded font-mono bg-gray-100">{{ $testResult['rule']['code'] }}</span> → {{ $testResult['does'] }}
                        @else
                            <span class="text-amber-600">{{ $testResult['does'] }}</span>
                        @endif
                    </p>
                    @if ($testResult['parsed'])
                        <p class="text-gray-500">
                            Amount <b>{{ $testResult['parsed']['amount'] !== null ? '৳' . number_format((float) $testResult['parsed']['amount'], 2) : '—' }}</b>
                            · Number <b>{{ $testResult['parsed']['number'] ?? $testResult['parsed']['number_hint'] ?? '—' }}</b>
                            · TrxID <b>{{ $testResult['parsed']['trx_id'] ?? '—' }}</b>
                            · Balance <b>{{ $testResult['parsed']['balance'] !== null ? '৳' . number_format((float) $testResult['parsed']['balance'], 2) : '—' }}</b>
                            · Commission <b>{{ $testResult['parsed']['commission'] !== null ? '৳' . number_format((float) $testResult['parsed']['commission'], 2) : 'from balance change' }}</b>
                        </p>
                        @if ($testResult['parsed']['amount'] === null)
                            <p class="text-amber-600">No amount — only the balance is read; money in / confirm can't use it.</p>
                        @endif
                    @else
                        <p class="text-red-500">No amount found in this text — money in / confirm can't use it.</p>
                    @endif
                @else
                    <p class="text-gray-400">Shows which rule catches it and what is read from it. Nothing is saved.</p>
                @endif
            </div>
            <button wire:click="testRule" type="button" class="shrink-0 px-4 py-2 text-sm font-medium text-indigo-600 bg-white border border-indigo-200 rounded-lg hover:bg-indigo-50 transition">Test</button>
        </div>
    </div>

    @can('service.manage')
        <form wire:submit.prevent="saveRule" class="space-y-4 rounded-xl border border-gray-200 p-4">
            <p class="text-sm font-semibold text-gray-800">{{ $ruleId ? 'Edit SMS rule' : 'New SMS rule' }}</p>
            @php $editingShared = $ruleId ? ($actionsService?->smsRules->firstWhere('id', $ruleId)?->wallets->where('id', '!=', $actionsService->id) ?? collect()) : collect(); @endphp
            @if ($editingShared->isNotEmpty())
                <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-700">
                    <i class="bx bx-link"></i> Shared with {{ $editingShared->pluck('name')->implode(', ') }} — changes apply there too (order is this wallet's only). Only here? Duplicate it.
                </p>
            @endif
            <div class="grid sm:grid-cols-4 gap-3">
                <div class="sm:col-span-2">
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Name <span class="text-red-500">*</span></label>
                    <input wire:model="ruleName" type="text" placeholder="Agent cash out received" class="{{ $input }}">
                    @error('ruleName') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Code</label>
                    <input wire:model="ruleCode" type="text" placeholder="auto" class="{{ $input }} font-mono">
                    @error('ruleCode') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Order <span class="text-red-500">*</span></label>
                    <input wire:model="ruleOrder" type="number" min="0" max="9999" class="{{ $input }}">
                    @error('ruleOrder') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1.5">Which SMS? <span class="text-red-500">*</span></label>
                <div wire:key="sms-rule-builder-{{ $actionsServiceId }}-{{ $ruleId ?? 'new' }}">
                    @include('livewire.admin.services.partials.sms-rule-builder', ['model' => 'rulePattern', 'props' => ['does' => 'ruleDoes', 'name' => 'ruleName', 'order' => 'ruleOrder'], 'ruleId' => $ruleId, 'walletId' => $actionsServiceId])
                </div>
                @error('rulePattern') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
            </div>
            <div class="grid sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Then <span class="text-red-500">*</span></label>
                    <select wire:model.live="ruleDoes" class="{{ $input }}">
                        @foreach ($doesOptions as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('ruleDoes') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                @if (in_array($ruleDoes, ['money_in', 'confirm'], true))
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Service <span class="text-gray-400 font-normal">(optional)</span></label>
                        <select wire:model="ruleProductId" class="{{ $input }}">
                            <option value="">{{ $ruleDoes === 'confirm' ? '— any of our requests —' : '— none —' }}</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}">{{ $product->name }}</option>
                            @endforeach
                        </select>
                        @error('ruleProductId') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        <p class="text-xs text-gray-400 mt-1">{{ $ruleDoes === 'confirm' ? 'Only confirm requests of this service.' : 'The entry counts as this service (e.g. Cash out) — filters and totals.' }}</p>
                    </div>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-5">
                @if ($ruleDoes === 'money_in')
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <input wire:model="ruleNeedsAccount" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                        Only on a SIM that has this wallet <span class="text-xs text-gray-400">(recommended)</span>
                    </label>
                @endif
                <label class="flex items-center gap-2 text-sm text-gray-700">
                    <input wire:model="ruleActive" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"> Active
                </label>
            </div>
            <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                @if ($ruleId)
                    <button wire:click="resetRuleForm" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition">Cancel edit</button>
                @endif
                <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition">
                    {{ $ruleId ? 'Save changes' : 'Add rule' }}
                </button>
            </div>
        </form>
    @endcan
</div>
