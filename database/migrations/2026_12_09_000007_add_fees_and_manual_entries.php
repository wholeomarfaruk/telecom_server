<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fee the wallet / company takes from our account (send money, bill pay,
 * agent cashout …) — it comes off the profit. Actions hold the expected fee
 * for when no SMS / balance tells it. "manual" marks entries staff made by
 * hand because no SMS came (wallet app).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_actions', function (Blueprint $table) {
            $table->json('fee_rules')->nullable()->after('account_kind');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->decimal('fee', 10, 2)->nullable()->after('commission');
            $table->boolean('manual')->default(false)->after('channel');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn(['fee', 'manual']));
        Schema::table('service_actions', fn (Blueprint $table) => $table->dropColumn('fee_rules'));
    }
};
