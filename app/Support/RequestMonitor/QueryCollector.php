<?php

namespace App\Support\RequestMonitor;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Str;

/**
 * Per-request database profile for the Request Monitor: how many queries,
 * how long they took, the slowest one, and the most repeated statement.
 *
 * The same SQL text (bindings are placeholders, so `where id = ?` with
 * different ids counts as one statement) running many times in one request
 * is the classic N+1 problem — usually a missing ->with() eager load.
 *
 * Bound as `scoped` (fresh per request / job) and fed by one DB::listen
 * registered in AppServiceProvider.
 */
class QueryCollector
{
    private int $count = 0;
    private float $totalMs = 0.0;
    private float $slowestMs = 0.0;
    private ?string $slowestSql = null;

    /** @var array<string, int> sql => times seen */
    private array $seen = [];

    private bool $paused = false;

    public function record(QueryExecuted $query): void
    {
        if ($this->paused) {
            return;
        }

        $this->count++;
        $this->totalMs += $query->time;

        if ($query->time > $this->slowestMs) {
            $this->slowestMs = $query->time;
            $this->slowestSql = $query->sql;
        }

        // Cap memory on pathological requests (thousands of distinct queries).
        if (isset($this->seen[$query->sql]) || count($this->seen) < 500) {
            $this->seen[$query->sql] = ($this->seen[$query->sql] ?? 0) + 1;
        }
    }

    /** Stop counting (the monitor's own INSERT must not count). */
    public function pause(): void
    {
        $this->paused = true;
    }

    /** Start a fresh profile (after each request is logged). */
    public function reset(): void
    {
        $this->count = 0;
        $this->totalMs = 0.0;
        $this->slowestMs = 0.0;
        $this->slowestSql = null;
        $this->seen = [];
        $this->paused = false;
    }

    /**
     * @return array{query_count:int, query_ms:int, repeated_query_count:int, repeated_query:?string, slowest_query_ms:int, slowest_query:?string}
     */
    public function summary(): array
    {
        $repeatedSql = null;
        $repeatedCount = 0;

        foreach ($this->seen as $sql => $times) {
            if ($times > $repeatedCount) {
                $repeatedCount = $times;
                $repeatedSql = $sql;
            }
        }

        $slowQueryMs = (int) config('request-monitor.slow_query_ms', 100);

        return [
            'query_count' => min($this->count, 65535),
            'query_ms' => (int) round($this->totalMs),
            // Only meaningful when a statement ran more than once.
            'repeated_query_count' => $repeatedCount > 1 ? min($repeatedCount, 65535) : 0,
            'repeated_query' => $repeatedCount > 1 ? Str::limit($repeatedSql, 1000) : null,
            'slowest_query_ms' => (int) round($this->slowestMs),
            'slowest_query' => $this->slowestMs >= $slowQueryMs ? Str::limit((string) $this->slowestSql, 1000) : null,
        ];
    }
}
