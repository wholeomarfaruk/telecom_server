<?php

use App\Models\AgentSim;
use App\Models\PhoneSms;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The number an SMS arrived on (the receiving SIM's number), saved with the
 * SMS itself — so it stays right even after the SIM in that slot changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_sms', function (Blueprint $table) {
            $table->string('receiver', 20)->nullable()->after('slot');
            $table->index(['receiver', 'received_at']);
        });

        PhoneSms::query()->whereNotNull('agent_sim_id')->each(function (PhoneSms $sms) {
            $sim = AgentSim::find($sms->agent_sim_id);
            $sms->forceFill(['receiver' => $sim?->msisdn ?? $sim?->reported_msisdn])->saveQuietly();
        });
    }

    public function down(): void
    {
        Schema::table('phone_sms', function (Blueprint $table) {
            $table->dropIndex(['receiver', 'received_at']);
            $table->dropColumn('receiver');
        });
    }
};
