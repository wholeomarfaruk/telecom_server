<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Money sent from one of our SIMs to another was caught as a customer's cash
 * out (before SmsTransactions knew our own numbers). Those still open are
 * closed: nobody is paid for them. The receiving account takes the newest
 * one's SMS balance, unless a newer balance came in since.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tail = fn ($n) => strlen($d = preg_replace('/\D+/', '', (string) $n)) >= 10 ? substr($d, -10) : null;

        // Our numbers, per wallet.
        $ours = [];
        foreach (DB::table('agent_sim_service as a')->leftJoin('agent_sims as s', 's.id', '=', 'a.agent_sim_id')
            ->get(['a.id', 'a.service_id', 'a.account_number', 's.msisdn']) as $a) {
            foreach ([$a->account_number, $a->msisdn] as $n) {
                if ($t = $tail($n)) {
                    $ours[$a->service_id][$t] = $a->id;
                }
            }
        }

        $now = now();
        $newest = [];
        $rows = DB::table('transactions')->where('kind', 'cash_out_received')->where('status', 'unsettled')
            ->whereNotNull('customer_number')->orderBy('id')->get();
        foreach ($rows as $tx) {
            $from = $ours[$tx->service_id][$tail($tx->customer_number)] ?? null;
            if (! $from || $from === $tx->agent_sim_service_id) {
                continue;
            }

            DB::table('transactions')->where('id', $tx->id)->update([
                'status' => 'cancelled', 'status_reason' => 'From our own SIM — not a cash out', 'updated_at' => $now,
            ]);
            DB::table('transaction_events')->insert([
                'transaction_id' => $tx->id, 'from_status' => 'unsettled', 'to_status' => 'cancelled',
                'note' => 'From our own SIM — not a cash out', 'created_at' => $now,
            ]);
            if ($tx->phone_sms_id) {
                DB::table('phone_sms')->where('id', $tx->phone_sms_id)->update(['outcome' => 'own_transfer', 'flag' => null, 'flag_reason' => null]);
            }
            if ($tx->agent_sim_service_id && $tx->balance_after !== null) {
                $newest[$tx->agent_sim_service_id] = $tx;
            }
        }

        foreach ($newest as $accountId => $tx) {
            DB::table('agent_sim_service')->where('id', $accountId)
                ->where(fn ($q) => $q->whereNull('balance_updated_at')->orWhere('balance_updated_at', '<=', $tx->created_at))
                ->update(['balance' => $tx->balance_after, 'balance_updated_at' => $now, 'balance_source' => 'sms']);
        }
    }

    public function down(): void
    {
        // Data fix: nothing to undo.
    }
};
