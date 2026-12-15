<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SMS guard: fake / doubtful wallet SMS are marked, and a doubtful cash out
 * must be checked by staff (Genuine / Fake) before it can be settled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_sms', function (Blueprint $table) {
            $table->string('smsc', 30)->nullable()->after('receiver');      // SMS centre the phone saw
            $table->string('flag', 20)->nullable()->after('outcome');       // spoof | suspicious | fake
            $table->string('flag_reason', 500)->nullable()->after('flag');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->string('flag_reason', 500)->nullable()->after('status_reason');
            $table->foreignId('verified_by')->nullable()->after('flag_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable()->after('verified_by');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn(['flag_reason', 'verified_at']);
        });

        Schema::table('phone_sms', function (Blueprint $table) {
            $table->dropColumn(['smsc', 'flag', 'flag_reason']);
        });
    }
};
