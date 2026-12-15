<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every WebSocket message to / from an agent, so "was it delivered?" always
 * has an answer: out = server → agent (sent → acked | failed),
 * in = client event from the agent (received).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_messages', function (Blueprint $table) {
            $table->id();
            $table->uuid('msg_id')->unique();
            $table->foreignId('agent_device_id')->constrained('agent_devices')->cascadeOnDelete();
            $table->string('direction', 3);                 // out | in
            $table->string('type', 50);                     // ping, job.assign … / client-ack …
            $table->json('payload')->nullable();
            $table->string('status', 20);                   // sent | acked | failed | received
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('acked_at')->nullable();
            $table->string('ack_via', 10)->nullable();      // socket | http
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['agent_device_id', 'created_at']);
            $table->index(['direction', 'status', 'sent_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_messages');
    }
};
