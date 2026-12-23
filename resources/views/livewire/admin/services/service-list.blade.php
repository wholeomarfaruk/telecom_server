@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
@endphp
<div x-data x-init="$store.pageName = { name: 'Wallets', slug: 'wallets' }">

    @can('service.manage')
        <div class="flex flex-wrap items-center justify-end gap-4 mb-6">
            <button wire:click="openService" type="button"
                class="inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-xl hover:bg-indigo-700 transition shadow-sm">
                <i class="bx bx-plus"></i> Add wallet
            </button>
        </div>
    @endcan

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-100">
            <p class="text-sm font-medium text-gray-700">{{ $services->count() }} {{ Str::plural('wallet', $services->count()) }}</p>
            <p class="text-xs text-gray-400 mt-0.5">A wallet (bKash, Rocket …) holds the balance. Its actions say how the phone does a service with it (USSD steps). Give a SIM a wallet account on the phone page.</p>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/40">
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Wallet</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Category</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">PIN</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Actions</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Accounts</th>
                        <th class="px-5 py-3 text-center text-xs font-semibold text-gray-500 uppercase tracking-wide">Active</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wide"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($services as $service)
                        <tr wire:key="service-{{ $service->id }}" class="hover:bg-gray-50/50 transition">
                            <td class="px-5 py-3">
                                <div class="flex items-center gap-3">
                                    @if ($service->logoUrl())
                                        <img src="{{ $service->logoUrl() }}" alt="" class="w-9 h-9 rounded-lg object-contain bg-white border border-gray-100 shrink-0">
                                    @else
                                        <span class="w-9 h-9 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center text-sm font-semibold shrink-0">{{ mb_strtoupper(mb_substr($service->name, 0, 1)) }}</span>
                                    @endif
                                    <span>
                                        <a href="{{ route('admin.wallets.show', $service) }}" wire:navigate class="block text-sm font-medium text-gray-800 hover:text-indigo-600">{{ $service->name }}</a>
                                        <span class="inline-flex items-center px-2 py-0.5 mt-1 rounded text-xs font-mono bg-gray-100 text-gray-600">{{ $service->code }}</span>
                                    </span>
                                </div>
                            </td>
                            <td class="px-5 py-3 text-sm text-gray-600">{{ $service->categoryLabel() }}</td>
                            <td class="px-5 py-3">
                                @if ($service->pin_required)
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-indigo-50 text-indigo-600"><i class="bx bx-lock-alt"></i> {{ $service->pinHint() }}</span>
                                @else
                                    <span class="text-xs text-gray-400">Not needed</span>
                                @endif
                            </td>
                            <td class="px-5 py-3">
                                <button wire:click="openActions({{ $service->id }})" type="button"
                                    class="inline-flex items-center gap-1.5 text-sm {{ $service->actions_count ? 'text-indigo-600 hover:text-indigo-800' : 'text-amber-600 hover:text-amber-700' }}">
                                    <i class="bx bx-code-block"></i>
                                    {{ $service->actions_count ? $service->actions_count . ' ' . Str::plural('action', $service->actions_count) : 'Add actions' }}
                                </button>
                                <button wire:click="openActions({{ $service->id }}, 'sms')" type="button"
                                    class="flex items-center gap-1.5 mt-0.5 text-xs {{ $service->sms_rules_count ? 'text-gray-500 hover:text-indigo-600' : 'text-gray-400 hover:text-indigo-600' }}">
                                    <i class="bx bx-message-square-detail"></i>
                                    {{ $service->sms_rules_count ? $service->sms_rules_count . ' SMS ' . Str::plural('rule', $service->sms_rules_count) : 'SMS rules' }}
                                </button>
                            </td>
                            <td class="px-5 py-3">
                                <span class="block text-sm text-gray-700">{{ $service->sims_count }} {{ Str::plural('SIM', $service->sims_count) }}</span>
                                @if ($service->accounts_sum_balance !== null)
                                    <span class="block text-xs text-emerald-600 font-medium">৳{{ number_format((float) $service->accounts_sum_balance, 2) }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-center">
                                @can('service.manage')
                                    <button wire:click="toggleService({{ $service->id }})" type="button"
                                        class="relative inline-flex h-5 w-9 items-center rounded-full transition-colors {{ $service->is_active ? 'bg-indigo-500' : 'bg-gray-300' }}">
                                        <span class="inline-block h-3.5 w-3.5 transform rounded-full bg-white shadow transition-transform {{ $service->is_active ? 'translate-x-4.5' : 'translate-x-0.5' }}"></span>
                                    </button>
                                @else
                                    <span class="text-xs {{ $service->is_active ? 'text-emerald-600' : 'text-gray-400' }}">{{ $service->is_active ? 'Yes' : 'No' }}</span>
                                @endcan
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex items-center justify-end gap-1">
                                    <a href="{{ route('admin.wallets.show', $service) }}" wire:navigate title="View details"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                        <i class="bx bx-show text-lg"></i>
                                    </a>
                                @can('service.manage')
                                        <button wire:click="openService({{ $service->id }})" type="button" title="Edit"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                            <i class="bx bx-edit text-lg"></i>
                                        </button>
                                        <button type="button" title="Delete"
                                            @click="Swal.fire({ title: 'Delete {{ addslashes($service->name) }}?', text: 'Its actions are deleted too.', icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Delete' })
                                                .then(r => { if (r.isConfirmed) $wire.deleteService({{ $service->id }}) })"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                            <i class="bx bx-trash text-lg"></i>
                                        </button>
                                @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-5 py-16 text-center">
                                <i class="bx bx-grid-alt text-4xl text-gray-300"></i>
                                <p class="text-sm font-semibold text-gray-700 mt-2">No wallets</p>
                                <p class="text-xs text-gray-400 mt-0.5">Add bKash, Rocket, Nagad… then their USSD actions.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Service modal --}}
    <div x-cloak x-data="{ open: @entangle('serviceModal') }" x-show="open" x-transition
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-md max-h-[90vh] bg-white rounded-2xl shadow-2xl overflow-y-auto">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                <h2 class="text-base font-semibold text-gray-900">{{ $serviceId ? 'Edit wallet' : 'Add wallet' }}</h2>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 transition">
                    <i class="bx bx-x text-xl"></i>
                </button>
            </div>
            <form wire:submit.prevent="saveService" class="px-6 py-5 space-y-4">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Name <span class="text-red-500">*</span></label>
                        <input wire:model="name" type="text" placeholder="bKash" class="{{ $input }}">
                        @error('name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Code <span class="text-red-500">*</span></label>
                        <input wire:model="code" type="text" placeholder="bkash" class="{{ $input }} font-mono">
                        @error('code') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Provider</label>
                        <input wire:model="provider" type="text" placeholder="bkash" class="{{ $input }} font-mono">
                        @error('provider') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Category <span class="text-red-500">*</span></label>
                        <select wire:model="category" class="{{ $input }}">
                            @foreach ($categories as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Description</label>
                    <textarea wire:model="description" rows="2" class="{{ $input }}"></textarea>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">SMS sender</label>
                    <input wire:model="smsSender" type="text" placeholder="bKash" class="{{ $input }}">
                    <p class="text-xs text-gray-400 mt-1">Who this wallet's SMS come from (comma for several). Used to read balances, cash outs and confirmations.</p>
                    @error('smsSender') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                @if ($category === 'mobile_banking')
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Wallet app (Android package)</label>
                        <input wire:model="appPackages" type="text" placeholder="com.bKash.customerapp, com.bkash.businessapp" class="{{ $input }} font-mono text-xs">
                        <p class="text-xs text-gray-400 mt-1">Things done on this wallet's app send no SMS. The agent phone reads this app's notifications and they count like its SMS. Only these exact apps (comma for several).</p>
                        @error('appPackages') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                @endif
                @if ($category === 'mobile_banking')
                    <div class="space-y-2">
                        <p class="text-xs font-medium text-gray-600">Wallet limits <span class="font-normal text-gray-400">— auto picks a SIM that still has limit left; one group per line</span></p>
                        @foreach (\App\Support\WalletLimits::KINDS as $kind => $kindLabel)
                            <div>
                                <label class="block text-[11px] text-gray-500 mb-1">{{ $kindLabel }}</label>
                                <textarea wire:model="walletLimits.{{ $kind }}" rows="2" spellcheck="false" placeholder="send_money: 50000/day, 300000/month" class="{{ $input }} font-mono text-xs"></textarea>
                                @error("walletLimits.{$kind}") <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                        @endforeach
                        <p class="text-[11px] text-gray-400">Groups: send_money, cash_out, cash_in, payment, recharge. Each action finds its own (cash in from a personal SIM = send_money). A SIM or an action can have its own instead.</p>
                    </div>
                @endif
                <div>
                    <x-media-picker-field field="logo_id" :value="$logo_id" label="Logo" type="image" placeholder="Select logo" />
                    @if ($logo_id)
                        <button type="button" wire:click="$set('logo_id', null)" class="text-xs text-red-500 hover:text-red-600 mt-1">Remove logo</button>
                    @endif
                    @error('logo_id') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="rounded-xl border border-gray-200 p-3 space-y-3">
                    <label class="flex items-center gap-2 text-sm font-medium text-gray-700">
                        <input wire:model.live="pinRequired" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                        <i class="bx bx-lock-alt text-gray-400"></i> Needs a PIN
                    </label>
                    @if ($pinRequired)
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">PIN length <span class="text-red-500">*</span></label>
                            <div class="flex gap-2">
                                @foreach ($pinLengths as $length)
                                    <label class="flex-1 cursor-pointer">
                                        <input wire:model="pinLength" type="radio" value="{{ $length }}" class="peer sr-only">
                                        <span class="block text-center rounded-lg border border-gray-300 px-3 py-2 text-sm peer-checked:border-indigo-500 peer-checked:bg-indigo-50 peer-checked:text-indigo-700">{{ $length }} digits</span>
                                    </label>
                                @endforeach
                            </div>
                            @error('pinLength') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <p class="text-xs text-gray-400">Each account's PIN is set on the phone page (Phones → SIM → Wallets).</p>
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

    {{-- Actions modal --}}
    <div x-cloak x-data="{ open: @entangle('actionsModal') }" x-show="open" x-transition
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-3xl max-h-[92vh] bg-white rounded-2xl shadow-2xl overflow-y-auto">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                <div>
                    <h2 class="text-base font-semibold text-gray-900">{{ $actionsService?->name }} — what it can do</h2>
                    @if ($modalTab === 'actions')
                        <p class="text-xs text-gray-400">What the app runs, step by step. Values can use @{{msisdn}}, @{{amount}}, @{{PIN}}.</p>
                    @else
                        <p class="text-xs text-gray-400">How this wallet's SMS are understood. Checked top to bottom; the first match decides.</p>
                    @endif
                </div>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 transition">
                    <i class="bx bx-x text-xl"></i>
                </button>
            </div>

            <div class="px-6 pt-4">
                <div class="inline-flex rounded-lg bg-gray-100 p-1">
                    @foreach (['actions' => ['bx-code-block', 'Actions (phone runs)', $actionsService?->actions->count()], 'sms' => ['bx-message-square-detail', 'SMS rules (caught)', $actionsService?->smsRules->count()]] as $key => [$icon, $label, $count])
                        <button type="button" wire:click="$set('modalTab', '{{ $key }}')"
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-md transition {{ $modalTab === $key ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500 hover:text-gray-700' }}">
                            <i class="bx {{ $icon }}"></i> {{ $label }}
                            <span class="text-xs text-gray-400">{{ $count }}</span>
                        </button>
                    @endforeach
                </div>
            </div>

            @if ($modalTab === 'sms')
                @include('livewire.admin.services.partials.sms-rules')
            @else
            <div class="px-6 py-4">
                <div class="divide-y divide-gray-100 border border-gray-100 rounded-xl">
                    @forelse ($actionsService?->actions ?? [] as $action)
                        <div wire:key="action-{{ $action->id }}" class="flex items-center justify-between gap-3 px-4 py-3 {{ $actionId === $action->id ? 'bg-indigo-50/50' : '' }}">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-gray-800">
                                    {{ $action->name }}
                                    <span class="ml-1 px-1.5 py-0.5 rounded text-xs font-mono bg-gray-100 text-gray-600">{{ $action->code }}</span>
                                    @unless ($action->is_active) <span class="text-xs text-gray-400 font-normal">(off)</span> @endunless
                                </p>
                                <p class="text-xs text-gray-400">
                                    @if ($action->product) <span class="text-indigo-600 font-medium">→ {{ $action->product->name }}</span> · @else <span class="text-amber-600">→ no service linked</span> · @endif
                                    @if ($action->operators) {{ strtoupper(implode(', ', $action->operators)) }} only · @endif
                                    @if ($action->account_kind) <span class="text-gray-600">on {{ strtolower(\App\Models\AgentSimService::KINDS[$action->account_kind] ?? $action->account_kind) }} account</span> · @endif
                                    @if ($action->limits) <span class="text-amber-700" title="Wallet limit per account{{ $action->limit_group ? ' · group ' . $action->limit_group : '' }}">limit {{ \App\Support\LimitRules::line($action->limits) }}</span> · @endif
                                    {{ $action->ussd_code ?? 'no USSD code' }} ·
                                    @if ($action->script) <span class="text-indigo-600" title="Library script"><i class="bx bx-library"></i> {{ $action->script->name }}</span> @else {{ count($action->steps ?? []) }} steps @endif
                                    · {{ count($action->allRules()) }} rules{{ $action->rule_set_ids ? ' (' . count($action->rule_set_ids) . ' from library)' : '' }} · {{ $action->timeout_seconds }}s
                                    @if ($action->usesPin()) · <i class="bx bx-lock-alt"></i> PIN @endif
                                    @if ($action->type_scripts) · <i class="bx bx-git-branch"></i> {{ collect(array_keys($action->type_scripts))->map(fn ($t) => \App\Models\Transaction::ACCOUNT_TYPES[$t] ?? $t)->implode(' / ') }} script @endif
                                </p>
                            </div>
                            @can('service.manage')
                                <div class="flex items-center gap-1 shrink-0">
                                    <button wire:click="editAction({{ $action->id }})" type="button" title="Edit"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                        <i class="bx bx-edit text-lg"></i>
                                    </button>
                                    <button wire:click="duplicateAction({{ $action->id }})" type="button" title="Duplicate (the copy starts off)"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                        <i class="bx bx-copy text-lg"></i>
                                    </button>
                                    <button wire:click="deleteAction({{ $action->id }})" wire:confirm="Delete this action?" type="button" title="Delete"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                        <i class="bx bx-trash text-lg"></i>
                                    </button>
                                </div>
                            @endcan
                        </div>
                    @empty
                        <p class="px-4 py-6 text-center text-sm text-gray-400">No actions yet.</p>
                    @endforelse
                </div>

                @can('service.manage')
                    <form wire:submit.prevent="saveAction" class="mt-5 space-y-4 rounded-xl border border-gray-200 p-4">
                        <p class="text-sm font-semibold text-gray-800">{{ $actionId ? 'Edit action' : 'New action' }}</p>
                        <div class="grid sm:grid-cols-4 gap-3">
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Name <span class="text-red-500">*</span></label>
                                <input wire:model="actionName" type="text" placeholder="Mobile recharge" class="{{ $input }}">
                                @error('actionName') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Code <span class="text-red-500">*</span></label>
                                <input wire:model="actionCode" type="text" placeholder="recharge" class="{{ $input }} font-mono">
                                @error('actionCode') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">USSD code</label>
                                <input wire:model="actionUssd" type="text" placeholder="*247#" class="{{ $input }} font-mono">
                                @error('actionUssd') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <div class="grid sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Does which service?</label>
                                <select wire:model.live="actionProductId" class="{{ $input }}">
                                    <option value="">— none (e.g. balance check) —</option>
                                    @foreach ($products as $product)
                                        <option value="{{ $product->id }}">{{ $product->name }}</option>
                                    @endforeach
                                </select>
                                @error('actionProductId') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            @if ($actionProductId !== '' && $products->firstWhere('id', (int) $actionProductId)?->category === 'mobile_recharge')
                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Only for operators <span class="text-gray-400 font-normal">(none = all)</span></label>
                                    <div class="flex flex-wrap gap-x-4 gap-y-1.5 pt-1">
                                        @foreach ($operators as $key => $label)
                                            <label class="flex items-center gap-1.5 text-sm text-gray-700">
                                                <input wire:model="actionOperators" type="checkbox" value="{{ $key }}" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"> {{ $label }}
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Runs on our</label>
                            <div class="flex flex-wrap gap-2">
                                @foreach (['' => 'Any account'] + \App\Models\AgentSimService::KINDS as $value => $label)
                                    <label class="cursor-pointer">
                                        <input wire:model="actionAccountKind" type="radio" value="{{ $value }}" class="peer sr-only">
                                        <span class="block rounded-lg border border-gray-300 px-3 py-1.5 text-sm peer-checked:border-indigo-500 peer-checked:bg-indigo-50 peer-checked:text-indigo-700">{{ $value === '' ? $label : $label . ' account' }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <p class="text-xs text-gray-400 mt-1">e.g. Cash in → Agent account. Agent cashout (customer gives an agent number) → Personal account.</p>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Fee the wallet takes from us <span class="text-gray-400 font-normal">(one rule per line)</span></label>
                            <textarea wire:model="actionFeeRules" rows="2" spellcheck="false" placeholder="* | 1.85%" class="w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-xs"></textarea>
                            <p class="text-xs text-gray-400 mt-1">
                                Used only when neither an SMS ("Fee Tk 18.50") nor the balance shows it — e.g. done on the wallet app.
                                <code>* | 1.85%</code> agent cashout · <code>* | 5</code> send money · <code>1000 | 5</code> up to ৳1,000. Comes off the profit.
                            </p>
                            @error('actionFeeRules') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div class="grid sm:grid-cols-3 gap-3">
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Limit group</label>
                                <input wire:model="actionLimitGroup" list="limit-groups" type="text" placeholder="send_money" class="w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-xs">
                                <datalist id="limit-groups">
                                    @foreach (\App\Support\LimitRules::GROUPS as $g => $gl) <option value="{{ $g }}">{{ $gl }}</option> @endforeach
                                </datalist>
                                @error('actionLimitGroup') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Wallet limit per account <span class="text-gray-400 font-normal">(blank = none)</span></label>
                                <input wire:model="actionLimits" type="text" spellcheck="false" placeholder="50000/day, 300000/month" class="w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-xs">
                                @error('actionLimits') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            <p class="sm:col-span-3 -mt-1 text-xs text-gray-400">
                                Auto picks a SIM that still has limit (and balance) left. Same group = one shared limit (e.g. DPDC + merchant pay → <code>payment</code>).
                                e.g. send money <code>50000/day, 300000/month</code> · count too: <code>50 tx/day</code>. A SIM with its own limit: Phones → SIM → wallet.
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-5">
                            <div class="flex items-center gap-2">
                                <label class="text-xs font-medium text-gray-600">Session timeout (s)</label>
                                <input wire:model="actionTimeout" type="number" min="10" max="600" class="w-24 rounded-lg border border-gray-300 px-2 py-1.5 text-sm">
                            </div>
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input wire:model="actionRequiresPin" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"> Uses PIN
                            </label>
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input wire:model="actionActive" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"> Active
                            </label>
                        </div>
                        @error('actionTimeout') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
                        @php
                            $typeOptions = $actionProductId !== '' ? (\App\Models\Product::find((int) $actionProductId)?->accountTypeOptions() ?? []) : [];
                            $chosenScript = $actionScriptId !== '' ? $scripts->firstWhere('id', (int) $actionScriptId) : null;
                        @endphp
                        <div class="grid md:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5"><i class="bx bx-library text-gray-400"></i> Script</label>
                                <select wire:model.live="actionScriptId" class="{{ $input }} mb-2">
                                    <option value="">— the steps written below —</option>
                                    @foreach ($scripts as $script)
                                        <option value="{{ $script->id }}">Library: {{ $script->name }} ({{ count($script->steps ?? []) }} steps)</option>
                                    @endforeach
                                </select>
                                @error('actionScriptId') <p class="text-xs text-red-500 mb-1">{{ $message }}</p> @enderror
                                @if ($chosenScript)
                                    <pre class="rounded-lg bg-gray-50 border border-gray-200 p-2 text-xs font-mono text-gray-600 max-h-48 overflow-auto">{{ json_encode($chosenScript->steps, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                                    <p class="text-xs text-gray-400 mt-1">Linked: fix it in the Library and every action using it gets the fix.</p>
                                @else
                                    <textarea wire:model="actionSteps" rows="10" spellcheck="false" class="{{ $input }} font-mono text-xs"></textarea>
                                    @error('actionSteps') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                    <div class="flex items-center justify-between gap-2 mt-1">
                                        <p class="text-xs text-gray-400">action: dial · reply · wait — value — expect (regex) — final</p>
                                        <button wire:click="saveStepsToLibrary" type="button" class="shrink-0 text-xs font-medium text-indigo-600 hover:underline"><i class="bx bx-save"></i> Save to library</button>
                                    </div>
                                @endif
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Issue rules (JSON) <span class="text-gray-400 font-normal">— this action's own, checked first</span></label>
                                <textarea wire:model="actionRules" rows="6" spellcheck="false" class="{{ $input }} font-mono text-xs"></textarea>
                                @error('actionRules') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                <div class="flex items-center justify-between gap-2 mt-1">
                                    <p class="text-xs text-gray-400">match (regex) — action: reply · reply_option · ask_user · abort · retry · wait</p>
                                    <button wire:click="saveRulesToLibrary" type="button" class="shrink-0 text-xs font-medium text-indigo-600 hover:underline"><i class="bx bx-save"></i> Save to library</button>
                                </div>
                                @if ($ruleSets->isNotEmpty())
                                    <p class="text-xs font-medium text-gray-600 mt-3 mb-1.5"><i class="bx bx-library text-gray-400"></i> Library issue rules <span class="text-gray-400 font-normal">— then these</span></p>
                                    <div class="flex flex-wrap gap-x-4 gap-y-1.5">
                                        @foreach ($ruleSets as $set)
                                            <label class="flex items-center gap-1.5 text-sm text-gray-700">
                                                <input wire:model="actionRuleSetIds" type="checkbox" value="{{ $set->id }}" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                                                {{ $set->name }} <span class="text-xs text-gray-400">({{ count($set->rules ?? []) }})</span>
                                            </label>
                                        @endforeach
                                    </div>
                                    @error('actionRuleSetIds.*') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                @endif
                            </div>
                        </div>
                        @if ($typeOptions)
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5"><i class="bx bx-git-branch text-gray-400"></i> Script by customer type <span class="text-gray-400 font-normal">(the type the customer picks on this service)</span></label>
                                <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
                                    @foreach ($typeOptions as $type => $label)
                                        <div wire:key="type-script-{{ $type }}">
                                            <span class="block text-xs text-gray-500 mb-1">{{ $label }}</span>
                                            <select wire:model="actionTypeScripts.{{ $type }}" class="{{ $input }}">
                                                <option value="">— usual script —</option>
                                                @foreach ($scripts as $script)
                                                    <option value="{{ $script->id }}">{{ $script->name }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    @endforeach
                                </div>
                                @error('actionTypeScripts') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                @error('actionTypeScripts.*') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                <p class="text-xs text-gray-400 mt-1">e.g. GP recharge: Prepaid → usual script, Postpaid → "GP postpaid". Scripts come from the Library. Use @{{type}} in a step for the type itself.</p>
                            </div>
                        @endif
                        <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                            @if ($actionId)
                                <button wire:click="resetActionForm" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition">Cancel edit</button>
                            @endif
                            <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition">
                                {{ $actionId ? 'Save changes' : 'Add action' }}
                            </button>
                        </div>
                    </form>
                @endcan
            </div>
            @endif
        </div>
    </div>
</div>
