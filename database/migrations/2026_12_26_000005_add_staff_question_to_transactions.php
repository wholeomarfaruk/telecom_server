<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The phone can ask staff in the middle of a USSD ("ask_user" rule: an offer
 * list came instead of the recharge). What it asked, until when, the answer,
 * and the answer staff chose beforehand for a "Send again".
 * The recharge rule sets already in the library learn to ask on such a list.
 */
return new class extends Migration
{
    protected const LIST = '(?is)^(?!.*success)(.*\n)?\s*1\s*[.):-]\s*\S.*\n\s*2\s*[.):-]\s*\S';

    protected const SETS = ['GP recharge (FlexiLoad)', 'Robi/Airtel recharge (EasyLoad)', 'Banglalink recharge (iTopUP)'];

    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('ask_id', 64)->nullable();        // the phone's id of the question
            $table->text('ask_screen')->nullable();          // the list it shows (kept for Send again)
            $table->dateTime('ask_until')->nullable();       // answer before this
            $table->string('ask_answer', 20)->nullable();    // what staff chose ('' = cancelled)
            $table->json('ask_reply')->nullable();           // {value, label} chosen at Send again
        });

        foreach (DB::table('ussd_rule_sets')->whereIn('name', self::SETS)->get() as $set) {
            $rules = json_decode((string) $set->rules, true);
            if (is_array($rules) && ! in_array(self::LIST, array_column($rules, 'match'), true)) {
                $rules[] = ['match' => self::LIST, 'action' => 'ask_user'];
                DB::table('ussd_rule_sets')->where('id', $set->id)->update(['rules' => json_encode($rules, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        foreach (DB::table('ussd_rule_sets')->whereIn('name', self::SETS)->get() as $set) {
            $rules = array_values(array_filter((array) json_decode((string) $set->rules, true), fn ($r) => ($r['match'] ?? null) !== self::LIST));
            DB::table('ussd_rule_sets')->where('id', $set->id)->update(['rules' => json_encode($rules, JSON_UNESCAPED_UNICODE)]);
        }
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn(['ask_id', 'ask_screen', 'ask_until', 'ask_answer', 'ask_reply']));
    }
};
