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

    public function read(string $text, ?AgentSimService $account = null): array
    {
        $text = static::clean($text);
        $parsed = $this->parser->parse($text) ?? [];
        // On a screenshot the number often sits right above "Tk 500": read the money without numbers.
        // Same for a meter / account / student number ("Meter No: 0123456789012"): never an amount.
        $money = $this->parser->parse(preg_replace([
            '/(?<!\d)(?:\+?88)?01[3-9]\d{8}(?!\d)/',
            '/\b(?:meter|account|a\/c|customer|consumer|bill|student|roll|reg(?:istration)?|subscriber|contract|token)\s*(?:no\.?|number|id|#)?\s*[:\-]?\s*[0-9][0-9\- ]{3,30}/iu',
            '/(?<![\d.,])\d{9,}(?![\d.,])/',
        ], ' ', $text)) ?? [];
        [$direction, $kind] = static::kindOf($text, $account?->account_kind);

        return [
            'direction' => $direction,
            'kind' => $kind,
            'amount' => $money['amount'] ?? null,
            // A bill / meter / fee is paid to its account number (meter no, student id …), not to a phone.
            'number' => in_array($kind, ['meter', 'pay_bill', 'education'], true) && ($acct = static::billAccount($text)) ? $acct : ($parsed['number'] ?? null),
            'trx_id' => $parsed['trx_id'] ?? static::looseTrx($text),
            'fee' => $money['fee'] ?? null,
            'balance' => $money['balance'] ?? null,
        ];
    }

    /** OCR quirks: "Tk500", "৳ 500", "Transaction ID\nABC" stay readable for the SMS reader. */
    public static function clean(string $text): string
    {
        $text = str_replace(["\r", "\u{00A0}"], ["\n", ' '], $text);
        $text = strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);   // Bangla digits
        $text = preg_replace('/[ \t]+/u', ' ', $text);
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
    protected static function looseTrx(string $text): ?string
    {
        preg_match_all('/\b(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])[A-Z0-9]{8,12}\b/', $text, $m);

        return $m[0][0] ?? null;
    }
}
