<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SIMs the server may send SMS from (the "Shop phone SIM" SMS gateway). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_sims', function (Blueprint $table) {
            $table->boolean('sms_enabled')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('agent_sims', function (Blueprint $table) {
            $table->dropColumn('sms_enabled');
        });
    }
};
