<?php

namespace App\Services\Transactions;

/**
 * Reads a wallet / operator SMS. Formats seen in the field (old system):
 *
 *   bKash  "Cash In Tk 500.00 to 01711000000 successful. Fee Tk 0.00. Balance Tk 1,234.00. TrxID ABC123XYZ at 01/03/2024 10:00"
 *   bKash  "Cash Out Tk 500.00 from 01711000000 successful. Fee Tk 0.00. Balance Tk 1,734.00. TrxID ABC124XYZ at …"
 *   bKash  "Bill successfully paid. … A/C: 12345678 Amount: Tk 500.00 Fee: Tk 0.00 TrxID: ABC125XYZ at …"
 *   NAGAD  "Cash In Successful. Amount: Tk 500 Customer: 01711000000 TxnID: 7ABC1234 Comm: Tk 2 Balance: Tk 9,000 …"
 *   NAGAD  "Cash Out Received. Amount: Tk 500 Customer: 01711000000 TxnID: … Balance: Tk …"
 *   Rocket "B2C: Cash-In to 017110000005 successful. Amount Tk500 … TxnId:1234567890 Balance Tk…"
 *   Rocket "B2C: Cash-Out from 017110000005 … Tk500 … TxnId:… Balance …"
 *
 * Returns what it could find; parsing is by keywords, not fixed positions,
 * so small wording changes don't break it.
 *
 * @return array{direction: string, amount: ?float, number: ?string, trx_id: ?string, balance: ?float, commission: ?float, fee: ?float}|null
 */
class WalletSmsParser
{
    public function parse(string $body): ?array
    {
        $text = preg_replace('/\s+/u', ' ', trim($body));
        if ($text === '') {
            return null;
        }

        $amount = $this->money($text, '/(?:Amount\s*:?\s*)?(?:Tk|BDT|৳)\.?\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu');
        // The first "Amount: Tk X" wins over a fee that may come first.
        if (preg_match('/Amount\s*:?\s*(?:Tk|BDT|৳)\.?\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu', $text, $m)) {
            $amount = (float) str_replace(',', '', $m[1]);
        }

        if ($amount === null) {
            return null;
        }

        preg_match('/(?<!\d)(?:\+?88)?(01[3-9]\d{8})/', $text, $num);
        preg_match('/(?:TrxID|TxnID|Trx\s*ID|Txn\s*ID|Transaction\s*ID)\s*[:#]?\s*([A-Z0-9]{6,20})/i', $text, $trx);

        // Money in = someone cashed out *to us* ("Cash Out … from …", "Cash Out Received")
        // or sent to our personal number ("You have received Tk …", "Money Received").
        $incoming = ((bool) preg_match('/cash[\s-]*out/i', $text) && (bool) preg_match('/\bfrom\b|received/i', $text))
            || (bool) preg_match('/\byou have received\b|\bmoney received\b|\breceived\s+(?:tk|bdt|৳)/iu', $text);

        return [
            'direction' => $incoming ? '+' : '-',
            'amount' => $amount,
            'number' => $num[1] ?? null,
            'trx_id' => isset($trx[1]) ? strtoupper($trx[1]) : null,
            'balance' => $this->money($text, '/Balance\s*:?\s*(?:Tk|BDT|৳)?\.?\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu'),
            // Only some wallets write it (Nagad "Comm: Tk 2"); bKash adds it to the balance silently.
            'commission' => $this->money($text, '/\bComm(?:ission)?\s*:?\s*(?:Tk|BDT|৳)?\.?\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu'),
            // What the wallet took from us ("Fee Tk 18.50", "Charge: Tk 5").
            'fee' => $this->money($text, '/\b(?:Fee|Charge)\s*:?\s*(?:Tk|BDT|৳)?\.?\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu'),
        ];
    }

    protected function money(string $text, string $pattern): ?float
    {
        return preg_match($pattern, $text, $m) ? (float) str_replace(',', '', $m[1]) : null;
    }
}
