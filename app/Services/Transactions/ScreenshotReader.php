<?php

namespace App\Services\Transactions;

use App\Models\AgentSimService;

/**
 * Text read from a wallet app screenshot (OCR in the browser) or a pasted
 * SMS / notification → what the entry form needs. Only a first guess: staff
 * check every field before saving.
 */
class ScreenshotReader
{
    public function __construct(protected WalletSmsParser $parser)
    {
    }

    /**
     * @return array{direction: ?string, kind: ?string, amount: ?float, number: ?string, trx_id: ?string, fee: ?float, balance: ?float}
     */
    /**
     * What was done, as on the wallet app / SMS (any wallet: bKash, Nagad, Rocket, Upay …).
     * kind => [direction, words on the screenshot, words in our action / service names].
     * Direction null = depends on the account (cash in / out: agent vs personal).
     * Order matters: a meter payment also says "Pay Bill", so the specific ones come first.
     */
    public const KINDS = [
        'meter' => ['-', 'prepaid\\s*meter|\\bmeter\\b|\\btoken\\b|dpdc|desco|nesco|wzpdcl|bpdb|palli\s*bidyut|rural\s*electri|electricity|বিদ্যুৎ|মিটার|প্রিপেইড', 'meter|prepaid|dpdc|desco|nesco|wzpdcl|bpdb|palli|bidyut|electric|token'],
        'education' => ['-', 'education|tuition|school|college|university|madrasa|institute|exam\s*fee|admission|শিক্ষা|স্কুল|কলেজ|বিশ্ববিদ্যালয়|ভর্তি', 'educat|school|college|univers|tuition|fee|institut|madrasa|admission'],
        'pay_bill' => ['-', 'pay\s*bill|bill\s*pay(ment)?|biller|\bgas\b|titas|jalalabad|karnaphuli|wasa|water|internet|broadband|dish|insurance|bill\s*no|বিল', 'bill|gas|titas|wasa|water|internet|insurance|biller'],
        'mobile_recharge' => ['-', 'mobile\s*recharge|\brecharge\b|top\s*-?\s*up|flexi\s*load|grameenphone|\bgp\b|robi|airtel|banglalink|teletalk|রিচার্জ', 'recharge|top.?up|flexi|grameenphone|\bgp|robi|airtel|banglalink|teletalk|mobile_r'],
        'to_bank' => ['-', '(bkash|nagad|rocket|upay|wallet)\s*to\s*bank|transfer(red)?\s*to\s*(your\s*)?bank|bank\s*account\s*no', 'to_bank|bank_transfer|tobank'],
        'add_money' => ['+', 'add\s*money|from\s*(bank|card|visa|master)|card\s*to\s*(bkash|nagad|wallet)|bank\s*to\s*(bkash|nagad|rocket|upay|wallet)|অ্যাড\s*মানি', 'add_money|addmoney'],
        'merchant' => ['-', 'merchant|make\s*payment|\bpayment\b|paid\s*to|purchase|পেমেন্ট', 'merchant|payment|\bpay\b|shop'],
        'cash_out' => [null, 'cash\s*-?\s*out|ক্যাশ\s*আউট', 'cash.?out'],
        'cash_in' => [null, 'cash\s*-?\s*in|ক্যাশ\s*ইন', 'cash.?in'],
        'received' => ['+', '\breceived\b|remittance|you\s*have\s*got|টাকা\s*পেয়েছেন|গ্রহণ|রিসিভ', 'received'],
        'send_money' => ['-', 'send\s*money|\bsent\b|সেন্ড\s*মানি|পাঠানো', 'send.?money'],
        'transfer' => ['-', '\btransfer(red)?\b|b2b', 'transfer|b2b'],
    ];

    /** Does our action / service (its codes and names) fit this kind? */
    public static function actionFits(string $kind, string $haystack): bool
    {
        $words = self::KINDS[$kind][2] ?? null;

        return $words !== null && preg_match('~' . $words . '~iu', $haystack) === 1;
    }

    /**
     * Labels of the money boxes on a wallet app receipt (bKash: "সর্বমোট | নতুন ব্যালেন্স",
     * English: "Total | New Balance"). The value sits on the same line or the line below,
     * in the same left-to-right order as the labels.
     */
    public const MONEY_LABELS = [
        'amount' => 'সর্বমোট|সর্ব\\s*মোট|পরিমাণ|\\btotal\\b|\\bamount\\b',
        'balance' => 'ব্যালেন্স|ব্যালান্স|\\bbalance\\b',
        'fee' => 'চার্জ|\\bcharge\\b|\\bfee\\b',
    ];

    /**
     * @param  string  $text  OCR text (eng+ben), a pasted SMS or a notification
     * @param  ?string  $latin  the same picture read with English only: better at the TrxID
     *                          (eng+ben reads "DLN28QORS4" as "01142800154"), worse at "৳"
     * @return array{direction: ?string, kind: ?string, amount: ?float, number: ?string, trx_id: ?string, fee: ?float, balance: ?float, at: ?string}
     */
    public function read(string $text, ?AgentSimService $account = null, ?string $latin = null): array
    {
        $text = static::clean($text);
        $latin = $latin !== null && trim($latin) !== '' ? static::clean($latin) : null;
        $parsed = $this->parser->parse($text) ?? [];
        // On a screenshot the number often sits right above "Tk 500": read the money without numbers.
        // Same for a meter / account / student number ("Meter No: 0123456789012"): never an amount.
        $money = $this->parser->parse(preg_replace([
            '/(?<!\d)(?:\+?88)?01[3-9]\d{8}(?!\d)/',
            '/\b(?:meter|account|a\/c|customer|consumer|bill|student|roll|reg(?:istration)?|subscriber|contract|token)\s*(?:no\.?|number|id|#)?\s*[:\-]?\s*[0-9][0-9\- ]{3,30}/iu',
            '/(?<![\d.,])\d{9,}(?![\d.,])/',
        ], ' ', $text)) ?? [];
        // A wallet app receipt: labels on one line, their values on the next.
        $receipt = static::receipt($text);
        [$direction, $kind] = static::kindOf($text, $account?->account_kind);

        return [
            'direction' => $direction,
            'kind' => $kind,
            'amount' => $receipt['amount'] ?? $money['amount'] ?? null,
            // A bill / meter / fee is paid to its account number (meter no, student id …), not to a phone.
            'number' => in_array($kind, ['meter', 'pay_bill', 'education'], true) && ($acct = static::billAccount($text)) ? $acct : ($parsed['number'] ?? $receipt['number']),
            'trx_id' => $parsed['trx_id'] ?? ($latin ? static::looseTrx($latin) : null) ?? static::looseTrx($text),
            'fee' => $receipt['fee'] ?? $money['fee'] ?? null,
            'balance' => $receipt['balance'] ?? $money['balance'] ?? null,
            'at' => $receipt['at'],
        ];
    }

    /**
     * The boxes of a wallet app receipt / success screen:
     *   "সর্বমোট নতুন ব্যালেন্স" + next line "৳10.00 ৳666.13" → amount 10, balance 666.13;
     *   "+ চার্জ প্রযোজ্য নয়" → fee 0; the one full phone number (the masked "016*****963" is ours);
     *   "12:48am 23/12/26" → when.
     *
     * @return array{amount: ?float, fee: ?float, balance: ?float, number: ?string, at: ?string}
     */
    public static function receipt(string $text): array
    {
        $out = ['amount' => null, 'fee' => null, 'balance' => null, 'number' => null, 'at' => null];
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), fn ($l) => $l !== ''));

        foreach ($lines as $i => $line) {
            $labels = [];
            foreach (self::MONEY_LABELS as $field => $words) {
                if (preg_match('~' . $words . '~iu', $line, $m, PREG_OFFSET_CAPTURE)) {
                    $labels[$m[0][1]] = $field;
                }
            }
            if (! $labels) {
                continue;
            }
            ksort($labels);
            $values = static::moneyIn($line) ?: (isset($lines[$i + 1]) && ! static::hasLabel($lines[$i + 1]) ? static::moneyIn($lines[$i + 1]) : []);
            foreach (array_values($labels) as $k => $field) {
                if (isset($values[$k]) && $out[$field] === null) {
                    $out[$field] = $values[$k];
                }
            }
        }

        // "+ চার্জ প্রযোজ্য নয়" / "Charge not applicable": no fee (OCR often garbles the word "চার্জ" itself).
        if ($out['fee'] === null && preg_match('/প্রযোজ্য\s*নয়|not\s*applicable|no\s*charge|চার্জ\s*নেই|charge\s*free/iu', $text)) {
            $out['fee'] = 0.0;
        }

        if (preg_match('/(?<![\d*])(?:\+?88)?(01[3-9]\d{8})(?![\d*])/', $text, $m)) {
            $out['number'] = $m[1];
        }

        $out['at'] = static::timeOf($text);

        return $out;
    }

    /** Money on one line, left to right: "Tk 10.00" or a plain "666.13" (2 decimals) — never a phone, time or date. */
    protected static function moneyIn(string $line): array
    {
        preg_match_all('/(?<![\w.,:\/*])(?:Tk\s*(\d[\d,]*(?:\.\d{1,2})?)|(\d[\d,]*\.\d{2}))(?![\d\/:])/iu', $line, $m, PREG_SET_ORDER);

        return array_map(fn ($x) => (float) str_replace(',', '', ($x[1] ?? '') !== '' ? $x[1] : $x[2]), $m);
    }

    protected static function hasLabel(string $line): bool
    {
        foreach (self::MONEY_LABELS as $words) {
            if (preg_match('~' . $words . '~iu', $line)) {
                return true;
            }
        }

        return false;
    }

    /** "12:48am 23/12/26" (bKash) or "23/12/2026 12:48 AM" → "2026-12-23 00:48". */
    protected static function timeOf(string $text): ?string
    {
        if (preg_match('/(\d{1,2}):(\d{2})\s*([ap]\.?m)\.?\s*,?\s*(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{2,4})/iu', $text, $m)) {
            [, $h, $i, $ap, $d, $mo, $y] = $m;
        } elseif (preg_match('/(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{2,4})\s*,?\s*(\d{1,2}):(\d{2})(?::\d{2})?\s*([ap]\.?m)?/iu', $text, $m)) {
            [, $d, $mo, $y, $h, $i] = $m;
            $ap = $m[6] ?? '';
        } else {
            return null;
        }
        $ap = strtolower((string) $ap);
        $h = $ap === '' ? (int) $h : (int) $h % 12 + (str_starts_with($ap, 'p') ? 12 : 0);
        $y = strlen($y) === 2 ? 2000 + (int) $y : (int) $y;
        if (! checkdate((int) $mo, (int) $d, $y) || $h > 23 || (int) $i > 59) {
            return null;
        }

        return sprintf('%04d-%02d-%02d %02d:%02d', $y, $mo, $d, $h, $i);
    }

    /** OCR quirks: "Tk500", "৳ 500", "Transaction ID\nABC" stay readable for the SMS reader. */
    public static function clean(string $text): string
    {
        $text = str_replace(["\r", "\u{00A0}"], ["\n", ' '], $text);
        $text = strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);   // Bangla digits
        $text = preg_replace('/[ \t]+/u', ' ', $text);
        // "৳10.00"; OCR often reads the taka sign as "$" ("$10.00").
        $text = preg_replace('/(?:৳|\$)\s*(?=\d)/u', 'Tk ', $text);
        // "Charge\n+Tk 0.00" → "Charge +Tk 0.00"; "TrxID\nDLK552RQNH" → one line
        $text = preg_replace('/\b(Trx\s*ID|Transaction\s*ID|TxnID|Charge|Fee|Amount|Balance|Total)\s*\n\s*/iu', '$1 ', $text);
        $text = preg_replace('/\bCharge\s*\+?\s*(Tk|৳)/iu', 'Fee $1', $text);   // "Charge +Tk 0.00": the wallet's fee

        return trim($text);
    }

    /**
     * In or out of OUR account, and what it was. An agent account: "Cash In" sends
     * money out, "Cash Out" brings it in; a personal account the other way round.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function kindOf(string $text, ?string $accountKind): array
    {
        $agent = $accountKind === 'agent';
        foreach (self::KINDS as $kind => [$direction, $words]) {
            if (preg_match('~' . $words . '~iu', $text)) {
                return [$direction ?? match ($kind) {
                    'cash_out' => $agent ? '+' : '-',   // a customer cashed out at our agent SIM: money came in
                    default => $agent ? '-' : '+',      // cash in from our agent SIM: money went out
                }, $kind];
            }
        }

        return [null, null];
    }

    /** "Meter No: 0123456789", "Account No 12345", "Student ID 2021…" → the number paid to. */
    protected static function billAccount(string $text): ?string
    {
        return preg_match('/\b(?:meter|account|a\/c|customer|consumer|bill|student|roll|reg(?:istration)?|subscriber|contract)\s*(?:no\.?|number|id|#)?\s*[:\-]?\s*([0-9]{4,20})\b/iu', $text, $m) ? $m[1] : null;
    }

    /** A TrxID-looking word when the label wasn't read (bKash: 10 letters/digits with both). */
    public static function looseTrx(string $text): ?string
    {
        preg_match_all('/\b(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])[A-Z0-9]{8,12}\b/', $text, $m);

        return $m[0][0] ?? null;
    }
}
