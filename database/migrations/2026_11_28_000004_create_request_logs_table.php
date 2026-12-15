<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Request Monitor — one row per web/API request
 * (App\Http\Middleware\MonitorRequests → Admin → Request Monitor).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_logs', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 64)->nullable()->index();   // X-Request-Id

            // No FK constraints — a log row must never block deleting a user,
            // and the insert stays a plain single-table write.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('visitor_key', 16)->nullable();            // hashed session id

            $table->string('method', 10);
            $table->string('url', 2048);
            $table->string('path', 512);
            $table->string('route_name')->nullable();
            $table->string('area', 20);                 // website | admin | api
            $table->string('type', 20);                 // page | livewire | ajax | other
            $table->string('livewire_action', 500)->nullable();

            $table->unsignedSmallInteger('status_code');
            $table->unsignedInteger('duration_ms');
            $table->unsignedSmallInteger('memory_mb')->default(0);

            // Database profile
            $table->unsignedSmallInteger('query_count')->default(0);
            $table->unsignedInteger('query_ms')->default(0);
            $table->unsignedSmallInteger('repeated_query_count')->default(0);  // N+1 signal
            $table->text('repeated_query')->nullable();
            $table->unsignedInteger('slowest_query_ms')->default(0);
            $table->text('slowest_query')->nullable();

            $table->string('ip_address', 45)->nullable();
            $table->string('referer', 2048)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->boolean('is_bot')->default(false);

            $table->string('exception_class')->nullable();
            $table->text('exception_message')->nullable();
            $table->string('exception_location', 512)->nullable();
            $table->string('fingerprint', 16)->nullable();   // groups the same error

            $table->timestamp('created_at')->nullable();

            $table->index('created_at');
            $table->index(['status_code', 'created_at']);
            $table->index(['fingerprint', 'created_at']);
            $table->index(['area', 'created_at']);
            $table->index(['type', 'created_at']);
            $table->index(['duration_ms', 'created_at']);
            $table->index(['visitor_key', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index('ip_address');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_logs');
    }
};
