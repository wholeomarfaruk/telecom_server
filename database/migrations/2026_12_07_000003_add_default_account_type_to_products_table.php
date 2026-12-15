<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Account type pre-selected when this service is picked (POS / customer panel); staff can still change it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('default_account_type', 20)->nullable()->after('max_amount');   // prepaid | postpaid | personal | agent
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('default_account_type');
        });
    }
};
