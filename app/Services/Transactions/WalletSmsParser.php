<?php

namespace App\Services\Transactions;

/**
 * Reads a wallet / operator SMS. Formats seen in the field (Dogair Telecom's
 * SMS log, March 2025 → December 2026):
 *
 *   bKash   "Cash In Tk 2,000.00 to 0173XXXX903 successful. Fee Tk 0.00. Balance Tk 138,404.16. TrxID DLM18F2GWD at 22/12/2026 20:06"
 *   bKash   "Cash Out Tk 4,750.00 from 0163XXXX901 successful. Fee Tk 0.00. Balance Tk 144,990.28. TrxID DLM18JLSFF at …"
 *   bKash   "You have received Tk 500.00 from Shop Name_01575489688 01575489688. Fee Tk 0.00. Balance Tk … TrxID …"
 *   bKash   "Bill successfully paid. Biller: DPDCprepaid MMYYYY/Contact: 017… A/C: 30114981 Amount: Tk 1,985.00 Fee: Tk 0.00 TrxID: …"
 *   NAGAD   "Cash In Successful. Amount: Tk 200.00 Customer: 016****2495 TxnID: 76IXMUH0 Comm: Tk 0.78 Balance: Tk 139389.17 …"
 *   NAGAD   "Cash Out Received. Amount: Tk 500.00 Customer: 017****2327 TxnID: … Comm: Tk 2.05 Balance: Tk …"
 *   NAGAD   "B2B Received. Amount: Tk 5000.00 Sender: 014****6120 TrxID: 76IV1EV9 Bal: Tk 117773.85 …"
 *   Rocket  "B2C: Cash-In to A/C: ***595 Tk2,000.00 Comm:Tk8.40;, Your A/C Balance: Tk27,070.02 TxnId: 7211421656 Date:…"
 *   Rocket  "B2C: Cash-Out from A/C: ***634 Tk1,250.00 Comm:Tk5.25; A/C Balance: Tk18,308.44.TxnId: 6791142798 …"
 *   GP      "210: Recharge of 34.00 BDT to 8801354435150 is successful. Your new balance is 2,761.46 BDT. Transaction ID BD221226210637096887."
 *   Robi/AT "Recharge 140 Tk to 1622431722 is successful. Transaction number is R261222.2013.340238.Your new balance is 2685.59 TAKA. …"
 *   Robi/AT "ট্রানজ্যাকশন নম্বর R261222.2113.340147 1861092048 নম্বরে 198 টাকা রিচার্জ সফল হয়েছে৷ আপনার নতুন ব্যালেন্স হল 2891.05 টাকা।"
 *   BL      "Recharge Request of TK 30 for mobile no 1923408213, transaction ID R261222.2058.210008 is successful. your account balance is TK 3430.20."
 *   stock   "Transfer of product(s) eTopUP:205 has been done by 1908448925, … Your new balance of product(s) eTopUP:3766.20. …"
 *
 * Parsing is by keywords, not fixed positions, so small wording changes
 * don't break it. The amount may stand before or after its currency
 * ("Tk 500", "500 Tk", "34.00 BDT", "198 টাকা"); numbers may be written
 * without the leading 0 (1622431722) or with 88 (8801354435150). Wallets now
 * hide part of the number ("016****2495", "0173XXXX903"): that comes back as
 * number_hint, and numberFits() tells whether a number can be it.
 *
 * Null when neither an amount nor a balance is in it.
 *
 * @return array{direction: string, amount: ?float, number: ?string, number_hint: ?string, trx_id: ?string, balance: ?float, commission: ?float, fee: ?float}|null
 */
class WalletSmsParser
{
    /** Currency words, before or after the number ("EasyLoad:"/"eTopUP:" are recharge stock). */
    protected const CUR = '(?:Tk|BDT|TAKA|Taka|টাকা|৳|EasyLoad\s*:|eTopUP\s*:)';

    /** A money number: 2,000.00 · 1,93,313.24 · .93 — never part of a longer one. */
    protected const NUM = '([0-9][0-9,]*+(?:\.[0-9]++)?+|\.[0-9]++)(?![0-9])';

    /** Words right before a number that make it not the main amount. */
    protected const NOT_AMOUNT = '/(?:balance|\bbal|\bfee|\bcharge|\bcomm(?:ission)?|bonus|payable|ব্যালেন্স)\s*(?:is|of|হল)?\s*[:\-]?\s*$/i';

    public function parse(string $body): ?array
    {
        $text = preg_replace('/\s+/u', ' ', trim($body));
        if ($text === '') {
            return null;
        }

        $amount = $this->amount($text);
        $balance = $this->balance($text);
        if ($amount === null && $balance === null) {
            return null;
        }

        $trx = $this->trxId($text);
        // The TrxID's digits must not be read as a phone number.
        $rest = $trx ? str_ireplace($trx, ' ', $text) : $text;
        [$number, $hint] = $this->number($rest);
        // A bill: the customer is the biller account (meter no.), not "MMYYYY/Contact: 017…" (our own number).
        if (preg_match('/\bBiller\b.*?\bA\/C\s*(?:no\.?)?\s*:?\s*(\d{4,20})/iu', $text, $bill)) {
            [$number, $hint] = [$bill[1], null];
        }

        // Money in = someone cashed out *to us* ("Cash Out … from …", "Cash Out Received")
        // or sent to our personal number ("You have received Tk …", "Money Received").
        $incoming = ((bool) preg_match('/cash[\s-]*out/i', $text) && (bool) preg_match('/\bfrom\b|received/i', $text))
            || (bool) preg_match('/\byou have received\b|\bmoney received\b|\breceived\s+(?:tk|bdt|৳)/iu', $text);

        return [
            'direction' => $incoming ? '+' : '-',
            'amount' => $amount,
            'number' => $number,
            'number_hint' => $hint,
            'trx_id' => $trx !== null ? strtoupper($trx) : null,
            'balance' => $balance,
            // Nagad "Comm: Tk 2", Rocket "Comm:Tk8.40", BL "commission of 2 TK"; bKash adds it to the balance silently.
            'commission' => $this->money($text, '/\bComm(?:ission)?\s*(?:of\s*)?:?\s*' . self::CUR . '?(?:\.(?=\s))?\s*' . self::NUM . '/iu'),
            // What the wallet took from us ("Fee Tk 18.50", "Charge: Tk 5").
            'fee' => $this->money($text, '/\b(?:Fee|Charge)\s*:?\s*' . self::CUR . '?(?:\.(?=\s))?\s*' . self::NUM . '/iu'),
        ];
    }

    /**
     * Can this number be the SMS's customer? True / false when the SMS names
     * one (in full, or hidden like "016****2495"), null when it names none.
     */
    public static function numberFits(array $parsed, ?string $number): ?bool
    {
        $digits = preg_replace('/\D+/', '', (string) $number);
        if (strlen($digits) >= 10) {
            $digits = '0' . substr($digits, -10);
        }

        if (! empty($parsed['number'])) {
            return $digits !== '' && substr($digits, -10) === substr($parsed['number'], -10);
        }
        if (! empty($parsed['number_hint']) && preg_match('/^(\d+)\D+(\d+)$/', $parsed['number_hint'], $m)) {
            return strlen($digits) === 11 && str_starts_with($digits, $m[1]) && str_ends_with($digits, $m[2]);
        }

        return null;
    }

    /**
     * The main amount: "Amount: Tk X" when written, else the first money
     * figure in the text that isn't a balance, fee or commission.
     */
    protected function amount(string $text): ?float
    {
        if (preg_match('/(?:Txn\s*)?Amount\s*:?\s*' . self::CUR . '(?:\.(?=\s))?\s*' . self::NUM . '/iu', $text, $m)) {
            return $this->toFloat($m[1]);
        }

        $found = [];
        // "Tk 500" / "Tk500" / "TK 30" / "EasyLoad:1027.0"
        preg_match_all('/' . self::CUR . '(?:\.(?=\s))?\s*' . self::NUM . '/iu', $text, $before, PREG_OFFSET_CAPTURE);
        foreach ($before[0] as $i => $whole) {
            $found[] = [$whole[1], $before[1][$i][0]];
        }
        // "500 Tk" / "34.00 BDT" / "198 টাকা" — not a hidden number's tail ("***595 Tk2,000")
        preg_match_all('/(?<![\w*.,])' . self::NUM . '\s*' . self::CUR . '(?![0-9])/iu', $text, $after, PREG_OFFSET_CAPTURE);
        foreach ($after[1] as $hit) {
            $found[] = [$hit[1], $hit[0]];
        }

        usort($found, fn ($a, $b) => $a[0] <=> $b[0]);
        foreach ($found as [$offset, $value]) {
            if (! preg_match(self::NOT_AMOUNT, substr($text, max(0, $offset - 40), min(40, $offset)))) {
                return $this->toFloat($value);
            }
        }

        return null;
    }

    /**
     * "Balance Tk 1,234.00" · "Bal: Tk 117773.85" · "Your new balance is 2685.59 TAKA" ·
     * "account balance is TK 3430.20" · "balance of product(s) eTopUP:3766.20" ·
     * "নতুন ব্যালেন্স হল 2891.05 টাকা". A garbled one ("2,865.460-20.56") is not read.
     */
    protected function balance(string $text): ?float
    {
        $pattern = '/(?:Balance|\bBal|ব্যালেন্স)\s*(?:of\s*product\s*\(s\))?\s*(?:is|হল)?\s*[:\-]?\s*'
            . self::CUR . '?(?:\.(?=\s))?\s*' . self::NUM . '(?!-)/iu';

        return $this->money($text, $pattern);
    }

    /**
     * TrxID / TxnID / "Transaction ID is CT…" / "Transaction number is R261222.2013.340238" /
     * "ট্রানজ্যাকশন নম্বর R…" / "লেনদেন আইডি হল CT…". Operator IDs have dots between
     * digit groups (Robi's end in hex: R261222.2031.37005e).
     */
    protected function trxId(string $text): ?string
    {
        $label = '(?:Trx\s*ID|Txn\s*ID|Transaction\s*(?:ID|number|no\.?)|Transfer\s*ID|Ref\s*no|ট্রানজ্যাকশন\s*নম্বর|লেনদেন\s*আইডি)';
        if (preg_match('/' . $label . '\s*(?:is|হল)?\s*[:#]?\s*([A-Z0-9]{6,30}(?:\.[0-9][0-9a-f]*)*)/iu', $text, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * [full number with leading 0, hidden one like "016****2495"].
     *
     * @return array{0: ?string, 1: ?string}
     */
    protected function number(string $text): array
    {
        // 01711000000 · 8801711000000 · +8801711000000 · Rocket's 12-digit 017110000005
        if (preg_match('/(?<!\d)(?:\+?88)?(01[3-9]\d{8})/', $text, $m)) {
            return [$m[1], null];
        }
        // Written without the 0: "to 1622431722", "mobile no 1923408213"
        if (preg_match('/(?<![\w*.])(1[3-9]\d{8})(?!\d)/', $text, $m)) {
            return ['0' . $m[1], null];
        }
        // Hidden: "016****2495", "0160***7741", "0173XXXX903" — 11 characters in all
        if (preg_match_all('/(?<![\w*])(01\d{1,4})([*Xx]{2,6})(\d{2,5})(?!\d)/', $text, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                if (strlen($m[1] . $m[2] . $m[3]) === 11) {
                    return [null, $m[1] . str_repeat('*', strlen($m[2])) . $m[3]];
                }
            }
        }

        return [null, null];
    }

    protected function money(string $text, string $pattern): ?float
    {
        return preg_match($pattern, $text, $m) ? $this->toFloat($m[1]) : null;
    }

    protected function toFloat(string $value): float
    {
        return (float) str_replace(',', '', $value);
    }
}
