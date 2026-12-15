<?php

/*
 * Request Monitor (Admin → Request Monitor). Every web/API request — page
 * loads, Livewire actions, AJAX — is written to `request_logs` by
 * App\Http\Middleware\MonitorRequests after the response has been sent, so
 * logging adds nothing to what the visitor waits for.
 */
return [

    // Master switch. Off → nothing is written (the page still shows old rows).
    'enabled' => env('REQUEST_MONITOR_ENABLED', true),

    // Rows older than this are deleted daily (request-monitor:prune).
    'retention_days' => (int) env('REQUEST_MONITOR_RETENTION_DAYS', 14),

    // Share (0–1) of fast, successful requests to keep. Errors (4xx/5xx) and
    // slow requests are ALWAYS logged. Lower it on very busy sites.
    'sample_rate' => (float) env('REQUEST_MONITOR_SAMPLE_RATE', 1.0),

    // ── What counts as a problem (Issues tab) ──
    'slow_ms' => (int) env('REQUEST_MONITOR_SLOW_MS', 1000),     // slow request
    'slow_query_ms' => 100,      // one query this slow is worth showing
    'n_plus_one' => 5,           // same SQL repeated ≥ N times in one request
    'heavy_queries' => 50,       // queries per request
    'memory_mb' => 128,          // peak memory per request

    // Paths never logged (Str::is patterns, no leading slash).
    'ignore_paths' => [
        'up',
        'livewire/livewire.js', 'livewire/livewire.min.js', 'livewire/*.js.map',
        'build/*', 'storage/*', 'favicon.ico', 'robots.txt',
        '_debugbar/*', 'telescope/*', 'horizon/*',
    ],

    // Livewire components that only poll (wire:poll / $refresh). Their
    // refresh requests are skipped so they don't flood the log; real actions
    // (button clicks) on them are still logged.
    'quiet_components' => [
        'admin.advance.queue-monitor',
        'admin.topbar.notifications',
    ],

    // Query-string / route-parameter names whose values are masked as ***
    // (matched case-insensitively; also any name containing "token",
    // "secret" or "password"). OWASP: never log credentials or tokens.
    'redact_keys' => [
        'password', 'password_confirmation', 'current_password', 'pass', 'pwd',
        'token', 'secret', 'signature', 'code', 'otp', 'key', 'api_key',
        'apikey', 'auth', 'authorization', 'access_token', 'refresh_token',
        'pin',
    ],

];
