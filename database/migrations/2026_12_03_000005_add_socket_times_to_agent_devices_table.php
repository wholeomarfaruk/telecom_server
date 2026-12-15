<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When each phone last joined / left its WebSocket channel (private-phone.{id}). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_devices', function (Blueprint $table) {
            $table->timestamp('ws_connected_at')->nullable()->after('last_seen_at');
            $table->timestamp('ws_disconnected_at')->nullable()->after('ws_connected_at');
        });
    }

    public function down(): void
    {
        Schema::table('agent_devices', function (Blueprint $table) {
            $table->dropColumn(['ws_connected_at', 'ws_disconnected_at']);
        });
    }
};
