{{-- Live: refresh every 10s while the toggle is on and the tab is visible --}}
<div x-data="{
        timer: null,
        init() {
            this.$store.pageName = { name: 'Request Monitor', slug: 'request-monitor' };
            this.timer = setInterval(() => { if (this.$wire.live && document.visibilityState === 'visible') this.$wire.$refresh(); }, 10000);
        },
        destroy() { clearInterval(this.timer); },
    }" class="space-y-6">

    @php
        $statusBadge = fn (int $code) => match (true) {
            $code >= 500 => 'bg-red-100 text-red-700',
            $code >= 400 => 'bg-amber-100 text-amber-700',
            $code >= 300 => 'bg-sky-100 text-sky-700',
            default      => 'bg-emerald-100 text-emerald-700',
        };
        $durationClass = fn (int $ms) => match (true) {
            $ms >= $slowMs => 'text-red-600 font-semibold',
            $ms >= 300     => 'text-amber-600',
            default        => 'text-emerald-600',
        };
        $severityStyle = [
            'critical' => ['bg-red-600 text-white', 'border-l-red-500'],
            'high'     => ['bg-orange-500 text-white', 'border-l-orange-400'],
            'medium'   => ['bg-amber-100 text-amber-800', 'border-l-amber-300'],
            'low'      => ['bg-gray-100 text-gray-600', 'border-l-gray-300'],
        ];
        $hasFilters = $search || $statusGroup || $statusCode || $visitor || $method || $area || $type || $slowOnly || $nPlusOneOnly || $hideBots || $fingerprint || $ip || $userId || $visitorKey || $deviceId;
        $inputClass = 'rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-700 focus:border-gray-400 focus:bg-white focus:ring-0 focus:outline-none transition';
    @endphp

    {{-- Header: period, live refresh, export, purge --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <div class="flex gap-1 bg-gray-100 rounded-lg p-1">
                @foreach (['1h' => 'Last hour', '24h' => '24 hours', '7d' => '7 days', '30d' => '30 days', 'custom' => 'Custom'] as $key => $label)
                    <button wire:click="$set('period', '{{ $key }}')" type="button"
                        class="px-3 py-1.5 rounded-md text-xs font-medium {{ $period === $key ? 'bg-white shadow-sm text-gray-900' : 'text-gray-500 hover:text-gray-700' }}">
                        {{ $label }}
                    </button>
                @endforeach
            </div>
            @if ($period === 'custom')
                <input type="date" wire:model.live="dateFrom" class="{{ $inputClass }}" aria-label="From">
                <span class="text-gray-400 text-sm">to</span>
                <input type="date" wire:model.live="dateTo" class="{{ $inputClass }}" aria-label="To">
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <label class="inline-flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-600 cursor-pointer">
                <input type="checkbox" wire:model.live="live" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                <span class="inline-flex items-center gap-1.5">
                    @if ($live)<span class="h-2 w-2 rounded-full bg-emerald-500 animate-pulse"></span>@endif
                    Live (10s)
                </span>
            </label>
            <button wire:click="export" type="button"
                class="inline-flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50 transition-colors">
                <i class="bx bx-download text-base text-gray-400"></i>
                Export CSV
            </button>
            @can('request_monitor.manage')
                <div x-data="{ open: false }" class="relative">
                    <button @click="open = !open" type="button"
                        class="inline-flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-red-600 hover:bg-red-50 transition-colors">
                        Purge
                    </button>
                    <div x-cloak x-show="open" @click.outside="open = false"
                        class="absolute right-0 mt-2 w-52 rounded-lg border border-gray-200 bg-white shadow-lg z-20 py-1 text-sm">
                        @foreach ([7 => 'Older than 7 days', 3 => 'Older than 3 days', 1 => 'Older than 1 day', 0 => 'Everything'] as $days => $label)
                            <button type="button" @click="open = false" wire:click="purgeOlderThan({{ $days }})"
                                wire:confirm="Delete request logs: {{ strtolower($label) }}? This can't be undone."
                                class="block w-full text-left px-4 py-2 text-gray-600 hover:bg-gray-50">{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
            @endcan
        </div>
    </div>

    @unless ($loggingEnabled)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            Request logging is turned off (<code>REQUEST_MONITOR_ENABLED=false</code>) — nothing new is being recorded.
        </div>
    @endunless

    {{-- Stats for the selected period; error/slow cards jump to those filters --}}
    <div class="grid grid-cols-2 sm:grid-cols-4 xl:grid-cols-8 gap-3">
        <div class="bg-white rounded-xl border border-gray-200 px-5 py-4">
            <p class="text-xs font-medium text-gray-400 uppercase tracking-wider">Requests</p>
            <p class="mt-1 text-2xl font-bold text-gray-800">{{ number_format((int) $stats->total) }}</p>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 px-5 py-4">
            <p class="text-xs font-medium text-gray-400 uppercase tracking-wider">Visitors</p>
            <p class="mt-1 text-2xl font-bold text-gray-800">{{ number_format((int) $stats->visitors) }}</p>
        </div>
        <button type="button" wire:click="quickFilter('active')" class="text-left bg-white rounded-xl border border-gray-200 px-5 py-4 hover:border-emerald-300 transition">
            <p class="text-xs font-medium text-gray-400 uppercase tracking-wider flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-emerald-500"></span>Active now</p>
            <p class="mt-1 text-2xl font-bold text-emerald-600">{{ number_format($activeNow) }}</p>
        </button>
        <button type="button" wire:click="quickFilter('5xx')" class="text-left bg-white rounded-xl border border-gray-200 px-5 py-4 hover:border-red-300 transition">
            <p class="text-xs font-medium text-gray-400 uppercase tracking-wider">Server errors 5xx</p>
            <p class="mt-1 text-2xl font-bold text-red-600">{{ number_format((int) $stats->server_errors) }}</p>
        </button>
        <button type="button" wire:click="quickFilter('4xx')" class="text-left bg-white rounded-xl border border-gray-200 px-5 py-4 hover:border-amber-300 transition">
            <p class="text-xs font-medium text-gray-400 uppercase tracking-wider">Client errors 4xx</p>
            <p class="mt-1 text-2xl font-bold text-amber-600">{{ number_format((int) $stats->client_errors) }}</p>
        </button>
        <button type="button" wire:click="quickFilter('slow')" class="text-left bg-white rounded-xl border border-gray-200 px-5 py-4 hover:border-red-300 transition">
            <p class="text-xs font-medium text-gray-400 uppercase tracking-wider">Slow ≥ {{ number_format($slowMs) }}ms</p>
            <p class="mt-1 text-2xl font-bold text-red-500">{{ number_format((int) $stats->slow) }}</p>
        </button>
        <div class="bg-white rounded-xl border border-gray-200 px-5 py-4">
            <p class="text-xs font-medium text-gray-400 uppercase tracking-wider">Avg response</p>
            <p class="mt-1 text-2xl font-bold {{ $durationClass((int) $stats->avg_ms) }}">{{ number_format((int) $stats->avg_ms) }}<span class="text-sm font-medium text-gray-400">ms</span></p>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 px-5 py-4" title="95% of requests were faster than this — the slow tail averages hide">
            <p class="text-xs font-medium text-gray-400 uppercase tracking-wider">p95 response</p>
            <p class="mt-1 text-2xl font-bold {{ $durationClass($p95) }}">{{ number_format($p95) }}<span class="text-sm font-medium text-gray-400">ms</span></p>
        </div>
    </div>

    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">

        {{-- Tabs --}}
        <div class="px-5 pt-4 border-b border-gray-100 flex gap-5 overflow-x-auto">
            @foreach (['issues' => 'Issues', 'requests' => 'All requests', 'errors' => 'Errors', 'slow' => 'Slowest', 'pages' => 'Top pages'] as $key => $label)
                <button wire:click="$set('tab', '{{ $key }}')" type="button"
                    class="pb-3 text-sm font-medium border-b-2 whitespace-nowrap {{ $tab === $key ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-gray-500 hover:text-gray-700' }}">
                    {{ $label }}
                    @if ($key === 'issues' && $issues && $issues->count())
                        <span class="ml-1 inline-flex items-center justify-center min-w-5 h-5 px-1.5 rounded-full text-[11px] font-bold
                            {{ $issues->contains('severity', 'critical') ? 'bg-red-600 text-white' : 'bg-amber-100 text-amber-800' }}">{{ $issues->count() }}</span>
                    @endif
                </button>
            @endforeach
        </div>

        {{-- ══════════ ISSUES ══════════ --}}
        @if ($tab === 'issues')
            <p class="px-5 pt-4 text-xs text-gray-500">
                Problems found automatically in this period — server errors, broken links, N+1 queries, slow endpoints and more — most severe first.
            </p>
            <div class="p-5 space-y-3">
                @forelse ($issues as $i => $issue)
                    @php [$badge, $border] = $severityStyle[$issue['severity']]; @endphp
                    <div wire:key="issue-{{ $i }}" class="rounded-xl border border-gray-200 border-l-4 {{ $border }} px-4 py-3">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <span class="text-[10px] font-bold uppercase tracking-wide rounded px-1.5 py-0.5 {{ $badge }}">{{ $issue['severity'] }}</span>
                                    <span class="text-xs font-semibold text-gray-500">{{ $issue['category'] }}</span>
                                    <span class="text-xs text-gray-400">· {{ number_format($issue['count']) }} {{ \Illuminate\Support\Str::plural('time', $issue['count']) }}
                                        @if ($issue['lastSeen']) · last {{ $issue['lastSeen']->diffForHumans() }} @endif
                                    </span>
                                </div>
                                <p class="mt-1 text-sm font-medium text-gray-900 break-words">{{ $issue['title'] }}</p>
                                <p class="mt-0.5 text-xs text-gray-500 break-words font-mono">{{ $issue['detail'] }}</p>
                                <p class="mt-1.5 text-xs text-indigo-700"><i class="bx bx-bulb"></i> {{ $issue['hint'] }}</p>
                            </div>
                            <div class="flex items-center gap-2 shrink-0">
                                <button type="button" wire:click="viewLog({{ $issue['logId'] }})"
                                    class="px-3 py-1.5 text-xs font-medium text-gray-700 bg-white border border-gray-200 rounded-lg hover:bg-gray-50">Latest</button>
                                <button type="button" wire:click="applyFilter(@js($issue['filter']))"
                                    class="px-3 py-1.5 text-xs font-medium text-indigo-600 bg-indigo-50 rounded-lg hover:bg-indigo-100">View requests</button>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="py-12 text-center">
                        <i class="bx bx-check-shield text-5xl text-emerald-400"></i>
                        <p class="mt-2 text-sm font-semibold text-gray-700">No problems detected in this period</p>
                        <p class="text-xs text-gray-400 mt-1">No server errors, broken links, N+1 queries or slow endpoints.</p>
                    </div>
                @endforelse
            </div>

        {{-- ══════════ ALL REQUESTS ══════════ --}}
        @elseif ($tab === 'requests')
            <div class="px-5 py-4 border-b border-gray-100 flex flex-wrap items-center gap-3">
                <div class="relative w-full lg:flex-1 lg:min-w-64">
                    <i class="bx bx-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                    <input wire:model.live.debounce.400ms="search" type="text" placeholder="Search URL, route, Livewire action, error, request ID…" autocomplete="off"
                        class="w-full {{ $inputClass }} pl-9">
                </div>

                <select wire:model.live="statusGroup" class="{{ $inputClass }}">
                    <option value="">All statuses</option>
                    <option value="2xx">2xx Success</option>
                    <option value="3xx">3xx Redirect</option>
                    <option value="errors">4xx + 5xx (all errors)</option>
                    <option value="4xx">4xx Client error</option>
                    <option value="5xx">5xx Server error</option>
                </select>

                <input wire:model.live.debounce.400ms="statusCode" type="text" inputmode="numeric" maxlength="3" placeholder="Code e.g. 404"
                    class="w-32 {{ $inputClass }}">

                <select wire:model.live="visitor" class="{{ $inputClass }}">
                    <option value="">All visitors</option>
                    <option value="active">Active now</option>
                    <option value="inactive">Inactive</option>
                </select>

                <select wire:model.live="type" class="{{ $inputClass }}">
                    <option value="">All types</option>
                    <option value="page">Page load</option>
                    <option value="livewire">Livewire action</option>
                    <option value="ajax">AJAX / JSON</option>
                    <option value="other">Other (form post…)</option>
                </select>

                <select wire:model.live="area" class="{{ $inputClass }}">
                    <option value="">All areas</option>
                    <option value="website">Website</option>
                    <option value="admin">Admin</option>
                    <option value="api">API</option>
                </select>

                <select wire:model.live="method" class="{{ $inputClass }}">
                    <option value="">All methods</option>
                    @foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $m)
                        <option value="{{ $m }}">{{ $m }}</option>
                    @endforeach
                </select>

                <label class="inline-flex items-center gap-2 text-sm text-gray-600 cursor-pointer">
                    <input type="checkbox" wire:model.live="slowOnly" class="rounded border-gray-300 text-red-600 focus:ring-red-500">
                    Slow only
                </label>
                <label class="inline-flex items-center gap-2 text-sm text-gray-600 cursor-pointer" title="Same SQL repeated ≥ {{ $nPlusOne }}× in one request">
                    <input type="checkbox" wire:model.live="nPlusOneOnly" class="rounded border-gray-300 text-orange-500 focus:ring-orange-500">
                    N+1 only
                </label>
                <label class="inline-flex items-center gap-2 text-sm text-gray-600 cursor-pointer">
                    <input type="checkbox" wire:model.live="hideBots" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                    Hide bots
                </label>

                @if ($hasFilters)
                    <button wire:click="clearFilters" type="button" class="text-sm font-medium text-gray-500 hover:text-gray-700 underline">Clear filters</button>
                @endif
            </div>

            @if ($fingerprint || $ip || $userId || $visitorKey || $deviceId)
                <div class="px-5 py-2 border-b border-gray-100 flex flex-wrap gap-2 bg-gray-50">
                    @foreach ([['fingerprint', 'Error group', $fingerprint], ['ip', 'IP', $ip], ['userId', 'User #', $userId], ['visitorKey', 'Visitor', $visitorKey], ['deviceId', 'Device #', $deviceId]] as [$prop, $label, $value])
                        @if ($value)
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-indigo-100 text-indigo-700 px-3 py-1 text-xs font-medium">
                                {{ $label }} {{ $value }}
                                <button type="button" wire:click="$set('{{ $prop }}', '')" aria-label="Remove filter">✕</button>
                            </span>
                        @endif
                    @endforeach
                </div>
            @endif

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-100 text-left text-xs font-medium text-gray-400">
                            <th class="px-5 py-3">Time</th>
                            <th class="px-5 py-3">Status</th>
                            <th class="px-5 py-3">Request</th>
                            <th class="px-5 py-3 text-right">Time taken</th>
                            <th class="px-5 py-3">Visitor</th>
                            <th class="px-5 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($logs as $log)
                            @php $isActive = $log->visitor_key && $activeKeys->has($log->visitor_key); @endphp
                            <tr wire:key="log-{{ $log->id }}" class="hover:bg-gray-50 align-top {{ $log->status_code >= 500 ? 'bg-red-50/40' : '' }}">
                                <td class="px-5 py-3 whitespace-nowrap">
                                    <p class="text-xs text-gray-700">{{ local_time($log->created_at)->format('d M, H:i:s') }}</p>
                                    <p class="text-[11px] text-gray-400">{{ $log->created_at->diffForHumans() }}</p>
                                </td>
                                <td class="px-5 py-3 whitespace-nowrap">
                                    <button type="button" wire:click="filterBy('status', '{{ $log->status_code }}')" title="Show only {{ $log->status_code }}"
                                        class="inline-flex text-[11px] font-bold font-mono px-2 py-0.5 rounded-full {{ $statusBadge($log->status_code) }}">
                                        {{ $log->status_code }}
                                    </button>
                                </td>
                                <td class="px-5 py-3 max-w-xl">
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        <span class="text-[10px] font-bold font-mono text-gray-500 bg-gray-100 rounded px-1.5 py-0.5">{{ $log->method }}</span>
                                        <span class="text-[10px] font-medium text-gray-500 bg-gray-100 rounded px-1.5 py-0.5">{{ $log->type }}</span>
                                        @if ($log->area !== 'website')
                                            <span class="text-[10px] font-medium text-violet-700 bg-violet-100 rounded px-1.5 py-0.5">{{ $log->area }}</span>
                                        @endif
                                        @if ($log->is_bot)
                                            <span class="text-[10px] font-medium text-gray-500 bg-gray-100 rounded px-1.5 py-0.5"><i class="bx bx-bot"></i> bot</span>
                                        @endif
                                        @if ($log->hasNPlusOne())
                                            <span class="text-[10px] font-bold text-orange-700 bg-orange-100 rounded px-1.5 py-0.5" title="Same query ×{{ $log->repeated_query_count }}">N+1 ×{{ $log->repeated_query_count }}</span>
                                        @endif
                                        <button type="button" wire:click="filterBy('path', @js($log->path))" class="font-mono text-xs text-gray-800 hover:text-indigo-600 break-all text-left">{{ $log->path }}</button>
                                    </div>
                                    @if ($log->livewire_action)
                                        <p class="mt-1 font-mono text-[11px] text-indigo-600 break-all">{{ $log->livewire_action }}</p>
                                    @endif
                                    @if ($log->exception_class)
                                        <button type="button" wire:click="filterBy('fingerprint', '{{ $log->fingerprint }}')" class="mt-1 text-left text-[11px] text-red-600 break-words hover:underline">
                                            {{ class_basename($log->exception_class) }}: {{ \Illuminate\Support\Str::limit($log->exception_message, 140) }}
                                        </button>
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-right whitespace-nowrap">
                                    <p class="font-mono text-xs {{ $durationClass($log->duration_ms) }}">{{ number_format($log->duration_ms) }}ms</p>
                                    <p class="text-[11px] text-gray-400">{{ $log->query_count }} queries · {{ number_format($log->query_ms) }}ms db</p>
                                </td>
                                <td class="px-5 py-3 whitespace-nowrap">
                                    <div class="flex items-center gap-1.5">
                                        <span class="h-2 w-2 rounded-full {{ $isActive ? 'bg-emerald-500' : 'bg-gray-300' }}" title="{{ $isActive ? 'Active now' : 'Inactive' }}"></span>
                                        @if ($log->user)
                                            <button type="button" wire:click="filterBy('user', '{{ $log->user_id }}')" class="text-xs text-gray-700 hover:text-indigo-600">{{ $log->user->name }}</button>
                                        @elseif ($log->visitor_key)
                                            <button type="button" wire:click="filterBy('visitor', '{{ $log->visitor_key }}')" class="font-mono text-[11px] text-gray-500 hover:text-indigo-600">Guest {{ substr($log->visitor_key, 0, 6) }}</button>
                                        @else
                                            <span class="text-xs text-gray-400">Unknown</span>
                                        @endif
                                    </div>
                                    @if ($log->ip_address)
                                        <button type="button" wire:click="filterBy('ip', '{{ $log->ip_address }}')" class="pl-3.5 font-mono text-[11px] text-gray-400 hover:text-indigo-600">{{ $log->ip_address }}</button>
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-right">
                                    <button wire:click="viewLog({{ $log->id }})" type="button"
                                        class="inline-flex items-center px-3 py-1.5 text-xs font-medium text-indigo-600 bg-indigo-50 rounded-lg hover:bg-indigo-100 transition">
                                        View
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-5 py-10 text-center text-sm text-gray-400">No requests match these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($logs->hasPages())
                <div class="px-5 py-4 border-t border-gray-100">{{ $logs->links() }}</div>
            @endif

        {{-- ══════════ ERRORS (grouped by cause) ══════════ --}}
        @elseif ($tab === 'errors')
            <p class="px-5 pt-4 text-xs text-gray-500">Every 4xx/5xx in this period, grouped by cause — the same exception at the same line is one row, whatever URL it hit.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-100 text-left text-xs font-medium text-gray-400">
                            <th class="px-5 py-3">Status</th>
                            <th class="px-5 py-3">Error</th>
                            <th class="px-5 py-3 text-right">Hits</th>
                            <th class="px-5 py-3 text-right">Visitors</th>
                            <th class="px-5 py-3">Seen</th>
                            <th class="px-5 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($errors as $row)
                            <tr wire:key="err-{{ $row->fingerprint }}" class="hover:bg-gray-50 align-top">
                                <td class="px-5 py-3">
                                    <span class="inline-flex text-[11px] font-bold font-mono px-2 py-0.5 rounded-full {{ $statusBadge((int) $row->status_code) }}">{{ $row->status_code }}</span>
                                </td>
                                <td class="px-5 py-3 max-w-xl">
                                    @if ($row->exception_class && $row->status_code >= 500)
                                        <p class="text-xs font-semibold text-red-700 break-words">{{ class_basename($row->exception_class) }}: {{ \Illuminate\Support\Str::limit($row->exception_message, 180) }}</p>
                                        @if ($row->exception_location)<p class="mt-0.5 font-mono text-[11px] text-gray-500 break-all">{{ $row->exception_location }}</p>@endif
                                    @endif
                                    <p class="mt-0.5 font-mono text-xs text-gray-700 break-all">{{ $row->path }}@if ($row->urls > 1) <span class="text-gray-400">+{{ $row->urls - 1 }} more URL(s)</span>@endif</p>
                                </td>
                                <td class="px-5 py-3 text-right font-semibold text-gray-800">{{ number_format($row->hits) }}</td>
                                <td class="px-5 py-3 text-right text-gray-600">{{ number_format($row->visitors) }}</td>
                                <td class="px-5 py-3 text-xs text-gray-400 whitespace-nowrap">
                                    last {{ \Illuminate\Support\Carbon::parse($row->last_seen)->diffForHumans() }}<br>
                                    first {{ \Illuminate\Support\Carbon::parse($row->first_seen)->diffForHumans() }}
                                </td>
                                <td class="px-5 py-3 text-right whitespace-nowrap space-x-1">
                                    <button type="button" wire:click="viewLog({{ $row->latest_id }})" class="px-2.5 py-1 text-xs font-medium text-gray-700 bg-white border border-gray-200 rounded-lg hover:bg-gray-50">Latest</button>
                                    <button type="button" wire:click="filterBy('fingerprint', '{{ $row->fingerprint }}')" class="px-2.5 py-1 text-xs font-medium text-indigo-600 bg-indigo-50 rounded-lg hover:bg-indigo-100">All</button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-5 py-10 text-center text-sm text-gray-400">No errors in this period. 🎉</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

        {{-- ══════════ SLOWEST ══════════ --}}
        @elseif ($tab === 'slow')
            <p class="px-5 pt-4 text-xs text-gray-500">Pages and Livewire actions by average time in this period — what to speed up first. "DB" shows how much of it was database time.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-100 text-left text-xs font-medium text-gray-400">
                            <th class="px-5 py-3">Page / action</th>
                            <th class="px-5 py-3 text-right">Hits</th>
                            <th class="px-5 py-3 text-right">Avg</th>
                            <th class="px-5 py-3 text-right">Max</th>
                            <th class="px-5 py-3 text-right">DB</th>
                            <th class="px-5 py-3 text-right">Avg queries</th>
                            <th class="px-5 py-3 text-right">Slow hits</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($slow as $row)
                            <tr class="hover:bg-gray-50">
                                <td class="px-5 py-3 max-w-xl">
                                    <span class="text-[10px] font-medium text-gray-500 bg-gray-100 rounded px-1.5 py-0.5 mr-1">{{ $row->type }}</span>
                                    @if ($row->max_repeat >= $nPlusOne)
                                        <span class="text-[10px] font-bold text-orange-700 bg-orange-100 rounded px-1.5 py-0.5 mr-1">N+1 ×{{ $row->max_repeat }}</span>
                                    @endif
                                    <button type="button" wire:click="filterBy('path', @js($row->target))" class="font-mono text-xs text-gray-800 hover:text-indigo-600 break-all text-left">{{ $row->target }}</button>
                                </td>
                                <td class="px-5 py-3 text-right text-gray-600">{{ number_format($row->hits) }}</td>
                                <td class="px-5 py-3 text-right font-mono text-xs {{ $durationClass((int) $row->avg_ms) }}">{{ number_format($row->avg_ms) }}ms</td>
                                <td class="px-5 py-3 text-right font-mono text-xs {{ $durationClass((int) $row->max_ms) }}">{{ number_format($row->max_ms) }}ms</td>
                                <td class="px-5 py-3 text-right font-mono text-xs text-gray-600">{{ number_format($row->avg_db_ms) }}ms</td>
                                <td class="px-5 py-3 text-right text-gray-600">{{ number_format($row->avg_queries) }}</td>
                                <td class="px-5 py-3 text-right {{ $row->slow_hits ? 'text-red-600 font-semibold' : 'text-gray-400' }}">{{ number_format($row->slow_hits) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-5 py-10 text-center text-sm text-gray-400">No requests in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

        {{-- ══════════ TOP PAGES ══════════ --}}
        @else
            <p class="px-5 pt-4 text-xs text-gray-500">Most visited website pages in this period (bots excluded).</p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-100 text-left text-xs font-medium text-gray-400">
                            <th class="px-5 py-3">Page</th>
                            <th class="px-5 py-3 text-right">Views</th>
                            <th class="px-5 py-3 text-right">Visitors</th>
                            <th class="px-5 py-3 text-right">Avg load</th>
                            <th class="px-5 py-3 text-right">Errors</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($pages as $row)
                            <tr class="hover:bg-gray-50">
                                <td class="px-5 py-3 max-w-xl">
                                    <button type="button" wire:click="filterBy('path', @js($row->path))" class="font-mono text-xs text-gray-800 hover:text-indigo-600 break-all text-left">{{ $row->path }}</button>
                                </td>
                                <td class="px-5 py-3 text-right font-semibold text-gray-800">{{ number_format($row->hits) }}</td>
                                <td class="px-5 py-3 text-right text-gray-600">{{ number_format($row->visitors) }}</td>
                                <td class="px-5 py-3 text-right font-mono text-xs {{ $durationClass((int) $row->avg_ms) }}">{{ number_format($row->avg_ms) }}ms</td>
                                <td class="px-5 py-3 text-right {{ $row->errors ? 'text-red-600 font-semibold' : 'text-gray-400' }}">{{ number_format($row->errors) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-5 py-10 text-center text-sm text-gray-400">No page views in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <p class="text-[11px] text-gray-400">
        Keeps {{ $retentionDays }} days · slow ≥ {{ number_format($slowMs) }}ms · N+1 ≥ {{ $nPlusOne }} repeats
        @if ($sampleRate < 1) · logging {{ (int) round($sampleRate * 100) }}% of fast successful requests (errors and slow requests always) @endif
        · settings in <code>config/request-monitor.php</code> / <code>.env</code>. Passwords and tokens in URLs are masked.
    </p>

    {{-- Detail drawer --}}
    @if ($viewing)
        <div class="fixed inset-0 bg-gray-900/40 z-40" wire:click="closeDrawer"></div>
        <div class="fixed top-0 right-0 h-screen w-full max-w-xl bg-white shadow-2xl z-50 overflow-y-auto">
            <div class="p-6 space-y-5">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="inline-flex text-[11px] font-bold font-mono px-2 py-0.5 rounded-full {{ $statusBadge($viewing->status_code) }}">{{ $viewing->status_code }}</span>
                            <span class="text-[11px] font-bold font-mono text-gray-500 bg-gray-100 rounded px-1.5 py-0.5">{{ $viewing->method }}</span>
                            <span class="text-[11px] font-mono {{ $durationClass($viewing->duration_ms) }}">{{ number_format($viewing->duration_ms) }}ms</span>
                            @if ($viewing->is_bot)<span class="text-[11px] text-gray-500 bg-gray-100 rounded px-1.5 py-0.5">bot</span>@endif
                        </div>
                        <h2 class="mt-2 font-mono text-sm text-gray-900 break-all">{{ $viewing->path }}</h2>
                        <p class="text-xs text-gray-400 mt-0.5">{{ local_time($viewing->created_at)->format('d M Y, H:i:s') }} · {{ $viewing->created_at->diffForHumans() }}</p>
                    </div>
                    <button wire:click="closeDrawer" type="button"
                        class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-600 transition shrink-0" aria-label="Close">
                        <i class="bx bx-x text-xl"></i>
                    </button>
                </div>

                @if ($viewing->exception_class)
                    <div class="rounded-lg bg-red-50 border border-red-100 px-4 py-3">
                        <p class="text-xs font-semibold text-red-700 break-all">{{ $viewing->exception_class }}</p>
                        <p class="mt-1 text-xs text-red-600 whitespace-pre-wrap break-words">{{ $viewing->exception_message }}</p>
                        @if ($viewing->exception_location)
                            <p class="mt-2 font-mono text-[11px] text-red-500 break-all">{{ $viewing->exception_location }}</p>
                        @endif
                    </div>
                @endif

                {{-- Database profile --}}
                <div class="rounded-lg border border-gray-200 px-4 py-3 space-y-2">
                    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide">Database</p>
                    <p class="text-sm text-gray-800">{{ $viewing->query_count }} queries · {{ number_format($viewing->query_ms) }}ms
                        <span class="text-xs text-gray-400">({{ $viewing->duration_ms > 0 ? (int) round($viewing->query_ms / $viewing->duration_ms * 100) : 0 }}% of the request)</span>
                    </p>
                    @if ($viewing->repeated_query)
                        <div class="rounded-md px-3 py-2 {{ $viewing->hasNPlusOne() ? 'bg-orange-50 border border-orange-200' : 'bg-gray-50' }}">
                            <p class="text-xs font-semibold {{ $viewing->hasNPlusOne() ? 'text-orange-700' : 'text-gray-600' }}">
                                Most repeated query ×{{ $viewing->repeated_query_count }}
                                @if ($viewing->hasNPlusOne()) — likely N+1: eager-load the relation with <code>->with()</code>@endif
                            </p>
                            <p class="mt-1 font-mono text-[11px] text-gray-700 break-all">{{ $viewing->repeated_query }}</p>
                        </div>
                    @endif
                    @if ($viewing->slowest_query)
                        <div class="rounded-md bg-gray-50 px-3 py-2">
                            <p class="text-xs font-semibold text-gray-600">Slowest query {{ number_format($viewing->slowest_query_ms) }}ms</p>
                            <p class="mt-1 font-mono text-[11px] text-gray-700 break-all">{{ $viewing->slowest_query }}</p>
                        </div>
                    @endif
                </div>

                @php
                    $rows = [
                        'Request ID'      => $viewing->request_id,
                        'Full URL'        => $viewing->url,
                        'Route'           => $viewing->route_name,
                        'Livewire action' => $viewing->livewire_action,
                        'Type / area'     => $viewing->type . ' · ' . $viewing->area,
                        'Peak memory'     => $viewing->memory_mb . ' MB',
                        'IP address'      => $viewing->ip_address,
                        'Referer'         => $viewing->referer,
                        'User'            => $viewing->user ? $viewing->user->name . ' (' . $viewing->user->email . ')' : null,
                        'Visitor'         => $viewing->visitor_key,
                        'User agent'      => $viewing->user_agent,
                    ];
                @endphp
                <dl class="divide-y divide-gray-100 rounded-lg border border-gray-200">
                    @foreach ($rows as $label => $value)
                        @if ($value !== null && $value !== '')
                            <div class="px-4 py-2.5 grid grid-cols-3 gap-3">
                                <dt class="text-xs font-medium text-gray-500">{{ $label }}</dt>
                                <dd class="col-span-2 text-xs text-gray-800 font-mono break-all">{{ $value }}</dd>
                            </div>
                        @endif
                    @endforeach
                </dl>

                <div class="flex flex-wrap gap-2">
                    @if ($viewing->fingerprint)
                        <button type="button" wire:click="filterBy('fingerprint', '{{ $viewing->fingerprint }}')" class="px-3 py-1.5 text-xs font-medium text-red-600 bg-red-50 rounded-lg hover:bg-red-100">Same error everywhere</button>
                    @endif
                    @if ($viewing->user_id)
                        <button type="button" wire:click="filterBy('user', '{{ $viewing->user_id }}')" class="px-3 py-1.5 text-xs font-medium text-indigo-600 bg-indigo-50 rounded-lg hover:bg-indigo-100">All requests by this user</button>
                    @elseif ($viewing->visitor_key)
                        <button type="button" wire:click="filterBy('visitor', '{{ $viewing->visitor_key }}')" class="px-3 py-1.5 text-xs font-medium text-indigo-600 bg-indigo-50 rounded-lg hover:bg-indigo-100">All requests by this visitor</button>
                    @endif
                    @if ($viewing->device_id)
                        <button type="button" wire:click="filterBy('device', '{{ $viewing->device_id }}')" class="px-3 py-1.5 text-xs font-medium text-indigo-600 bg-indigo-50 rounded-lg hover:bg-indigo-100">All requests from this device</button>
                        @can('device.view')
                            <a href="{{ route('admin.devices.show', $viewing->device_id) }}" class="px-3 py-1.5 text-xs font-medium text-gray-700 bg-white border border-gray-200 rounded-lg hover:bg-gray-50">Open device #{{ $viewing->device_id }}</a>
                        @endcan
                    @endif
                    @if ($viewing->ip_address)
                        <button type="button" wire:click="filterBy('ip', '{{ $viewing->ip_address }}')" class="px-3 py-1.5 text-xs font-medium text-indigo-600 bg-indigo-50 rounded-lg hover:bg-indigo-100">All requests from this IP</button>
                    @endif
                    <button type="button" wire:click="filterBy('path', @js($viewing->path))" class="px-3 py-1.5 text-xs font-medium text-indigo-600 bg-indigo-50 rounded-lg hover:bg-indigo-100">All requests to this URL</button>
                </div>
            </div>
        </div>
    @endif

</div>
