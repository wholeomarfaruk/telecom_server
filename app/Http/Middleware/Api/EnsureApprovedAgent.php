<?php

namespace App\Http\Middleware\Api;

use App\Models\AgentDevice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate 2 (after app.device): only an approved agent may handle actions —
 * jobs, results, SMS, config, and (later) the WebSocket channel.
 * Sets $request->attributes['agent'].
 */
class EnsureApprovedAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        $device = $request->attributes->get('device');
        $agent = $device ? AgentDevice::where('device_id', $device->id)->first() : null;

        if (! $agent instanceof AgentDevice) {
            return EnsureAppDevice::deny('phone_not_registered', 'Register this phone for services first.', 403);
        }

        if (! $agent->isApproved()) {
            return EnsureAppDevice::deny('phone_' . $agent->status, match ($agent->status) {
                AgentDevice::PENDING => 'This phone is waiting for administrator approval.',
                AgentDevice::REJECTED => 'This phone was rejected by the administrator.',
                default => 'This phone has been disabled by the administrator.',
            }, 403, ['phone_status' => $agent->status]);
        }

        $request->attributes->set('agent', $agent);

        return $next($request);
    }
}
