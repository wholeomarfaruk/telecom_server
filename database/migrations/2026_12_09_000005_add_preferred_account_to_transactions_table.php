<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Staff can choose which of our SIMs / accounts runs a request (else the best ready one). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('preferred_account_id')->nullable()->after('agent_sim_service_id')
                ->constrained('agent_sim_service')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('preferred_account_id');
        });
    }
};
