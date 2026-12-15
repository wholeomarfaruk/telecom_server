<?php

namespace App\Support\RequestMonitor;

use Illuminate\Http\Request;

/**
 * Masks credentials before a URL is written to the request log — query
 * parameters (?token=…, ?password=…) and route parameters (the {token} in
 * /reset-password/{token}). OWASP Logging Cheat Sheet: never log passwords,
 * session ids, access tokens or other secrets.
 */
class Redactor
{
    public const MASK = '***';

    public function isSensitive(string $name): bool
    {
        $name = strtolower($name);

        if (in_array($name, array_map('strtolower', (array) config('request-monitor.redact_keys', [])), true)) {
            return true;
        }

        return str_contains($name, 'token') || str_contains($name, 'secret') || str_contains($name, 'password');
    }

    /** Full URL with sensitive query + route parameter values masked. */
    public function url(Request $request): string
    {
        $path = $this->path($request);
        $query = $this->query($request->query());

        return rtrim($request->getSchemeAndHttpHost() . $request->getBaseUrl(), '/') . $path . ($query !== '' ? '?' . $query : '');
    }

    /** "/reset-password/***" — leading slash, sensitive route params masked. */
    public function path(Request $request): string
    {
        $path = '/' . ltrim($request->path(), '/');

        foreach ((array) $request->route()?->parameters() as $name => $value) {
            if (is_scalar($value) && (string) $value !== '' && $this->isSensitive((string) $name)) {
                $path = str_replace('/' . rawurlencode((string) $value), '/' . self::MASK, $path);
                $path = str_replace('/' . $value, '/' . self::MASK, $path);
            }
        }

        return $path;
    }

    /** Masks sensitive values in an arbitrary URL string (e.g. the Referer header). */
    public function anyUrl(?string $url): ?string
    {
        if ($url === null || $url === '' || ! str_contains($url, '?')) {
            return $url;
        }

        [$base, $qs] = explode('?', $url, 2);
        [$qs, $fragment] = array_pad(explode('#', $qs, 2), 2, null);
        parse_str($qs, $params);

        return $base . '?' . $this->query($params) . ($fragment !== null ? '#' . $fragment : '');
    }

    private function query(array $params): string
    {
        array_walk_recursive($params, function (&$value, $key) {
            if ($this->isSensitive((string) $key)) {
                $value = self::MASK;
            }
        });

        foreach ($params as $key => $value) {
            if (is_array($value) && $this->isSensitive((string) $key)) {
                $params[$key] = self::MASK;
            }
        }

        return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
