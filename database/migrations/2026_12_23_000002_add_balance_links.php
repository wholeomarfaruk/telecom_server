<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - shared_proofs.balance_check_id: a shared receipt makes the phone check the wallet's real balance;
 * - balance_checks.covered: how much of a gap the entries found since explain (receipts, late SMS),
 *   e.g. a ৳400 gap = two ৳200 app sends: covered 200, then 400 → sorted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shared_proofs', function (Blueprint $table) {
            $table->foreignId('balance_check_id')->nullable()->after('transaction_id')->constrained('balance_checks')->nullOnDelete();
        });

        Schema::table('balance_checks', function (Blueprint $table) {
            $table->decimal('covered', 14, 2)->default(0)->after('gap');
        });
    }

    public function down(): void
    {
        Schema::table('balance_checks', function (Blueprint $table) {
            $table->dropColumn('covered');
        });
        Schema::table('shared_proofs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('balance_check_id');
        });
    }
};
