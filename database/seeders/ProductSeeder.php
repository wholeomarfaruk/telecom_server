<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;

/**
 * Starter services (what customers buy). They are linked to wallets on the
 * Wallets page (wallet → action → "Does which service?") once the real USSD
 * menus are confirmed — nothing is linked here.
 */
class ProductSeeder extends Seeder
{
    public function run(): void
    {
        $products = [
            ['code' => 'mobile_recharge', 'name' => 'Mobile recharge', 'category' => 'mobile_recharge', 'min_amount' => 10, 'max_amount' => 1000],
            ['code' => 'dpdc_prepaid', 'name' => 'DPDC prepaid meter', 'category' => 'bill_payment'],
            ['code' => 'desco_prepaid', 'name' => 'DESCO prepaid meter', 'category' => 'bill_payment'],
            ['code' => 'palli_bidyut', 'name' => 'Palli Bidyut', 'category' => 'bill_payment'],
            ['code' => 'send_money', 'name' => 'Send money', 'category' => 'money_transfer'],
            ['code' => 'cash_in', 'name' => 'Cash in', 'category' => 'money_transfer', 'min_amount' => 50, 'max_amount' => 25000],
            // Money in: not done by a phone — caught from the wallet SMS (SMS rule bkacr …).
            ['code' => 'cash_out_received', 'name' => 'Cash Out Received', 'category' => 'money_transfer'],
            // Customer sent money to our PERSONAL number; we give cash (minus what we keep).
            ['code' => 'send_money_received', 'name' => 'Send Money Received', 'category' => 'money_transfer'],
            // An agent cashed in to our PERSONAL number ("Cash In Tk 500.00 from 01605…").
            ['code' => 'cash_in_received', 'name' => 'Cash In Received', 'category' => 'money_transfer'],
            // Customer gives an agent number; our PERSONAL SIM cashes out to it.
            ['code' => 'bkash_agent_cashout', 'name' => 'bKash Agent Cashout', 'category' => 'money_transfer', 'account_types' => ['agent'], 'default_account_type' => 'agent'],
            ['code' => 'nagad_agent_cashout', 'name' => 'Nagad Agent Cashout', 'category' => 'money_transfer', 'account_types' => ['agent'], 'default_account_type' => 'agent'],
        ];

        foreach ($products as $i => $product) {
            Product::firstOrCreate(['code' => $product['code']], $product + ['sort_order' => $i + 1, 'is_active' => true]);
        }
    }
}
