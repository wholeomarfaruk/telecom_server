<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The phone asks before it dials ("job-start"): when it was let to, and which
 * try it is. A job that was cancelled, sent again or already paid is refused,
 * so an old copy left on a phone can never send the money a second time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dateTime('job_started_at')->nullable();
            $table->unsignedTinyInteger('job_tries')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn(['job_started_at', 'job_tries']));
    }
};
