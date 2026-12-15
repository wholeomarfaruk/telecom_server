<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suggested amounts per service, shown as one row of chips under the amount:
 * [{ "amount": 500 }, { "amount": 49, "label": "1GB · 7 days" }, …]
 * A label makes it an offer (recharge packs). Null = the default chips.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('quick_amounts')->nullable()->after('max_amount');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('quick_amounts');
        });
    }
};
