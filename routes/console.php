<?php

use App\Services\LicenseService;
use App\Services\UpdateService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('scheduler:heartbeat', function () {
    Cache::put('scheduler_last_ran_at', now());
})->purpose('Record a heartbeat used to verify the scheduler is running')
    ->everyMinute();

// Locked out of every approved browser: approve one from the server.
Artisan::command('devices:approve {request? : The # shown on the waiting page}', function () {
    $waiting = \App\Models\DeviceApproval::with(['device', 'user'])->where('status', 'pending')->latest('last_requested_at')->get();
    if (! $this->argument('request')) {
        $this->table(['#', 'Who', 'Device', 'IP', 'Asked'], $waiting->map(fn ($a) => [$a->id, $a->user?->name ?? $a->request_meta['name'] ?? '', $a->device?->label(), $a->request_ip, $a->last_requested_at?->diffForHumans()]));
        $this->info('Approve one: php artisan devices:approve <#>');

        return 0;
    }
    $approval = \App\Models\DeviceApproval::find((int) $this->argument('request'));
    if (! $approval) {
        $this->error('No such request.');

        return 1;
    }
    $approval->update(['status' => 'approved', 'decided_at' => now(), 'note' => 'Approved on the server']);
    \App\Services\Devices\DeviceApprovalService::forget($approval->device_id, (int) $approval->user_id);
    $this->info("Request #{$approval->id} approved.");

    return 0;
})->purpose('List devices waiting for approval, or approve one');

Artisan::command('devices:prune', function () {
    // Device visit history past its retention, and anonymous devices (no
    // user, no blocks) that haven't been seen for a long time.
    $visits = \App\Models\DeviceVisit::where('created_at', '<', now()->subDays(max(1, (int) config('devices.visit_retention_days'))))->delete();

    $devices = \App\Models\Device::whereNull('user_id')
        ->where(fn ($q) => $q->whereNull('last_active_at')->orWhere('last_active_at', '<', now()->subDays(max(1, (int) config('devices.prune_inactive_days')))))
        ->whereDoesntHave('blocks')
        ->whereDoesntHave('approvals', fn ($q) => $q->where('status', '!=', 'pending'))
        ->delete();

    $this->info("Deleted {$visits} old visit(s) and {$devices} inactive anonymous device(s).");
})->purpose('Prune old device visits and long-inactive anonymous devices')
    ->daily()
    ->withoutOverlapping();

Artisan::command('request-monitor:prune', function () {
    // Request Monitor log — keeps config('request-monitor.retention_days').
    $this->call('model:prune', ['--model' => [\App\Models\RequestLog::class]]);
})->purpose('Delete request_logs rows past their retention window')
    ->daily()
    ->withoutOverlapping();

// With QUEUE_CONNECTION=database every queued job (SMS, emails, notifications)
// just sits in the jobs table until a worker runs. Hosts without Supervisor
// only have the schedule:run cron, so drain the queue from here each minute;
// a Supervisor worker can run alongside safely. Site Settings → Queue Setup
// shows whether a worker is actually checking in.
// The queue name follows .env (e.g. DB_QUEUE for the database driver), the
// same value Advance → Queue Setup shows.
Schedule::command('queue:work --queue='.config('queue.connections.'.config('queue.default').'.queue', 'default')
        .' --stop-when-empty --max-time=55 --sleep=3')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

Artisan::command('license:check', function () {
    app(LicenseService::class)->check();
})->purpose('Re-validate the license with the remote server')
    ->daily();

Artisan::command('app:auto-update', function () {
    app(UpdateService::class)->run();
})->purpose('Check for and automatically apply application updates')
    ->hourly()
    ->withoutOverlapping();

Artisan::command('agents:retry-messages', function () {
    // WebSocket messages the agent hasn't ACKed: re-send (same msg_id) or give up.
    [$resent, $failed] = app(\App\Services\Agents\AgentMessenger::class)->retryUnacked();

    if ($resent || $failed) {
        $this->info("Re-sent {$resent}, failed {$failed} agent message(s).");
    }
})->purpose('Re-send unacknowledged agent WebSocket messages')
    ->everyTenSeconds()
    // Lock expires after 1 minute: a killed run (PC sleep, closed terminal) must not stop it for a day.
    ->withoutOverlapping(1);

Artisan::command('agents:prune-messages', function () {
    // Phone WebSocket message log: keep config('agents.messaging.keep_days').
    $deleted = \App\Models\AgentMessage::where('created_at', '<', now()->subDays(max(1, (int) config('agents.messaging.keep_days', 30))))->delete();
    $this->info("Deleted {$deleted} old phone message(s).");
})->purpose('Delete phone WebSocket messages past their retention')
    ->daily()
    ->withoutOverlapping();

Artisan::command('transactions:tick', function () {
    // Pending requests → a ready phone; stuck ones (no answer in time) → review.
    [$dispatched, $reviewed] = app(\App\Services\Transactions\TransactionService::class)->tick();
    if ($dispatched || $reviewed) {
        $this->info("Dispatched {$dispatched}, moved {$reviewed} to review.");
    }
})->purpose('Send pending transactions to phones and flag stuck ones')
    ->everyTenSeconds()
    // Lock expires after 1 minute: a killed run (PC sleep, closed terminal) must not stop it for a day.
    ->withoutOverlapping(1);
