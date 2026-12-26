@php $input = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500'; @endphp
<div x-data x-init="$store.pageName = { name: 'Library', slug: 'wallet-library' }">

    <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
        <p class="text-sm text-gray-500 max-w-2xl">
            Saved once, used by many. Actions and wallets <b>link</b> these, so a fix here reaches every one of them.
            Need a different version for one? <i class="bx bx-copy"></i> Duplicate it.
        </p>
        @if ($tab !== 'commission' && auth()->user()->can('service.manage'))
            <button wire:click="resetForm" type="button"
                class="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition shadow-sm">
                <i class="bx bx-plus"></i> New {{ ['scripts' => 'USSD script', 'rules' => 'issue rules', 'sms' => 'SMS rule'][$tab] ?? '' }}
            </button>
        @endif
    </div>

    {{-- Tabs --}}
    <div class="grid grid-cols-2 {{ count($tabs) > 3 ? 'lg:grid-cols-4' : 'lg:grid-cols-3' }} gap-3 mb-6">
        @foreach (array_intersect_key(['scripts' => ['USSD scripts', 'bx-code-block'], 'rules' => ['Issue rules', 'bx-error-circle'], 'sms' => ['SMS rules', 'bx-message-square-detail'], 'commission' => ['Commission rules', 'bx-gift']], array_flip($tabs)) as $key => [$label, $icon])
            <button type="button" wire:click="$set('tab', '{{ $key }}')"
                class="text-left bg-white rounded-xl border px-4 py-3 transition {{ $tab === $key ? 'border-indigo-400 ring-1 ring-indigo-400' : 'border-gray-200 hover:border-gray-300' }}">
                <p class="text-xs text-gray-400"><i class="bx {{ $icon }}"></i> {{ $label }}</p>
                <p class="text-xl font-semibold mt-0.5 text-gray-800">{{ number_format($counts[$key]) }}</p>
            </button>
        @endforeach
    </div>

    @if ($tab === 'commission')
        <livewire:admin.services.commission-rules />
    @elseif ($tab === 'sms')
        <div class="grid lg:grid-cols-5 gap-6">
        <div class="lg:col-span-3 bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden self-start">
            <div class="px-5 py-4 border-b border-gray-100 text-xs text-gray-400">
                One rule can work for many wallets — tick them in the form. The order inside each wallet is set in <a href="{{ route('admin.wallets.index') }}" class="text-indigo-600 hover:underline">Wallets</a> → SMS rules.
            </div>
            <div class="divide-y divide-gray-100">
                @forelse ($smsRules as $rule)
                    <div wire:key="sms-{{ $rule->id }}" class="flex items-center justify-between gap-3 px-5 py-3 {{ $editId === $rule->id ? 'bg-indigo-50/50' : '' }} {{ $rule->is_active ? '' : 'opacity-60' }}">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-gray-800">
                                {{ $rule->name }}
                                <span class="ml-1 px-1.5 py-0.5 rounded text-xs font-mono bg-gray-100 text-gray-600">{{ $rule->code }}</span>
                                <span class="ml-1 text-xs text-gray-400 font-normal">{{ $rule->doesLabel() }}{{ $rule->product ? ' → ' . $rule->product->name : '' }}</span>
                            </p>
                            <p class="text-xs mt-0.5">
                                @if ($rule->wallets->isNotEmpty())
                                    <span class="text-gray-500"><i class="bx bx-link"></i> {{ $rule->wallets->pluck('name')->implode(', ') }}</span>
                                @else
                                    <span class="text-amber-600">No wallet uses it</span>
                                @endif
                                · <span wire:ignore wire:key="words-{{ $rule->id }}-{{ md5($rule->pattern) }}" x-data x-text="$smsWords(@js($rule->pattern))" class="text-gray-500 break-words">{{ $rule->pattern }}</span>
                            </p>
                        </div>
                        @can('service.manage')
                            <div class="flex items-center gap-1 shrink-0">
                                <button wire:click="editSmsRule({{ $rule->id }})" type="button" title="Edit"
                                    class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                    <i class="bx bx-edit text-lg"></i>
                                </button>
                                <button wire:click="duplicateSmsRule({{ $rule->id }})" type="button" title="Duplicate"
                                    class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                    <i class="bx bx-copy text-lg"></i>
                                </button>
                                @if ($rule->wallets->isEmpty())
                                    <button wire:click="deleteSmsRule({{ $rule->id }})" wire:confirm="Delete this SMS rule?" type="button" title="Delete"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                        <i class="bx bx-trash text-lg"></i>
                                    </button>
                                @endif
                            </div>
                        @endcan
                    </div>
                @empty
                    <p class="px-5 py-10 text-center text-sm text-gray-400">No SMS rules yet.</p>
                @endforelse
            </div>
        </div>

        @can('service.manage')
            <form wire:submit.prevent="saveSmsRule" class="lg:col-span-2 bg-white rounded-2xl shadow-sm border border-gray-200 p-5 space-y-4 self-start">
                <p class="text-sm font-semibold text-gray-800">{{ $editId ? 'Edit SMS rule' : 'New SMS rule' }}</p>
                @if ($editId && count($smsWallets) > 1)
                    <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-700">
                        <i class="bx bx-link"></i> Used by {{ count($smsWallets) }} wallets — saving changes it for all of them. Only one should change? Duplicate it.
                    </p>
                @endif
                <div class="grid grid-cols-3 gap-3">
                    <div class="col-span-2">
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Name <span class="text-red-500">*</span></label>
                        <input wire:model="name" type="text" placeholder="Agent cash out received" class="{{ $input }}">
                        @error('name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Code</label>
                        <input wire:model="smsCode" type="text" placeholder="auto" class="{{ $input }} font-mono">
                        @error('smsCode') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Which SMS? <span class="text-red-500">*</span></label>
                    <div wire:key="sms-rule-builder-{{ $editId ?? 'new' }}">
                        @include('livewire.admin.services.partials.sms-rule-builder', ['model' => 'smsPattern', 'props' => ['does' => 'smsDoes', 'name' => 'name', 'wallets' => 'smsWallets'], 'ruleId' => $editId])
                    </div>
                    @error('smsPattern') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Then <span class="text-red-500">*</span></label>
                        <select wire:model.live="smsDoes" class="{{ $input }}">
                            @foreach ($doesOptions as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if (in_array($smsDoes, ['money_in', 'confirm'], true))
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Service</label>
                            <select wire:model="smsProductId" class="{{ $input }}">
                                <option value="">{{ $smsDoes === 'confirm' ? '— any of our requests —' : '— none —' }}</option>
                                @foreach ($products as $product)
                                    <option value="{{ $product->id }}">{{ $product->name }}</option>
                                @endforeach
                            </select>
                            @error('smsProductId') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                    @endif
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Used by wallets</label>
                    <div class="flex flex-wrap gap-x-4 gap-y-1.5">
                        @foreach ($wallets as $wallet)
                            <label class="flex items-center gap-1.5 text-sm text-gray-700">
                                <input wire:model="smsWallets" type="checkbox" value="{{ $wallet->id }}" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                                {{ $wallet->name }}
                                @if (empty($wallet->settings['sms_sender'])) <span class="text-xs text-amber-600" title="No SMS sender set — its SMS are never read">(no sender)</span> @endif
                            </label>
                        @endforeach
                    </div>
                    @error('smsWallets.*') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-wrap items-center gap-5">
                    @if ($smsDoes === 'money_in')
                        <label class="flex items-center gap-2 text-sm text-gray-700">
                            <input wire:model="smsNeedsAccount" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                            Only on a SIM that has the wallet
                        </label>
                    @endif
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <input wire:model="smsActive" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"> Active
                    </label>
                </div>
                <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                    @if ($editId)
                        <button wire:click="resetForm" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition">Cancel edit</button>
                    @endif
                    <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition">{{ $editId ? 'Save changes' : 'Add rule' }}</button>
                </div>
            </form>
        @endcan
        </div>
    @else
        <div class="grid lg:grid-cols-5 gap-6">
            <div class="lg:col-span-3 bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden self-start">
                <div class="divide-y divide-gray-100">
                    @forelse ($items as $item)
                        @php $count = count($tab === 'rules' ? ($item->rules ?? []) : ($item->steps ?? [])); @endphp
                        <div wire:key="{{ $tab }}-{{ $item->id }}" class="flex items-center justify-between gap-3 px-5 py-3 {{ $editId === $item->id ? 'bg-indigo-50/50' : '' }}">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-gray-800">
                                    {{ $item->name }}
                                    <span class="ml-1 text-xs text-gray-400 font-normal">{{ $count }} {{ $tab === 'rules' ? 'rules' : 'steps' }}</span>
                                    @if ($tab === 'scripts' && $item->usesPin()) <i class="bx bx-lock-alt text-xs text-gray-400" title="Types the PIN"></i> @endif
                                </p>
                                <p class="text-xs mt-0.5">
                                    @if ($item->used->isNotEmpty())
                                        <span class="text-gray-500"><i class="bx bx-link"></i> {{ $item->used->map(fn ($a) => ($a->service?->name ?? '?') . ' · ' . $a->name)->implode(', ') }}</span>
                                    @else
                                        <span class="text-amber-600">No action uses it</span>
                                    @endif
                                    @if ($item->note) · <span class="text-gray-400">{{ $item->note }}</span> @endif
                                </p>
                            </div>
                            @can('service.manage')
                                <div class="flex items-center gap-1 shrink-0">
                                    <button wire:click="edit({{ $item->id }})" type="button" title="Edit"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                        <i class="bx bx-edit text-lg"></i>
                                    </button>
                                    <button wire:click="duplicate({{ $item->id }})" type="button" title="Duplicate"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                        <i class="bx bx-copy text-lg"></i>
                                    </button>
                                    <button wire:click="delete({{ $item->id }})" wire:confirm="Delete it?" type="button" title="Delete"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                        <i class="bx bx-trash text-lg"></i>
                                    </button>
                                </div>
                            @endcan
                        </div>
                    @empty
                        <p class="px-5 py-10 text-center text-sm text-gray-400">
                            Nothing saved yet. Write one here, or use "Save to library" on an action (Wallets → Actions).
                        </p>
                    @endforelse
                </div>
            </div>

            @can('service.manage')
                <form wire:submit.prevent="save" class="lg:col-span-2 bg-white rounded-2xl shadow-sm border border-gray-200 p-5 space-y-4 self-start">
                    <p class="text-sm font-semibold text-gray-800">
                        {{ $editId ? 'Edit' : 'New' }} {{ $tab === 'rules' ? 'issue rules' : 'USSD script' }}
                    </p>
                    @if ($editId && ($editing = $items->firstWhere('id', $editId)) && $editing->used->isNotEmpty())
                        <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-700">
                            <i class="bx bx-link"></i> Used by {{ $editing->used->count() }} action(s) — saving changes them all. Only one should change? Duplicate it.
                        </p>
                    @endif
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Name <span class="text-red-500">*</span></label>
                        <input wire:model="name" type="text" placeholder="{{ $tab === 'rules' ? 'bKash errors' : 'GP postpaid recharge' }}" class="{{ $input }}">
                        @error('name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        @if ($tab === 'rules')
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">When the screen says … <span class="text-red-500">*</span></label>
                            <div wire:key="rules-editor-library-{{ $editId ?? 'new' }}">
                                @include('livewire.admin.services.partials.rules-editor', ['model' => 'json'])
                            </div>
                            @error('json') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        @else
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Steps <span class="text-red-500">*</span></label>
                            <div wire:key="steps-editor-library-{{ $editId ?? 'new' }}">
                                @include('livewire.admin.services.partials.steps-editor', ['model' => 'json'])
                            </div>
                            @error('json') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        @endif
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Note</label>
                        <input wire:model="note" type="text" placeholder="Optional" class="{{ $input }}">
                        @error('note') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                        @if ($editId)
                            <button wire:click="resetForm" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition">Cancel edit</button>
                        @endif
                        <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition">{{ $editId ? 'Save changes' : 'Save to library' }}</button>
                    </div>
                </form>
            @endcan
        </div>
    @endif
</div>
