<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each shop's fund: its share of the wallet money (all SIMs are the admin's).
 * A request sent from the shop takes from it, a settled cash out gives to it,
 * the admin adds, takes back or moves it between shops. amount > 0: more fund.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fund_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 12, 2);
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('other_shop_id')->nullable()->constrained('shops')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'created_at']);
            $table->index('transaction_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fund_entries');
    }
};
