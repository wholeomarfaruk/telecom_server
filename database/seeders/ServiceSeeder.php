<?php

namespace Database\Seeders;

use App\Models\Service;
use App\Models\SmsRule;
use Illuminate\Database\Seeder;

/**
 * Starter services. Actions (USSD code, steps, rules) are added in
 * Admin → Agents → Services once the real menus are confirmed on a phone —
 * none are seeded, so nothing runs with a guessed menu.
 */
class ServiceSeeder extends Seeder
{
    public function run(): void
    {
        $services = [
            ['code' => 'bkash', 'name' => 'bKash', 'provider' => 'bkash', 'category' => 'mobile_banking', 'pin_required' => true, 'pin_length' => 5, 'settings' => ['sms_sender' => 'bKash']],
            ['code' => 'nagad', 'name' => 'Nagad', 'provider' => 'nagad', 'category' => 'mobile_banking', 'pin_required' => true, 'pin_length' => 4, 'settings' => ['sms_sender' => 'NAGAD']],
            ['code' => 'rocket', 'name' => 'Rocket', 'provider' => 'rocket', 'category' => 'mobile_banking', 'pin_required' => true, 'pin_length' => 4, 'settings' => ['sms_sender' => '16216']],
            ['code' => 'upay', 'name' => 'Upay', 'provider' => 'upay', 'category' => 'mobile_banking', 'pin_required' => true, 'pin_length' => 4, 'settings' => ['sms_sender' => 'upay']],
            ['settings' => ['sms_sender' => 'FlexiLoad'], 'code' => 'gp_recharge', 'name' => 'Grameenphone recharge', 'provider' => 'gp', 'category' => 'recharge'],
            ['settings' => ['sms_sender' => '8383'], 'code' => 'robi_recharge', 'name' => 'Robi recharge', 'provider' => 'robi', 'category' => 'recharge'],
            ['settings' => ['sms_sender' => '8383'], 'code' => 'airtel_recharge', 'name' => 'Airtel recharge', 'provider' => 'airtel', 'category' => 'recharge'],
            ['settings' => ['sms_sender' => 'iTopUP'], 'code' => 'banglalink_recharge', 'name' => 'Banglalink recharge', 'provider' => 'banglalink', 'category' => 'recharge'],
            ['code' => 'teletalk_recharge', 'name' => 'Teletalk recharge', 'provider' => 'teletalk', 'category' => 'recharge'],
        ];

        foreach ($services as $i => $service) {
            $row = Service::firstOrCreate(['code' => $service['code']], $service + ['sort_order' => $i + 1, 'is_active' => true]);

            // Fill PIN defaults on rows seeded before PIN settings existed — never override an admin's choice.
            if (! empty($service['pin_required']) && ! $row->pin_required && $row->pin_length === null) {
                $row->update(['pin_required' => true, 'pin_length' => $service['pin_length']]);
            }
            if (isset($service['settings']['sms_sender']) && empty($row->settings['sms_sender'])) {
                $row->update(['settings' => array_merge((array) $row->settings, $service['settings'])]);
            }
        }

        $this->seedSmsRules();
        $this->call(WalletLimitSeeder::class);
    }

    /**
     * Starter SMS rules (Admin → Wallets → SMS rules). Only added when the
     * code doesn't exist yet, so an admin's edits are never overwritten.
     * Money-in wording seen in the field:
     *   bKash  "Cash Out Tk 500.00 from 01711000000 successful. … TrxID …"
     *   Nagad  "Cash Out Received. Amount: Tk 500 Customer: 01711000000 TxnID: …"
     *   Rocket "B2C: Cash-Out from 017110000005 … TxnId:…"
     * Everything else from the wallet (cash in, recharge, bill …) is our own
     * payment, so the last rule confirms a waiting request.
     */
    protected function seedSmsRules(): void
    {
        $cashOutIn = '(?i)cash\s*-?\s*out\b.*(\bfrom\b|received)';
        // Money sent to our PERSONAL number (customer pays us, or "cashes out" to us without an agent SIM).
        $moneyIn = '(?i)\byou have received\b|\bmoney received\b|\breceived\s+(tk|bdt|৳)';

        $rules = [
            'bkash' => [
                ['code' => 'bkacr', 'name' => 'Agent cash out received', 'pattern' => $cashOutIn, 'does' => SmsRule::MONEY_IN],
                ['code' => 'bkpsr', 'name' => 'Send money received (personal)', 'pattern' => $moneyIn, 'does' => SmsRule::MONEY_IN, 'sort_order' => 30, 'product' => 'send_money_received'],
            ],
            'nagad' => [
                ['code' => 'ngacr', 'name' => 'Agent cash out received', 'pattern' => $cashOutIn, 'does' => SmsRule::MONEY_IN],
                ['code' => 'ngpsr', 'name' => 'Send money received (personal)', 'pattern' => $moneyIn, 'does' => SmsRule::MONEY_IN, 'sort_order' => 30, 'product' => 'send_money_received'],
            ],
            'rocket' => [
                ['code' => 'rkacr', 'name' => 'Agent cash out received', 'pattern' => $cashOutIn, 'does' => SmsRule::MONEY_IN],
                ['code' => 'rkpsr', 'name' => 'Send money received (personal)', 'pattern' => $moneyIn, 'does' => SmsRule::MONEY_IN, 'sort_order' => 30, 'product' => 'send_money_received'],
            ],
            'upay' => [
                ['code' => 'upacr', 'name' => 'Agent cash out received', 'pattern' => $cashOutIn, 'does' => SmsRule::MONEY_IN],
                ['code' => 'uppsr', 'name' => 'Send money received (personal)', 'pattern' => $moneyIn, 'does' => SmsRule::MONEY_IN, 'sort_order' => 30, 'product' => 'send_money_received'],
            ],
        ];

        // Cash outs are a service too (also in ProductSeeder; whichever runs first makes it).
        $cashOut = \App\Models\Product::firstOrCreate(['code' => 'cash_out_received'], [
            'name' => 'Cash Out Received', 'category' => 'money_transfer', 'is_active' => true,
            'sort_order' => (\App\Models\Product::max('sort_order') ?? 0) + 1,
        ])->id;
        $products = [
            'send_money_received' => \App\Models\Product::firstOrCreate(['code' => 'send_money_received'], [
                'name' => 'Send Money Received', 'category' => 'money_transfer', 'is_active' => true,
                'sort_order' => (\App\Models\Product::max('sort_order') ?? 0) + 1,
            ])->id,
        ];

        foreach (Service::whereNotNull('settings')->get() as $wallet) {
            if (empty($wallet->settings['sms_sender'])) {
                continue;
            }

            $list = $rules[$wallet->code] ?? [];
            $list[] = ['code' => $wallet->code . '_confirm', 'name' => 'Our payment done (cash in, recharge, bill…)', 'pattern' => '.', 'does' => SmsRule::CONFIRM, 'sort_order' => 100];

            foreach ($list as $i => $rule) {
                $productId = isset($rule['product']) ? $products[$rule['product']] : ($rule['does'] === SmsRule::MONEY_IN ? $cashOut : null);
                $order = $rule['sort_order'] ?? ($i + 1) * 10;
                unset($rule['product'], $rule['sort_order']);
                $row = SmsRule::firstOrCreate(['code' => $rule['code']], $rule + [
                    'product_id' => $productId,
                    'needs_account' => true,
                    'is_active' => true,
                ]);
                // Linked to its wallet (a rule can be shared; never re-ordering an admin's list).
                if ($row->wasRecentlyCreated) {
                    $row->wallets()->syncWithoutDetaching([$wallet->id => ['sort_order' => $order]]);
                }

                // Cash outs are a service too: link rules seeded before, never replacing an admin's choice.
                if ($row->does === SmsRule::MONEY_IN && $row->product_id === null && $cashOut) {
                    $row->update(['product_id' => $cashOut]);
                }
            }
        }

        // Entries caught before their rule had a service.
        foreach (SmsRule::whereNotNull('product_id')->where('does', SmsRule::MONEY_IN)->get() as $rule) {
            \App\Models\Transaction::where('sms_rule_id', $rule->id)->whereNull('product_id')->update(['product_id' => $rule->product_id]);
        }
    }
}
