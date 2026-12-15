<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What staff typed as the wallet's "Reference" when sending (bKash Send
 * Money asks for one). Scripts / rules use it as {{reference|1}}: this
 * value, or "1" when none was given.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('send_reference', 50)->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('send_reference');
        });
    }
};
