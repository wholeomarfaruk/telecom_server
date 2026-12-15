<?php

namespace App\Support\RequestMonitor;

/**
 * Cheap user-agent check so crawler / scanner / uptime-monitor traffic can
 * be filtered out of the Request Monitor (most "404 /wp-login.php" noise
 * comes from these).
 */
class BotDetector
{
    private const PATTERN = '/bot|crawl|spider|slurp|scan|curl|wget|python-requests|python-urllib|httpclient|go-http-client'
        . '|java\/|okhttp|libwww|headless|phantom|puppeteer|playwright|lighthouse|pingdom|uptime|monitor'
        . '|facebookexternalhit|whatsapp|telegrambot|preview|feedfetcher|semrush|ahrefs|mj12|dotbot|petalbot/i';

    public static function isBot(?string $userAgent): bool
    {
        // No user agent at all is almost never a real browser.
        return $userAgent === null || trim($userAgent) === '' || (bool) preg_match(self::PATTERN, $userAgent);
    }
}
