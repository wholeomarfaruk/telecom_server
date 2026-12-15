<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Services get a logo (media library file) and PIN rules: whether a SIM
 * needs a PIN for this service and how many digits it has (bKash 5, …).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->unsignedBigInteger('logo_id')->nullable()->after('description');
            $table->boolean('pin_required')->default(false)->after('logo_id');
            $table->unsignedTinyInteger('pin_length')->nullable()->after('pin_required');
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn(['logo_id', 'pin_required', 'pin_length']);
        });
    }
};
