<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SMS the shop's phones received (bKash TrxID, operator messages …), sent up
 * by the app ("app-sms" / POST /api/phone/sms). Later used to confirm jobs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_sms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_device_id')->constrained('agent_devices')->cascadeOnDelete();
            $table->foreignId('agent_sim_id')->nullable()->constrained('agent_sims')->nullOnDelete();
            $table->unsignedTinyInteger('slot')->nullable();
            $table->string('sender', 50);
            $table->text('body');
            $table->timestamp('received_at');                  // on the phone
            $table->string('app_sms_id', 64)->nullable();      // the phone's own id — duplicates are ignored
            $table->timestamps();

            $table->unique(['agent_device_id', 'app_sms_id']);
            $table->index(['sender', 'received_at']);
            $table->index('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_sms');
    }
};
