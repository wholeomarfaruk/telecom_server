<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money movements of the shop.
 *
 *  transactions        one row per customer request (out, −: recharge,
 *                      cash in, DPDC …) or per money received (in, +:
 *                      "Cash Out Received" read from a wallet SMS)
 *  transaction_events  every status change (who / what / when) — audit trail
 *  users.action_pin    staff PIN (hashed) asked before sending money
 *
 * Request lifecycle:
 *   requested → pending (sent with the action PIN) → processing (phone got
 *   it) → waiting (USSD accepted, waiting for the SMS) → successful | failed
 *   | review (no clear answer — check by hand) ; requested/pending → cancelled
 * Money received:
 *   unsettled → settled
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();             // TX-… shown to people
            $table->string('kind', 20);                            // request | cash_out_received
            $table->char('direction', 1);                          // - (money goes out) | + (comes in)
            $table->string('status', 20);
            $table->string('payment_status', 20)->nullable();      // unpaid | paid | due | refunded (requests)

            // What and for whom
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();          // wallet
            $table->foreignId('service_action_id')->nullable()->constrained('service_actions')->nullOnDelete();
            $table->string('customer_number', 20)->nullable();     // recharge / cash-in to, or cash-out from
            $table->string('operator', 30)->nullable();
            $table->string('account_type', 20)->nullable();        // prepaid | postpaid | personal | agent
            $table->decimal('amount', 12, 2);
            $table->string('customer_name', 100)->nullable();
            $table->text('note')->nullable();

            // Where it ran
            $table->foreignId('agent_sim_service_id')->nullable()->constrained('agent_sim_service')->nullOnDelete();   // the account
            $table->foreignId('agent_device_id')->nullable()->constrained('agent_devices')->nullOnDelete();
            $table->unsignedTinyInteger('slot')->nullable();
            $table->string('account_number', 20)->nullable();      // our SIM / wallet number at that time
            $table->uuid('job_msg_id')->nullable()->index();       // job.assign message

            // Result
            $table->string('trx_id', 40)->nullable()->index();
            $table->decimal('balance_after', 14, 2)->nullable();
            $table->text('response')->nullable();                  // USSD screen text
            $table->text('sms_body')->nullable();                  // confirming SMS
            $table->foreignId('phone_sms_id')->nullable()->constrained('phone_sms')->nullOnDelete();
            $table->string('status_reason')->nullable();

            // Who / when
            $table->string('channel', 20)->default('admin');       // admin | customer | sms
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('settled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['kind', 'status']);
            $table->index(['payment_status', 'created_at']);
            $table->index(['customer_number', 'created_at']);
            $table->index(['created_by', 'created_at']);
        });

        Schema::create('transaction_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->string('note')->nullable();
            $table->json('data')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');

            $table->index(['transaction_id', 'id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('action_pin')->nullable()->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('action_pin');
        });
        Schema::dropIfExists('transaction_events');
        Schema::dropIfExists('transactions');
    }
};
