<div x-data x-init="$store.pageName = { name: 'Devices', slug: 'devices' }">

    {{-- Stats --}}
    <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 mb-6">
        @foreach ([
            ['Total devices', $totalCount, 'text-gray-800', ''],
            ['Active now', $activeCount, 'text-emerald-600', 'active'],
            ['Signed in', $signedInCount, 'text-indigo-600', 'signed_in'],
            ['Trusted', $trustedCount, 'text-emerald-600', 'trusted'],
            ['Blocked', $blockedCount, 'text-red-500', 'blocked'],
        ] as [$label, $value, $color, $status])
            <button type="button" wire:click="$set('filterStatus', '{{ $status }}')"
                class="text-left bg-white rounded-xl border px-4 py-3 transition {{ $filterStatus === $status && $status !== '' ? 'border-indigo-400 ring-1 ring-indigo-400' : 'border-gray-200 hover:border-gray-300' }}">
                <p class="text-xs text-gray-400">{{ $label }}</p>
                <p class="text-xl font-semibold mt-0.5 {{ $color }}">{{ number_format($value) }}</p>
            </button>
        @endforeach
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">

        {{-- Toolbar --}}
        <div class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <div class="relative flex-1 min-w-[220px]">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input wire:model.live.debounce.300ms="search" type="text" placeholder="Search browser, OS, brand, IP, user…"
                    class="w-full pl-9 pr-3 py-2 text-sm rounded-lg border border-gray-300 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            </div>
            <select wire:model.live="filterType" class="text-sm rounded-lg border border-gray-300 px-3 py-2 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                <option value="">All types</option>
                @foreach ($deviceTypes as $type)
                    <option value="{{ $type }}">{{ ucfirst($type) }}</option>
                @endforeach
            </select>
            <select wire:model.live="filterStatus" class="text-sm rounded-lg border border-gray-300 px-3 py-2 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                <option value="">All statuses</option>
                <option value="active">Active now</option>
                <option value="inactive">Offline</option>
                <option value="signed_in">Signed in</option>
                <option value="guest">Guests</option>
                <option value="trusted">Trusted</option>
                <option value="blocked">Blocked</option>
            </select>
            @if ($filterUser)
                <span class="inline-flex items-center gap-1.5 rounded-full bg-indigo-100 text-indigo-700 px-3 py-1 text-xs font-medium">
                    {{ $filterUser->name }}
                    <button type="button" wire:click="$set('userId', '')" aria-label="Remove user filter">✕</button>
                </span>
            @endif
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/40">
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Device</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">User</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">IP address</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Last active</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Status</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wide">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($devices as $device)
                        @php $active = $device->isActive(); @endphp
                        <tr wire:key="device-{{ $device->id }}" class="hover:bg-gray-50/50 transition">
                            <td class="px-5 py-3">
                                <a href="{{ route('admin.devices.show', $device) }}" class="flex items-center gap-3 group">
                                    <span class="w-9 h-9 rounded-lg bg-gray-100 text-gray-500 flex items-center justify-center shrink-0 group-hover:bg-indigo-50 group-hover:text-indigo-600">
                                        <i class="bx {{ $device->icon() }} text-lg"></i>
                                    </span>
                                    <span class="min-w-0">
                                        <span class="block text-sm font-medium text-gray-800 group-hover:text-indigo-600">
                                            {{ $device->browser ?? 'Unknown browser' }} {{ $device->browser_version ? '· ' . \Illuminate\Support\Str::before($device->browser_version, '.') : '' }}
                                        </span>
                                        <span class="block text-xs text-gray-400">
                                            {{ $device->operating_system ?? 'Unknown OS' }} {{ $device->os_version }}
                                            · {{ ucfirst($device->device_type) }}{{ $device->device_brand ? ' · ' . $device->device_brand . ' ' . $device->device_model : '' }}
                                        </span>
                                    </span>
                                </a>
                            </td>
                            <td class="px-5 py-3">
                                @if ($device->user)
                                    <button type="button" wire:click="$set('userId', '{{ $device->user_id }}')" class="text-left">
                                        <span class="block text-sm text-gray-700 hover:text-indigo-600">{{ $device->user->name }}</span>
                                        <span class="block text-xs text-gray-400">{{ $device->user->email }}</span>
                                    </button>
                                @else
                                    <span class="text-xs text-gray-400">Guest</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-sm text-gray-500 font-mono">{{ $device->ip_address ?? '—' }}</td>
                            <td class="px-5 py-3">
                                @if ($active)
                                    <span class="inline-flex items-center gap-1.5 text-sm font-medium text-emerald-600">
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span> Active now
                                    </span>
                                @else
                                    <span class="text-sm text-gray-500" title="{{ local_time($device->last_active_at)?->format('d M Y, h:i A') }}">{{ $device->last_active_at?->diffForHumans() ?? '—' }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    @if ($device->is_trusted)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-emerald-50 text-emerald-600">Trusted</span>
                                    @endif
                                    @if ($device->is_blocked)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-50 text-red-500">Blocked</span>
                                    @endif
                                    @if (! $device->is_trusted && ! $device->is_blocked)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-500">Normal</span>
                                    @endif
                                </div>
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex items-center justify-end gap-1">
                                    <a href="{{ route('admin.devices.show', $device) }}" title="View details"
                                        class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-indigo-50 hover:text-indigo-600 transition">
                                        <i class="bx bx-show text-lg"></i>
                                    </a>
                                    @can('device.manage')
                                        <button wire:click="toggleTrusted({{ $device->id }})" type="button" title="{{ $device->is_trusted ? 'Untrust' : 'Trust' }}"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg transition {{ $device->is_trusted ? 'text-emerald-600 hover:bg-emerald-50' : 'text-gray-400 hover:bg-emerald-50 hover:text-emerald-600' }}">
                                            <i class="bx {{ $device->is_trusted ? 'bxs-check-shield' : 'bx-check-shield' }} text-lg"></i>
                                        </button>
                                    @endcan
                                    @can('device_block.manage')
                                        <button wire:click="toggleBlocked({{ $device->id }})" type="button" title="{{ $device->is_blocked ? 'Unblock' : 'Block from the website' }}"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg transition {{ $device->is_blocked ? 'text-red-500 hover:bg-red-50' : 'text-gray-400 hover:bg-red-50 hover:text-red-500' }}">
                                            <i class="bx bx-block text-lg"></i>
                                        </button>
                                    @endcan
                                    @can('device.manage')
                                        <button type="button" title="Remove"
                                            @click="Swal.fire({
                                                title: 'Remove device?',
                                                text: 'Its IP and visit history and its blocks are deleted too. The browser gets a new device record on its next visit.',
                                                icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Remove'
                                            }).then(r => { if (r.isConfirmed) $wire.deleteDevice({{ $device->id }}) })"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-500 transition">
                                            <i class="bx bx-trash text-lg"></i>
                                        </button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-5 py-16 text-center">
                                <i class="bx bx-devices text-4xl text-gray-300"></i>
                                <p class="text-sm font-semibold text-gray-700 mt-2">No devices found</p>
                                <p class="text-xs text-gray-400 mt-0.5">Devices are added automatically as people browse the site.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($devices->hasPages())
            <div class="px-5 py-3 border-t border-gray-100">{{ $devices->links() }}</div>
        @endif
    </div>
</div>
