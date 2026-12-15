<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The phone runs its jobs one by one, so a job may wait in its line. Before a
 * long one goes to Check, the server asks the phone ("job.status"):
 *  - job_asked_at: when we asked (no answer in time → Check)
 *  - job_alive_at: when the phone last said it is queued / running
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->timestamp('job_asked_at')->nullable()->after('processing_at');
            $table->timestamp('job_alive_at')->nullable()->after('job_asked_at');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['job_asked_at', 'job_alive_at']);
        });
    }
};
