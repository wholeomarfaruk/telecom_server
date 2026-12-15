<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The alternative phone gets its own dial code (it can be a different
 * country than the main phone, e.g. a local number + a WhatsApp abroad).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->string('alt_country_code', 10)->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('alt_country_code');
        });
    }
};
