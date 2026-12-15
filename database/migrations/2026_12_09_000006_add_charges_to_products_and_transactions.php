<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the customer pays (charged) vs what we send (amount): 199 recharge for
 * ৳200, cash in under ৳500 + ৳10 … Products hold the default charge rules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('charge_rules')->nullable()->after('quick_amounts');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->decimal('charged', 12, 2)->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('charged'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('charge_rules'));
    }
};
