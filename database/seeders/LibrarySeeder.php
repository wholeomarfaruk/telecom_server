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

        // "Connection problem or invalid MMI code": wait 5 seconds and dial again (once only; then failed, staff check and Send again).
        // The phone never retries after the PIN — then it waits for the wallet SMS instead,
        // and a retry that still fails before the PIN is "failed, nothing was sent".
        $network = ['match' => '(?i)connection\s*problem|invalid\s*mmi', 'action' => 'retry', 'value' => '5'];
        // Refused as a repeat of a recent same-amount one ("Possible duplicate request", "… within 3.00
        // minutes of last successful transaction …"): the same one most likely went already, so never
        // failed — wait for the wallet SMS, even before the PIN ("always"). Old system: these ended successful.
        $duplicate = ['match' => '(?i)duplicate|within\s*[\d.]+\s*min(ute)?s?\s*of\s*(the\s*)?last|same\s*recharge\s*service|same\s*as\s*current\s*requested|try\s*(again\s*)?after\s*[\d.]+\s*min', 'action' => 'wait', 'value' => 'always'];

        $ruleSets = [
            [
                'name' => 'bKash errors',
                'note' => 'Optional "Enter Reference" screen, plus bKash error screens that stop the job. Use on every bKash action. Screens taken from real cash in / bill jobs.',
                'rules' => [
                    $network,
                    $duplicate,
                    // Optional screen: staff's reference, else "1". Same step continues.
                    ['match' => '(?i)enter\s*reference', 'action' => 'reply', 'value' => '{{reference|1}}'],
                    ['match' => '(?i)(wrong|incorrect|invalid)\s*(menu\s*)?pin', 'action' => 'abort'],
                    ['match' => '(?i)pin.*(blocked|locked)|(blocked|locked).*pin', 'action' => 'abort'],
                    ['match' => '(?i)insufficient|not\s*enough\s*balance', 'action' => 'abort'],
                    // "Invalid bKash Account No." — no bKash account on that number
                    ['match' => '(?i)invalid\s*bkash\s*account|(invalid|not\s*a\s*valid)\s*(receiver|account|mobile|number|wallet)|not\s*(a\s*)?(registered|bkash\s*(account|user|customer))|does\s*not\s*exist', 'action' => 'abort'],
                    // Cash in to an agent / merchant number: "The feature is not supported for this product."
                    ['match' => '(?i)feature\s*is\s*not\s*supported', 'action' => 'abort'],
                    // Number closed / blocked: "The destination account is in a state which prohibits …"
                    ['match' => '(?i)destination\s*account\s*is\s*in\s*a\s*state|prohibits\s*the\s*execution', 'action' => 'abort'],
                    ['match' => '(?i)(invalid|wrong)\s*amount|amount\s*too\s*low|minimum\s*(amount|transaction)|maximum\s*(amount|transaction)', 'action' => 'abort'],
                    // "Payee limit exceeded." / "Payee transaction limit exceeded." — customer's cash in limit is full
                    ['match' => '(?i)limit\s*(exceed|reached|crossed)|exceed(s|ed)?\s*(the\s*)?(daily|monthly)?\s*limit', 'action' => 'abort'],
                    ['match' => '(?i)(account|wallet)\s*(is\s*)?(blocked|suspended|inactive|locked)', 'action' => 'abort'],
                    ['match' => '(?i)entered\s*menu\s*number\s*is\s*incorrect', 'action' => 'abort'],
                    ['match' => '(?i)(service|system)\s*(is\s*)?(temporarily\s*)?(unavailable|busy|down|not\s*available)|try\s*(again\s*)?later', 'action' => 'abort'],
                ],
            ],
            [
                'name' => 'Nagad errors',
                'note' => 'Nagad agent (uddokta) screens seen on real cash in jobs. Use on every Nagad action.',
                'rules' => [
                    $network,
                    $duplicate,
                    ['match' => '(?i)incorrect\s*pin|wrong\s*pin|invalid\s*pin', 'action' => 'abort'],
                    ['match' => '(?i)insufficient\s*balance', 'action' => 'abort'],
                    // "You do not have a registered Nagad account." / "Invalid account type for cash in." / "Invalid or Inactive account number."
                    ['match' => '(?i)not\s*have\s*a\s*registered\s*nagad|invalid\s*account\s*type|invalid\s*(or\s*inactive\s*)?account\s*number', 'action' => 'abort'],
                    ['match' => '(?i)restricted\s*and\s*needs\s*to\s*update\s*kyc', 'action' => 'abort'],
                    ['match' => '(?i)maximum\s*(daily|monthly)?\s*transaction\s*amount\s*exceeded|usage\s*limit\s*exceeded|not\s*within\s*limit|limit\s*exceed', 'action' => 'abort'],
                    // No verdict: check the wallet SMS before sending again.
                    ['match' => '(?i)something\s*went\s*wrong', 'action' => 'wait'],
                ],
            ],
            [
                'name' => 'Rocket errors',
                'note' => 'Rocket (*322#) agent screens seen on real cash in jobs; they end with "1.Main menu 0.LogOut". Use on every Rocket action.',
                'rules' => [
                    $network,
                    $duplicate,
                    ['match' => '(?i)insufficient\s*balance', 'action' => 'abort'],
                    ['match' => '(?i)mobile\s*account\s*does\s*not\s*exist', 'action' => 'abort'],
                    // "Monthly total amount limit exceed." / "Daily total amount limit exceed." / "Per transaction maximum amount exceed."
                    ['match' => '(?i)amount\s*limit\s*exceed|maximum\s*amount\s*exceed', 'action' => 'abort'],
                    ['match' => '(?i)policy\s*does\s*not\s*allow', 'action' => 'abort'],
                    ['match' => '(?i)\btemp\s*error\b|temporarily\s*unavailable', 'action' => 'abort'],
                    ['match' => '(?i)(wrong|incorrect|invalid)\s*pin', 'action' => 'abort'],
                ],
            ],
            [
                'name' => 'GP recharge (FlexiLoad)',
                'note' => 'GP retailer screens. GP answers "underprocess" and confirms by SMS (FlexiLoad): wait for it.',
                'rules' => [
                    $network,
                    $duplicate,
                    ['match' => '(?i)under\s*process|confirmation\s*message\s*shortly', 'action' => 'wait'],
                    ['match' => '(?i)subscriber\s*(number|account)\s*not\s*found', 'action' => 'abort'],
                    ['match' => '(?i)not\s*have\s*sufficient\s*credit|insufficient', 'action' => 'abort'],
                    ['match' => '(?i)service\s*is\s*currently\s*unavailable', 'action' => 'abort'],
                    // A GP offer screen instead of the answer: no verdict.
                    ['match' => '(?i)special\s*offer\s*jante', 'action' => 'wait'],
                ],
            ],
            [
                'name' => 'Robi/Airtel recharge (EasyLoad)',
                'note' => 'Robi (*888#) and Airtel (*444*1#) retailer screens. Airtel answers "sent for processing" and confirms by SMS (8383).',
                'rules' => [
                    $network,
                    $duplicate,
                    ['match' => '(?i)recharge\s*failed', 'action' => 'abort'],
                    ['match' => '(?i)request\s*not\s*processed', 'action' => 'abort'],
                    ['match' => '(?i)sorry,?\s*service\s*not\s*available', 'action' => 'abort'],
                    ['match' => '(?i)^\s*invalid\s*input', 'action' => 'abort'],
                    ['match' => '(?i)sent\s*for\s*processing|notified\s*by\s*sms', 'action' => 'wait'],
                    // Amount equals a pack price: Robi lists packs ("1. TK49: 70MIN, 2Days") — staff decide.
                    ['match' => '(?i)TK\d+\s*[-:]\s*\d+\s*MIN', 'action' => 'ask_user'],
                    ['match' => '(?i)offer\s*dekhte\s*dial', 'action' => 'wait'],
                ],
            ],
            [
                'name' => 'Banglalink recharge (iTopUP)',
                'note' => 'Banglalink retailer (*555#) screens. Success comes on the screen and by SMS (iTopUP).',
                'rules' => [
                    $network,
                    $duplicate,
                    ['match' => '(?i)un-?supported\s*network|not\s*valid\.?\s*please\s*check', 'action' => 'abort'],
                    ['match' => '(?i)cannot\s*be\s*processed\s*at\s*this\s*time|try\s*again\s*later', 'action' => 'abort'],
                    ['match' => '(?i)insufficient|(wrong|incorrect|invalid)\s*pin', 'action' => 'abort'],
                ],
            ],
        ];

        // "bKash errors" as first seeded: replaced by the list above only while nobody has edited it.
        $firstBkash = [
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
        ];

        foreach ($scripts as $script) {
            UssdScript::firstOrCreate(['name' => $script['name']], $script);
        }

        // bKash "check_balance": the phone runs it when an SMS's balance doesn't add up (something was
        // done on the wallet app, which sends no SMS) — see BalanceChecks. Picks "My bKash" → "Check
        // Balance" by their text, then the PIN only on a PIN screen; any other menu stops before the PIN.
        // OFF until an admin tests it on a SIM (Services → bKash → Check balance → Test) and turns it on.
        if ($bkash = \App\Models\Service::where('code', 'bkash')->first()) {
            \App\Models\ServiceAction::firstOrCreate(['service_id' => $bkash->id, 'code' => \App\Services\Transactions\BalanceChecks::ACTION], [
                'name' => 'Check balance (auto, when an SMS doesn\'t add up)',
                'ussd_code' => '*247#',
                'steps' => [
                    ['action' => 'dial', 'value' => '*247#', 'expect' => '(?i)pin'],
                    ['action' => 'reply', 'value' => '{{PIN}}', 'final' => true],
                ],
                'rules' => [
                    ['match' => '(?im)^\s*\d{1,2}\s*[.):-]\s*check\s*balance', 'action' => 'reply_option', 'value' => 'check\s*balance'],
                    ['match' => '(?im)^\s*\d{1,2}\s*[.):-]\s*my\s*bkash', 'action' => 'reply_option', 'value' => 'my\s*bkash'],
                ],
                'requires_pin' => true,
                'timeout_seconds' => 60,
                'is_active' => false,
                'show_in_pos' => false,
                'show_in_customer' => false,
            ]);
        }
        foreach ($ruleSets as $set) {
            $row = UssdRuleSet::firstOrCreate(['name' => $set['name']], $set);
            if (! $row->wasRecentlyCreated && $set['name'] === 'bKash errors' && $row->rules == $firstBkash) {
                $row->update(['rules' => $set['rules'], 'note' => $set['note']]);
            }
        }
    }
}
