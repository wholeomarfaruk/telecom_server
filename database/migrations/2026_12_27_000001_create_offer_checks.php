<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offers an operator has for one customer number (GP Power Load …): the phone reads
 * the whole list over all its pages (OfferChecks), staff pick one and it is recharged.
 *  - offer_checks: one look at the list;
 *  - transactions.offer: the picked offer the phone must type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offer_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->nullable()->constrained('shops')->nullOnDelete();
            $table->foreignId('recharge_action_id')->nullable()->constrained('service_actions')->nullOnDelete();   // the tile it recharges with
            $table->foreignId('service_action_id')->nullable()->constrained('service_actions')->nullOnDelete();    // "check_offers…"
            $table->foreignId('agent_sim_service_id')->nullable()->constrained('agent_sim_service')->nullOnDelete();
            $table->foreignId('agent_device_id')->nullable()->constrained('agent_devices')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('customer_number', 30);
            $table->decimal('amount', 12, 2)->nullable();
            $table->uuid('msg_id')->nullable()->unique();
            $table->string('status', 20)->index();
            $table->string('note')->nullable();          // where it is now / why it failed
            $table->json('pages')->nullable();           // the screens as they were
            $table->json('offers')->nullable();          // [{page, value, text, price}]
            $table->timestamp('done_at')->nullable();
            $table->timestamps();
        });

        Schema::table('transactions', fn (Blueprint $table) => $table->json('offer')->nullable());
    }

    public function down(): void
    {
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('offer'));
        Schema::dropIfExists('offer_checks');
    }
};
