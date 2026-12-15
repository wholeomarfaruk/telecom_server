<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Device tracking & access control.
 *
 *  devices              one row per browser (permanent cookie id)
 *  device_ip_addresses  every IP a device used, with hit counts
 *  device_visits        page-view history per device
 *  blocks               IP / device / user blocks, per scope, optional expiry
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('fingerprint', 64)->unique();

            $table->text('user_agent')->nullable();
            $table->string('user_agent_hash', 40)->nullable();
            $table->text('sec_ch_ua')->nullable();

            $table->string('device_type', 40)->default('unknown');   // desktop, smartphone, tablet…
            $table->string('platform', 60)->default('unknown');
            $table->string('device_brand')->nullable();
            $table->string('device_model')->nullable();
            $table->string('operating_system')->nullable();
            $table->string('os_version')->nullable();
            $table->string('browser')->nullable();
            $table->string('browser_version')->nullable();

            $table->string('screen_resolution', 20)->nullable();
            $table->string('screen_density', 10)->nullable();
            $table->string('language')->nullable();
            $table->string('timezone', 100)->nullable();

            $table->string('ip_address', 45)->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('last_active_at')->nullable();
            $table->boolean('is_trusted')->default(false);
            $table->timestamps();

            $table->index('last_active_at');
            $table->index('device_type');
            $table->index('is_trusted');
            $table->index(['user_id', 'last_active_at']);
        });

        Schema::create('device_ip_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('devices')->cascadeOnDelete();
            $table->string('ip_address', 45);
            $table->unsignedInteger('hits')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamps();

            $table->unique(['device_id', 'ip_address']);
            $table->index(['ip_address', 'last_seen_at']);
        });

        Schema::create('device_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('devices')->cascadeOnDelete();
            $table->string('url', 2048);
            $table->string('route_name')->nullable();
            $table->string('method', 10);
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('referer', 2048)->nullable();

            // What the page showed (config('devices.visitable_routes')).
            $table->nullableMorphs('visitable');
            $table->string('content_type', 50)->nullable();
            $table->string('content_slug')->nullable();
            $table->string('content_title')->nullable();

            $table->timestamp('created_at')->nullable();

            $table->index(['device_id', 'created_at']);
            $table->index(['content_type', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('blocks', function (Blueprint $table) {
            $table->id();
            // A polymorphic target (Device, User) or a bare IP — never both.
            $table->nullableMorphs('blockable');
            $table->string('ip_address', 45)->nullable();
            $table->string('scope', 30);   // full_site | login | registration | admin_panel
            $table->text('reason')->nullable();
            $table->foreignId('blocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['blockable_type', 'blockable_id', 'scope', 'is_active'], 'blocks_target_scope_active_idx');
            $table->index(['ip_address', 'scope', 'is_active'], 'blocks_ip_scope_active_idx');
            $table->index('expires_at');
        });

        // Request Monitor ↔ device
        Schema::table('request_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('device_id')->nullable()->after('visitor_key');
            $table->index(['device_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('request_logs', function (Blueprint $table) {
            $table->dropIndex(['device_id', 'created_at']);
            $table->dropColumn('device_id');
        });
        Schema::dropIfExists('blocks');
        Schema::dropIfExists('device_visits');
        Schema::dropIfExists('device_ip_addresses');
        Schema::dropIfExists('devices');
    }
};
