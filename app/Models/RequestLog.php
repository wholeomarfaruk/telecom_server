<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per web/API request — written by App\Http\Middleware\MonitorRequests,
 * shown in Admin → Request Monitor.
 */
class RequestLog extends Model
{
    use MassPrunable;

    const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'is_bot' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Daily via request-monitor:prune (routes/console.php). */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(max(1, (int) config('request-monitor.retention_days'))));
    }

    public function getIsSlowAttribute(): bool
    {
        return $this->duration_ms >= (int) config('request-monitor.slow_ms');
    }

    public function hasNPlusOne(): bool
    {
        return $this->repeated_query_count >= (int) config('request-monitor.n_plus_one');
    }
}
