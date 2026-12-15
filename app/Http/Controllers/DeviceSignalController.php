<?php

namespace App\Http\Controllers;

use App\Http\Middleware\DeviceTracker;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Client-side signals DeviceTracker can't read from headers (screen size /
 * pixel density, timezone) — posted at most once a day per browser by
 * <x-device-fingerprint-script>, off the critical render path.
 */
class DeviceSignalController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $device = $request->attributes->get('device');

        if (! $device instanceof Device) {
            return response()->json(['ok' => false]);
        }

        // devicePixelRatio is a raw float (zoomed browsers / webviews send
        // 1.100000023841858) — round so it fits the column.
        if (is_numeric($request->input('screen_density'))) {
            $request->merge(['screen_density' => (string) round((float) $request->input('screen_density'), 2)]);
        }

        $data = $request->validate([
            'screen_resolution' => ['nullable', 'string', 'max:20', 'regex:/^\d{2,5}x\d{2,5}$/'],
            'screen_density' => 'nullable|numeric|min:0.1|max:10',
            'timezone' => ['nullable', 'string', 'max:100', 'timezone:all'],
        ]);

        Device::whereKey($device->id)->update(array_filter($data, fn ($v) => $v !== null));
        Cache::forget(DeviceTracker::cacheKey($device->fingerprint));

        return response()->json(['ok' => true]);
    }
}
