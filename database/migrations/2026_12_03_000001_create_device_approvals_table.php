<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gate 1 — device access approval.
 *
 *  device_approvals         one row per (device, user): may this user sign in
 *                           from this browser / app install?
 *  devices.source           web (browser cookie) | app (Android install id)
 *  devices.secret_hash      app installs prove their identity with a secret
 *                           they generated (the install id alone is not secret)
 *  personal_access_tokens.device_id
 *                           an app token only works from the device it was
 *                           issued to, and dies when that device is revoked
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('source', 10)->default('web')->after('fingerprint');
            $table->string('app_version', 30)->nullable()->after('browser_version');
            $table->string('secret_hash')->nullable()->after('app_version');
            $table->index('source');
        });

        Schema::create('device_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('devices')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('pending');   // pending | approved | rejected | revoked
            $table->string('source', 10)->default('web');
            $table->string('request_ip', 45)->nullable();
            $table->json('request_meta')->nullable();
            $table->unsignedInteger('request_count')->default(1);
            $table->timestamp('last_requested_at')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'user_id']);
            $table->index(['status', 'last_requested_at']);
        });

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('device_id')->nullable()->after('tokenable_id');
            $table->index('device_id');
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex(['device_id']);
            $table->dropColumn('device_id');
        });

        Schema::dropIfExists('device_approvals');

        Schema::table('devices', function (Blueprint $table) {
            $table->dropIndex(['source']);
            $table->dropColumn(['source', 'app_version', 'secret_hash']);
        });
    }
};
