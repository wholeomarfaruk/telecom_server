<?php

namespace App\Support;

/**
 * Starter limits per wallet, by account kind — so nobody types them again.
 *
 * Amounts: Bangladesh Bank circular of 27 March 2025 (every MFS: bKash,
 * Nagad, Rocket, Upay): customer account send money 50,000/day, 3 lakh/month;
 * cash out 30,000/day, 2 lakh/month; cash in 50,000/day, 3 lakh/month.
 * Counts and recharge / bill limits: the wallet's own limits page, where it
 * showed them (BB itself caps no count). An agent account has no published
 * cap of its own — its cash in is limited by the customer's cash in limit
 * ("customer": checked on the receiving number).
 *
 * Wallets change these: edit them in Admin → Wallets → the wallet.
 */
class WalletLimits
{
    /** kind → group → limits text */
    protected const BB_2025 = [
        'personal' => [
            'send_money' => '50000/day, 300000/month',
            'cash_out' => '30000/day, 200000/month',
        ],
        'agent' => [],
        'customer' => [
            'cash_in' => '50000/day, 300000/month',
        ],
    ];

    protected const OWN = [
        'bkash' => [
            'personal' => [
                'send_money' => '50000/day, 300000/month, 100 tx/day',
                'recharge' => '10000/day, 50 tx/day',
            ],
        ],
        'nagad' => [
            'personal' => [
                'send_money' => '50000/day, 300000/month, 100 tx/day, 250 tx/month',
                'cash_out' => '30000/day, 200000/month, 15 tx/day, 150 tx/month',
                'recharge' => '10000/day, 50 tx/day',
                'payment' => '30000/day, 200000/month',
            ],
        ],
        'rocket' => [],
        'upay' => [],
    ];

    /** Kinds of limits a wallet keeps, with their labels. */
    public const KINDS = [
        'personal' => 'Personal account',
        'agent' => 'Agent account',
        'customer' => 'Customer number (what the receiving number may get)',
    ];

    /** @return array<string, array<string, array>>|null  kind → group → limits; null = not a mobile wallet we know */
    public static function defaultsFor(string $walletCode): ?array
    {
        if (! array_key_exists($walletCode, self::OWN)) {
            return null;
        }
        $out = [];
        foreach (array_keys(self::KINDS) as $kind) {
            $groups = array_merge(self::BB_2025[$kind] ?? [], self::OWN[$walletCode][$kind] ?? []);
            $out[$kind] = array_map(fn ($t) => LimitRules::parseLine($t), $groups);
        }

        return $out;
    }
}
