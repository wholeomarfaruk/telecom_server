<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SMS rules: how a wallet SMS is understood. Each wallet has its own list,
 * checked top to bottom; the first rule whose pattern matches decides what
 * the SMS does (money in entry, confirm a request, balance only, ignore).
 * Transactions and SMS remember which rule caught them, so you can filter
 * by it ("bkacr" = bKash agent cash out received).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();   // the wallet
            $table->string('code', 50)->unique();          // bkacr
            $table->string('name', 100);                   // bKash agent cash out received
            $table->string('pattern', 500);                // regex, Java style: (?i)cash\s*out.*from
            $table->string('does', 20);                    // money_in | confirm | balance | ignore
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->boolean('needs_account')->default(true); // money in only on a SIM that holds this wallet
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['service_id', 'is_active', 'sort_order']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('sms_rule_id')->nullable()->after('phone_sms_id')->constrained('sms_rules')->nullOnDelete();
        });

        Schema::table('phone_sms', function (Blueprint $table) {
            $table->foreignId('sms_rule_id')->nullable()->after('fingerprint')->constrained('sms_rules')->nullOnDelete();
            $table->string('outcome', 20)->nullable()->after('sms_rule_id');   // what the SMS did
        });
    }

    public function down(): void
    {
        Schema::table('phone_sms', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sms_rule_id');
            $table->dropColumn('outcome');
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sms_rule_id');
        });
        Schema::dropIfExists('sms_rules');
    }
};
