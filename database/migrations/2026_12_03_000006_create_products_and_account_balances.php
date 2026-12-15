<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money lives in wallets, not in services.
 *
 *  services (UI: "Wallets")        bKash, Rocket, Nagad, GP recharge SIM … — hold balance
 *  agent_sim_service (UI: account) one SIM's wallet: PIN, limit and now its BALANCE
 *  products (UI: "Services")       what customers buy: mobile recharge, DPDC meter,
 *                                  send money … — no balance of their own
 *  service_actions.product_id      "this wallet can do this service, with these USSD
 *                                  steps" (bKash → DPDC, Rocket → DPDC …)
 *  service_actions.operators       optional: only for these mobile operators
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->string('category', 30)->default('other');   // mobile_recharge | bill_payment | money_transfer | other
            $table->text('description')->nullable();
            $table->unsignedBigInteger('logo_id')->nullable();
            $table->decimal('min_amount', 12, 2)->nullable();
            $table->decimal('max_amount', 12, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('service_actions', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->after('service_id')->constrained('products')->nullOnDelete();
            $table->json('operators')->nullable()->after('rules');
        });

        Schema::table('agent_sim_service', function (Blueprint $table) {
            $table->decimal('balance', 14, 2)->nullable()->after('daily_limit');
            $table->timestamp('balance_updated_at')->nullable()->after('balance');
            $table->string('balance_source', 10)->nullable()->after('balance_updated_at');   // manual | app | sms
        });
    }

    public function down(): void
    {
        Schema::table('agent_sim_service', function (Blueprint $table) {
            $table->dropColumn(['balance', 'balance_updated_at', 'balance_source']);
        });

        Schema::table('service_actions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_id');
            $table->dropColumn('operators');
        });

        Schema::dropIfExists('products');
    }
};
