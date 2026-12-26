<?php

/*
 * Device tracking & access control (Admin → Devices).
 *
 * App\Http\Middleware\DeviceTracker gives every browser a permanent device
 * id (cookie + localStorage), records its IPs and page visits, and links it
 * to the user who signs in on it. Blocks (IP / device / user) are enforced
 * by App\Services\BlockGuard.
 */
return [

    'enabled' => env('DEVICE_TRACKING_ENABLED', true),

    'cookie' => 'device_fingerprint',

    // A device counts as "active now" when seen within this many minutes.
    'active_minutes' => 5,

    // last_active_at / IP hit counters are re-written at most this often per device.
    'activity_throttle_seconds' => 300,

    // Crawlers, scanners, curl… don't keep cookies, so tracking them would
    // create a new device row on every request. Off by default.
    'track_bots' => false,

    // devices:prune (daily): visit history older than this is deleted…
    'visit_retention_days' => (int) env('DEVICE_VISIT_RETENTION_DAYS', 90),
    // …and anonymous devices (no user, no blocks) unseen this long are removed.
    'prune_inactive_days' => (int) env('DEVICE_PRUNE_INACTIVE_DAYS', 180),

    /*
     * Route name → [content label, model class, route parameter / column].
     * Visits to these routes are tagged with the model they show, so you can
     * see who viewed which product / post / page. Example:
     *   'blog.show' => ['post', \App\Models\Post::class, 'slug'],
     */
    'visitable_routes' => [],

    /*
     * Device access approval (Admin → Devices → Access Requests).
     * When on, a browser opens no page at all (not even the login page) until
     * an admin approves it, and an Android app can't sign in; superadmins
     * included. The admin-panel toggle (settings group "devices", key
     * "approval_required") overrides this default. Locked out of every
     * approved browser: php artisan devices:approve
     */
    'approval' => [
        'enabled' => env('DEVICE_APPROVAL_ENABLED', true),
        'exempt_roles' => [],   // app sign-in only; browsers are never exempt
    ],

];
