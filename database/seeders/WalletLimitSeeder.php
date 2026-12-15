<?php

namespace Database\Seeders;

use App\Models\Service;
use App\Support\WalletLimits;
use Illuminate\Database\Seeder;

/**
 * Starter wallet limits (bKash, Nagad, Rocket, Upay: Bangladesh Bank 2025 +
 * the wallet's own page). Only fills a wallet that has none, so limits an
 * admin edited are never overwritten.
 */
class WalletLimitSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Service::all() as $wallet) {
            $defaults = WalletLimits::defaultsFor($wallet->code);
            if ($defaults === null || ! empty($wallet->settings['limits'])) {
                continue;
            }
            $wallet->update(['settings' => array_merge((array) $wallet->settings, ['limits' => array_filter($defaults)])]);
        }
    }
}
