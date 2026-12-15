<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gate 2 — service agents (Android phones that run USSD actions), their SIMs,
 * and the services those SIMs may perform.
 *
 *  agent_devices      an approved app device that asked to handle actions
 *  agent_sims         one row per SIM slot: what the admin registered
 *                     (msisdn / operator) next to what the app reported
 *                     (reported_*), and whether they match
 *  services           bKash, Nagad, GP recharge…
 *  service_actions    per service: USSD code, step script, issue rules
 *  agent_sim_service  which SIM may run which service (+ its PIN, limits)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->unique()->constrained('devices')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nickname', 60);
            $table->string('status', 20)->default('pending');   // pending | approved | rejected | disabled
            $table->text('public_key')->nullable();             // Android Keystore public key (future E2E PIN)
            $table->string('public_key_fingerprint', 64)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->json('meta')->nullable();
            $table->text('status_note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('agent_sims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_device_id')->constrained('agent_devices')->cascadeOnDelete();
            $table->unsignedTinyInteger('slot');                // 1, 2 …
            $table->string('label', 60)->nullable();

            // Registered by the admin (source of truth).
            $table->string('msisdn', 20)->nullable();           // E.164
            $table->string('operator', 30)->nullable();

            // Reported by the app.
            $table->boolean('present_in_device')->default(false);
            $table->string('reported_msisdn', 20)->nullable();
            $table->string('reported_carrier', 60)->nullable();
            $table->string('subscription_id', 40)->nullable();
            $table->timestamp('reported_at')->nullable();

            $table->string('match_status', 20)->default('pending');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['agent_device_id', 'slot']);
            $table->index('msisdn');
            $table->index('match_status');
        });

        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->string('provider', 30)->nullable();         // bkash, nagad, gp …
            $table->string('category', 30)->default('other');   // mobile_banking | recharge | other
            $table->text('description')->nullable();
            $table->json('settings')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('service_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();
            $table->string('code', 50);                         // recharge, send_money, balance …
            $table->string('name');
            $table->string('ussd_code', 50)->nullable();
            $table->json('steps')->nullable();
            $table->json('rules')->nullable();
            $table->unsignedSmallInteger('timeout_seconds')->default(120);
            $table->boolean('requires_pin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['service_id', 'code']);
        });

        Schema::create('agent_sim_service', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_sim_id')->constrained('agent_sims')->cascadeOnDelete();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();
            $table->text('pin')->nullable();                    // encrypted; never shown back
            $table->timestamp('pin_set_at')->nullable();
            $table->string('account_number', 20)->nullable();   // wallet number when it differs from the SIM
            $table->decimal('daily_limit', 12, 2)->nullable();
            $table->json('settings')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['agent_sim_id', 'service_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_sim_service');
        Schema::dropIfExists('service_actions');
        Schema::dropIfExists('services');
        Schema::dropIfExists('agent_sims');
        Schema::dropIfExists('agent_devices');
    }
};
