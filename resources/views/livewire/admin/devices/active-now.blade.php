<div x-data="{
        timer: null,
        init() {
            this.$store.pageName = { name: 'Active Now', slug: 'devices-active' };
            this.timer = setInterval(() => { if (this.$wire.live && document.visibilityState === 'visible') this.$wire.$refresh(); }, 15000);
        },
        destroy() { clearInterval(this.timer); },
    }">

    <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
        <div class="flex items-center gap-2">
            <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 animate-pulse"></span>
            <h1 class="text-lg font-semibold text-gray-900">Active now</h1>
            <span class="text-xs text-gray-400">— seen within the last {{ $minutes }} minutes · {{ number_format($guestCount) }} guest device(s)</span>
        </div>
        <label class="inline-flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-600 cursor-pointer">
            <input type="checkbox" wire:model.live="live" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
            Auto-refresh (15s)
        </label>
    </div>

    <div class="flex items-center gap-1 mb-5 border-b border-gray-200">
        @foreach (['users' => ['Users', $userCount], 'devices' => ['Devices', $deviceCount], 'ips' => ['IP addresses', $ipCount]] as $key => [$label, $count])
            <button type="button" wire:click="$set('tab', '{{ $key }}')"
                class="px-4 py-2.5 text-sm font-medium border-b-2 transition flex items-center gap-2 {{ $tab === $key ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-gray-500 hover:text-gray-700' }}">
                {{ $label }}
                <span class="inline-flex items-center justify-center min-w-5 h-5 px-1 rounded-full text-xs font-semibold {{ $tab === $key ? 'bg-indigo-100 text-indigo-600' : 'bg-gray-100 text-gray-500' }}">{{ $count }}</span>
            </button>
        @endforeach
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <div class="relative flex-1 min-w-[200px]">
                <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input wire:model.live.debounce.300ms="search" type="text"
                    placeholder="{{ $tab === 'users' ? 'Search name or email…' : ($tab === 'ips' ? 'Search IP…' : 'Search browser, OS, brand, IP…') }}"
                    class="w-full pl-9 pr-3 py-2 text-sm rounded-lg border border-gray-300 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            </div>
            @if ($tab === 'users')
                <select wire:model.live="role" class="text-sm rounded-lg border border-gray-300 px-3 py-2 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                    <option value="">All roles</option>
                    @foreach ($roles as $roleName)
                        <option value="{{ $roleName }}">{{ ucfirst($roleName) }}</option>
                    @endforeach
                </select>
            @endif
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                @if ($tab === 'users')
                    <thead>
                        <tr class="border-b border-gray-100 bg-gray-50/40">
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">User</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Role</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Active devices</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Last active</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($users as $u)
                            <tr wire:key="u-{{ $u->id }}" class="hover:bg-gray-50/50">
                                <td class="px-5 py-3">
                                    <div class="flex items-center gap-3">
                                        <img src="{{ $u->avatarUrl() }}" alt="" class="w-8 h-8 rounded-full object-cover">
                                        <div>
                                            <p class="text-sm font-medium text-gray-800">{{ $u->name }}</p>
                                            <p class="text-xs text-gray-400">{{ $u->email }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-5 py-3 text-sm text-gray-600">{{ $u->roles->pluck('name')->join(', ') ?: '—' }}</td>
                                <td class="px-5 py-3">
                                    <a href="{{ route('admin.devices.index', ['userId' => $u->id, 'filterStatus' => 'active']) }}" class="text-sm text-indigo-600 hover:text-indigo-700">{{ $u->devices_count }} device(s)</a>
                                </td>
                                <td class="px-5 py-3 text-sm text-emerald-600">{{ \Illuminate\Support\Carbon::parse($u->devices_max_last_active_at)->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-5 py-14 text-center text-sm text-gray-400">No signed-in users active right now.</td></tr>
                        @endforelse
                    </tbody>
                @elseif ($tab === 'devices')
                    <thead>
                        <tr class="border-b border-gray-100 bg-gray-50/40">
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Device</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">User</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">IP address</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Last active</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($devices as $d)
                            <tr wire:key="d-{{ $d->id }}" class="hover:bg-gray-50/50">
                                <td class="px-5 py-3">
                                    <a href="{{ route('admin.devices.show', $d) }}" class="flex items-center gap-2 text-sm text-gray-800 hover:text-indigo-600">
                                        <i class="bx {{ $d->icon() }} text-lg text-gray-400"></i> {{ $d->label() }}
                                    </a>
                                </td>
                                <td class="px-5 py-3 text-sm text-gray-600">{{ $d->user?->name ?? 'Guest' }}</td>
                                <td class="px-5 py-3 text-sm text-gray-500 font-mono">{{ $d->ip_address ?? '—' }}</td>
                                <td class="px-5 py-3 text-sm text-emerald-600">{{ $d->last_active_at?->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-5 py-14 text-center text-sm text-gray-400">No devices active right now.</td></tr>
                        @endforelse
                    </tbody>
                @else
                    <thead>
                        <tr class="border-b border-gray-100 bg-gray-50/40">
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">IP address</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Device</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wide">Hits</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Last seen</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($ips as $ip)
                            <tr wire:key="ip-{{ $ip->id }}" class="hover:bg-gray-50/50">
                                <td class="px-5 py-3 text-sm text-gray-800 font-mono">{{ $ip->ip_address }}</td>
                                <td class="px-5 py-3 text-sm">
                                    @if ($ip->device)
                                        <a href="{{ route('admin.devices.show', $ip->device) }}" class="text-gray-700 hover:text-indigo-600">{{ $ip->device->label() }}</a>
                                        <span class="text-xs text-gray-400">· {{ $ip->device->user?->name ?? 'Guest' }}</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-sm text-gray-600 text-right">{{ number_format($ip->hits) }}</td>
                                <td class="px-5 py-3 text-sm text-emerald-600">{{ $ip->last_seen_at?->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-5 py-14 text-center text-sm text-gray-400">No IP addresses active right now.</td></tr>
                        @endforelse
                    </tbody>
                @endif
            </table>
        </div>

        @php $page = $users ?? $devices ?? $ips; @endphp
        @if ($page && $page->hasPages())
            <div class="px-5 py-3 border-t border-gray-100">{{ $page->links() }}</div>
        @endif
    </div>
</div>
