<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wallet limits (Bangladesh Bank / the wallet): per account, per kind of
 * transaction — send money 50,000/day, 3 lakh/month …, optionally a count.
 *
 *  service_actions.limit_group  actions sharing one limit (DPDC + merchant pay = "payment")
 *  service_actions.limits       {"day":50000,"month":300000,"day_count":null,"month_count":null}
 *  agent_sim_service.limits     this SIM's own limits by group ("*" = everything it sends)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_actions', function (Blueprint $table) {
            $table->string('limit_group', 30)->nullable()->after('fee_rules');
            $table->json('limits')->nullable()->after('limit_group');
        });
        Schema::table('agent_sim_service', function (Blueprint $table) {
            $table->json('limits')->nullable()->after('daily_limit');
        });
    }

    public function down(): void
    {
        Schema::table('service_actions', fn (Blueprint $table) => $table->dropColumn(['limit_group', 'limits']));
        Schema::table('agent_sim_service', fn (Blueprint $table) => $table->dropColumn('limits'));
    }
};
