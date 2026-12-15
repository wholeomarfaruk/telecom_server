<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Models\DeviceIpAddress;
use App\Models\DeviceVisit;
use App\Support\Devices\UserAgentParser;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Gives every browser a permanent device id (cookie, mirrored in
 * localStorage by <x-device-fingerprint-script>), keeps its details (browser,
 * OS, device, IP, user) and records its page visits and IP history.
 *
 * Hot-path cost is kept low:
 *  - the device row is cached by fingerprint and only written when something
 *    changed (new device, new browser version, signed in as someone else);
 *  - user-agent parsing is cached per distinct UA (UserAgentParser);
 *  - bots are skipped — they don't keep cookies, so each request would
 *    otherwise create a new device row;
 *  - activity / IP / visit writes happen in terminate(), after the response
 *    has been sent.
 *
 * Sets $request->attributes['device'] for BlockGuard, the Request Monitor
 * and anything else that needs to know "which device is this".
 */
class DeviceTracker
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('devices.enabled')) {
            return $next($request);
        }

        $userAgent = (string) $request->userAgent();
        if ($userAgent === '') {
            return $next($request);
        }

        try {
            $parsed = app(UserAgentParser::class)->parse($userAgent);
            // DeviceDetector's bots + scripts / HTTP libraries (curl, python-requests…),
            // which never keep cookies either.
            $isBot = $parsed['is_bot'] || \App\Support\RequestMonitor\BotDetector::isBot($userAgent);
            if ($isBot && ! config('devices.track_bots')) {
                return $next($request);
            }

            $cookieName = (string) config('devices.cookie', 'device_fingerprint');
            $cookie = (string) $request->cookie($cookieName, '');
            // Only accept ids this app issued — never arbitrary strings.
            $isNew = ! Str::isUuid($cookie);
            $fingerprint = $isNew ? (string) Str::uuid() : strtolower($cookie);

            $request->attributes->set('device', $this->resolveDevice($fingerprint, $userAgent, $parsed, $request));
        } catch (Throwable $e) {
            // Tracking must never break a page (e.g. before the migration runs).
            Log::warning('Device tracking failed: ' . $e->getMessage());

            return $next($request);
        }

        $response = $next($request);

        // Cookies are headers, so this must happen before the response is sent.
        if ($isNew) {
            $response->headers->setCookie(Cookie::make(
                $cookieName,
                $fingerprint,
                60 * 24 * 365 * 10,   // ~10 years
                '/',
                null,
                $request->isSecure(),
                false,                 // readable by the localStorage self-heal script
                false,
                'lax',
            ));
        }

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $device = $request->attributes->get('device');
        if (! $device instanceof Device) {
            return;
        }

        try {
            $this->touchActivity($device, $request);

            if ($this->shouldLogVisit($request)) {
                $this->recordVisit($device, $request, $response);
            }
        } catch (Throwable $e) {
            Log::warning('Device tracking write failed: ' . $e->getMessage());
        }
    }

    /** Cached lookup; one portable upsert only when the row is new or changed. */
    protected function resolveDevice(string $fingerprint, string $userAgent, array $parsed, Request $request): Device
    {
        $cacheKey = static::cacheKey($fingerprint);
        $userId = $request->user()?->getAuthIdentifier();
        $uaHash = sha1($userAgent);

        $device = Cache::get($cacheKey);

        $stale = ! $device instanceof Device
            || $device->user_agent_hash !== $uaHash
            || ($userId !== null && (int) $device->user_id !== (int) $userId);

        if (! $stale) {
            return $device;
        }

        $now = now();
        $row = [
            'fingerprint' => $fingerprint,
            'user_agent' => Str::limit($userAgent, 1000, ''),
            'user_agent_hash' => $uaHash,
            'sec_ch_ua' => $request->header('Sec-CH-UA') ? Str::limit($request->header('Sec-CH-UA'), 1000, '') : null,
            'device_type' => $parsed['device_type'],
            'platform' => $parsed['platform'],
            'device_brand' => $parsed['device_brand'],
            'device_model' => $parsed['device_model'],
            'operating_system' => $parsed['operating_system'],
            'os_version' => $parsed['os_version'],
            'browser' => $parsed['browser'],
            'browser_version' => $parsed['browser_version'],
            'language' => $request->header('Accept-Language') ? Str::limit($request->header('Accept-Language'), 250, '') : null,
            'ip_address' => $request->ip(),
            'last_active_at' => $now,
        ];

        // Identity columns follow the browser; admin decisions (is_trusted),
        // first-seen time and last_active_at (throttled in terminate) don't.
        $update = ['user_agent', 'user_agent_hash', 'sec_ch_ua', 'device_type', 'platform', 'device_brand', 'device_model',
            'operating_system', 'os_version', 'browser', 'browser_version', 'language', 'ip_address'];

        // A guest request never clears the owner of a device.
        if ($userId !== null) {
            $row['user_id'] = $userId;
            $update[] = 'user_id';
        }

        Device::upsert([$row], ['fingerprint'], $update);

        $device = Device::where('fingerprint', $fingerprint)->firstOrFail();
        Cache::put($cacheKey, $device, now()->addMinutes(5));

        return $device;
    }

    /** last_active_at + IP hit counter, at most once per throttle window per device. */
    protected function touchActivity(Device $device, Request $request): void
    {
        $throttle = (int) config('devices.activity_throttle_seconds', 300);

        if (! Cache::add('device-touch:' . $device->id, true, $throttle)) {
            return;
        }

        $now = now();
        Device::whereKey($device->id)->update(['last_active_at' => $now, 'ip_address' => $request->ip()]);

        if ($ip = $request->ip()) {
            DeviceIpAddress::upsert(
                [['device_id' => $device->id, 'ip_address' => $ip, 'hits' => 1, 'first_seen_at' => $now, 'last_seen_at' => $now]],
                ['device_id', 'ip_address'],
                ['hits' => DB::raw('hits + 1'), 'last_seen_at'],
            );
        }

        Cache::forget(static::cacheKey($device->fingerprint));
    }

    protected function shouldLogVisit(Request $request): bool
    {
        return $request->isMethod('GET')
            && ! $request->ajax()
            && ! $request->hasHeader('X-Livewire')
            && ! $request->expectsJson()
            && ! str_starts_with($request->path(), 'livewire');
    }

    protected function recordVisit(Device $device, Request $request, Response $response): void
    {
        [$visitable, $contentType, $contentSlug, $contentTitle] = $this->resolveContent($request);

        DeviceVisit::create([
            'device_id' => $device->id,
            'url' => Str::limit($request->fullUrl(), 2048, ''),
            'route_name' => $request->route()?->getName(),
            'method' => $request->method(),
            'status_code' => $response->getStatusCode(),
            'ip_address' => $request->ip(),
            'referer' => $request->header('referer') ? Str::limit($request->header('referer'), 2048, '') : null,
            'visitable_type' => $visitable?->getMorphClass(),
            'visitable_id' => $visitable?->getKey(),
            'content_type' => $contentType,
            'content_slug' => $contentSlug,
            'content_title' => $contentTitle ? Str::limit($contentTitle, 250, '') : null,
            'created_at' => now(),
        ]);
    }

    /** @return array{0: ?Model, 1: ?string, 2: ?string, 3: ?string} */
    protected function resolveContent(Request $request): array
    {
        $routes = (array) config('devices.visitable_routes', []);
        $routeName = $request->route()?->getName();

        if (! $routeName || ! isset($routes[$routeName])) {
            return [null, null, null, null];
        }

        [$contentType, $modelClass, $column] = $routes[$routeName];
        $value = $request->route($column);

        if ($value instanceof Model) {   // route-model binding already resolved it
            return [$value, $contentType, (string) $value->getAttribute($column), $value->name ?? $value->title ?? null];
        }

        if (! $value) {
            return [null, $contentType, null, null];
        }

        $model = $modelClass::query()->where($column, $value)->first();

        return [$model, $contentType, (string) $value, $model?->name ?? $model?->title ?? null];
    }

    public static function cacheKey(string $fingerprint): string
    {
        return 'device-fp:' . $fingerprint;
    }
}
