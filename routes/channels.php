<?php

use App\Models\AgentDevice;
use Illuminate\Support\Facades\Broadcast;

/*
| Channel authorization — POST /api/broadcasting/auth (see bootstrap/app.php).
| That route runs auth:sanctum + app.device + phone.approved, so only an
| approved agent's app token gets here (gate 2), and only for its own channel.
*/

Broadcast::channel('phone.{agentId}', function ($user, int $agentId) {
    $agent = request()->attributes->get('agent');

    $allowed = $agent instanceof AgentDevice
        && $agent->id === $agentId
        && $agent->isApproved();

    if ($allowed) {
        // The phone is joining its channel now (Admin → Phones shows it live).
        $agent->forceFill(['ws_connected_at' => now()])->save();
        \Illuminate\Support\Facades\Cache::forget('phone-connections');
    }

    return $allowed;
});
