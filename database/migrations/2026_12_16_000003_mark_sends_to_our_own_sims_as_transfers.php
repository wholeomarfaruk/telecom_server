<?php

use App\Models\AgentSimService;
use App\Models\Transaction;
use App\Models\TransactionEvent;
use Illuminate\Database\Migrations\Migration;

/**
 * Money sent to one of our own SIMs was taken as a sale (Paid / Due), so the
 * cash drawer counted cash nobody paid. Those become "own transfer": no
 * charge, no customer. Saved through the model, so the drawer and the khata
 * follow (the drawer gets a "Back" line for the sale it had counted).
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = Transaction::where('kind', Transaction::KIND_REQUEST)
            ->whereIn('payment_status', [Transaction::PAY_PAID, Transaction::PAY_DUE, Transaction::PAY_REFUNDED])
            ->whereNotNull('customer_number')->orderBy('id')->get();

        foreach ($rows as $tx) {
            $own = AgentSimService::ownByNumber($tx->service_id, $tx->customer_number);
            if (! $own) {
                continue;
            }
            $tx->update(['payment_status' => Transaction::PAY_TRANSFER, 'charged' => null, 'profile_id' => null]);
            TransactionEvent::create([
                'transaction_id' => $tx->id, 'from_status' => $tx->status, 'to_status' => $tx->status,
                'note' => 'To our own SIM: own transfer — not a sale', 'created_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Data fix: nothing to undo.
    }
};
