<?php

namespace App\Http\Middleware;

use App\Models\RequestLog;
use App\Support\RequestMonitor\BotDetector;
use App\Support\RequestMonitor\QueryCollector;
use App\Support\RequestMonitor\Redactor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Request Monitor: logs every web / API request — page loads, Livewire
 * actions, AJAX — with status, timing, DB profile (count, time, slowest,
 * most repeated = N+1) and the exception behind any error.
 *
 * handle() measures and tags the request with an X-Request-Id (shown on the
 * 500 page so a user's report can be traced). The INSERT happens in
 * terminate(), after the response has reached the browser, so logging
 * adds nothing to what the visitor waits for.
 */
class MonitorRequests
{
    /** Livewire component of the monitor page itself — never logged. */
    public const SELF_COMPONENT = 'admin.monitoring.request-monitor';

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $this->requestId($request);
        $request->attributes->set('request_id', $requestId);

        if (! config('request-monitor.enabled')) {
            return $this->tag($next($request), $requestId);
        }

        // Profile only this request (not boot-time / previous-request queries).
        app(QueryCollector::class)->reset();

        $response = $next($request);

        // Measured when the response is ready — terminate() runs after it
        // was sent and would include the transfer time.
        $start = defined('LARAVEL_START') ? LARAVEL_START : $request->server('REQUEST_TIME_FLOAT', microtime(true));
        $request->attributes->set('request_monitor', [
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
            'memory_mb' => (int) round(memory_get_peak_usage(true) / 1048576),
            'db' => app(QueryCollector::class)->summary(),
        ]);

        return $this->tag($response, $requestId);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            $this->write($request, $response);
        } finally {
            // Fresh profile for the next request in long-running processes.
            app(QueryCollector::class)->reset();
        }
    }

    private function write(Request $request, Response $response): void
    {
        $measured = $request->attributes->get('request_monitor');

        if (! $measured || $this->ignoredPath($request)) {
            return;
        }

        try {
            $livewireAction = $this->livewireAction($request);
            if ($livewireAction === false) {
                return; // monitor page itself, or a quiet polling component
            }

            $status = $response->getStatusCode();
            if (! $this->keep($status, $measured['duration_ms'])) {
                return;
            }

            app(QueryCollector::class)->pause();

            $exception = $response->exception ?? null;
            $exception = $exception instanceof Throwable ? $exception : null;
            $location = $exception
                ? Str::limit(str_replace(base_path() . DIRECTORY_SEPARATOR, '', $exception->getFile()) . ':' . $exception->getLine(), 512, '')
                : null;
            $redactor = app(Redactor::class);
            $path = Str::limit($redactor->path($request), 512, '');
            $userAgent = $request->userAgent();

            RequestLog::create([
                'request_id' => $request->attributes->get('request_id'),
                'user_id' => $request->user()?->getAuthIdentifier(),
                'visitor_key' => $this->visitorKey($request),
                'device_id' => ($device = $request->attributes->get('device')) instanceof \App\Models\Device ? $device->id : null,
                'method' => $request->method(),
                'url' => Str::limit($redactor->url($request), 2048, ''),
                'path' => $path,
                'route_name' => $request->route()?->getName(),
                'area' => $this->area($request, $livewireAction),
                'type' => $this->type($request),
                'livewire_action' => $livewireAction ? Str::limit($livewireAction, 500, '…') : null,
                'status_code' => $status,
                'duration_ms' => min($measured['duration_ms'], 4294967295),
                'memory_mb' => min($measured['memory_mb'], 65535),
                ...$measured['db'],
                'ip_address' => $request->ip(),
                'referer' => $request->header('referer') ? Str::limit((string) $redactor->anyUrl($request->header('referer')), 2048, '') : null,
                'user_agent' => $userAgent ? Str::limit($userAgent, 512, '') : null,
                'is_bot' => BotDetector::isBot($userAgent),
                'exception_class' => $exception ? get_class($exception) : null,
                'exception_message' => $exception ? Str::limit($exception->getMessage(), 2000) : null,
                'exception_location' => $location,
                'fingerprint' => $this->fingerprint($status, $exception, $location, $request->route()?->getName() ?? $path),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            // Monitoring must never break anything — e.g. before the migration runs.
            Log::warning('Request Monitor write failed: ' . $e->getMessage());
        }
    }

    /**
     * Same bug → same fingerprint, whatever URL it happened on:
     * exceptions by class + file:line, other errors by status + route.
     */
    private function fingerprint(int $status, ?Throwable $exception, ?string $location, string $target): ?string
    {
        if ($exception && $status >= 500) {
            return substr(sha1(get_class($exception) . '|' . $location), 0, 16);
        }

        return $status >= 400 ? substr(sha1($status . '|' . $target), 0, 16) : null;
    }

    /** Errors and slow requests always; the rest per sample_rate. */
    private function keep(int $status, int $durationMs): bool
    {
        if ($status >= 400 || $durationMs >= (int) config('request-monitor.slow_ms')) {
            return true;
        }

        $rate = (float) config('request-monitor.sample_rate', 1.0);

        return $rate >= 1.0 || ($rate > 0 && mt_rand() / mt_getrandmax() < $rate);
    }

    /** Reuse an upstream X-Request-Id (load balancer / proxy) when it looks sane. */
    private function requestId(Request $request): string
    {
        $incoming = (string) $request->headers->get('X-Request-Id', '');

        return preg_match('/^[A-Za-z0-9._\-]{8,64}$/', $incoming) ? $incoming : (string) Str::ulid();
    }

    private function tag(Response $response, string $requestId): Response
    {
        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }

    /** Hashed session id — groups a visitor's requests without storing the cookie value. */
    private function visitorKey(Request $request): ?string
    {
        $raw = $request->hasSession() ? $request->session()->getId() : $request->ip() . '|' . $request->userAgent();

        return $raw ? substr(hash_hmac('sha256', (string) $raw, (string) config('app.key')), 0, 16) : null;
    }

    private function ignoredPath(Request $request): bool
    {
        $path = ltrim($request->path(), '/');

        // Livewire's own JS bundle / assets (its update endpoint is a POST).
        if ($request->isMethod('GET') && str_starts_with($path, 'livewire')) {
            return true;
        }

        return Str::is((array) config('request-monitor.ignore_paths', []), $path);
    }

    /**
     * "component@method" for each component in a Livewire update request
     * ("component@event:name" for dispatched events, "component@set:prop"
     * for bare property syncs); null for non-Livewire requests; false when
     * the request only touches the monitor page or a quiet poller's refresh.
     */
    private function livewireAction(Request $request): string|false|null
    {
        if (! $request->hasHeader('X-Livewire')) {
            return null;
        }

        $quiet = (array) config('request-monitor.quiet_components', []);
        $parts = [];
        $allSkippable = true;

        foreach ((array) $request->input('components', []) as $component) {
            $snapshot = json_decode($component['snapshot'] ?? '', true);
            $name = $snapshot['memo']['name'] ?? '?';

            $actions = [];
            foreach ((array) ($component['calls'] ?? []) as $call) {
                $method = $call['method'] ?? '';
                $actions[] = $method === '__dispatch' ? 'event:' . ($call['params'][0] ?? '?') : $method;
            }

            if (! $actions && ! empty($component['updates'])) {
                $actions[] = 'set:' . implode(',', array_keys((array) $component['updates']));
            }

            $isRefreshOnly = ! array_diff($actions, ['$refresh']);
            $skippable = $name === self::SELF_COMPONENT || (in_array($name, $quiet, true) && $isRefreshOnly);
            $allSkippable = $allSkippable && $skippable;

            $parts[] = $name . ($actions ? '@' . implode(',', $actions) : '');
        }

        if ($parts && $allSkippable) {
            return false;
        }

        return $parts ? implode(' | ', $parts) : null;
    }

    private function area(Request $request, ?string $livewireAction): string
    {
        $path = $request->path();

        if ($path === 'admin' || str_starts_with($path, 'admin/') || str_starts_with((string) $livewireAction, 'admin.')) {
            return 'admin';
        }

        if ($path === 'api' || str_starts_with($path, 'api/')) {
            return 'api';
        }

        return 'website';
    }

    private function type(Request $request): string
    {
        if ($request->hasHeader('X-Livewire')) {
            return 'livewire';
        }

        if ($request->ajax() || $request->expectsJson()) {
            return 'ajax';
        }

        return $request->isMethod('GET') ? 'page' : 'other';
    }
}
