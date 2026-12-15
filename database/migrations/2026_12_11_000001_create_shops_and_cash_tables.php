<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shops / branches. One owner (company) can run many shops:
 *
 *   shops          each branch (code, name, address …); one is the default
 *   shop_user      staff of a shop (manager / staff); owners see every shop
 *   shop_id        on transactions and khata lines: where it happened. Phones,
 *                  SIMs and wallets are NOT per shop: the admin sets them up and
 *                  every shop's requests run on the same phones.
 *   cash_entries   the shop's cash drawer, a ledger (sales, cash out given,
 *                  khata payments, expenses, owner in / out, transfers …)
 *   cash_closings  "count the drawer": expected vs counted, the difference
 *
 * Everything that exists now goes to the default "Main shop".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shops', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->string('address')->nullable();
            $table->string('phone', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(false);
            $table->json('settings')->nullable();   // use_other_shops …
            $table->timestamps();
        });

        Schema::create('shop_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20)->default('staff');   // manager | staff
            $table->timestamps();
            $table->unique(['shop_id', 'user_id']);
        });

        foreach (['transactions', 'customer_entries'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('shop_id')->nullable()->after('id')->constrained()->nullOnDelete();
            });
        }

        Schema::create('cash_closings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('from_at')->nullable();   // the closing before (null = first)
            $table->decimal('opening', 12, 2)->default(0);
            $table->decimal('cash_in', 12, 2)->default(0);
            $table->decimal('cash_out', 12, 2)->default(0);
            $table->decimal('expected', 12, 2)->default(0);
            $table->decimal('counted', 12, 2)->default(0);
            $table->decimal('difference', 12, 2)->default(0);
            $table->json('summary')->nullable();   // [type => total] since the last closing, notes counted
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'created_at']);
        });

        Schema::create('cash_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 12, 2);   // + into the drawer, − out of it
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('profile_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('other_shop_id')->nullable()->constrained('shops')->nullOnDelete();   // transfers
            $table->foreignId('cash_closing_id')->nullable()->constrained()->nullOnDelete();         // short / over
            $table->string('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['shop_id', 'created_at']);
        });

        // Everything so far belongs to the first shop.
        $now = now();
        $shopId = DB::table('shops')->insertGetId([
            'code' => 'MAIN', 'name' => 'Main shop', 'is_active' => true, 'is_default' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach (['transactions', 'customer_entries'] as $name) {
            DB::table($name)->update(['shop_id' => $shopId]);
        }
        if (Schema::hasTable('panel_user')) {
            $staff = DB::table('panel_user')->distinct()->pluck('user_id');
            DB::table('shop_user')->insert($staff->map(fn ($id) => [
                'shop_id' => $shopId, 'user_id' => $id, 'role' => 'staff', 'created_at' => $now, 'updated_at' => $now,
            ])->all());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_entries');
        Schema::dropIfExists('cash_closings');
        foreach (['transactions', 'customer_entries'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('shop_id');
            });
        }
        Schema::dropIfExists('shop_user');
        Schema::dropIfExists('shops');
    }
};
