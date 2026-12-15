# Request Monitor

**Admin → Request Monitor** (`/admin/request-monitor`) logs every request to `request_logs`: page loads, Livewire actions, AJAX, API calls and 404s for unknown URLs. It then finds problems in that log for you.

## Tabs

| Tab | What it shows |
|---|---|
| **Issues** | Problems found automatically, most severe first (see below). Each one has a fix hint, **Latest** (opens the full request) and **View requests**. |
| **All requests** | The full log. Filters: search (URL, route, Livewire action, error, request ID), status, visitor, type, area, method, slow only, N+1 only, hide bots. Click a status, path, user, IP or error to narrow the list to it. |
| **Errors** | 4xx and 5xx responses grouped by cause. The same exception at the same `file:line` is one row, whatever URL it happened on. |
| **Slowest** | Endpoints and Livewire actions ranked by average time, with database time and the largest N+1 repeat count. |
| **Top pages** | The most visited website pages, without bots. |

The stats row shows requests, visitors, active now, 5xx, 4xx, slow requests, average and **p95**. p95 is the time 95% of requests stayed under, so it shows the slow tail that an average hides.

The top bar has a period picker, Live (refresh every 10s), CSV export, and Purge (needs `request_monitor.manage`).

## What the Issues tab detects

| Severity | Issue |
|---|---|
| critical | **Server error (5xx)**, grouped by exception and `file:line`, with how many URLs and users it affected |
| high | **Broken link**: a 404 reached from one of your own pages (bots are excluded) |
| high | **N+1 queries**: the same SQL runs N or more times in one request, usually because a `->with()` is missing |
| medium / high | **Slow endpoint**: average time ≥ `slow_ms`. The hint says whether the time is mostly database or PHP. |
| medium | **Slow query**, **too many queries** per request, **high memory**, external 404s, **419 Page expired** |
| low | Repeated **403**, **405** and **429** responses |

## How it works

- **Collection:** `App\Http\Middleware\MonitorRequests` is global middleware, so it also sees 404s for unknown routes. It measures the request in `handle()` and writes the row in `terminate()`, after the response has gone to the browser. A failed write is only logged as a warning and never breaks the request.
- **Database profile:** `App\Support\RequestMonitor\QueryCollector` is fed by one `DB::listen`. It records query count, total database time, the slowest query, and the most repeated SQL (the N+1 signal).
- **Request ID:** every response carries an `X-Request-Id` header. An incoming ID from a load balancer is reused. The 500 page shows **Reference: …**, and pasting that into the search box finds the exact request.
- **Privacy** (OWASP Logging Cheat Sheet):
  - passwords, tokens, OTP codes and API keys in query strings, route parameters such as `/reset-password/{token}`, and the referer are stored as `***`;
  - visitors are identified by an HMAC of the session ID, never the session cookie itself.
- **Bots:** crawlers, scanners and uptime monitors are flagged with `is_bot` and can be hidden.
- **Noise control:** the monitor page and auto-refreshing widgets (`quiet_components`) are not logged. Real button clicks on those widgets are still logged.

## Configuration

These live in `config/request-monitor.php` and `.env`:

| Setting | Default | Meaning |
|---|---|---|
| `REQUEST_MONITOR_ENABLED` | `true` | Master switch |
| `REQUEST_MONITOR_RETENTION_DAYS` | `14` | `request-monitor:prune` runs daily and deletes older rows |
| `REQUEST_MONITOR_SAMPLE_RATE` | `1.0` | Share of fast, successful requests to keep. Errors and slow requests are always kept. Lower it on busy sites. |
| `REQUEST_MONITOR_SLOW_MS` | `1000` | Threshold for a slow request |
| `n_plus_one` / `heavy_queries` / `memory_mb` / `slow_query_ms` | `5` / `50` / `128` / `100` | Thresholds for the Issues tab |
| `ignore_paths`, `quiet_components`, `redact_keys` | — | See the comments in the config file |

Permissions: `request_monitor.view` (see the page and export) and `request_monitor.manage` (purge).
