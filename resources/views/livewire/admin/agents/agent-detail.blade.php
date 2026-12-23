@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $device = $agent->device;
    $health = $agent->meta['health'] ?? [];
@endphp
<div x-data x-init="$store.pageName = { name: 'Phone: {{ addslashes($agent->nickname) }}', slug: 'agent-detail' }" @unless ($simModal || $servicesModal || $smsModal) wire:poll.5s @endunless>

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
        <div class="flex items-center gap-3 min-w-0">
            <a href="{{ route('admin.agents.index') }}"
                class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-500 bg-white border border-gray-200 hover:bg-gray-50 transition shrink-0">
                <i class="bx bx-arrow-back"></i>
            </a>
            <span class="w-11 h-11 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
                <i class="bx bx-mobile-alt text-2xl"></i>
            </span>
            <div class="min-w-0">
                <h1 class="text-lg font-semibold text-gray-900 truncate">{{ $agent->nickname }}</h1>
                <p class="text-xs text-gray-400">
                    @if ($agent->isOnline())
                        <span class="text-emerald-600 font-medium">● Online</span>
                    @else
                        Last seen {{ $agent->last_seen_at?->diffForHumans() ?? 'never' }}
                    @endif
                    · {{ trim(($device?->device_brand ?? '') . ' ' . ($device?->device_model ?? '')) ?: 'Unknown phone' }}
                </p>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <span class="inline-flex items-center px-3 py-1 rounded-full bg-white border border-gray-200">
                @include('livewire.admin.agents.partials.socket-badge', ['live' => $live])
            </span>
            <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium {{ $agent->statusColor() }}">{{ ucfirst($agent->status) }}</span>
            @if ($agent->jobsPaused())
                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-medium bg-amber-50 text-amber-700" title="Paused {{ $agent->jobs_paused_at->diffForHumans() }} {{ $agent->jobs_paused_by ? 'by ' . ($agent->jobsPausedBy?->name ?? 'an admin') : 'from the phone' }}">
                    <i class="bx bx-pause-circle"></i> Jobs paused
                </span>
            @endif
            @can('agent.manage')
                @if ($agent->status === 'approved')
                    <button wire:click="toggleJobsPaused" type="button"
                        class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium rounded-lg transition {{ $agent->jobsPaused() ? 'text-white bg-emerald-600 hover:bg-emerald-700' : 'text-amber-700 bg-amber-50 border border-amber-200 hover:bg-amber-100' }}"
                        title="{{ $agent->jobsPaused() ? 'Send it jobs again' : 'No new jobs go to this phone; jobs already on it finish' }}">
                        <i class="bx {{ $agent->jobsPaused() ? 'bx-play' : 'bx-pause-circle' }}"></i> {{ $agent->jobsPaused() ? 'Resume jobs' : 'Pause jobs' }}
                    </button>
                @endif
                @if ($agent->status !== 'approved')
                    <button wire:click="approve" type="button"
                        class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700 transition">
                        <i class="bx bx-check"></i> Approve
                    </button>
                @endif
                @if ($agent->status === 'pending')
                    <button type="button"
                        @click="Swal.fire({ title: 'Reject this phone?', input: 'text', inputPlaceholder: 'Reason (optional)', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Reject' })
                            .then(r => { if (r.isConfirmed) $wire.reject(r.value || null) })"
                        class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-red-600 bg-red-50 rounded-lg hover:bg-red-100 transition">
                        <i class="bx bx-x"></i> Reject
                    </button>
                @elseif ($agent->status === 'approved')
                    <button type="button"
                        @click="Swal.fire({ title: 'Disable this phone?', text: 'It stops receiving actions until approved again.', input: 'text', inputPlaceholder: 'Reason (optional)', icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Disable' })
                            .then(r => { if (r.isConfirmed) $wire.disable(r.value || null) })"
                        class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-red-600 bg-red-50 rounded-lg hover:bg-red-100 transition">
                        <i class="bx bx-pause"></i> Disable
                    </button>
                @endif
            @endcan
        </div>
    </div>

    @if ($agent->status_note)
        <div class="mb-6 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700">{{ $agent->status_note }}</div>
    @endif

    <div class="grid xl:grid-cols-3 gap-6">

        {{-- Device info --}}
        <div class="bg-white rounded-2xl shadow-sm border border-gray-200 p-5 space-y-4 xl:col-span-1">
            <h2 class="text-sm font-semibold text-gray-800">Device</h2>

            @can('agent.manage')
                <form wire:submit.prevent="saveNickname" class="flex gap-2">
                    <input wire:model="nickname" type="text" class="{{ $input }}" placeholder="Nickname">
                    <button type="submit" class="px-3 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition">Save</button>
                </form>
                @error('nickname') <p class="text-xs text-red-500 -mt-2">{{ $message }}</p> @enderror
            @endcan

            <dl class="grid grid-cols-3 gap-y-2 text-sm">
                <dt class="text-gray-400">Phone</dt>
                <dd class="col-span-2 text-gray-700">{{ trim(($device?->device_brand ?? '') . ' ' . ($device?->device_model ?? '')) ?: '—' }}</dd>
                <dt class="text-gray-400">Android</dt>
                <dd class="col-span-2 text-gray-700">{{ $device?->os_version ?? '—' }}</dd>
                <dt class="text-gray-400">App</dt>
                <dd class="col-span-2 text-gray-700">{{ $agent->app_version ?? '—' }}</dd>
                <dt class="text-gray-400">Signed in</dt>
                <dd class="col-span-2 text-gray-700">{{ $agent->user?->name ?? '—' }}</dd>
                <dt class="text-gray-400">IP</dt>
                <dd class="col-span-2 text-gray-700 font-mono">{{ $device?->ip_address ?? '—' }}</dd>
                @if ($health)
                    <dt class="text-gray-400">Battery</dt>
                    <dd class="col-span-2 text-gray-700">{{ isset($health['battery']) ? $health['battery'] . '%' : '—' }}{{ ! empty($health['charging']) ? ' · charging' : '' }}</dd>
                    <dt class="text-gray-400">Network</dt>
                    <dd class="col-span-2 text-gray-700">{{ $health['network'] ?? '—' }}</dd>
                @endif
                <dt class="text-gray-400">Device key</dt>
                <dd class="col-span-2 text-gray-700 font-mono text-xs break-all">
                    {{ $agent->public_key_fingerprint ? strtoupper(implode('-', str_split(substr($agent->public_key_fingerprint, 0, 16), 4))) : 'not sent' }}
                </dd>
                @if ($agent->decided_at)
                    <dt class="text-gray-400">Decided</dt>
                    <dd class="col-span-2 text-gray-700">{{ $agent->decidedBy?->name }} · {{ $agent->decided_at->diffForHumans() }}</dd>
                @endif
            </dl>
            @if ($device)
                @can('device.view')
                    <a href="{{ route('admin.devices.show', $device) }}" class="inline-flex items-center gap-1 text-xs font-medium text-indigo-600 hover:text-indigo-800">
                        <i class="bx bx-link-external"></i> Device record
                    </a>
                @endcan
            @endif
        </div>

        {{-- SIMs --}}
        <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden xl:col-span-2">
            <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100">
                <div>
                    <h2 class="text-sm font-semibold text-gray-800">SIMs</h2>
                    <p class="text-xs text-gray-400 mt-0.5">The number you register must match the number set in the app for the same slot.</p>
                </div>
                @can('agent.manage')
                    <button wire:click="openSim" type="button"
                        class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition">
                        <i class="bx bx-plus"></i> Add SIM
                    </button>
                @endcan
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full">
                    <thead>
                        <tr class="border-b border-gray-100 bg-gray-50/40">
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Slot</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Registered</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">App reports</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Match</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Wallets</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wide"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($sims as $sim)
                            <tr wire:key="sim-{{ $sim->id }}" class="align-top {{ $sim->is_active ? '' : 'opacity-60' }}">
                                <td class="px-5 py-3">
                                    <span class="block text-sm font-semibold text-gray-800">SIM {{ $sim->slot }}</span>
                                    @if ($sim->label)
                                        <span class="block text-xs text-gray-400">{{ $sim->label }}</span>
                                    @endif
                                    @unless ($sim->is_active)
                                        <span class="block text-xs text-gray-400">Disabled</span>
                                    @endunless
                                    @if ($sim->sms_enabled)
                                        <span class="inline-flex items-center gap-1 mt-1 px-1.5 py-0.5 rounded text-xs font-medium bg-sky-50 text-sky-600"><i class="bx bx-message-rounded-dots"></i> SMS on</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3">
                                    <span class="block text-sm font-mono text-gray-700">{{ $sim->msisdn ?? '—' }}</span>
                                    <span class="block text-xs text-gray-400">{{ $operators[$sim->operator] ?? '' }}</span>
                                </td>
                                <td class="px-5 py-3">
                                    @if ($sim->present_in_device)
                                        <span class="block text-sm font-mono text-gray-700">{{ $sim->reported_msisdn ?? 'no number' }}</span>
                                        <span class="block text-xs text-gray-400">{{ $sim->reported_carrier }}</span>
                                    @else
                                        <span class="text-xs text-gray-400">{{ $sim->reported_at ? 'Not in device' : 'Not reported yet' }}</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium {{ $sim->matchColor() }}">{{ $sim->matchLabel() }}</span>
                                    @if ($sim->setRelation('agentDevice', $agent)->isUsable())
                                        <span class="block text-xs text-emerald-600 mt-1">Ready</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3">
                                    <div class="flex flex-wrap gap-1">
                                        @forelse ($sim->serviceAssignments as $assignment)
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium {{ $assignment->is_active ? 'bg-indigo-50 text-indigo-600' : 'bg-gray-100 text-gray-400 line-through' }}">
                                                @if ($assignment->service?->logoUrl())
                                                    <img src="{{ $assignment->service->logoUrl() }}" alt="" class="w-4 h-4 rounded object-contain">
                                                @endif
                                                {{ $assignment->service?->name }}
                                                @if ($assignment->account_kind) <span class="text-gray-400">{{ \App\Models\AgentSimService::KINDS[$assignment->account_kind] ?? '' }}</span> @endif
                                                @if ($assignment->balance !== null) <span class="text-emerald-600">৳{{ number_format((float) $assignment->balance, 2) }}</span> @endif
                                                @if ($assignment->hasPin()) <i class="bx bx-lock-alt" title="PIN set"></i>
                                                @elseif ($assignment->service?->pin_required) <i class="bx bx-error-circle text-red-500" title="PIN missing"></i> @endif
                                            </span>
                                        @empty
                                            @if (($removedWallets[$sim->id] ?? collect())->isEmpty())
                                                <span class="text-xs text-gray-400">None</span>
                                            @endif
                                        @endforelse
                                        @foreach ($removedWallets[$sim->id] ?? [] as $gone)
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs bg-gray-50 text-gray-400 border border-dashed border-gray-200"
                                                title="Removed {{ local_time($gone->removed_at)?->format('d M Y') }}: history kept, not our own number">
                                                {{ $gone->service?->name }} · removed
                                            </span>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="px-5 py-3">
                                    <div class="grid grid-cols-3 gap-1 w-max ml-auto">
                                        <button wire:click="openServices({{ $sim->id }})" type="button" title="Wallets & balance"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                            <i class="bx bx-grid-alt text-lg"></i>
                                        </button>
                                        @can('agent.manage')
                                            <button wire:click="toggleSms({{ $sim->id }})" type="button" title="{{ $sim->sms_enabled ? 'Turn SMS off' : 'Allow sending SMS from this SIM' }}"
                                                class="w-8 h-8 inline-flex items-center justify-center rounded-lg transition {{ $sim->sms_enabled ? 'text-sky-600 bg-sky-50 hover:bg-sky-100' : 'text-gray-400 hover:bg-sky-50 hover:text-sky-600' }}">
                                                <i class="bx bx-message-rounded-dots text-lg"></i>
                                            </button>
                                            <button wire:click="openSms({{ $sim->id }})" type="button" title="Send an SMS from this SIM"
                                                class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-sky-50 hover:text-sky-600 transition">
                                                <i class="bx bx-send text-lg"></i>
                                            </button>
                                            <button wire:click="openSim({{ $sim->slot }})" type="button" title="{{ $sim->msisdn ? 'Edit SIM' : 'Register this SIM' }}"
                                                class="w-8 h-8 inline-flex items-center justify-center rounded-lg transition {{ $sim->msisdn ? 'text-gray-400 hover:bg-indigo-50 hover:text-indigo-600' : 'text-amber-600 bg-amber-50 hover:bg-amber-100' }}">
                                                <i class="bx {{ $sim->msisdn ? 'bx-edit' : 'bx-plus-circle' }} text-lg"></i>
                                            </button>
                                            <button wire:click="toggleSim({{ $sim->id }})" type="button" title="{{ $sim->is_active ? 'Disable' : 'Enable' }}"
                                                class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 transition">
                                                <i class="bx {{ $sim->is_active ? 'bx-pause-circle' : 'bx-play-circle' }} text-lg"></i>
                                            </button>
                                            <button type="button" title="Remove"
                                                @click="Swal.fire({ title: 'Remove SIM {{ $sim->slot }}?', text: 'Its PINs are dropped. Wallets with history are kept as removed (not our own numbers any more), so old transactions stay right.', icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Remove' })
                                                    .then(r => { if (r.isConfirmed) $wire.deleteSim({{ $sim->id }}) })"
                                                class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                                <i class="bx bx-trash text-lg"></i>
                                            </button>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-5 py-12 text-center">
                                    <i class="bx bx-sim-card text-4xl text-gray-300"></i>
                                    <p class="text-sm font-semibold text-gray-700 mt-2">No SIMs yet</p>
                                    <p class="text-xs text-gray-400 mt-0.5">SIMs appear when the app reports them, or add one yourself.</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- WebSocket --}}
    <div class="mt-6 bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 border-b border-gray-100">
            <div>
                <h2 class="text-sm font-semibold text-gray-800">WebSocket messages</h2>
                <p class="text-xs text-gray-400 mt-0.5">
                    Channel <span class="font-mono">private-phone.{{ $agent->id }}</span> · the app answers every message with <span class="font-mono">app-received</span>. No answer → sent again, then Failed.
                </p>
            </div>
            @can('agent.manage')
                <button wire:click="sendPing" type="button" @disabled($agent->status !== 'approved')
                    class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition disabled:opacity-50 disabled:cursor-not-allowed">
                    <i class="bx bx-broadcast"></i> Send test ping
                </button>
            @endcan
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/40">
                        <th class="px-5 py-2.5 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Time</th>
                        <th class="px-5 py-2.5 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Dir</th>
                        <th class="px-5 py-2.5 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Type</th>
                        <th class="px-5 py-2.5 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">msg_id</th>
                        <th class="px-5 py-2.5 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($messages as $message)
                        <tr wire:key="msg-{{ $message->id }}" class="text-sm">
                            <td class="px-5 py-2 text-gray-500 whitespace-nowrap" title="{{ local_time($message->created_at)?->format('d M Y, h:i:s A') }}">{{ local_time($message->created_at)?->format('h:i:s A') }}</td>
                            <td class="px-5 py-2">
                                <i class="bx {{ $message->direction === 'out' ? 'bx-up-arrow-alt text-indigo-500' : 'bx-down-arrow-alt text-emerald-500' }}" title="{{ $message->direction === 'out' ? 'Server → app' : 'App → server' }}"></i>
                            </td>
                            <td class="px-5 py-2 font-mono text-gray-700">{{ $message->type }}</td>
                            <td class="px-5 py-2 font-mono text-xs text-gray-400 select-all">{{ $message->msg_id }}</td>
                            <td class="px-5 py-2">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium {{ $message->statusColor() }}">{{ $message->statusLabel() }}</span>
                                @if ($message->direction === 'out')
                                    <span class="text-xs text-gray-400 ml-1">
                                        × {{ $message->attempts }}
                                        @if ($message->acked_at) · {{ $message->ack_via }} {{ number_format($message->sent_at ? $message->acked_at->diffInMilliseconds($message->sent_at, true) : 0) }} ms @endif
                                    </span>
                                @endif
                                @if ($message->error)
                                    <span class="block text-xs text-red-500 mt-0.5">{{ \Illuminate\Support\Str::limit($message->error, 120) }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-5 py-8 text-center text-sm text-gray-400">No messages yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Send SMS modal --}}
    <div x-cloak x-data="{ open: @entangle('smsModal') }" x-show="open" x-transition
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-md max-h-[90vh] bg-white rounded-2xl shadow-2xl overflow-y-auto">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                <div>
                    <h2 class="text-base font-semibold text-gray-900">Send SMS from SIM {{ $smsSim?->slot }}</h2>
                    <p class="text-xs text-gray-400 font-mono">{{ $smsSim?->msisdn }}</p>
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
                    <p class="text-xs text-gray-400 mt-1"><span x-text="n"></span> characters · costs SIM balance</p>
                    @error('smsText') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <p class="text-xs text-gray-400">Status shows under SMS Configuration → Logs (queued → sent / failed).</p>
                <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                    <button @click="open = false" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition">Cancel</button>
                    <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition inline-flex items-center gap-1.5"><i class="bx bx-send"></i> Send</button>
                </div>
            </form>
        </div>
    </div>

    {{-- SIM modal --}}
    <div x-cloak x-data="{ open: @entangle('simModal') }" x-show="open" x-transition
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-md max-h-[90vh] bg-white rounded-2xl shadow-2xl overflow-y-auto">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                <h2 class="text-base font-semibold text-gray-900">{{ $simIsNew ? 'Register SIM' : 'Edit SIM ' . $simSlot }}</h2>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 transition">
                    <i class="bx bx-x text-xl"></i>
                </button>
            </div>
            <form wire:submit.prevent="saveSim" class="px-6 py-5 space-y-4">
                <div class="grid grid-cols-3 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Slot <span class="text-red-500">*</span></label>
                        <select wire:model="simSlot" @disabled($simSlotLocked) class="{{ $input }} disabled:bg-gray-100">
                            @foreach (range(1, (int) config('agents.max_sims', 4)) as $slot)
                                <option value="{{ $slot }}">SIM {{ $slot }}</option>
                            @endforeach
                        </select>
                        @error('simSlot') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="col-span-2">
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Number <span class="text-red-500">*</span></label>
                        <input wire:model="simMsisdn" type="text" placeholder="01XXXXXXXXX" class="{{ $input }} font-mono">
                        @error('simMsisdn') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Operator</label>
                    <select wire:model="simOperator" class="{{ $input }}">
                        <option value="">—</option>
                        @foreach ($operators as $key => $name)
                            <option value="{{ $key }}">{{ $name }}</option>
                        @endforeach
                    </select>
                    @error('simOperator') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Label</label>
                    <input wire:model="simLabel" type="text" placeholder="e.g. bKash SIM" class="{{ $input }}">
                </div>
                <label class="flex items-center gap-2 text-sm text-gray-700">
                    <input wire:model="simActive" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"> Active
                </label>
                <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                    <button @click="open = false" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition">Cancel</button>
                    <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition">Save</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Services modal --}}
    <div x-cloak x-data="{ open: @entangle('servicesModal') }" x-show="open" x-transition
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-2xl max-h-[90vh] bg-white rounded-2xl shadow-2xl overflow-y-auto">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                <div>
                    <h2 class="text-base font-semibold text-gray-900">Wallets on SIM {{ $servicesSim?->slot }}</h2>
                    <p class="text-xs text-gray-400 font-mono">{{ $servicesSim?->msisdn ?? $servicesSim?->reported_msisdn }}</p>
                </div>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 transition">
                    <i class="bx bx-x text-xl"></i>
                </button>
            </div>

            <div class="px-6 py-4">
                @if ($servicesSim && ! $servicesSim->setRelation('agentDevice', $agent)->isUsable())
                    <div class="mb-4 rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-700">
                        This SIM can't be used yet: it must be active, its number must match the app, and the phone must be approved.
                    </div>
                @endif

                <div class="divide-y divide-gray-100 border border-gray-100 rounded-xl">
                    @forelse ($servicesSim?->serviceAssignments ?? [] as $assignment)
                        <div wire:key="assignment-{{ $assignment->id }}" class="flex items-center justify-between gap-3 px-4 py-3 {{ $assignmentId === $assignment->id ? 'bg-indigo-50/50' : '' }}">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-gray-800">
                                    {{ $assignment->service?->name }}
                                    @unless ($assignment->is_active) <span class="text-xs text-gray-400 font-normal">(off)</span> @endunless
                                    <span class="ml-2 text-sm {{ $assignment->balance !== null ? 'text-emerald-600' : 'text-amber-600 font-normal text-xs' }}"
                                        title="{{ $assignment->balance_updated_at ? 'Updated ' . local_time($assignment->balance_updated_at)->format('d M, h:i A') . ' (' . $assignment->balance_source . ')' : '' }}">
                                        {{ $assignment->balance !== null ? '৳' . number_format((float) $assignment->balance, 2) : 'balance unknown' }}
                                    </span>
                                </p>
                                <p class="text-xs {{ $assignment->service?->pin_required && ! $assignment->hasPin() ? 'text-red-500' : 'text-gray-400' }}">
                                    @if ($assignment->service?->pin_required)
                                        PIN {{ $assignment->hasPin() ? 'set ' . $assignment->pin_set_at?->diffForHumans() : 'missing — set it to use this service' }}
                                    @else
                                        No PIN needed
                                    @endif
                                    @if ($assignment->account_kind) · <b class="font-medium text-gray-600">{{ \App\Models\AgentSimService::KINDS[$assignment->account_kind] ?? $assignment->account_kind }}</b> @endif
                                    @if ($assignment->account_number) · wallet {{ $assignment->account_number }} @endif
                                    @if ($assignment->daily_limit !== null) · limit {{ number_format((float) $assignment->daily_limit, 2) }}/day @endif
                                </p>
                                @foreach ($limitsOf($assignment) as $l)
                                    <p class="text-xs {{ $l['full'] ? 'text-red-600' : 'text-gray-500' }}">
                                        <i class="bx bx-tachometer"></i> {{ $l['label'] }}:
                                        @if ($l['limits']['day'] !== null) today ৳{{ number_format($l['used']['day'], 2) }} / {{ number_format($l['limits']['day'], 2) }} @endif
                                        @if ($l['limits']['month'] !== null) · month ৳{{ number_format($l['used']['month'], 2) }} / {{ number_format($l['limits']['month'], 2) }} @endif
                                        @if ($l['limits']['day_count'] !== null) · {{ $l['used']['day_count'] }}/{{ $l['limits']['day_count'] }} tx today @endif
                                        @if ($l['limits']['month_count'] !== null) · {{ $l['used']['month_count'] }}/{{ $l['limits']['month_count'] }} tx month @endif
                                        @if ($l['full']) <b>· limit reached</b> @endif
                                    </p>
                                @endforeach
                            </div>
                            @can('agent.manage')
                                <div class="flex items-center gap-1 shrink-0">
                                    <button wire:click="editAssignment({{ $assignment->id }})" type="button" title="Edit"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                        <i class="bx bx-edit text-lg"></i>
                                    </button>
                                    <button wire:click="removeAssignment({{ $assignment->id }})" wire:confirm="{{ (float) $assignment->balance > 0 ? 'This wallet still has ৳' . number_format((float) $assignment->balance, 2) . '. Move it to another SIM first. ' : '' }}Remove {{ $assignment->service?->name }} from this SIM? Its history stays. It is no longer our own number, and its PIN is dropped. You can add it back later." type="button" title="Remove (history kept)"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                        <i class="bx bx-trash text-lg"></i>
                                    </button>
                                </div>
                            @endcan
                        </div>
                    @empty
                        <p class="px-4 py-6 text-center text-sm text-gray-400">No wallets on this SIM yet.</p>
                    @endforelse
                </div>

                @if ($servicesSim && ($removedWallets[$servicesSim->id] ?? collect())->isNotEmpty())
                    <div class="mt-3 rounded-xl border border-dashed border-gray-200">
                        <p class="px-4 pt-3 text-xs font-medium text-gray-500">Removed (history kept, not our own numbers)</p>
                        @foreach ($removedWallets[$servicesSim->id] as $gone)
                            <div wire:key="removed-{{ $gone->id }}" class="flex items-center justify-between gap-3 px-4 py-2.5">
                                <p class="text-sm text-gray-500">
                                    {{ $gone->service?->name }}
                                    @if ($gone->account_number) <span class="text-xs font-mono text-gray-400">{{ $gone->account_number }}</span> @endif
                                    <span class="text-xs text-gray-400">· removed {{ local_time($gone->removed_at)?->format('d M Y') }}</span>
                                </p>
                                @can('agent.manage')
                                    <button wire:click="addBackAssignment({{ $gone->id }})" type="button"
                                        class="shrink-0 inline-flex items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-700 hover:bg-indigo-100">
                                        <i class="bx bx-undo"></i> Add back
                                    </button>
                                @endcan
                            </div>
                        @endforeach
                    </div>
                @endif

                @can('agent.manage')
                    <form wire:submit.prevent="saveAssignment" class="mt-5 space-y-4 rounded-xl border border-gray-200 p-4">
                        <p class="text-sm font-semibold text-gray-800">{{ $assignmentId ? 'Edit wallet account' : 'Add a wallet to this SIM' }}</p>
                        <div class="grid sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Wallet <span class="text-red-500">*</span></label>
                                <select wire:model.live="assignServiceId" class="{{ $input }}">
                                    <option value="">Choose…</option>
                                    @foreach ($allServices as $service)
                                        <option value="{{ $service->id }}">{{ $service->name }}{{ $service->is_active ? '' : ' (inactive)' }}</option>
                                    @endforeach
                                </select>
                                @error('assignServiceId') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Wallet / account number</label>
                                <input wire:model="assignAccount" type="text" placeholder="Same as SIM if blank" class="{{ $input }} font-mono">
                                @error('assignAccount') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Account is</label>
                                <div class="flex gap-2">
                                    @foreach (['' => 'Not set'] + \App\Models\AgentSimService::KINDS as $value => $label)
                                        <label class="flex-1 cursor-pointer">
                                            <input wire:model="assignKind" type="radio" value="{{ $value }}" class="peer sr-only">
                                            <span class="block text-center rounded-lg border border-gray-300 px-3 py-2 text-sm peer-checked:border-indigo-500 peer-checked:bg-indigo-50 peer-checked:text-indigo-700">{{ $label }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                <p class="text-xs text-gray-400 mt-1">Cash in runs on an agent account, agent cashout on a personal one.</p>
                                @error('assignKind') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            @if (! $selectedService || $selectedService->pin_required)
                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5">
                                        PIN @if ($selectedService?->pin_required) <span class="text-red-500">*</span> @endif
                                    </label>
                                    <input wire:model="assignPin" type="password" inputmode="numeric" autocomplete="new-password"
                                        @if ($selectedService?->pin_length) maxlength="{{ $selectedService->pin_length }}" @endif
                                        placeholder="{{ $assignmentId ? 'Leave blank to keep current' : ($selectedService?->pinHint() ?? 'Choose a service first') }}" class="{{ $input }} font-mono">
                                    @error('assignPin') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                    <p class="text-xs text-gray-400 mt-1">Stored encrypted. It is never shown again, to anyone.</p>
                                </div>
                            @else
                                <div class="text-xs text-gray-400 self-center"><i class="bx bx-lock-open-alt"></i> {{ $selectedService->name }} doesn't use a PIN.</div>
                            @endif
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Daily limit <span class="text-gray-400 font-normal">(all it sends)</span></label>
                                <input wire:model="assignLimit" type="number" step="0.01" min="0" placeholder="No limit" class="{{ $input }}">
                                @error('assignLimit') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">Balance (৳)</label>
                                <input wire:model="assignBalance" type="number" step="0.01" min="0" placeholder="Unknown" class="{{ $input }}">
                                @error('assignBalance') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                <p class="text-xs text-gray-400 mt-1">The phone also updates it (app-balance).</p>
                            </div>
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-medium text-gray-600 mb-1.5">This SIM's own limits <span class="text-gray-400 font-normal">(only if different from the wallet action's; one per line)</span></label>
                                <textarea wire:model="assignLimits" rows="2" spellcheck="false" placeholder="send_money: 25000/day, 200000/month&#10;*: 300000/month, 100 tx/month" class="{{ $input }} font-mono text-xs"></textarea>
                                @error('assignLimits') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                                <p class="text-xs text-gray-400 mt-1">Group (send_money, cash_out, payment …) or the action code. <code>*</code> = everything this SIM sends.</p>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-4">
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input wire:model="assignActive" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"> Active
                            </label>
                            @if ($assignmentId)
                                <label class="flex items-center gap-2 text-sm text-red-600">
                                    <input wire:model="assignClearPin" type="checkbox" class="rounded border-gray-300 text-red-600 focus:ring-red-500"> Remove stored PIN
                                </label>
                            @endif
                        </div>
                        <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                            @if ($assignmentId)
                                <button wire:click="resetAssignForm" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition">Cancel edit</button>
                            @endif
                            <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition">
                                {{ $assignmentId ? 'Save changes' : 'Add' }}
                            </button>
                        </div>
                    </form>
                @endcan
            </div>
        </div>
    </div>
</div>
