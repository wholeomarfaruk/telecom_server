<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Wallet limits as text staff can read and type:
 *
 *   50000/day, 300000/month, 50 tx/day, 100 tx/month
 *   50k/day · 3 lakh/month
 *
 * Several groups (an account's own limits), one per line:
 *
 *   send_money: 25000/day, 200000/month
 *   *: 100000/day                       ← everything this SIM sends
 *
 * Stored as ["day" => 50000, "month" => 300000, "day_count" => 50, "month_count" => 100].
 */
class LimitRules
{
    public const KEYS = ['day', 'month', 'day_count', 'month_count'];

    /** Common groups (wallet transaction types) to pick from. */
    public const GROUPS = [
        'send_money' => 'Send money',
        'cash_out' => 'Cash out',
        'cash_in' => 'Cash in (agent)',
        'payment' => 'Payment / bill',
        'recharge' => 'Mobile recharge',
        'b2b' => 'B2B / bank',
    ];

    /** One line → limits; blank → null. */
    public static function parseLine(?string $text): ?array
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        $out = [];
        // "50,000/day, 3 lakh/month": a comma splits only after day / month (not inside 50,000).
        foreach (preg_split('/[;·|]+|(?<=day|month|daily|monthly|din|mash)\s*,/u', $text) as $part) {
            $part = mb_strtolower(trim($part));
            if ($part === '') {
                continue;
            }
            if (! preg_match('/^([\d,.]+)\s*(k|lakh|lac|l)?\s*(tx|txn|trx|times|x|bar)?\s*(?:\/|per|a)\s*(day|daily|month|monthly|din|mash)$/u', $part, $m)) {
                throw new InvalidArgumentException("Can't read \"{$part}\" — write like 50000/day, 300000/month, 50 tx/day.");
            }
            $n = (float) str_replace(',', '', $m[1]);
            $n *= match ($m[2] ?? '') { 'k' => 1000, 'lakh', 'lac', 'l' => 100000, default => 1 };
            $period = in_array($m[4], ['day', 'daily', 'din'], true) ? 'day' : 'month';
            $key = ($m[3] ?? '') !== '' ? "{$period}_count" : $period;
            $out[$key] = $key === $period ? round($n, 2) : (int) $n;
        }

        return $out ? array_merge(array_fill_keys(self::KEYS, null), $out) : null;
    }

    /** Limits → one line. */
    public static function line(?array $limits): string
    {
        if (! $limits) {
            return '';
        }
        $parts = [];
        foreach (['day', 'month'] as $p) {
            if (($limits[$p] ?? null) !== null) {
                $parts[] = rtrim(rtrim(number_format((float) $limits[$p], 2, '.', ''), '0'), '.') . "/{$p}";
            }
        }
        foreach (['day', 'month'] as $p) {
            if (($limits["{$p}_count"] ?? null) !== null) {
                $parts[] = (int) $limits["{$p}_count"] . " tx/{$p}";
            }
        }

        return implode(', ', $parts);
    }

    /** Lines "group: limits" → [group => limits]. */
    public static function parse(?string $text): ?array
    {
        $out = [];
        foreach (preg_split('/\R/', trim((string) $text)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! preg_match('/^([a-z0-9_*]+)\s*[:=]\s*(.+)$/i', $line, $m)) {
                throw new InvalidArgumentException("Write it as group: limits — e.g. send_money: 25000/day (\"{$line}\").");
            }
            if (($limits = self::parseLine($m[2])) !== null) {
                $out[strtolower($m[1])] = $limits;
            }
        }

        return $out ?: null;
    }

    public static function text(?array $groups): string
    {
        return collect($groups ?? [])->map(fn ($l, $g) => "{$g}: " . self::line($l))->implode("\n");
    }

    public static function money(float $v): string
    {
        return '৳' . number_format($v, 2);
    }
}
