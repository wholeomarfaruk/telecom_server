<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email / SMS one-time codes.
 *
 *  users.two_factor_method — the user's chosen second factor:
 *      null (off) | totp (authenticator app, Fortify) | email | sms
 *
 *  otp_codes — every code ever issued (hashed). Generic on purpose:
 *      purpose "login" (2FA sign-in), "setup" (confirm a channel before
 *      enabling it), and anything else a project needs later
 *      (phone verification, confirming a payout, …).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('two_factor_method', 10)->nullable()->after('two_factor_confirmed_at');
        });

        Schema::create('otp_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('purpose', 40);
            $table->string('channel', 10);                 // email | sms
            $table->string('destination')->nullable();     // where it was sent (audit)
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'purpose', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('otp_codes');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('two_factor_method');
        });
    }
};
