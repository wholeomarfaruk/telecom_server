@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500';
    $active = $device->isActive();
@endphp
<div x-data x-init="$store.pageName = { name: 'Device #{{ $device->id }}', slug: 'device-detail' }">

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
        <div class="flex items-center gap-3 min-w-0">
            <a href="{{ route('admin.devices.index') }}"
                class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-500 bg-white border border-gray-200 hover:bg-gray-50 transition shrink-0">
                <i class="bx bx-arrow-back"></i>
            </a>
            <span class="w-11 h-11 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
                <i class="bx {{ $device->icon() }} text-2xl"></i>
            </span>
            <div class="min-w-0">
                <h1 class="text-lg font-semibold text-gray-900 truncate">{{ $device->label() }}</h1>
                <p class="text-xs text-gray-400">
                    @if ($active)
                        <span class="text-emerald-600 font-medium">● Active now</span>
                    @else
                        Last active {{ $device->last_active_at?->diffForHumans() ?? 'never' }}
                    @endif
                    · <span class="font-mono">{{ $device->fingerprint }}</span>
                </p>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($device->is_trusted)
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-emerald-50 text-emerald-600">Trusted</span>
            @endif
            @if ($isBlocked)
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-red-50 text-red-500">Blocked from website</span>
            @endif
            @can('request_monitor.view')
                <a href="{{ route('admin.request-monitor', ['tab' => 'requests', 'deviceId' => $device->id, 'period' => '7d']) }}"
                    class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-200 rounded-lg hover:bg-gray-50 transition">
                    <i class="bx bx-pulse"></i> Requests
                </a>
            @endcan
            @can('device.manage')
                <button wire:click="toggleTrusted" type="button"
                    class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-200 rounded-lg hover:bg-gray-50 transition">
                    <i class="bx bx-check-shield"></i> {{ $device->is_trusted ? 'Untrust' : 'Trust' }}
                </button>
            @endcan
            @can('device_block.manage')
                <button wire:click="openBlockModal" type="button"
                    class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-red-600 rounded-lg hover:bg-red-700 transition">
                    <i class="bx bx-block"></i> Add block
                </button>
            @endcan
        </div>
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="flex items-center gap-1 px-5 pt-3 border-b border-gray-100 overflow-x-auto">
            @foreach (['info' => 'Device info', 'ips' => 'IP addresses (' . $counts['ips'] . ')', 'visits' => 'Visited pages (' . number_format($counts['visits']) . ')', 'blocks' => 'Blocks'] as $key => $label)
                <button type="button" wire:click="$set('tab', '{{ $key }}')"
                    class="px-4 py-2.5 text-sm font-medium border-b-2 whitespace-nowrap transition {{ $tab === $key ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-gray-500 hover:text-gray-700' }}">
                    {{ $label }}
                </button>
            @endforeach
        </div>

        @if ($tab === 'info')
            <div class="p-6">
                <dl class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-8 gap-y-5">
                    @foreach ([
                        'Signed-in user' => $device->user ? $device->user->name . ' (' . $device->user->email . ')' : 'Guest',
                        'Device type' => ucfirst($device->device_type),
                        'Brand / model' => trim(($device->device_brand ?? '') . ' ' . ($device->device_model ?? '')) ?: '—',
                        'Operating system' => trim(($device->operating_system ?? '—') . ' ' . ($device->os_version ?? '')),
                        'Browser' => trim(($device->browser ?? '—') . ' ' . ($device->browser_version ?? '')),
                        'Screen' => $device->screen_resolution ? $device->screen_resolution . ($device->screen_density ? ' @' . $device->screen_density . 'x' : '') : '—',
                        'Language' => $device->language ?? '—',
                        'Timezone' => $device->timezone ?? '—',
                        'Last IP address' => $device->ip_address ?? '—',
                        'Last active' => $device->last_active_at ? local_time($device->last_active_at)->format('d M Y, h:i A') : '—',
                        'Last sign-in' => $device->last_login_at ? local_time($device->last_login_at)->format('d M Y, h:i A') : '—',
                        'First seen' => $device->created_at ? local_time($device->created_at)->format('d M Y, h:i A') : '—',
                    ] as $label => $value)
                        <div>
                            <dt class="text-xs font-medium text-gray-400 uppercase tracking-wide">{{ $label }}</dt>
                            <dd class="mt-1 text-sm text-gray-800 break-words">{{ $value }}</dd>
                        </div>
                    @endforeach
                    <div class="sm:col-span-2 lg:col-span-3">
                        <dt class="text-xs font-medium text-gray-400 uppercase tracking-wide">User agent</dt>
                        <dd class="mt-1 text-xs text-gray-600 font-mono break-all">{{ $device->user_agent ?? '—' }}</dd>
                    </div>
                    @if ($device->sec_ch_ua)
                        <div class="sm:col-span-2 lg:col-span-3">
                            <dt class="text-xs font-medium text-gray-400 uppercase tracking-wide">Sec-CH-UA</dt>
                            <dd class="mt-1 text-xs text-gray-600 font-mono break-all">{{ $device->sec_ch_ua }}</dd>
                        </div>
                    @endif
                </dl>
            </div>

        @elseif ($tab === 'ips')
            <div class="overflow-x-auto">
                <table class="min-w-full">
                    <thead>
                        <tr class="border-b border-gray-100 bg-gray-50/40">
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">IP address</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wide">Seen</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">First seen</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Last seen</th>
                            <th class="px-5 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($ipAddresses as $ip)
                            <tr wire:key="ip-{{ $ip->id }}" class="hover:bg-gray-50/50">
                                <td class="px-5 py-3 text-sm text-gray-800 font-mono">{{ $ip->ip_address }}</td>
                                <td class="px-5 py-3 text-sm text-gray-600 text-right">{{ number_format($ip->hits) }}×</td>
                                <td class="px-5 py-3 text-sm text-gray-500">{{ local_time($ip->first_seen_at)?->format('d M Y, h:i A') }}</td>
                                <td class="px-5 py-3 text-sm text-gray-500">{{ local_time($ip->last_seen_at)?->format('d M Y, h:i A') }}</td>
                                <td class="px-5 py-3 text-right">
                                    @can('device_block.manage')
                                        <button type="button" wire:click="openBlockModal('ip', '{{ $ip->ip_address }}')"
                                            class="px-2.5 py-1 text-xs font-medium text-red-600 bg-red-50 rounded-lg hover:bg-red-100">Block IP</button>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-5 py-14 text-center text-sm text-gray-400">No IP addresses recorded yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($ipAddresses->hasPages())
                <div class="px-5 py-3 border-t border-gray-100">{{ $ipAddresses->links() }}</div>
            @endif

        @elseif ($tab === 'visits')
            <div class="overflow-x-auto">
                <table class="min-w-full">
                    <thead>
                        <tr class="border-b border-gray-100 bg-gray-50/40">
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Page</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Status</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">IP address</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wide">Visited</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($visits as $visit)
                            <tr wire:key="visit-{{ $visit->id }}" class="hover:bg-gray-50/50 align-top">
                                <td class="px-5 py-3 max-w-xl">
                                    <p class="text-sm text-gray-800 font-mono break-all">{{ \Illuminate\Support\Str::after($visit->url, request()->getSchemeAndHttpHost()) ?: '/' }}</p>
                                    <p class="text-xs text-gray-400">
                                        {{ $visit->route_name ?? 'no route name' }}
                                        @if ($visit->content_type) · {{ $visit->content_type }}: {{ $visit->content_title ?? $visit->content_slug }} @endif
                                        @if ($visit->referer) · from {{ \Illuminate\Support\Str::limit($visit->referer, 60) }} @endif
                                    </p>
                                </td>
                                <td class="px-5 py-3">
                                    <span class="inline-flex px-2 py-0.5 rounded text-xs font-mono {{ $visit->status_code && $visit->status_code < 400 ? 'bg-emerald-50 text-emerald-600' : 'bg-red-50 text-red-500' }}">{{ $visit->status_code ?? '—' }}</span>
                                </td>
                                <td class="px-5 py-3 text-sm text-gray-500 font-mono">{{ $visit->ip_address ?? '—' }}</td>
                                <td class="px-5 py-3 text-sm text-gray-500 whitespace-nowrap" title="{{ local_time($visit->created_at)?->format('d M Y, h:i:s A') }}">{{ $visit->created_at?->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-5 py-14 text-center text-sm text-gray-400">No page visits recorded yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($visits->hasPages())
                <div class="px-5 py-3 border-t border-gray-100">{{ $visits->links() }}</div>
            @endif

        @else
            <p class="px-5 pt-4 text-xs text-gray-500">Blocks on this device, its signed-in user, and any IP address it has used.</p>
            <div class="overflow-x-auto">
                <table class="min-w-full">
                    @include('livewire.admin.devices.partials.block-head')
                    <tbody class="divide-y divide-gray-100">
                        @include('livewire.admin.devices.partials.block-rows', ['blocks' => $blocks])
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    {{-- Add block modal --}}
    <div x-cloak x-data="{ open: @entangle('blockModal') }" x-show="open" x-transition.opacity
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog">
        <div class="w-full max-w-lg bg-white rounded-2xl shadow-2xl overflow-hidden" @click.outside="open = false">
            <div class="flex items-center gap-3 px-6 py-4 border-b border-gray-100">
                <span class="w-8 h-8 rounded-lg bg-red-100 text-red-600 flex items-center justify-center"><i class="bx bx-block"></i></span>
                <h2 class="flex-1 text-base font-semibold text-gray-900">Add block</h2>
                <button @click="open = false" type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100"><i class="bx bx-x text-xl"></i></button>
            </div>
            <form wire:submit.prevent="createBlock" class="px-6 py-5 space-y-4">
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Block</label>
                    <div class="grid grid-cols-3 gap-2">
                        @foreach (['device' => 'This device', 'ip' => 'An IP address', 'user' => 'The user'] as $key => $label)
                            <button type="button" wire:click="$set('blockTarget', '{{ $key }}')" @if ($key === 'user' && ! $device->user) disabled @endif
                                class="px-3 py-2 text-xs font-medium rounded-lg border transition disabled:opacity-40 {{ $blockTarget === $key ? 'border-red-500 bg-red-50 text-red-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50' }}">
                                {{ $label }}
                            </button>
                        @endforeach
                    </div>
                    @if ($blockTarget === 'user' && $device->user)
                        <p class="text-xs text-gray-500 mt-1.5">{{ $device->user->name }} — applies on every device they sign in on.</p>
                    @endif
                    @error('blockTarget') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                @if ($blockTarget === 'ip')
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">IP address</label>
                        <input wire:model="blockIp" type="text" class="{{ $input }} font-mono" placeholder="203.0.113.5">
                        @error('blockIp') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                @endif
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Scope</label>
                    <select wire:model="blockScope" class="{{ $input }}">
                        @foreach ($scopeOptions as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Reason <span class="text-gray-400">(internal)</span></label>
                    <textarea wire:model="blockReason" rows="2" class="{{ $input }}"></textarea>
                    @error('blockReason') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Expires <span class="text-gray-400">(empty = permanent)</span></label>
                    <input wire:model="blockExpiresAt" type="datetime-local" class="{{ $input }}">
                    @error('blockExpiresAt') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
                    <button @click="open = false" type="button" class="px-4 py-2 text-sm font-medium text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Cancel</button>
                    <button type="submit" class="px-5 py-2 text-sm font-medium text-white bg-red-600 rounded-lg hover:bg-red-700">Create block</button>
                </div>
            </form>
        </div>
    </div>
</div>
