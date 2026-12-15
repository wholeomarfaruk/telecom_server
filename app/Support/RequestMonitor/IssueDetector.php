<?php

namespace App\Support\RequestMonitor;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns the raw request log into a ranked list of problems for the
 * Request Monitor's "Issues" tab:
 *
 *   critical  server errors (5xx), grouped by cause (exception + file:line)
 *   high      broken links reached from your own pages · N+1 queries
 *   medium    slow endpoints · slow queries · heavy query counts · memory
 *             spikes · broken links from outside · session-expired (419)
 *   low       repeated 403 / 405 / 429 responses
 *
 * Every query is a GROUP BY over the selected period, so the work stays in
 * the database; each group is capped.
 */
class IssueDetector
{
    private const TARGET = 'COALESCE(livewire_action, route_name, path)';
    private const LIMIT = 15;

    public const SEVERITY_ORDER = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

    /**
     * @param  \Closure(): Builder  $base  fresh query scoped to the period
     * @return Collection<int, array<string, mixed>>
     */
    public function detect(\Closure $base): Collection
    {
        return collect()
            ->merge($this->serverErrors($base()))
            ->merge($this->brokenLinks($base()))
            ->merge($this->nPlusOne($base()))
            ->merge($this->slowEndpoints($base()))
            ->merge($this->slowQueries($base()))
            ->merge($this->heavyQueries($base()))
            ->merge($this->memorySpikes($base()))
            ->merge($this->clientErrors($base()))
            ->sortBy([
                fn ($a, $b) => self::SEVERITY_ORDER[$a['severity']] <=> self::SEVERITY_ORDER[$b['severity']],
                fn ($a, $b) => $b['count'] <=> $a['count'],
            ])
            ->values();
    }

    private function serverErrors(Builder $q): array
    {
        return $q->where('status_code', '>=', 500)
            ->selectRaw('fingerprint, COUNT(*) as hits, COUNT(DISTINCT user_id) as users, COUNT(DISTINCT path) as urls,
                MIN(created_at) as first_seen, MAX(created_at) as last_seen, MAX(status_code) as status_code,
                MAX(exception_class) as exception_class, MAX(exception_message) as exception_message,
                MAX(exception_location) as exception_location, MAX(path) as path, MAX(id) as latest_id')
            ->groupBy('fingerprint')
            ->orderByDesc('hits')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn ($r) => $this->issue('critical', 'Server error', $r->exception_class
                    ? class_basename($r->exception_class) . ': ' . Str::limit((string) $r->exception_message, 160)
                    : "HTTP {$r->status_code} on {$r->path}",
                detail: trim(($r->exception_location ? "at {$r->exception_location} · " : '')
                    . "{$r->urls} URL(s) · {$r->users} signed-in user(s) affected · first seen " . $this->ago($r->first_seen), ' ·'),
                hint: 'Open the latest occurrence for the full error and request details, fix the code at the location shown.',
                count: (int) $r->hits, lastSeen: $r->last_seen, filter: ['fingerprint' => (string) $r->fingerprint], logId: (int) $r->latest_id))
            ->all();
    }

    private function brokenLinks(Builder $q): array
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return $q->where('status_code', 404)->where('is_bot', false)->where('type', 'page')
            ->selectRaw('path, COUNT(*) as hits, COUNT(DISTINCT visitor_key) as visitors, MAX(referer) as referer, MAX(created_at) as last_seen, MAX(id) as latest_id')
            ->groupBy('path')
            ->orderByDesc('hits')
            ->limit(self::LIMIT)
            ->get()
            ->map(function ($r) use ($host) {
                $refHost = $r->referer ? parse_url((string) $r->referer, PHP_URL_HOST) : null;
                $internal = $refHost && $host && strcasecmp($refHost, $host) === 0;

                return $this->issue($internal ? 'high' : 'medium', 'Broken link', "404 Not Found: {$r->path}",
                    detail: $internal
                        ? 'Linked from your own page ' . $r->referer . " · {$r->visitors} visitor(s)"
                        : ($r->referer ? "Linked from {$r->referer}" : 'Typed / bookmarked URL') . " · {$r->visitors} visitor(s)",
                    hint: $internal ? 'Fix or remove the link on the referring page.' : 'Add a redirect if this URL used to exist.',
                    count: (int) $r->hits, lastSeen: $r->last_seen, filter: ['search' => $r->path, 'statusCode' => '404'], logId: (int) $r->latest_id);
            })
            ->all();
    }

    private function nPlusOne(Builder $q): array
    {
        $min = (int) config('request-monitor.n_plus_one', 5);

        return $q->where('repeated_query_count', '>=', $min)
            ->selectRaw(self::TARGET . ' as target, COUNT(*) as hits, MAX(repeated_query_count) as max_repeat,
                ROUND(AVG(duration_ms)) as avg_ms, MAX(repeated_query) as sample, MAX(created_at) as last_seen, MAX(id) as latest_id')
            ->groupByRaw(self::TARGET)
            ->orderByDesc('max_repeat')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn ($r) => $this->issue('high', 'N+1 queries', "Same query runs up to {$r->max_repeat}× per request — {$r->target}",
                detail: 'Repeated SQL: ' . Str::limit((string) $r->sample, 220) . " · avg {$r->avg_ms}ms",
                hint: 'Usually a relation loaded inside a loop — eager-load it with ->with(…) / ->load(…).',
                count: (int) $r->hits, lastSeen: $r->last_seen, filter: ['search' => $r->target], logId: (int) $r->latest_id))
            ->all();
    }

    private function slowEndpoints(Builder $q): array
    {
        $slow = (int) config('request-monitor.slow_ms', 1000);

        return $q->selectRaw(self::TARGET . ' as target, type, COUNT(*) as hits, ROUND(AVG(duration_ms)) as avg_ms, MAX(duration_ms) as max_ms,
                ROUND(AVG(query_ms)) as avg_db_ms, ROUND(AVG(query_count)) as avg_queries, MAX(created_at) as last_seen, MAX(id) as latest_id')
            ->groupByRaw(self::TARGET . ', type')
            ->havingRaw('AVG(duration_ms) >= ?', [$slow])
            ->orderByDesc('avg_ms')
            ->limit(self::LIMIT)
            ->get()
            ->map(function ($r) use ($slow) {
                $dbShare = $r->avg_ms > 0 ? (int) round($r->avg_db_ms / $r->avg_ms * 100) : 0;

                return $this->issue($r->avg_ms >= $slow * 3 ? 'high' : 'medium', 'Slow endpoint', "Avg {$r->avg_ms}ms (max {$r->max_ms}ms) — {$r->target}",
                    detail: "{$r->type} · {$r->avg_queries} queries avg · database ≈ {$dbShare}% of the time",
                    hint: $dbShare >= 50 ? 'Mostly database time: add indexes, eager loading or caching.' : 'Mostly PHP / external calls: profile the code path, queue slow work.',
                    count: (int) $r->hits, lastSeen: $r->last_seen, filter: ['search' => $r->target], logId: (int) $r->latest_id);
            })
            ->all();
    }

    private function slowQueries(Builder $q): array
    {
        return $q->whereNotNull('slowest_query')
            ->selectRaw('slowest_query, COUNT(*) as hits, MAX(slowest_query_ms) as max_ms, ROUND(AVG(slowest_query_ms)) as avg_ms,
                MAX(' . self::TARGET . ') as target, MAX(created_at) as last_seen, MAX(id) as latest_id')
            ->groupBy('slowest_query')
            ->orderByDesc('max_ms')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn ($r) => $this->issue('medium', 'Slow query', "Query took up to {$r->max_ms}ms (avg {$r->avg_ms}ms)",
                detail: Str::limit((string) $r->slowest_query, 220) . " · e.g. on {$r->target}",
                hint: 'Check the WHERE / ORDER BY columns have an index (EXPLAIN the query).',
                count: (int) $r->hits, lastSeen: $r->last_seen, filter: ['search' => $r->target], logId: (int) $r->latest_id))
            ->all();
    }

    private function heavyQueries(Builder $q): array
    {
        $heavy = (int) config('request-monitor.heavy_queries', 50);

        return $q->selectRaw(self::TARGET . ' as target, COUNT(*) as hits, ROUND(AVG(query_count)) as avg_queries, MAX(query_count) as max_queries,
                MAX(created_at) as last_seen, MAX(id) as latest_id')
            ->groupByRaw(self::TARGET)
            ->havingRaw('AVG(query_count) >= ?', [$heavy])
            ->orderByDesc('avg_queries')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn ($r) => $this->issue('medium', 'Too many queries', "{$r->avg_queries} queries per request (max {$r->max_queries}) — {$r->target}",
                detail: 'Many small queries add up even when each one is fast.',
                hint: 'Eager-load relations, cache lookups that repeat on every request, batch work.',
                count: (int) $r->hits, lastSeen: $r->last_seen, filter: ['search' => $r->target], logId: (int) $r->latest_id))
            ->all();
    }

    private function memorySpikes(Builder $q): array
    {
        $limit = (int) config('request-monitor.memory_mb', 128);

        return $q->where('memory_mb', '>=', $limit)
            ->selectRaw(self::TARGET . ' as target, COUNT(*) as hits, MAX(memory_mb) as max_mb, MAX(created_at) as last_seen, MAX(id) as latest_id')
            ->groupByRaw(self::TARGET)
            ->orderByDesc('max_mb')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn ($r) => $this->issue('medium', 'High memory', "Peak {$r->max_mb} MB — {$r->target}",
                detail: "PHP's memory_limit can kill the request; large result sets are the usual cause.",
                hint: 'Use chunk() / cursor() / pagination instead of loading everything at once.',
                count: (int) $r->hits, lastSeen: $r->last_seen, filter: ['search' => $r->target], logId: (int) $r->latest_id))
            ->all();
    }

    private function clientErrors(Builder $q): array
    {
        $labels = [
            403 => ['low', 'Forbidden (403)', 'Users reach pages they lack permission for — hide the link or grant the permission.'],
            405 => ['low', 'Method not allowed (405)', 'A form or script uses the wrong HTTP method for this route.'],
            419 => ['medium', 'Page expired (419)', 'CSRF / session timeout: forms left open too long, or session cookie problems.'],
            429 => ['low', 'Rate limited (429)', 'Clients hit a throttle — check for scripts or retries hammering this endpoint.'],
        ];

        return $q->whereIn('status_code', array_keys($labels))
            ->selectRaw('status_code, ' . self::TARGET . ' as target, COUNT(*) as hits, COUNT(DISTINCT visitor_key) as visitors,
                MAX(fingerprint) as fingerprint, MAX(created_at) as last_seen, MAX(id) as latest_id')
            ->groupByRaw('status_code, ' . self::TARGET)
            ->havingRaw('COUNT(*) >= 3')
            ->orderByDesc('hits')
            ->limit(self::LIMIT)
            ->get()
            ->map(function ($r) use ($labels) {
                [$severity, $title, $hint] = $labels[(int) $r->status_code];

                return $this->issue($severity, $title, "{$r->target}",
                    detail: "{$r->visitors} visitor(s)", hint: $hint,
                    count: (int) $r->hits, lastSeen: $r->last_seen, filter: ['fingerprint' => (string) $r->fingerprint], logId: (int) $r->latest_id);
            })
            ->all();
    }

    private function issue(string $severity, string $category, string $title, string $detail, string $hint,
        int $count, mixed $lastSeen, array $filter, int $logId): array
    {
        return compact('severity', 'category', 'title', 'detail', 'hint', 'count', 'filter', 'logId')
            + ['lastSeen' => $lastSeen ? Carbon::parse($lastSeen) : null];
    }

    private function ago(mixed $time): string
    {
        return $time ? Carbon::parse($time)->diffForHumans() : '—';
    }
}
