<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Pause jobs" on a phone (a work phone, or an admin's own): the router sends it
 * no new jobs until it is resumed. Jobs already on the phone finish.
 * jobs_paused_by: the admin who paused it, null when paused from the phone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_devices', function (Blueprint $table) {
            $table->timestamp('jobs_paused_at')->nullable()->after('status_note');
            $table->foreignId('jobs_paused_by')->nullable()->after('jobs_paused_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('agent_devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('jobs_paused_by');
            $table->dropColumn('jobs_paused_at');
        });
    }
};
