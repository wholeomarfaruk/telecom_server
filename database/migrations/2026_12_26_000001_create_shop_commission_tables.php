<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the admin gives the shops for the work they do.
 *   commission_rules        saved once, used again anywhere ("৳2 per 1,000")
 *   commission_assignments  a rule given to shops for services / wallets
 *   commission_entries      each shop's commission account (amount > 0: earned)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('basis', 10);                    // each | per | total
            $table->decimal('value', 12, 4);
            $table->string('unit', 10)->default('taka');    // taka | percent
            $table->decimal('step', 14, 2)->nullable();     // per ৳1,000 / every ৳100,000
            $table->boolean('full_steps')->default(false);  // per: only full steps count
            $table->string('period', 10)->nullable();       // total: day | month | always
            $table->decimal('max_each', 12, 2)->nullable();
            $table->json('conditions')->nullable();         // min, max, operators, account_types
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('commission_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commission_rule_id')->constrained()->cascadeOnDelete();
            $table->json('shop_ids')->nullable();       // null: every shop
            $table->json('product_ids')->nullable();    // null: every service
            $table->json('service_ids')->nullable();    // null: every wallet
            $table->boolean('instead')->default(false); // replaces the all-shops commission in these shops
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('commission_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('base', 14, 2)->default(0);     // the sale it was worked out on
            $table->integer('steps')->default(0);           // bonus: how many targets
            $table->string('period', 10)->nullable();       // 2026-12-26 | 2026-12 | always
            $table->foreignId('commission_assignment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'created_at']);
            $table->index(['commission_assignment_id', 'shop_id', 'period'], 'commission_entries_target_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_entries');
        Schema::dropIfExists('commission_assignments');
        Schema::dropIfExists('commission_rules');
    }
};
