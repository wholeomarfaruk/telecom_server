<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Our own wallet accounts are personal or agent, and some actions need one
 * kind: Cash In runs on an agent SIM; "Agent Cashout" (customer gives an
 * agent number, we cash out to it) runs on a personal SIM.
 *   agent_sim_service.account_kind  what this account is
 *   service_actions.account_kind    which kind of our account runs it (null = any)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_sim_service', function (Blueprint $table) {
            $table->string('account_kind', 20)->nullable()->after('account_number');   // personal | agent
        });
        Schema::table('service_actions', function (Blueprint $table) {
            $table->string('account_kind', 20)->nullable()->after('operators');
        });
    }

    public function down(): void
    {
        Schema::table('service_actions', function (Blueprint $table) {
            $table->dropColumn('account_kind');
        });
        Schema::table('agent_sim_service', function (Blueprint $table) {
            $table->dropColumn('account_kind');
        });
    }
};
