<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a service item (wallet action linked to a service) appears as a
 * tile: POS and/or the customer panel, and in which order.
 * Admin → Services → Display.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_actions', function (Blueprint $table) {
            $table->boolean('show_in_pos')->default(true)->after('is_active');
            $table->boolean('show_in_customer')->default(true)->after('show_in_pos');
            $table->unsignedInteger('tile_order')->default(0)->after('show_in_customer');
        });
    }

    public function down(): void
    {
        Schema::table('service_actions', function (Blueprint $table) {
            $table->dropColumn(['show_in_pos', 'show_in_customer', 'tile_order']);
        });
    }
};
