<div x-data x-init="$store.pageName = { name: 'Phones', slug: 'agents' }" wire:poll.5s>

    @can('agent.manage')
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
            <p class="text-sm text-gray-500">Phones that run USSD jobs, and staff phones signed in to the app.</p>
            <button type="button" wire:click="openPair" class="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">
                <i class="bx bx-qr-scan"></i> Pair phone (QR)
            </button>
        </div>

        {{-- Phones that scanned a QR and wait for an admin --}}
        @foreach ($awaitingPairings as $waiting)
            <div wire:key="await-{{ $waiting->id }}" class="flex flex-wrap items-center gap-3 mb-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3">
                <i class="bx bx-mobile-alt text-2xl text-amber-600"></i>
                <div class="flex-1 min-w-[200px] text-sm">
                    <p class="font-medium text-gray-900">{{ $waiting->phoneLabel() }} scanned a QR</p>
                    <p class="text-xs text-gray-500">
                        Signs in as <b>{{ $waiting->user?->name }}</b> · {{ $waiting->service_phone ? 'runs jobs' : 'no jobs' }}
                        · IP {{ $waiting->scanned_ip }} · {{ $waiting->scanned_at?->diffForHumans() }} · QR by {{ $waiting->creator?->name ?? '—' }}
                    </p>
                </div>
                <button type="button" wire:click="rejectPairing({{ $waiting->id }})" wire:confirm="Reject this phone?" class="px-3 py-1.5 text-sm font-medium text-red-600 bg-white border border-red-200 rounded-lg hover:bg-red-50">Reject</button>
                <button type="button" wire:click="approvePairing({{ $waiting->id }})" class="px-3 py-1.5 text-sm font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700"><i class="bx bx-check"></i> Approve</button>
            </div>
        @endforeach
    @endcan

    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-6">
        @foreach ($stats as [$label, $value, $color, $key])
            <button type="button" wire:click="$set('status', '{{ $status === $key ? '' : $key }}')"
                class="text-left bg-white rounded-xl border px-4 py-3 transition {{ $status === $key ? 'border-indigo-400 ring-1 ring-indigo-400' : 'border-gray-200 hover:border-gray-300' }}">
                <p class="text-xs text-gray-400">{{ $label }}</p>
                <p class="text-xl font-semibold mt-0.5 {{ $color }}">{{ number_format($value) }}</p>
            </button>
        @endforeach
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <div class="relative flex-1 min-w-[220px]">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input wire:model.live.debounce.300ms="search" type="text" placeholder="Search nickname, SIM number, phone model, user…"
                    class="w-full pl-9 pr-3 py-2 text-sm rounded-lg border border-gray-300 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            </div>
            <select wire:model.live="status" class="text-sm rounded-lg border border-gray-300 px-3 py-2 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                <option value="">All phones</option>
                <option value="pending">Pending</option>
                <option value="approved">Approved</option>
                <option value="rejected">Rejected</option>
                <option value="disabled">Disabled</option>
                <option value="online">Online now</option>
                <option value="alerts">SIM alerts</option>
                <option value="deleted">Deleted</option>
            </select>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/40">
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Phone</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">SIMs</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Signed in as</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Connection</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Status</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wide">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($agents as $agent)
                        <tr wire:key="agent-{{ $agent->id }}" class="hover:bg-gray-50/50 transition align-top">
                            <td class="px-5 py-3">
                                <a @unless ($agent->trashed()) href="{{ route('admin.agents.show', $agent) }}" @endunless class="flex items-center gap-3 group">
                                    <span class="w-9 h-9 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
                                        <i class="bx bx-mobile-alt text-lg"></i>
                                    </span>
                                    <span class="min-w-0">
                                        <span class="block text-sm font-medium text-gray-800 group-hover:text-indigo-600">{{ $agent->nickname }}</span>
                                        <span class="block text-xs text-gray-400">{{ trim(($agent->device?->device_brand ?? '') . ' ' . ($agent->device?->device_model ?? '')) ?: 'Unknown phone' }} · app {{ $agent->app_version ?? '?' }}</span>
                                    </span>
                                </a>
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex flex-col gap-1">
                                    @forelse ($agent->sims as $sim)
                                        <span class="inline-flex items-center gap-1.5 text-xs">
                                            <span class="font-medium text-gray-500">SIM {{ $sim->slot }}</span>
                                            <span class="font-mono text-gray-700">{{ $sim->msisdn ?? $sim->reported_msisdn ?? '—' }}</span>
                                            <span class="px-1.5 py-0.5 rounded-full font-medium {{ $sim->matchColor() }}">{{ $sim->matchLabel() }}</span>
                                        </span>
                                    @empty
                                        <span class="text-xs text-gray-400">No SIMs reported</span>
                                    @endforelse
                                </div>
                            </td>
                            <td class="px-5 py-3">
                                <span class="block text-sm text-gray-700">{{ $agent->user?->name ?? '—' }}</span>
                                <span class="block text-xs text-gray-400">{{ $agent->user?->email }}</span>
                            </td>
                            <td class="px-5 py-3">
                                @include('livewire.admin.agents.partials.socket-badge', ['live' => $connectedIds === null ? null : in_array($agent->id, $connectedIds, true)])
                                <span class="block text-xs text-gray-400 mt-1">Last seen {{ $agent->last_seen_at?->diffForHumans() ?? 'never' }}</span>
                            </td>
                            <td class="px-5 py-3">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium {{ $agent->statusColor() }}">{{ $agent->trashed() ? 'Deleted' : ucfirst($agent->status) }}</span>
                                @if ($agent->jobsPaused())
                                    <span class="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-full text-xs font-medium bg-amber-50 text-amber-700"><i class="bx bx-pause-circle"></i> Jobs paused</span>
                                    <span class="block text-xs text-gray-400 mt-1">{{ $agent->jobs_paused_by ? 'by ' . ($agent->jobsPausedBy?->name ?? 'an admin') : 'from the phone' }} · {{ $agent->jobs_paused_at->diffForHumans() }}</span>
                                @endif
                                @if ($agent->trashed())
                                    <span class="block text-xs text-gray-400 mt-1">{{ $agent->deleted_at->diffForHumans() }}</span>
                                @elseif ($agent->status_note)
                                    <span class="block text-xs text-gray-400 mt-1 italic">{{ $agent->status_note }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex items-center justify-end gap-1.5">
                                    @if ($agent->trashed())
                                        @can('agent.manage')
                                            <button type="button" wire:click="restore({{ $agent->id }})"
                                                class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-indigo-700 bg-indigo-50 rounded-lg hover:bg-indigo-100 transition">
                                                <i class="bx bx-undo"></i> Restore
                                            </button>
                                        @endcan
                                    @else
                                    @can('agent.manage')
                                        @if ($agent->status !== 'approved')
                                            <button type="button" wire:click="approve({{ $agent->id }})"
                                                class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700 transition">
                                                <i class="bx bx-check"></i> Approve
                                            </button>
                                        @endif
                                        @if ($agent->status === 'pending')
                                            <button type="button"
                                                @click="Swal.fire({ title: 'Reject this phone?', input: 'text', inputPlaceholder: 'Reason (optional)', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Reject' })
                                                    .then(r => { if (r.isConfirmed) $wire.reject({{ $agent->id }}, r.value || null) })"
                                                class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-red-600 bg-red-50 rounded-lg hover:bg-red-100 transition">
                                                <i class="bx bx-x"></i> Reject
                                            </button>
                                        @elseif ($agent->status === 'approved')
                                            <button type="button" wire:click="toggleJobsPaused({{ $agent->id }})"
                                                title="{{ $agent->jobsPaused() ? 'Send it jobs again' : 'No new jobs go to this phone; jobs already on it finish' }}"
                                                class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium rounded-lg transition {{ $agent->jobsPaused() ? 'text-white bg-emerald-600 hover:bg-emerald-700' : 'text-amber-700 bg-amber-50 hover:bg-amber-100' }}">
                                                <i class="bx {{ $agent->jobsPaused() ? 'bx-play' : 'bx-pause-circle' }}"></i> {{ $agent->jobsPaused() ? 'Resume' : 'Pause' }}
                                            </button>
                                            <button type="button"
                                                @click="Swal.fire({ title: 'Disable this phone?', text: 'It stops receiving actions until approved again.', input: 'text', inputPlaceholder: 'Reason (optional)', icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Disable' })
                                                    .then(r => { if (r.isConfirmed) $wire.disable({{ $agent->id }}, r.value || null) })"
                                                class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-red-600 bg-red-50 rounded-lg hover:bg-red-100 transition">
                                                <i class="bx bx-pause"></i> Disable
                                            </button>
                                        @endif
                                    @endcan
                                    <a href="{{ route('admin.agents.show', $agent) }}" title="Manage SIMs & services"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                        <i class="bx bx-cog text-lg"></i>
                                    </a>
                                    @can('agent.manage')
                                        <button type="button" title="Delete phone"
                                            @click="Swal.fire({ title: @js('Delete ' . $agent->nickname . '?'), text: @js(\App\Livewire\Admin\Agents\AgentList::deleteWarning($agent)), icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Delete' })
                                                .then(r => { if (r.isConfirmed) $wire.delete({{ $agent->id }}) })"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                            <i class="bx bx-trash text-lg"></i>
                                        </button>
                                    @endcan
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-5 py-16 text-center">
                                <i class="bx bx-mobile-vibration text-4xl text-gray-300"></i>
                                <p class="text-sm font-semibold text-gray-700 mt-2">{{ $status === 'deleted' ? 'No deleted phones' : 'No phones yet' }}</p>
                                <p class="text-xs text-gray-400 mt-0.5">A phone appears here after it signs in to the app (approved device) and is registered for services.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($agents->hasPages())
            <div class="px-5 py-3 border-t border-gray-100">{{ $agents->links() }}</div>
        @endif
    </div>

    {{-- Pair phone (QR) --}}
    @if ($pairModal)
        @php $input = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500'; @endphp
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
            <div class="w-full max-w-md max-h-[90vh] bg-white rounded-2xl shadow-2xl overflow-y-auto">
                <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                    <div>
                        <h2 class="text-base font-semibold text-gray-900">Pair phone (QR)</h2>
                        <p class="text-xs text-gray-400">Sign the app in without email and password</p>
                    </div>
                    <button wire:click="closePair" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100"><i class="bx bx-x text-xl"></i></button>
                </div>

                <div class="px-6 py-5 space-y-4">
                    @if (! $pairing)
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Signs in as</label>
                            <select wire:model="pairUserId" class="{{ $input }}">
                                @foreach ($pairUsers as $u)
                                    <option value="{{ $u->id }}">{{ $u->name }}{{ $u->id === auth()->id() ? ' (you)' : '' }} · {{ $u->email }}</option>
                                @endforeach
                            </select>
                            <p class="text-xs text-gray-400 mt-1">A work account, or your own for your own phone.</p>
                            @error('pairUserId') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <label class="flex items-start gap-2 cursor-pointer">
                            <input wire:model="pairServicePhone" type="checkbox" class="mt-0.5 rounded border-gray-300 text-indigo-600">
                            <span class="text-sm text-gray-700">Runs jobs (service phone)
                                <span class="block text-xs text-gray-400">Approved as a service phone when it registers, no second approval. Untick for a phone that only signs in.</span></span>
                        </label>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Server address in the QR</label>
                            <input wire:model="pairServer" type="text" class="{{ $input }} font-mono">
                            <p class="text-xs text-gray-400 mt-1">The address the phone can reach (on the local network e.g. http://192.168.0.104:8000).</p>
                            @error('pairServer') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                            <button wire:click="closePair" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Cancel</button>
                            <button wire:click="createPair" type="button" class="px-5 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 inline-flex items-center gap-1.5"><i class="bx bx-qr"></i> Make QR</button>
                        </div>
                    @elseif ($pairQr)
                        <div class="flex justify-center">
                            <div class="p-3 bg-white rounded-xl border border-gray-200">{!! $pairQr !!}</div>
                        </div>
                        <div class="text-center text-sm text-gray-600 space-y-1">
                            <p>Open the app → <b>Scan QR</b>. Signs in as <b>{{ $pairing->user?->name }}</b>{{ $pairing->service_phone ? ', runs jobs' : '' }}.</p>
                            <p class="text-xs text-gray-400">One use only · expires {{ $pairing->expires_at->diffForHumans() }} · <span class="font-mono">{{ $pairServer }}</span></p>
                        </div>
                    @elseif ($pairing->status === \App\Models\PhonePairing::SCANNED && ! $pairing->isExpired())
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm space-y-1">
                            <p class="font-medium text-gray-900"><i class="bx bx-mobile-alt"></i> {{ $pairing->phoneLabel() }} scanned it</p>
                            <p class="text-xs text-gray-500">Signs in as <b>{{ $pairing->user?->name }}</b> · IP {{ $pairing->scanned_ip }} · {{ $pairing->scanned_at?->diffForHumans() }}</p>
                            <p class="text-xs text-gray-500">Is this the phone you mean? Approve only then.</p>
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" wire:click="rejectPairing({{ $pairing->id }})" class="px-4 py-2.5 text-sm font-medium text-red-600 bg-white border border-red-200 rounded-lg hover:bg-red-50">Reject</button>
                            <button type="button" wire:click="approvePairing({{ $pairing->id }})" class="px-4 py-2.5 text-sm font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700"><i class="bx bx-check"></i> Approve</button>
                        </div>
                    @elseif (in_array($pairing->status, [\App\Models\PhonePairing::APPROVED, \App\Models\PhonePairing::USED], true))
                        <div class="text-center py-4 space-y-2">
                            <i class="bx bx-check-circle text-5xl text-emerald-500"></i>
                            <p class="text-sm font-medium text-gray-900">{{ $pairing->status === \App\Models\PhonePairing::USED ? 'The phone is signed in' : 'Approved — the phone signs in in a few seconds' }}</p>
                            @if ($pairing->service_phone)
                                <p class="text-xs text-gray-400">It shows in this list once it registers its SIMs.</p>
                            @endif
                        </div>
                        <div class="flex justify-end"><button wire:click="closePair" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Close</button></div>
                    @else
                        <div class="text-center py-4 space-y-2">
                            <i class="bx bx-error-circle text-5xl text-gray-300"></i>
                            <p class="text-sm text-gray-600">{{ $pairing->status === \App\Models\PhonePairing::REJECTED ? 'Rejected.' : 'This QR expired.' }}</p>
                        </div>
                        <div class="flex justify-end gap-2">
                            <button wire:click="closePair" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Close</button>
                            <button wire:click="openPair" type="button" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">New QR</button>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
