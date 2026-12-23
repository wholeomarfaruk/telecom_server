<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A wallet app receipt shared to the Telecom app on an agent phone (the app's
 * "Share" button, or a screenshot shared from the gallery). Waits in POS until
 * staff turn it into an entry (FromScreenshot) or ignore it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_proofs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_device_id')->nullable()->constrained('agent_devices')->nullOnDelete();
            $table->foreignId('agent_sim_service_id')->nullable()->constrained('agent_sim_service')->nullOnDelete();
            $table->string('msg_id', 64)->nullable();                 // the phone's id: a re-send is a duplicate
            $table->string('app_package', 100)->nullable();           // the app that shared it (bKash …), when Android tells
            $table->string('path')->nullable();                       // the picture (public disk)
            $table->string('sha1', 40)->nullable()->index();          // the same picture twice is a duplicate
            $table->text('text')->nullable();                         // text the app shared with it
            $table->text('ocr_text')->nullable();                     // the picture read on the phone (ML Kit, English letters / digits)
            $table->string('trx_id', 40)->nullable()->index();        // TrxID found in it
            $table->string('status', 12)->default('new')->index();    // new | used | ignored
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->timestamp('shared_at')->nullable();
            $table->timestamps();

            $table->unique(['agent_device_id', 'msg_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_proofs');
    }
};
