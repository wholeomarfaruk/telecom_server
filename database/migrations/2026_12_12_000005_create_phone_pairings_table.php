<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QR pairing (Admin → Phones → Pair phone): the QR holds the server address and
 * a one-time code (only its hash is stored). The app scans it → an admin sees the
 * phone and approves → the app gets its token. open → scanned → approved → used.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_pairings', function (Blueprint $table) {
            $table->id();
            $table->string('code_hash', 64)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();   // the account the phone signs in as
            $table->boolean('service_phone')->default(true);                  // runs jobs: approved as a service phone too
            $table->string('status', 20)->default('open');
            $table->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $table->json('scan_meta')->nullable();
            $table->string('scanned_ip', 45)->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_pairings');
    }
};
