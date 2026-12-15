<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer (Master profile, type Customer) uses many numbers: their own
 * bKash / Nagad, the mother's mobile they recharge, a DPDC meter … Their
 * primary number (profile phone) is where SMS go.
 *
 * customer_entries is their khata: + they owe us (pabo), − we owe them /
 * they paid (debo). Balance = sum.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('profiles')->cascadeOnDelete();
            $table->string('kind', 20);                       // mobile | wallet | bill
            $table->string('number', 30)->index();            // digits only
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();   // wallet: bKash, Nagad …
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();   // bill: DPDC prepaid …
            $table->string('account_type', 20)->nullable();   // personal / agent / prepaid / postpaid
            $table->string('relation', 20)->default('self');  // self, mother, father …
            $table->string('holder_name', 100)->nullable();
            $table->string('label', 100)->nullable();
            $table->unsignedInteger('use_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->index(['profile_id', 'kind']);
        });

        Schema::create('customer_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('profiles')->cascadeOnDelete();
            $table->foreignId('transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
            $table->string('type', 20);                       // due | paid | reversal | payment | deposit | given | adjust
            $table->decimal('amount', 12, 2);                 // + they owe us · − we owe them / they paid
            $table->string('method', 20)->nullable();         // cash, bkash …
            $table->string('note', 250)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['profile_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_entries');
        Schema::dropIfExists('customer_accounts');
    }
};
