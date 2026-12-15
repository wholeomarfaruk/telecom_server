<?php

namespace Database\Seeders;

use App\Models\UssdRuleSet;
use App\Models\UssdScript;
use Illuminate\Database\Seeder;

/**
 * Starter Library items (Admin → Wallets → Library). Added only when the name
 * doesn't exist yet, so an admin's edits are never overwritten. Nothing is
 * linked to an action: link them in the action once the menu is checked on
 * a real phone.
 *
 * Every step has an "expect", so a menu that differs from this one stops
 * BEFORE the PIN ("Unexpected USSD screen") and nothing is sent.
 */
class LibrarySeeder extends Seeder
{
    public function run(): void
    {
        $scripts = [
            [
                'name' => 'bKash send money (personal)',
                'note' => '*247# → 1 Send Money → number → amount → (reference, by the "bKash errors" rules) → PIN. Personal account only.',
                'steps' => [
                    ['action' => 'dial', 'value' => '*247#', 'expect' => '(?i)send\s*money'],
                    ['action' => 'reply', 'value' => '1', 'expect' => '(?i)receiver|account\s*no|mobile\s*no|number'],
                    ['action' => 'reply', 'value' => '{{msisdn}}', 'expect' => '(?i)amount'],
                    ['action' => 'reply', 'value' => '{{amount}}', 'expect' => '(?i)pin'],
                    ['action' => 'reply', 'value' => '{{PIN}}', 'final' => true],
                ],
            ],
        ];

        $ruleSets = [
            [
                'name' => 'bKash errors',
                'note' => 'Optional "Enter Reference" screen, plus bKash error screens that stop the job. Use on every bKash action.',
                'rules' => [
                    // Optional screen: staff's reference, else "1". Same step continues.
                    ['match' => '(?i)enter\s*reference', 'action' => 'reply', 'value' => '{{reference|1}}'],
                    ['match' => '(?i)(wrong|incorrect|invalid)\s*(menu\s*)?pin', 'action' => 'abort'],
                    ['match' => '(?i)pin.*(blocked|locked)|(blocked|locked).*pin', 'action' => 'abort'],
                    ['match' => '(?i)insufficient|not\s*enough\s*balance', 'action' => 'abort'],
                    ['match' => '(?i)(invalid|not\s*a\s*valid)\s*(receiver|account|mobile|number|wallet)|not\s*(a\s*)?(registered|bkash\s*(account|user|customer))|does\s*not\s*exist', 'action' => 'abort'],
                    ['match' => '(?i)(invalid|wrong)\s*amount|minimum\s*(amount|transaction)|maximum\s*(amount|transaction)', 'action' => 'abort'],
                    ['match' => '(?i)limit\s*(exceed|reached|crossed)|exceed(s|ed)?\s*(the\s*)?(daily|monthly)?\s*limit', 'action' => 'abort'],
                    ['match' => '(?i)same\s*amount.*same\s*(receiver|number|account)|duplicate\s*transaction', 'action' => 'abort'],
                    ['match' => '(?i)(account|wallet)\s*(is\s*)?(blocked|suspended|inactive|locked)', 'action' => 'abort'],
                    ['match' => '(?i)(service|system)\s*(is\s*)?(temporarily\s*)?(unavailable|busy|down)|try\s*again\s*later', 'action' => 'abort'],
                ],
            ],
        ];

        foreach ($scripts as $script) {
            UssdScript::firstOrCreate(['name' => $script['name']], $script);
        }
        foreach ($ruleSets as $set) {
            UssdRuleSet::firstOrCreate(['name' => $set['name']], $set);
        }
    }
}
