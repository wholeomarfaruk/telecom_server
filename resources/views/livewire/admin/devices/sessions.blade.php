<div x-data x-init="$store.pageName = { name: 'Signed-in Sessions', slug: 'device-sessions' }">

    {{-- Panel filter --}}
    <div class="grid grid-cols-3 gap-3 mb-6">
        @foreach (['' => ['All sessions', 'text-gray-800', 'all'], 'admin' => ['Admin panel', 'text-indigo-600', 'admin'], 'customer' => ['Customer panel', 'text-emerald-600', 'customer']] as $key => [$label, $color, $count])
            <button type="button" wire:click="$set('panel', '{{ $key }}')"
                class="text-left bg-white rounded-xl border px-4 py-3 transition {{ $panel === $key ? 'border-indigo-400 ring-1 ring-indigo-400' : 'border-gray-200 hover:border-gray-300' }}">
                <p class="text-xs text-gray-400">{{ $label }}</p>
                <p class="text-xl font-semibold mt-0.5 {{ $color }}">{{ number_format($counts[$count]) }}</p>
            </button>
        @endforeach
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <div class="relative flex-1 min-w-[220px]">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input wire:model.live.debounce.300ms="search" type="text" placeholder="Search user, email, IP…"
                    class="w-full pl-9 pr-3 py-2 text-sm rounded-lg border border-gray-300 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            </div>
            <p class="text-xs text-gray-400">Log out ends that session right away; "remember me" on that user's browsers stops working too.</p>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/40">
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">User</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Panel</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Device</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">IP</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Last active</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wide">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($rows as $row)
                        @php $lastActive = \Illuminate\Support\Carbon::createFromTimestamp($row->last_activity); @endphp
                        <tr wire:key="session-{{ md5($row->id) }}" class="hover:bg-gray-50/50 transition align-top">
                            <td class="px-5 py-3">
                                <span class="block text-sm text-gray-700">{{ $row->user->name }}</span>
                                <span class="block text-xs text-gray-400">{{ $row->user->email }}</span>
                            </td>
                            <td class="px-5 py-3">
                                @if ($row->panel === 'admin')
                                    <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-indigo-50 text-indigo-600">Admin</span>
                                @elseif ($row->panel === 'customer')
                                    <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-emerald-50 text-emerald-600">Customer</span>
                                @else
                                    <span class="text-xs text-gray-400">—</span>
                                @endif
                                @if ($row->is_current)
                                    <span class="block text-xs text-amber-600 mt-1">This browser (you)</span>
                                @endif
                            </td>
                            <td class="px-5 py-3">
                                @if ($row->device)
                                    <a href="{{ route('admin.devices.show', $row->device) }}" class="block text-sm text-gray-700 hover:text-indigo-600">{{ $row->device->label() }}</a>
                                @else
                                    <span class="block text-sm text-gray-700">{{ $row->agent ?? 'Unknown' }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-sm text-gray-500 font-mono">{{ $row->ip_address ?? '—' }}</td>
                            <td class="px-5 py-3">
                                <span class="text-sm text-gray-500" title="{{ local_time($lastActive)?->format('d M Y, h:i A') }}">{{ $lastActive->diffForHumans() }}</span>
                            </td>
                            <td class="px-5 py-3">
                                @can('device.manage')
                                    <div class="flex items-center justify-end gap-1.5">
                                        @unless ($row->is_current)
                                            <button type="button"
                                                @click="Swal.fire({ title: 'Log out this session?', text: @js($row->user->name . ' will be signed out on this device.'), icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Log out' })
                                                    .then(r => { if (r.isConfirmed) $wire.logout(@js($row->id)) })"
                                                class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-red-600 bg-red-50 rounded-lg hover:bg-red-100 transition">
                                                <i class="bx bx-log-out"></i> Log out
                                            </button>
                                        @endunless
                                        <button type="button" title="Log out from every device (except this browser)"
                                            @click="Swal.fire({ title: 'Log out from all devices?', text: @js('Every session of ' . $row->user->name . ' ends (except this browser).'), icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Log out all' })
                                                .then(r => { if (r.isConfirmed) $wire.logoutAll({{ $row->user->id }}) })"
                                            class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-gray-600 bg-gray-100 rounded-lg hover:bg-gray-200 transition">
                                            All
                                        </button>
                                    </div>
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-5 py-16 text-center">
                                <i class="bx bx-log-in-circle text-4xl text-gray-300"></i>
                                <p class="text-sm font-semibold text-gray-700 mt-2">No signed-in sessions</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
