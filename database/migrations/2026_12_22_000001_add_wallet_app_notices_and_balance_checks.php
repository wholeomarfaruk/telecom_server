<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transactions made on the wallet app send no SMS, so the next SMS's balance
 * doesn't add up. Three helps:
 *  - phone_sms.source "app": a wallet app's notification, read by the phone, kept like an SMS;
 *  - balance_checks: the phone dials the wallet's "Check balance" when an SMS doesn't add up;
 *    a gap that stays is money moved without an SMS, for staff to explain;
 *  - transactions.proof_path: a screenshot staff uploaded to make an entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_sms', function (Blueprint $table) {
            $table->string('source', 10)->default('sms')->after('body');      // sms | app (wallet app notification)
            $table->string('app_package', 100)->nullable()->after('source');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->string('proof_path')->nullable()->after('sms_body');      // uploaded screenshot (public disk)
        });

        Schema::create('balance_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_sim_service_id')->constrained('agent_sim_service')->cascadeOnDelete();
            $table->foreignId('phone_sms_id')->nullable()->constrained('phone_sms')->nullOnDelete();
            $table->uuid('msg_id')->nullable()->unique();                     // the phone job
            $table->string('status', 12)->default('pending');                 // pending | done | gap | mismatch | failed | no_action | explained
            $table->string('reason')->nullable();
            $table->decimal('our_balance', 14, 2)->nullable();                // what we had before the SMS
            $table->decimal('sms_before', 14, 2)->nullable();                 // what the SMS says it was before (its balance ∓ its amount)
            $table->decimal('sms_balance', 14, 2)->nullable();
            $table->decimal('real_balance', 14, 2)->nullable();               // the wallet's own answer (USSD)
            $table->decimal('gap', 14, 2)->nullable();                        // − went out / + came in without an SMS
            $table->text('response')->nullable();
            $table->foreignId('explained_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('explained_note')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('balance_checks');
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('proof_path'));
        Schema::table('phone_sms', fn (Blueprint $table) => $table->dropColumn(['source', 'app_package']));
    }
};
