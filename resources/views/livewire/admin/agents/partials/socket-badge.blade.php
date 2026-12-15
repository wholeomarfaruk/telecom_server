{{-- Live WebSocket state of a phone. $live: true | false | null (socket server down) --}}
@if ($live === null)
    <span class="inline-flex items-center gap-1.5 text-xs font-medium text-gray-400" title="{{ \App\Services\Agents\PhoneConnections::driver() === 'pusher' ? 'Pusher isn\'t reachable (check the PUSHER_* keys)' : 'The WebSocket server (php artisan reverb:start) isn\'t reachable' }}">
        <span class="w-2 h-2 rounded-full bg-gray-300"></span> Server offline
    </span>
@elseif ($live)
    <span class="inline-flex items-center gap-1.5 text-xs font-medium text-emerald-600"
        title="Connected since {{ local_time($agent->ws_connected_at)?->format('d M Y, h:i:s A') ?? '?' }}">
        <span class="relative flex w-2 h-2">
            <span class="absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75 animate-ping"></span>
            <span class="relative inline-flex w-2 h-2 rounded-full bg-emerald-500"></span>
        </span>
        Live{{ $agent->ws_connected_at ? ' · ' . $agent->ws_connected_at->diffForHumans(null, true) : '' }}
    </span>
@else
    <span class="inline-flex items-center gap-1.5 text-xs font-medium text-red-500"
        title="{{ $agent->ws_disconnected_at ? 'Disconnected ' . local_time($agent->ws_disconnected_at)->format('d M Y, h:i:s A') : 'Never connected' }}">
        <span class="w-2 h-2 rounded-full bg-red-400"></span>
        Not connected{{ $agent->ws_disconnected_at ? ' · ' . $agent->ws_disconnected_at->diffForHumans() : '' }}
    </span>
@endif
