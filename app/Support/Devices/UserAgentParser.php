<?php

namespace App\Support\Devices;

use DeviceDetector\ClientHints;
use DeviceDetector\DeviceDetector;
use Illuminate\Support\Facades\Cache;

/**
 * matomo/device-detector wrapper. Parsing a user agent costs a few
 * milliseconds (hundreds of regexes), so results are cached per distinct
 * UA string — the same browser version is parsed once, not on every request.
 */
class UserAgentParser
{
    /**
     * @return array{is_bot:bool, device_type:string, platform:string, device_brand:?string, device_model:?string,
     *               operating_system:?string, os_version:?string, browser:?string, browser_version:?string}
     */
    public function parse(string $userAgent, array $headers = []): array
    {
        $key = 'device-ua:' . sha1($userAgent . '|' . ($headers['sec-ch-ua'] ?? ''));

        return Cache::remember($key, now()->addDay(), function () use ($userAgent, $headers) {
            $dd = new DeviceDetector($userAgent, $headers ? ClientHints::factory($headers) : null);
            $dd->discardBotInformation();
            $dd->parse();

            if ($dd->isBot()) {
                return ['is_bot' => true] + array_fill_keys(['device_type', 'platform'], 'bot')
                    + array_fill_keys(['device_brand', 'device_model', 'operating_system', 'os_version', 'browser', 'browser_version'], null);
            }

            $os = $dd->getOs('name');

            return [
                'is_bot' => false,
                'device_type' => $dd->getDeviceName() ?: 'unknown',
                'platform' => $os ?: 'unknown',
                'device_brand' => $dd->getBrandName() ?: null,
                'device_model' => $dd->getModel() ?: null,
                'operating_system' => $os ?: null,
                'os_version' => $dd->getOs('version') ?: null,
                'browser' => $dd->getClient('name') ?: null,
                'browser_version' => $dd->getClient('version') ?: null,
            ];
        });
    }
}
