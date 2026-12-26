<div x-data x-init="$store.pageName = { name: 'Device Access Requests', slug: 'device-access' }">

    {{-- Approval switch --}}
    <div class="flex flex-wrap items-center justify-between gap-4 mb-6 bg-white rounded-2xl border border-gray-200 px-5 py-4">
        <div class="min-w-0">
            <p class="text-sm font-semibold text-gray-800">Require device approval</p>
            <p class="text-xs text-gray-400 mt-0.5">
                When on, a device you did not approve opens nothing: no page, no login, no app. Superadmins too.
                Approve না করলে সেই device এ কিছুই খুলবে না।
            </p>
        </div>
        @can('device_access.manage')
            <button wire:click="toggleRequired" type="button" title="{{ $required ? 'Turn off' : 'Turn on' }}"
                class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors {{ $required ? 'bg-indigo-500' : 'bg-gray-300' }}">
                <span class="inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform {{ $required ? 'translate-x-6' : 'translate-x-1' }}"></span>
            </button>
        @else
            <span class="text-xs font-medium {{ $required ? 'text-emerald-600' : 'text-gray-400' }}">{{ $required ? 'On' : 'Off' }}</span>
        @endcan
    </div>

    {{-- Status tabs --}}
    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-6">
        @foreach ([
            'pending' => ['Pending', 'text-amber-600'],
            'approved' => ['Approved', 'text-emerald-600'],
            'rejected' => ['Rejected', 'text-red-500'],
            'revoked' => ['Revoked', 'text-gray-500'],
        ] as $key => [$label, $color])
            <button type="button" wire:click="$set('status', '{{ $key }}')"
                class="text-left bg-white rounded-xl border px-4 py-3 transition {{ $status === $key ? 'border-indigo-400 ring-1 ring-indigo-400' : 'border-gray-200 hover:border-gray-300' }}">
                <p class="text-xs text-gray-400">{{ $label }}</p>
                <p class="text-xl font-semibold mt-0.5 {{ $color }}">{{ number_format($counts[$key] ?? 0) }}</p>
            </button>
        @endforeach
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <div class="relative flex-1 min-w-[220px]">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input wire:model.live.debounce.300ms="search" type="text" placeholder="Search user, device, IP…"
                    class="w-full pl-9 pr-3 py-2 text-sm rounded-lg border border-gray-300 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            </div>
            <select wire:model.live="source" class="text-sm rounded-lg border border-gray-300 px-3 py-2 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                <option value="">Browser + app</option>
                <option value="web">Browser</option>
                <option value="app">Android app</option>
            </select>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/40">
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Request</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">User</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Device</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">IP</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">{{ $status === 'pending' ? 'Last attempt' : 'Decided' }}</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wide">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($requests as $request)
                        <tr wire:key="approval-{{ $request->id }}" class="hover:bg-gray-50/50 transition align-top">
                            <td class="px-5 py-3">
                                <span class="block text-sm font-medium text-gray-800">#{{ $request->id }}</span>
                                <span class="inline-flex items-center gap-1 mt-1 px-2 py-0.5 rounded-full text-xs font-medium {{ $request->source === 'app' ? 'bg-indigo-50 text-indigo-600' : 'bg-gray-100 text-gray-600' }}">
                                    <i class="bx {{ $request->source === 'app' ? 'bx-mobile-alt' : 'bx-globe' }}"></i>
                                    {{ $request->source === 'app' ? 'Android app' : 'Browser' }}
                                </span>
                                @if ($request->request_count > 1)
                                    <span class="block text-xs text-gray-400 mt-1">{{ $request->request_count }} attempts</span>
                                @endif
                            </td>
                            <td class="px-5 py-3">
                                <span class="block text-sm text-gray-700">{{ $request->user?->name ?? $request->request_meta['name'] ?? $request->device?->user?->name ?? '—' }}</span>
                                <span class="block text-xs text-gray-400">{{ $request->user?->email ?? 'Whole browser' }}</span>
                            </td>
                            <td class="px-5 py-3">
                                @if ($request->device)
                                    @can('device.view')
                                        <a href="{{ route('admin.devices.show', $request->device) }}" class="block text-sm text-gray-700 hover:text-indigo-600">{{ $request->device->label() }}</a>
                                    @else
                                        <span class="block text-sm text-gray-700">{{ $request->device->label() }}</span>
                                    @endcan
                                    <span class="block text-xs text-gray-400 font-mono">{{ \Illuminate\Support\Str::limit($request->device->fingerprint, 13, '…') }}</span>
                                @else
                                    <span class="text-xs text-gray-400">Removed</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-sm text-gray-500 font-mono">{{ $request->request_ip ?? '—' }}</td>
                            <td class="px-5 py-3">
                                @if ($status === 'pending')
                                    <span class="text-sm text-gray-500" title="{{ local_time($request->last_requested_at)?->format('d M Y, h:i A') }}">{{ $request->last_requested_at?->diffForHumans() ?? '—' }}</span>
                                @else
                                    <span class="block text-sm text-gray-500" title="{{ local_time($request->decided_at)?->format('d M Y, h:i A') }}">{{ $request->decided_at?->diffForHumans() ?? '—' }}</span>
                                    <span class="block text-xs text-gray-400">{{ $request->decidedBy?->name }}</span>
                                @endif
                                @if ($request->note)
                                    <span class="block text-xs text-gray-400 mt-1 italic">“{{ $request->note }}”</span>
                                @endif
                            </td>
                            <td class="px-5 py-3">
                                @can('device_access.manage')
                                    <div class="flex items-center justify-end gap-1.5">
                                        @if ($request->status !== 'approved')
                                            <button type="button" wire:click="approve({{ $request->id }})"
                                                class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700 transition">
                                                <i class="bx bx-check"></i> Approve
                                            </button>
                                        @endif
                                        @if ($request->status === 'pending')
                                            <button type="button"
                                                @click="Swal.fire({ title: 'Reject this device?', input: 'text', inputPlaceholder: 'Reason (optional)', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Reject' })
                                                    .then(r => { if (r.isConfirmed) $wire.reject({{ $request->id }}, r.value || null) })"
                                                class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-red-600 bg-red-50 rounded-lg hover:bg-red-100 transition">
                                                <i class="bx bx-x"></i> Reject
                                            </button>
                                        @endif
                                        @if ($request->status === 'approved')
                                            <button type="button"
                                                @click="Swal.fire({ title: 'Revoke access?', text: 'Nothing opens on this device any more.', input: 'text', inputPlaceholder: 'Reason (optional)', icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Revoke' })
                                                    .then(r => { if (r.isConfirmed) $wire.revoke({{ $request->id }}, r.value || null) })"
                                                class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-red-600 bg-red-50 rounded-lg hover:bg-red-100 transition">
                                                <i class="bx bx-block"></i> Revoke
                                            </button>
                                        @endif
                                    </div>
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-5 py-16 text-center">
                                <i class="bx bx-shield-quarter text-4xl text-gray-300"></i>
                                <p class="text-sm font-semibold text-gray-700 mt-2">No {{ $status }} requests</p>
                                <p class="text-xs text-gray-400 mt-0.5">A new browser or app shows here when it asks for approval.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($requests->hasPages())
            <div class="px-5 py-3 border-t border-gray-100">{{ $requests->links() }}</div>
        @endif
    </div>
</div>
