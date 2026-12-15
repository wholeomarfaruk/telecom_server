<?php

namespace App\Support;

/**
 * Amount rules written one per line, used for what the customer pays
 * (Product::charge_rules) and the fee a wallet takes from us
 * (ServiceAction::fee_rules):
 *
 *   499 | 10      up to ৳499 → ৳10
 *   1000 | 1.85%  up to ৳1,000 → 1.85%
 *   * | 18.5      anything else → ৳18.50
 *   round 5       round the result to ৳5 (bill up, payout down)
 *
 * Stored as ['tiers' => [['upto' => ?float, 'fee' => float, 'percent' => bool]], 'round' => float].
 */
class MoneyRules
{
    /** The fee for an amount: the first tier it fits, 0 when none. */
    public static function fee(?array $rules, float $amount): float
    {
        foreach ($rules['tiers'] ?? [] as $tier) {
            if ($tier['upto'] === null || $amount <= (float) $tier['upto']) {
                return round(! empty($tier['percent']) ? $amount * (float) $tier['fee'] / 100 : (float) $tier['fee'], 2);
            }
        }

        return 0.0;
    }

    public static function roundUp(?array $rules, float $value): float
    {
        $round = (float) ($rules['round'] ?? 0);

        return round($round > 0 ? ceil(round($value / $round, 6)) * $round : $value, 2);
    }

    public static function roundDown(?array $rules, float $value): float
    {
        $round = (float) ($rules['round'] ?? 0);

        return round($round > 0 ? floor(round($value / $round, 6)) * $round : $value, 2);
    }

    /** Admin text → rules (null when empty). Tiers are kept smallest first, "*" last. */
    public static function parse(string $text): ?array
    {
        $tiers = [];
        $round = 0;
        foreach (preg_split('/\R/', trim($text)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^round\s*(?:to\s*)?(\d+(?:\.\d+)?)$/i', $line, $m)) {
                $round = (float) $m[1];

                continue;
            }
            [$upto, $fee] = array_pad(array_map('trim', explode('|', $line, 2)), 2, null);
            $upto = str_replace([',', '৳'], '', (string) $upto);
            $fee = str_replace([',', '৳', ' ', '+'], '', (string) $fee);
            $percent = str_ends_with($fee, '%');
            $fee = rtrim($fee, '%');
            if (! ($upto === '*' || (is_numeric($upto) && (float) $upto > 0)) || ! is_numeric($fee) || (float) $fee < 0) {
                throw new \InvalidArgumentException("\"{$line}\" — write \"up-to-amount | money\" (e.g. 499 | 10, * | 1.85%) or \"round 5\".");
            }
            $tiers[] = ['upto' => $upto === '*' ? null : round((float) $upto, 2), 'fee' => round((float) $fee, 2), 'percent' => $percent];
        }

        usort($tiers, fn ($a, $b) => ($a['upto'] === null) <=> ($b['upto'] === null) ?: $a['upto'] <=> $b['upto']);

        $tiers = array_slice($tiers, 0, 20);

        return $tiers || $round > 0 ? ['tiers' => $tiers, 'round' => $round] : null;
    }

    public static function text(?array $rules): string
    {
        $n = fn (float $v) => $v == (int) $v ? (string) (int) $v : rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');

        return collect($rules['tiers'] ?? [])
            ->map(fn ($t) => ($t['upto'] === null ? '*' : $n((float) $t['upto'])) . ' | ' . $n((float) $t['fee']) . (! empty($t['percent']) ? '%' : ''))
            ->when(! empty($rules['round']), fn ($c) => $c->push('round ' . $n((float) $rules['round'])))
            ->implode("\n");
    }
}
