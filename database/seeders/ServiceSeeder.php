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
     * code doesn't exist yet, so an admin's edits are never overwritten; a
     * rule is linked to its wallets only in the run that creates it.
     *
     * Learnt from Dogair Telecom's SMS log (82k SMS, 2025-03 → 2026-12):
     *   bKash  "Cash Out Tk 4,750.00 from 0163XXXX901 successful. … TrxID …"        → money in
     *          "Congratulations! You have received Cashback Tk 2.00. Balance Tk …"  → balance only
     *          "You have received Tk 2.00 as Commission from DM343 …"               → balance only
     *          "You have received deposit of Tk 50,000.00 from MTBL A/C …"         → balance only (bank → bKash)
     *          "You have transferred Tk 20,000.00 to MTBL A/C …"                    → balance only (bKash → bank)
     *          "Received Pay Bill request of Tk … Wait for confirmation."           → ignore ("Bill successfully paid" confirms)
     *   Nagad  "Cash Out Received. Amount: Tk 500.00 Customer: 017****2327 …"       → money in
     *          "B2B Received. … Sender: 014****6120 …" / "B2B Transfer Successful." → balance only
     *   Rocket "B2C: Cash-Out from A/C: ***634 Tk1,250.00 …"                         → money in
     *          "B2B: Cash-In from A/C: ***022 Tk25,000.00 …"                         → balance only (stock in)
     *          "Your A/C has been credited by Comm:Tk15.65 for A/C opening …"       → balance only
     *   GP     "You have successfully received 514.00 BDT. … uplifting commission …" → balance only (stock in)
     *          "You have received 4.5 Tk as SIM Replacement / MyGP Activation Commission" → balance only
     *          "Operator has withdrawn amount of 115 BDT. Your new balance is …"   → balance only
     *          "FOC transfer request of 20.56 BDT …", "You have Successfully recharged with amount …" → ignore
     *          "Failed due to 115:Duplicate transaction detected. …" → ignore: the same one went already,
     *          the request keeps waiting for its success SMS (Check if none comes)
     *   Robi/Airtel (8383, one rule for both) "Transfer of product(s) EasyLoad:1027.0 TAKA has been done by …",
     *          "পণ্য (গুলি) স্থানান্তর EasyLoad: 30 টাকা … দ্বারা সম্পন্ন হয়েছে" → balance only (stock in)
     *   BL     "Transfer of product(s) eTopUP:205 has been done by …"               → balance only (stock in)
     *          "…:Amar offer commission of 2 TK … has been credited …"              → balance only
     *          "6166:FOC transfer has been done for product(s) eTopUP:72.90, …"     → balance only (free stock)
     *   recharge "…credited back for failed transaction number R… to transfer 30 TK to 1302264607" → refund:
     *          that request goes to Check (BL, Robi/Airtel; GP alike if it ever sends one)
     *   all    no money in it (OTP, "Transfer details.", registration, reseller notice) → ignore;
     *          a "Failed due to …" / "Sorry … failed" SMS is NOT ignored: it stays "Amount not found" for staff.
     * Everything else from the wallet (cash in, recharge in English or Bangla,
     * bill paid …) is our own payment, so the last rule confirms a waiting request.
     */
    protected function seedSmsRules(): void
    {
        $cashOutIn = '(?i)cash\s*-?\s*out\b.*(\bfrom\b|received)';
        // Money sent to our PERSONAL number (customer pays us, or "cashes out" to us without an agent SIM).
        $moneyIn = '(?i)\byou have received\b|\bmoney received\b|\breceived\s+(tk|bdt|৳)';
        // An agent cashed in to our PERSONAL number: "Cash In Tk 500.00 from 01605440266 successful."
        // (Our agent SIM's own cash in says "… to 01…", so it still confirms a waiting request.)
        $cashInIn = '(?i)cash\s*-?\s*in\b.*(\bfrom\b|\breceived\b)';
        // "…credited back for failed transaction number R… to transfer 30 TK to 1302264607" (BL, Robi/Airtel).
        $refund = '(?i)credited back|\brefund(ed)?\b|\brevers(ed|al)\b';
        // Stock bought from the distributor / moved in from another retailer (recharge SIMs).
        $stockIn = '(?i)transfer of product|has been done by|স্থানান্তর|দ্বারা সম্পন্ন';

        $b = SmsRule::BALANCE;
        $x = SmsRule::IGNORE;
        $rules = [
            'bkash' => [
                ['code' => 'bkacr', 'name' => 'Agent cash out received', 'pattern' => $cashOutIn, 'does' => SmsRule::MONEY_IN],
                ['code' => 'bk_cashback', 'name' => 'Cashback / incentive', 'pattern' => '(?i)\b(cashback|incentive)\b', 'does' => $b, 'sort_order' => 20],
                ['code' => 'bk_commission', 'name' => 'Commission (DM, registration)', 'pattern' => '(?i)\bcommission\b', 'does' => $b, 'sort_order' => 21],
                ['code' => 'bk_bank_in', 'name' => 'Bank deposit to bKash (own money)', 'pattern' => '(?i)received\s+deposit\b', 'does' => $b, 'sort_order' => 22],
                ['code' => 'bk_bank_out', 'name' => 'bKash to bank (own money)', 'pattern' => '(?i)you have transferred\b.*\bA/C\b', 'does' => $b, 'sort_order' => 23],
                ['code' => 'bk_bill_request', 'name' => 'Bill request received (wait for "paid")', 'pattern' => '(?i)pay\s*bill\s*request|wait\s*for\s*confirmation', 'does' => $x, 'sort_order' => 24],
                ['code' => 'bkpsr', 'name' => 'Send money received (personal)', 'pattern' => $moneyIn, 'does' => SmsRule::MONEY_IN, 'sort_order' => 30, 'product' => 'send_money_received'],
                ['code' => 'bkpcir', 'name' => 'Cash in received (personal, from an agent)', 'pattern' => $cashInIn, 'does' => SmsRule::MONEY_IN, 'sort_order' => 31, 'product' => 'cash_in_received'],
            ],
            'nagad' => [
                ['code' => 'ngacr', 'name' => 'Agent cash out received', 'pattern' => $cashOutIn, 'does' => SmsRule::MONEY_IN],
                ['code' => 'ng_b2b', 'name' => 'B2B received / sent (stock)', 'pattern' => '(?i)\bB2B\s+(received|transfer)', 'does' => $b, 'sort_order' => 20],
                ['code' => 'ng_commission', 'name' => 'Commission / cashback', 'pattern' => '(?i)\b(commission|cashback|incentive)\b', 'does' => $b, 'sort_order' => 21],
                ['code' => 'ngpsr', 'name' => 'Send money received (personal)', 'pattern' => $moneyIn, 'does' => SmsRule::MONEY_IN, 'sort_order' => 30, 'product' => 'send_money_received'],
                ['code' => 'ngpcir', 'name' => 'Cash in received (personal, from an agent)', 'pattern' => $cashInIn, 'does' => SmsRule::MONEY_IN, 'sort_order' => 31, 'product' => 'cash_in_received'],
            ],
            'rocket' => [
                ['code' => 'rkacr', 'name' => 'Agent cash out received', 'pattern' => $cashOutIn, 'does' => SmsRule::MONEY_IN],
                ['code' => 'rk_b2b', 'name' => 'B2B cash in (stock)', 'pattern' => '(?i)\bB2B\b', 'does' => $b, 'sort_order' => 20],
                ['code' => 'rk_commission', 'name' => 'Commission (account opening)', 'pattern' => '(?i)credited by comm|\bcommission\b', 'does' => $b, 'sort_order' => 21],
                ['code' => 'rkpsr', 'name' => 'Send money received (personal)', 'pattern' => $moneyIn, 'does' => SmsRule::MONEY_IN, 'sort_order' => 30, 'product' => 'send_money_received'],
            ],
            'upay' => [
                ['code' => 'upacr', 'name' => 'Agent cash out received', 'pattern' => $cashOutIn, 'does' => SmsRule::MONEY_IN],
                ['code' => 'uppsr', 'name' => 'Send money received (personal)', 'pattern' => $moneyIn, 'does' => SmsRule::MONEY_IN, 'sort_order' => 30, 'product' => 'send_money_received'],
                ['code' => 'upcir', 'name' => 'Cash in received (personal, from an agent)', 'pattern' => $cashInIn, 'does' => SmsRule::MONEY_IN, 'sort_order' => 31, 'product' => 'cash_in_received'],
            ],
            'gp_recharge' => [
                ['code' => 'gp_refund', 'name' => 'Failed recharge refunded', 'pattern' => $refund, 'does' => SmsRule::REFUND, 'sort_order' => 15],
                ['code' => 'gp_stock_in', 'name' => 'Stock received (Main Sale)', 'pattern' => '(?i)successfully received\b|main sale balance|net payable', 'does' => $b, 'sort_order' => 20],
                ['code' => 'gp_commission', 'name' => 'Commission (SIM replacement, MyGP, ownership)', 'pattern' => '(?i)received\s+[0-9.,]+\s*(tk|bdt)\s+as\b|transfer comm\b', 'does' => $b, 'sort_order' => 21],
                ['code' => 'gp_withdrawn', 'name' => 'Operator withdrew balance', 'pattern' => '(?i)operator has withdrawn', 'does' => $b, 'sort_order' => 22],
                ['code' => 'gp_foc', 'name' => 'FOC transfer / own SIM recharged', 'pattern' => '(?i)\bFOC transfer\b|successfully recharged with amount', 'does' => $x, 'sort_order' => 23],
                // The same one went already: the request keeps waiting for its success SMS.
                ['code' => 'gp_duplicate', 'name' => 'Duplicate (same one went already) — keep waiting', 'pattern' => '(?i)duplicate\s*transaction', 'does' => $x, 'sort_order' => 24],
            ],
            // 8383 sends for both: one rule, linked to both wallets.
            'robi_recharge' => [
                $raRefund = ['code' => 'ra_refund', 'name' => 'Failed recharge refunded', 'pattern' => $refund, 'does' => SmsRule::REFUND, 'sort_order' => 15],
                $robiAirtel = ['code' => 'ra_stock_in', 'name' => 'Stock received (EasyLoad)', 'pattern' => $stockIn, 'does' => $b, 'sort_order' => 20],
            ],
            'airtel_recharge' => [$raRefund, $robiAirtel],
            'banglalink_recharge' => [
                ['code' => 'bl_refund', 'name' => 'Failed recharge refunded', 'pattern' => $refund, 'does' => SmsRule::REFUND, 'sort_order' => 15],
                ['code' => 'bl_stock_in', 'name' => 'Stock received (eTopUP)', 'pattern' => $stockIn, 'does' => $b, 'sort_order' => 20],
                ['code' => 'bl_commission', 'name' => 'Commission credited', 'pattern' => '(?i)\bcommission\b.*\bcredited\b|adjustment id', 'does' => $b, 'sort_order' => 21],
                ['code' => 'bl_foc', 'name' => 'FOC (free) stock credited', 'pattern' => '(?i)\bFOC transfer\b', 'does' => $b, 'sort_order' => 22],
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
            'cash_in_received' => \App\Models\Product::firstOrCreate(['code' => 'cash_in_received'], [
                'name' => 'Cash In Received', 'category' => 'money_transfer', 'is_active' => true,
                'sort_order' => (\App\Models\Product::max('sort_order') ?? 0) + 1,
            ])->id,
        ];

        // No money in it at all (OTP, notices) — one rule shared by every wallet. A failure SMS
        // ("Failed due to …", "Sorry … failed") is left out so staff still see it.
        $notice = ['code' => 'no_money_notice', 'name' => 'No money in it (OTP, notice) — skip',
            'pattern' => '(?i)^(?!.*(tk|bdt|৳|taka|টাকা|easyload|etopup|fail|unsuccessful|error)).*$', 'does' => $x, 'sort_order' => 90];

        $createdNow = [];
        foreach (Service::whereNotNull('settings')->get() as $wallet) {
            if (empty($wallet->settings['sms_sender'])) {
                continue;
            }

            $list = $rules[$wallet->code] ?? [];
            $list[] = $notice;
            $list[] = ['code' => $wallet->code . '_confirm', 'name' => 'Our payment done (cash in, recharge, bill…)', 'pattern' => '.', 'does' => SmsRule::CONFIRM, 'sort_order' => 100];

            foreach ($list as $i => $rule) {
                $order = $rule['sort_order'] ?? ($i + 1) * 10;
                $code = $rule['code'];
                $row = SmsRule::where('code', $code)->first();
                if (! $row) {
                    $productId = isset($rule['product']) ? $products[$rule['product']] : ($rule['does'] === SmsRule::MONEY_IN ? $cashOut : null);
                    unset($rule['product'], $rule['sort_order']);
                    $row = SmsRule::create($rule + ['product_id' => $productId, 'needs_account' => true, 'is_active' => true]);
                    $createdNow[$code] = true;
                }
                // Linked to its wallet(s) only in the run that made it (never re-adding a link an admin removed).
                if (isset($createdNow[$code])) {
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
