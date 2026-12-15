<?php

use App\Models\PhoneSms;
use App\Services\Transactions\SmsTransactions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Money from our own SIMs is money in after all: a settled row with no cash
 * given (not a cash out to pay, not nothing). The rows the last fix cancelled
 * become that, and SMS caught as "From our own SIM" without a row get one.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        foreach (DB::table('transactions')->where('kind', 'cash_out_received')->where('status', 'cancelled')
            ->where('status_reason', 'From our own SIM — not a cash out')->get() as $tx) {
            DB::table('transactions')->where('id', $tx->id)->update([
                'status' => 'settled', 'status_reason' => 'From our own SIM — no cash given',
                'settled_at' => $tx->created_at, 'charged' => null, 'updated_at' => $now,
            ]);
            DB::table('transaction_events')->insert([
                'transaction_id' => $tx->id, 'from_status' => 'cancelled', 'to_status' => 'settled',
                'note' => 'From our own SIM — money in, no cash given', 'created_at' => $now,
            ]);
        }

        $sms = app(SmsTransactions::class);
        foreach (PhoneSms::where('outcome', 'own_transfer')->orderBy('id')->get() as $row) {
            $sms->backfillOwnTransfer($row);
        }
    }

    public function down(): void
    {
        // Data fix: nothing to undo.
    }
};
