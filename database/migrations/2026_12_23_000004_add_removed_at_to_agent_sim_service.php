<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A wallet SIM we no longer have (given away, closed): "removed" instead of deleted, so its
 * transactions, ledger, SMS and balance checks keep pointing at it. It is no longer ours:
 * no jobs, no balance, not an own number. "Add back" brings it back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_sim_service', function (Blueprint $table) {
            $table->timestamp('removed_at')->nullable()->after('is_active');
            $table->foreignId('removed_by')->nullable()->after('removed_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('agent_sim_service', function (Blueprint $table) {
            $table->dropConstrainedForeignId('removed_by');
            $table->dropColumn('removed_at');
        });
    }
};
