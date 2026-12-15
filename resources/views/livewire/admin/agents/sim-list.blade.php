@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
@endphp
<div x-data x-init="$store.pageName = { name: 'All SIMs', slug: 'sims' }" @unless ($smsModal) wire:poll.10s @endunless>

    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-6">
        @foreach ($stats as [$label, $value, $color, $key])
            <button type="button" wire:click="$set('filter', '{{ $filter === $key ? '' : $key }}')"
                class="text-left bg-white rounded-xl border px-4 py-3 transition {{ $filter === $key && $key !== '' ? 'border-indigo-400 ring-1 ring-indigo-400' : 'border-gray-200 hover:border-gray-300' }}">
                <p class="text-xs text-gray-400">{{ $label }}</p>
                <p class="text-xl font-semibold mt-0.5 {{ $color }}">{{ number_format($value) }}</p>
            </button>
        @endforeach
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <div class="relative flex-1 min-w-[200px]">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input wire:model.live.debounce.300ms="search" type="text" placeholder="Search number or label…"
                    class="w-full pl-9 pr-3 py-2 text-sm rounded-lg border border-gray-300 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            </div>
            <select wire:model.live="phone" class="text-sm rounded-lg border border-gray-300 px-3 py-2">
                <option value="">All phones</option>
                @foreach ($phones as $p)
                    <option value="{{ $p->id }}">{{ $p->nickname }}</option>
                @endforeach
            </select>
            <select wire:model.live="operator" class="text-sm rounded-lg border border-gray-300 px-3 py-2">
                <option value="">All operators</option>
                @foreach ($operators as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/40">
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">SIM</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Phone</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Status</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Wallets · balance</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wide"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($sims as $sim)
                        @php $isLive = $live !== null && in_array($sim->agent_device_id, $live, true); @endphp
                        <tr wire:key="sim-{{ $sim->id }}" class="hover:bg-gray-50/50 transition align-top {{ $sim->is_active ? '' : 'opacity-60' }}">
                            <td class="px-5 py-3">
                                <span class="block text-sm font-mono font-medium text-gray-800">{{ $sim->msisdn ?? $sim->reported_msisdn ?? '—' }}</span>
                                <span class="block text-xs text-gray-400">
                                    {{ $operators[$sim->operator] ?? ($sim->reported_carrier ?: 'Unknown operator') }}
                                    @if ($sim->label) · {{ $sim->label }} @endif
                                </span>
                            </td>
                            <td class="px-5 py-3">
                                <a href="{{ route('admin.agents.show', $sim->agent_device_id) }}" class="block text-sm text-gray-700 hover:text-indigo-600">{{ $sim->agentDevice?->nickname }}</a>
                                <span class="inline-flex items-center gap-1.5 text-xs {{ $isLive ? 'text-emerald-600' : 'text-gray-400' }}">
                                    <span class="w-1.5 h-1.5 rounded-full {{ $isLive ? 'bg-emerald-500' : 'bg-gray-300' }}"></span>
                                    {{ $isLive ? 'Live' : 'Not connected' }} · SIM {{ $sim->slot }}
                                </span>
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex flex-wrap gap-1">
                                    <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ $sim->matchColor() }}">{{ $sim->matchLabel() }}</span>
                                    @unless ($sim->is_active)
                                        <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-500">Off</span>
                                    @endunless
                                    @if ($sim->sms_enabled)
                                        <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-sky-50 text-sky-600">SMS on</span>
                                    @endif
                                </div>
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex flex-col gap-1">
                                    @forelse ($sim->serviceAssignments as $account)
                                        <span class="inline-flex items-center gap-1.5 text-xs {{ $account->is_active ? 'text-gray-700' : 'text-gray-400 line-through' }}">
                                            @if ($account->service?->logoUrl())
                                                <img src="{{ $account->service->logoUrl() }}" alt="" class="w-4 h-4 rounded object-contain">
                                            @endif
                                            <span class="font-medium">{{ $account->service?->name }}</span>
                                            <span class="{{ $account->balance !== null ? 'text-emerald-600' : 'text-amber-600' }}">
                                                {{ $account->balance !== null ? '৳' . number_format((float) $account->balance, 2) : 'balance ?' }}
                                            </span>
                                            @if ($account->service?->pin_required && ! $account->hasPin())
                                                <i class="bx bx-error-circle text-red-500" title="PIN missing"></i>
                                            @endif
                                        </span>
                                    @empty
                                        <span class="text-xs text-gray-400">No wallet</span>
                                    @endforelse
                                </div>
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex items-center justify-end gap-1">
                                    @can('agent.manage')
                                        <button wire:click="toggleSms({{ $sim->id }})" type="button" title="{{ $sim->sms_enabled ? 'Turn SMS off' : 'Allow sending SMS from this SIM' }}"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg transition {{ $sim->sms_enabled ? 'text-sky-600 bg-sky-50 hover:bg-sky-100' : 'text-gray-400 hover:bg-sky-50 hover:text-sky-600' }}">
                                            <i class="bx bx-message-rounded-dots text-lg"></i>
                                        </button>
                                        <button wire:click="openSms({{ $sim->id }})" type="button" title="Send an SMS from this SIM"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-sky-50 hover:text-sky-600 transition">
                                            <i class="bx bx-send text-lg"></i>
                                        </button>
                                        <button wire:click="toggleActive({{ $sim->id }})" type="button" title="{{ $sim->is_active ? 'Disable' : 'Enable' }}"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 transition">
                                            <i class="bx {{ $sim->is_active ? 'bx-pause-circle' : 'bx-play-circle' }} text-lg"></i>
                                        </button>
                                    @endcan
                                    <a href="{{ route('admin.agents.show', $sim->agent_device_id) }}" title="Open phone (wallets, PIN, balance)"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                        <i class="bx bx-cog text-lg"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-5 py-16 text-center">
                                <i class="bx bx-sim-card text-4xl text-gray-300"></i>
                                <p class="text-sm font-semibold text-gray-700 mt-2">No SIMs</p>
                                <p class="text-xs text-gray-400 mt-0.5">SIMs appear when a phone reports them, or add one on the phone page.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($sims->hasPages())
            <div class="px-5 py-3 border-t border-gray-100">{{ $sims->links() }}</div>
        @endif
    </div>

    {{-- Send SMS --}}
    <div x-cloak x-data="{ open: @entangle('smsModal') }" x-show="open" x-transition
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-md max-h-[90vh] bg-white rounded-2xl shadow-2xl overflow-y-auto">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                <div>
                    <h2 class="text-base font-semibold text-gray-900">Send SMS from {{ $smsSim?->msisdn }}</h2>
                    <p class="text-xs text-gray-400">{{ $smsSim?->agentDevice?->nickname }} · SIM {{ $smsSim?->slot }}</p>
                </div>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 transition">
                    <i class="bx bx-x text-xl"></i>
                </button>
            </div>
            <form wire:submit.prevent="sendSms" class="px-6 py-5 space-y-4">
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">To <span class="text-red-500">*</span></label>
                    <input wire:model="smsTo" type="text" placeholder="01XXXXXXXXX" class="{{ $input }} font-mono">
                    @error('smsTo') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div x-data="{ n: 0 }">
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Message <span class="text-red-500">*</span></label>
                    <textarea wire:model="smsText" x-on:input="n = $event.target.value.length" rows="4" maxlength="1000" class="{{ $input }}"></textarea>
                    <p class="text-xs text-gray-400 mt-1"><span x-text="n"></span> characters</p>
                    @error('smsText') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                    <button @click="open = false" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition">Cancel</button>
                    <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition inline-flex items-center gap-1.5"><i class="bx bx-send"></i> Send</button>
                </div>
            </form>
        </div>
    </div>
</div>
