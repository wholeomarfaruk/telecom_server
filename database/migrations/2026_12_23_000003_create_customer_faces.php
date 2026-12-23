<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Faces the customer panel's camera knows, only to make a customer's request
 * quick (their numbers come up). Not a lock: money is always sent by staff.
 *
 * approved: a face code of a customer (their profile). Several per customer.
 * pending:  a face seen on a request that nobody knows yet: staff link it to a
 *           customer or throw it away. Its photo is kept only for that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_faces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->nullable()->constrained('profiles')->cascadeOnDelete();
            $table->string('status', 10)->default('pending')->index();   // pending | approved
            $table->text('embedding');                                     // the face code: float32s, base64
            $table->string('photo_path')->nullable();                      // small face photo (private disk), for staff to compare
            $table->string('source', 10)->default('kiosk');                // kiosk | admin | tablet | auto
            $table->decimal('score', 4, 2)->nullable();                    // how close it was to the customer when it was added
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();         // the request it came with
            $table->foreignId('suggested_profile_id')->nullable()->constrained('profiles')->nullOnDelete();   // that request's customer
            $table->unsignedInteger('seen')->default(1);                   // pending: requests the same new face came with
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedInteger('matches')->default(0);
            $table->timestamp('last_matched_at')->nullable();
            $table->timestamps();
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->decimal('face_score', 4, 2)->nullable()->after('profile_id');   // the customer came from their face (how close)
        });
    }

    public function down(): void
    {
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('face_score'));
        Schema::dropIfExists('customer_faces');
    }
};
