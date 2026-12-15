<?php

namespace App\Livewire\Admin\Monitoring;

use App\Models\RequestLog;
use App\Support\RequestMonitor\IssueDetector;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin → Request Monitor: every logged request (App\Http\Middleware\MonitorRequests)
 * with an auto-detected Issues list (errors, broken links, N+1, slow…),
 * errors grouped by cause, slowest endpoints, top pages, filters and a
 * detail drawer. This component's own requests are never logged.
 */
class RequestMonitor extends Component
{
    use WithPagination;

    /** Visitors seen within this many minutes count as "active now". */
    public const ACTIVE_MINUTES = 5;

    /** issues | requests | errors | slow | pages */
    #[Url]
    public string $tab = 'issues';

    /** 1h | 24h | 7d | 30d | custom */
    #[Url]
    public string $period = '24h';

    #[Url]
    public string $dateFrom = '';

    #[Url]
    public string $dateTo = '';

    #[Url]
    public string $search = '';

    /** '' | 2xx | 3xx | 4xx | 5xx | errors */
    #[Url]
    public string $statusGroup = '';

    /** Exact code, e.g. 404 — overrides statusGroup when set. */
    #[Url]
    public string $statusCode = '';

    /** '' | active | inactive */
    #[Url]
    public string $visitor = '';

    #[Url]
    public string $method = '';

    /** '' | website | admin | api */
    #[Url]
    public string $area = '';

    /** '' | page | livewire | ajax | other */
    #[Url]
    public string $type = '';

    #[Url]
    public bool $slowOnly = false;

    #[Url]
    public bool $nPlusOneOnly = false;

    #[Url]
    public bool $hideBots = false;

    #[Url]
    public string $fingerprint = '';

    #[Url]
    public string $ip = '';

    #[Url]
    public string $userId = '';

    #[Url]
    public string $visitorKey = '';

    #[Url]
    public string $deviceId = '';

    public bool $live = false;

    public ?int $viewLogId = null;

    public function updating($property): void
    {
        if (! in_array($property, ['live', 'viewLogId'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'statusGroup', 'statusCode', 'visitor', 'method', 'area', 'type', 'slowOnly',
            'nPlusOneOnly', 'hideBots', 'fingerprint', 'ip', 'userId', 'visitorKey', 'deviceId', 'dateFrom', 'dateTo']);
        $this->period = '24h';
        $this->resetPage();
    }

    /** Clicking a code / IP / user / visitor / path / error in a row narrows the list to it. */
    public function filterBy(string $field, string $value): void
    {
        match ($field) {
            'status' => $this->statusCode = $value,
            'ip' => $this->ip = $value,
            'user' => $this->userId = $value,
            'visitor' => $this->visitorKey = $value,
            'device' => $this->deviceId = $value,
            'path' => $this->search = $value,
            'fingerprint' => $this->fingerprint = $value,
            default => null,
        };

        $this->tab = 'requests';
        $this->viewLogId = null;
        $this->resetPage();
    }

    /** "View requests" on an issue: apply its filter set to the request list. */
    public function applyFilter(array $filter): void
    {
        // Keep the chosen period; replace every other filter.
        $this->reset(['search', 'statusGroup', 'statusCode', 'visitor', 'method', 'area', 'type', 'slowOnly',
            'nPlusOneOnly', 'hideBots', 'fingerprint', 'ip', 'userId', 'visitorKey', 'deviceId']);

        foreach (['search', 'statusCode', 'fingerprint'] as $key) {
            if (isset($filter[$key]) && is_string($filter[$key])) {
                $this->{$key} = $filter[$key];
            }
        }

        $this->tab = 'requests';
        $this->resetPage();
    }

    /** Stat cards → jump to the request list with that filter. */
    public function quickFilter(string $filter): void
    {
        match ($filter) {
            'active' => $this->visitor = 'active',
            '5xx', '4xx' => [$this->statusGroup = $filter, $this->statusCode = ''],
            'slow' => $this->slowOnly = true,
            default => null,
        };

        $this->tab = 'requests';
        $this->resetPage();
    }

    public function viewLog(int $id): void
    {
        $this->viewLogId = $id;
    }

    public function closeDrawer(): void
    {
        $this->viewLogId = null;
    }

    public function purgeOlderThan(int $days): void
    {
        abort_unless(auth()->user()->can('request_monitor.manage'), 403);

        $deleted = RequestLog::where('created_at', '<', now()->subDays(max(0, $days)))->delete();

        activity('settings')->causedBy(auth()->user())->event('deleted')
            ->withProperties(['older_than_days' => $days, 'deleted' => $deleted])
            ->log('Request Monitor log purged');

        $this->dispatch('toast', ['type' => 'success', 'message' => 'Deleted ' . number_format($deleted) . ' request log ' . ($deleted === 1 ? 'entry' : 'entries') . '.']);
    }

    public function export(): StreamedResponse
    {
        abort_unless(auth()->user()->can('request_monitor.view'), 403);

        $filename = 'request-monitor-' . local_time(now())->format('Y-m-d-His') . '.csv';
        $query = $this->filteredQuery()->with('user:id,name')->latest('id')->limit(10000);

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, ['Time', 'Request ID', 'Method', 'Status', 'URL', 'Livewire action', 'Area', 'Type', 'Duration (ms)',
                'Queries', 'DB (ms)', 'Repeated query ×', 'Memory (MB)', 'IP', 'User', 'Bot', 'Exception']);

            foreach ($query->cursor() as $log) {
                fputcsv($handle, [
                    local_time($log->created_at)?->format('Y-m-d H:i:s'),
                    $log->request_id,
                    $log->method,
                    $log->status_code,
                    $log->url,
                    $log->livewire_action,
                    $log->area,
                    $log->type,
                    $log->duration_ms,
                    $log->query_count,
                    $log->query_ms,
                    $log->repeated_query_count,
                    $log->memory_mb,
                    $log->ip_address,
                    $log->user?->name,
                    $log->is_bot ? 'yes' : '',
                    $log->exception_class ? $log->exception_class . ': ' . $log->exception_message : '',
                ]);
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /** Period only — base for stats and the insight tabs. */
    private function periodQuery(): Builder
    {
        $query = RequestLog::query();

        if ($this->period === 'custom') {
            return $query
                ->when($this->siteDayToUtc($this->dateFrom), fn ($q, $from) => $q->where('created_at', '>=', $from))
                ->when($this->siteDayToUtc($this->dateTo, endOfDay: true), fn ($q, $to) => $q->where('created_at', '<=', $to));
        }

        $since = match ($this->period) {
            '1h' => now()->subHour(),
            '7d' => now()->subDays(7),
            '30d' => now()->subDays(30),
            default => now()->subDay(),
        };

        return $query->where('created_at', '>=', $since);
    }

    /** A Y-m-d date picked in the site's timezone → that day's UTC start/end; null if blank or invalid. */
    private function siteDayToUtc(string $date, bool $endOfDay = false): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }

        $day = Carbon::createFromFormat('Y-m-d', $date, site_timezone());

        return ($endOfDay ? $day->endOfDay() : $day->startOfDay())->utc();
    }

    private function activeVisitorsQuery()
    {
        return RequestLog::select('visitor_key')
            ->whereNotNull('visitor_key')
            ->where('created_at', '>=', now()->subMinutes(self::ACTIVE_MINUTES));
    }

    /** Period + every filter — the request list and CSV export. */
    private function filteredQuery(): Builder
    {
        $query = $this->periodQuery();
        $search = trim($this->search);

        $query->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
            ->where('path', 'like', "%{$search}%")
            ->orWhere('url', 'like', "%{$search}%")
            ->orWhere('route_name', 'like', "%{$search}%")
            ->orWhere('livewire_action', 'like', "%{$search}%")
            ->orWhere('exception_message', 'like', "%{$search}%")
            ->orWhere('request_id', $search)
        ));

        if (ctype_digit(trim($this->statusCode))) {
            $query->where('status_code', (int) trim($this->statusCode));
        } else {
            match ($this->statusGroup) {
                '2xx', '3xx', '4xx', '5xx' => $query->whereBetween('status_code', [(int) $this->statusGroup[0] * 100, (int) $this->statusGroup[0] * 100 + 99]),
                'errors' => $query->where('status_code', '>=', 400),
                default => null,
            };
        }

        if ($this->visitor !== '') {
            $this->visitor === 'active'
                ? $query->whereIn('visitor_key', $this->activeVisitorsQuery())
                : $query->where(fn ($w) => $w->whereNull('visitor_key')->orWhereNotIn('visitor_key', $this->activeVisitorsQuery()));
        }

        return $query
            ->when($this->method, fn ($q) => $q->where('method', $this->method))
            ->when($this->area, fn ($q) => $q->where('area', $this->area))
            ->when($this->type, fn ($q) => $q->where('type', $this->type))
            ->when($this->slowOnly, fn ($q) => $q->where('duration_ms', '>=', config('request-monitor.slow_ms')))
            ->when($this->nPlusOneOnly, fn ($q) => $q->where('repeated_query_count', '>=', config('request-monitor.n_plus_one')))
            ->when($this->hideBots, fn ($q) => $q->where('is_bot', false))
            ->when($this->fingerprint, fn ($q) => $q->where('fingerprint', $this->fingerprint))
            ->when($this->ip, fn ($q) => $q->where('ip_address', $this->ip))
            ->when(ctype_digit($this->userId), fn ($q) => $q->where('user_id', (int) $this->userId))
            ->when($this->visitorKey, fn ($q) => $q->where('visitor_key', $this->visitorKey))
            ->when(ctype_digit($this->deviceId), fn ($q) => $q->where('device_id', (int) $this->deviceId));
    }

    /** 95th-percentile response time — averages hide the slow tail. */
    private function p95(int $total): int
    {
        if ($total === 0) {
            return 0;
        }

        return (int) $this->periodQuery()
            ->orderBy('duration_ms')
            ->offset(max(0, (int) ceil($total * 0.95) - 1))
            ->limit(1)
            ->value('duration_ms');
    }

    public function render()
    {
        abort_unless(auth()->user()->can('request_monitor.view'), 403);

        $slowMs = (int) config('request-monitor.slow_ms');

        $stats = $this->periodQuery()->selectRaw('
            COUNT(*) as total,
            COUNT(DISTINCT visitor_key) as visitors,
            SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) as server_errors,
            SUM(CASE WHEN status_code >= 400 AND status_code < 500 THEN 1 ELSE 0 END) as client_errors,
            SUM(CASE WHEN duration_ms >= ? THEN 1 ELSE 0 END) as slow,
            AVG(duration_ms) as avg_ms
        ', [$slowMs])->first();

        $activeKeys = $this->activeVisitorsQuery()->distinct()->pluck('visitor_key')->flip();

        $issues = $logs = $errors = $slow = $pages = null;

        match ($this->tab) {
            'requests' => $logs = $this->filteredQuery()
                ->with('user:id,name')
                ->latest('id')
                ->paginate(30),
            'errors' => $errors = $this->periodQuery()
                ->where('status_code', '>=', 400)
                ->selectRaw('fingerprint, MAX(status_code) as status_code, COUNT(*) as hits, COUNT(DISTINCT visitor_key) as visitors,
                    COUNT(DISTINCT path) as urls, MIN(created_at) as first_seen, MAX(created_at) as last_seen, MAX(path) as path,
                    MAX(exception_class) as exception_class, MAX(exception_message) as exception_message,
                    MAX(exception_location) as exception_location, MAX(id) as latest_id')
                ->groupBy('fingerprint')
                ->orderByDesc('status_code')
                ->orderByDesc('hits')
                ->limit(100)
                ->get(),
            'slow' => $slow = $this->periodQuery()
                ->selectRaw('COALESCE(livewire_action, route_name, path) as target, type, COUNT(*) as hits, ROUND(AVG(duration_ms)) as avg_ms,
                    MAX(duration_ms) as max_ms, ROUND(AVG(query_count)) as avg_queries, ROUND(AVG(query_ms)) as avg_db_ms,
                    MAX(repeated_query_count) as max_repeat, SUM(CASE WHEN duration_ms >= ? THEN 1 ELSE 0 END) as slow_hits', [$slowMs])
                ->groupByRaw('COALESCE(livewire_action, route_name, path), type')
                ->orderByDesc('avg_ms')
                ->limit(100)
                ->get(),
            'pages' => $pages = $this->periodQuery()
                ->where('type', 'page')
                ->where('area', 'website')
                ->where('is_bot', false)
                ->selectRaw('path, COUNT(*) as hits, COUNT(DISTINCT visitor_key) as visitors, ROUND(AVG(duration_ms)) as avg_ms,
                    SUM(CASE WHEN status_code >= 400 THEN 1 ELSE 0 END) as errors')
                ->groupBy('path')
                ->orderByDesc('hits')
                ->limit(100)
                ->get(),
            default => $issues = app(IssueDetector::class)->detect(fn () => $this->periodQuery()),
        };

        $viewing = $this->viewLogId ? RequestLog::with('user:id,name,email')->find($this->viewLogId) : null;

        return view('livewire.admin.monitoring.request-monitor', [
            'stats' => $stats,
            'p95' => $this->p95((int) $stats->total),
            'activeNow' => $activeKeys->count(),
            'activeKeys' => $activeKeys,
            'issues' => $issues,
            'logs' => $logs,
            'errors' => $errors,
            'slow' => $slow,
            'pages' => $pages,
            'viewing' => $viewing,
            'slowMs' => $slowMs,
            'nPlusOne' => (int) config('request-monitor.n_plus_one'),
            'loggingEnabled' => (bool) config('request-monitor.enabled'),
            'retentionDays' => (int) config('request-monitor.retention_days'),
            'sampleRate' => (float) config('request-monitor.sample_rate'),
        ])->layout('layouts.admin.admin');
    }
}
