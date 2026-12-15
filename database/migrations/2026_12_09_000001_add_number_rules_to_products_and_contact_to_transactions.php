<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per service, what number it takes:
 *   number_length  exact digits (DPDC meter 10, mobile 11, Rocket 12) — validation, placeholder, keypad
 *   number_label   what to ask for ("Meter number")
 *   contact_mode   also ask a contact number (DPDC: where the token SMS goes): optional | required
 *   contact_label  what to call it
 * The request keeps the contact number (transactions.contact_number); USSD steps can use {{contact}}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedTinyInteger('number_length')->nullable()->after('max_amount');
            $table->string('number_label', 50)->nullable()->after('number_length');
            $table->string('contact_mode', 10)->nullable()->after('number_label');
            $table->string('contact_label', 50)->nullable()->after('contact_mode');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->string('contact_number', 20)->nullable()->after('customer_number');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('contact_number');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['number_length', 'number_label', 'contact_mode', 'contact_label']);
        });
    }
};
