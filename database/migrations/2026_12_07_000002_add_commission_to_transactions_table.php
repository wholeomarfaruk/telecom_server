<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wallets (bKash …) send no SMS for commission: it is simply added to the
 * balance with the transaction. "Cash Out Tk 1000 … Balance Tk 1,003.75"
 * after a balance of 0 means ৳3.75 commission. So each transaction keeps the
 * account balance before it, and commission = after − (before ± amount).
 * Negative = a fee was taken.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->decimal('balance_before', 14, 2)->nullable()->after('trx_id');
            $table->decimal('commission', 10, 2)->nullable()->after('balance_after');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['balance_before', 'commission']);
        });
    }
};
