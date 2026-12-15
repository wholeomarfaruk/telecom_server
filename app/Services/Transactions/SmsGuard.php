<?php

namespace App\Services\Transactions;

use App\Models\AgentSimService;
use App\Models\Service;
use App\Models\Transaction;
use Illuminate\Support\Collection;

/**
 * Is this wallet SMS really from the wallet? Scammers send texts that look
 * like a bKash "Cash Out … received" SMS, then ask the shop for the cash.
 *
 *  1. Sender, exactly. A real bKash SMS comes from "bKash" — exactly that,
 *     same capitals. "BKASH", "bKash.", "bKash-BD", "bКash" (Cyrillic К),
 *     or text hidden with invisible characters is a fake sender.
 *  2. Wallet text from a personal number ("01…", "+8801…") is fake: the
 *     wallets never send from a personal number.
 *  3. The balance must add up (bKash's own advice: check *247# and see the
 *     balance is what you expect). Before + amount (± a small commission or
 *     fee) must equal the balance in the SMS. A scammer can't know our
 *     balance, so a fake usually fails here even from a perfect sender.
 *  4. SMS centre (when the phone app sends it): a wallet's SMS keep coming
 *     through the same operator SMS centres; a new one is a warning sign.
 *
 * 1 and 2 → "spoof": nothing is done with the SMS at all.
 * 3 and 4 → "suspicious": a cash out is made but can't be settled until a
 *           staff member checks it (Genuine / Fake); a request is not
 *           confirmed from it; our balance is not overwritten by it.
 */
class SmsGuard
{
    /** Letters that look like Latin ones (Cyrillic, Greek) and digits used as letters. */
    protected const LOOKALIKES = [
        'а' => 'a', 'А' => 'a', 'в' => 'b', 'В' => 'b', 'Ь' => 'b', 'ь' => 'b', 'е' => 'e', 'Е' => 'e', 'к' => 'k', 'К' => 'k',
        'м' => 'm', 'М' => 'm', 'н' => 'h', 'Н' => 'h', 'о' => 'o', 'О' => 'o', 'р' => 'p', 'Р' => 'p', 'с' => 'c', 'С' => 'c',
        'т' => 't', 'Т' => 't', 'у' => 'y', 'У' => 'y', 'х' => 'x', 'Х' => 'x', 'ѕ' => 's', 'Ѕ' => 's', 'і' => 'i', 'І' => 'i',
        'ј' => 'j', 'Ј' => 'j', 'ԁ' => 'd', 'ɡ' => 'g', 'һ' => 'h', 'ո' => 'n', 'ս' => 'u',
        'α' => 'a', 'Α' => 'a', 'β' => 'b', 'Β' => 'b', 'ε' => 'e', 'Ε' => 'e', 'κ' => 'k', 'Κ' => 'k', 'ν' => 'v', 'Ν' => 'n',
        'ο' => 'o', 'Ο' => 'o', 'ρ' => 'p', 'Ρ' => 'p', 'τ' => 't', 'Τ' => 't', 'υ' => 'u', 'χ' => 'x', 'Χ' => 'x', 'ι' => 'i',
        '0' => 'o', '1' => 'l', '|' => 'l', '$' => 's', '@' => 'a',
    ];

    /** How many SMS centres to remember per account. */
    public const MAX_SMSC = 6;

    /**
     * Why this SMS, which matched no wallet's sender exactly, is a fake
     * wallet SMS — or null when it is just some other SMS.
     *
     * @param  Collection<int, Service>  $wallets  every wallet with an SMS sender
     */
    public function spoofReason(string $sender, string $body, Collection $wallets): ?string
    {
        $folded = self::fold($sender);

        foreach ($wallets as $wallet) {
            foreach (self::sendersOf($wallet) as $official) {
                if ($sender === $official) {
                    continue;
                }
                $real = self::fold($official);

                if (ctype_digit($official)) {
                    // Short codes: only exact. "+16216" / "016216" pretending.
                    if ($real !== '' && preg_replace('/\D+/', '', $sender) === $official) {
                        return "Sender \"{$sender}\" pretends to be {$wallet->name} ({$official})";
                    }

                    continue;
                }

                if ($real !== '' && ($folded === $real || (mb_strlen($real) >= 4 && str_contains($folded, $real)))) {
                    return "Sender \"{$sender}\" looks like {$wallet->name} but is not \"{$official}\"";
                }
            }
        }

        if (! $this->looksLikeWalletSms($body)) {
            return null;
        }

        if (self::isPersonalNumber($sender)) {
            return "Wallet-style SMS from a personal number ({$sender})";
        }

        foreach ($wallets as $wallet) {
            $name = self::fold($wallet->name);
            if (mb_strlen($name) >= 4 && str_contains(self::fold($body), $name)) {
                return "Says {$wallet->name} but did not come from {$wallet->name}'s sender";
            }
        }

        return null;
    }

    /**
     * Money in/out SMS: does the balance add up?
     *
     * @param  string  $direction  '+' money came in, '-' money went out
     */
    public function balanceProblem(?float $before, ?float $after, float $amount, string $direction): ?string
    {
        if ($before === null) {
            return null;   // first SMS on this account: nothing to compare with yet
        }
        if ($after === null) {
            return 'SMS has no balance — can\'t cross-check it';
        }
        if (Transaction::commissionFrom($before, $after, $amount, $direction) !== null) {
            return null;
        }

        $expected = $before + ($direction === '+' ? $amount : -$amount);

        return sprintf('Balance doesn\'t add up: was ৳%s, %s৳%s should be about ৳%s, SMS says ৳%s',
            number_format($before, 2), $direction, number_format($amount, 2), number_format($expected, 2), number_format($after, 2));
    }

    /** A known account got its SMS through an SMS centre it never used before. */
    public function smscProblem(?AgentSimService $account, ?string $smsc): ?string
    {
        if (! $account || ! $smsc) {
            return null;
        }
        $known = (array) ($account->settings['smsc'] ?? []);

        return $known && ! in_array($smsc, $known, true)
            ? "Came through a new SMS centre ({$smsc}) — usual: " . implode(', ', $known)
            : null;
    }

    /** Remember an SMS centre a genuine SMS of this account came through. */
    public function learnSmsc(?AgentSimService $account, ?string $smsc): void
    {
        if (! $account || ! $smsc) {
            return;
        }
        $settings = (array) ($account->settings ?? []);
        $known = (array) ($settings['smsc'] ?? []);
        if (in_array($smsc, $known, true)) {
            return;
        }

        $settings['smsc'] = array_slice([...$known, $smsc], -self::MAX_SMSC);
        $account->forceFill(['settings' => $settings])->save();
    }

    /** "Tk 1,000" + "TrxID …" — the shape of a money SMS. */
    public function looksLikeWalletSms(string $body): bool
    {
        $text = self::clean($body);

        return (bool) preg_match('/(?:tk|৳|bdt)\.?\s*[\d,]+/iu', $text)
            && (bool) preg_match('/\b(?:trx|txn|transaction)\s*\.?\s*(?:id|no)\b|\bcash\s*-?\s*(?:out|in)\b|\bbalance\s*:?\s*(?:tk|৳|bdt)/iu', $text);
    }

    /** @return list<string> a wallet's SMS senders, exactly as set ("bKash", "8383"). */
    public static function sendersOf(Service $wallet): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) ($wallet->settings['sms_sender'] ?? '')))));
    }

    public static function isPersonalNumber(string $sender): bool
    {
        return (bool) preg_match('/^\+?(?:88)?01[3-9]\d{8}$/', preg_replace('/[\s-]+/', '', $sender));
    }

    /** Invisible characters removed (zero-width, direction marks, soft hyphen …). */
    public static function clean(string $text): string
    {
        return (string) preg_replace('/[\x{00AD}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{FEFF}]/u', '', $text);
    }

    /** For comparing only: lookalikes → Latin, lower case, letters and digits only. */
    public static function fold(string $text): string
    {
        $text = self::clean($text);
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        }
        $text = strtr($text, self::LOOKALIKES);

        return (string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower($text));
    }
}
