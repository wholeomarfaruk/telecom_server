<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Library (Admin → Wallets → Library): saved once, linked many times.
 *
 *   ussd_scripts      a USSD script (steps). An action links one as its
 *                     script, and one per customer type (type_scripts:
 *                     { "postpaid": 5 }). Fix it once → every action has it.
 *   ussd_rule_sets    issue rules ("wrong pin" → abort …). An action links
 *                     any number of sets (rule_set_ids) on top of its own.
 *   service_sms_rule  an SMS rule can be used by many wallets, each with its
 *                     own order (bKash, Nagad, Rocket, Upay share one
 *                     "cash out received"). Existing rules stay on their wallet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ussd_scripts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->json('steps');
            $table->string('note', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('ussd_rule_sets', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->json('rules');
            $table->string('note', 500)->nullable();
            $table->timestamps();
        });

        Schema::table('service_actions', function (Blueprint $table) {
            $table->foreignId('script_id')->nullable()->after('ussd_code')->constrained('ussd_scripts')->nullOnDelete();
            $table->json('rule_set_ids')->nullable()->after('rules');
        });

        Schema::create('service_sms_rule', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();   // the wallet
            $table->foreignId('sms_rule_id')->constrained('sms_rules')->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0);                             // this wallet's order
            $table->timestamps();

            $table->unique(['service_id', 'sms_rule_id']);
        });

        // Every rule keeps its wallet and its place.
        $now = now();
        foreach (DB::table('sms_rules')->get(['id', 'service_id', 'sort_order']) as $rule) {
            DB::table('service_sms_rule')->insert([
                'service_id' => $rule->service_id, 'sms_rule_id' => $rule->id, 'sort_order' => $rule->sort_order,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        Schema::table('sms_rules', function (Blueprint $table) {
            $table->dropForeign(['service_id']);
            $table->dropIndex(['service_id', 'is_active', 'sort_order']);
        });
        Schema::table('sms_rules', function (Blueprint $table) {
            $table->dropColumn(['service_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::table('sms_rules', function (Blueprint $table) {
            $table->foreignId('service_id')->nullable()->after('id')->constrained('services')->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0)->after('needs_account');
        });
        foreach (DB::table('service_sms_rule')->orderBy('id')->get() as $link) {
            DB::table('sms_rules')->where('id', $link->sms_rule_id)->whereNull('service_id')
                ->update(['service_id' => $link->service_id, 'sort_order' => $link->sort_order]);
        }
        Schema::dropIfExists('service_sms_rule');

        Schema::table('service_actions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('script_id');
            $table->dropColumn('rule_set_ids');
        });
        Schema::dropIfExists('ussd_rule_sets');
        Schema::dropIfExists('ussd_scripts');
    }
};
