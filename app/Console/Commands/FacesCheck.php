<?php

namespace App\Console\Commands;

use App\Models\CustomerAccount;
use App\Models\CustomerFace;
use App\Models\Profile;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Services\Customers\CustomerBook;
use App\Services\Transactions\TransactionService;
use Illuminate\Console\Command;

/**
 * Why a known face shows no number chips on the customer panel: the customer's
 * faces, requests and saved numbers, and what each panel service would offer.
 * Read only. No PIN or photo is shown.
 */
class FacesCheck extends Command
{
    protected $signature = 'faces:check {name? : Part of the customer name (default: everyone with a face)}';

    protected $description = 'Show what the customer panel number chips are built from, per customer with a face';

    public function handle(): int
    {
        $profiles = Profile::query()
            ->when($this->argument('name'), fn ($q, $n) => $q->where('display_name', 'like', "%{$n}%"))
            ->when(! $this->argument('name'), fn ($q) => $q->whereIn('id', CustomerFace::query()->select('profile_id')))
            ->get(['id', 'display_name', 'phone']);

        if ($profiles->isEmpty()) {
            $this->warn('No customer found.');

            return self::SUCCESS;
        }

        $tiles = ServiceAction::tiles('customer');

        foreach ($profiles as $p) {
            $this->newLine();
            $this->info("#{$p->id} {$p->display_name} ({$p->phone})");

            $faces = CustomerFace::where('profile_id', $p->id)->get(['id', 'status', 'source', 'matches', 'last_matched_at']);
            $this->line('Faces: ' . ($faces->isEmpty() ? 'none' : $faces->map(fn ($f) => "#{$f->id} {$f->status}/{$f->source} matched {$f->matches}x")->implode(', ')));

            $txs = Transaction::with('product:id,name')->where('profile_id', $p->id)->latest('id')->limit(8)
                ->get(['id', 'reference', 'product_id', 'service_action_id', 'customer_number', 'status', 'face_score']);
            $this->line('Requests:');
            $this->table(['id', 'ref', 'product', 'action', 'number', 'status', 'face'], $txs->map(fn ($t) => [
                $t->id, $t->reference, "{$t->product_id} " . $t->product?->name, $t->service_action_id, $t->customer_number, $t->status, $t->face_score,
            ])->all());

            $accs = CustomerAccount::where('profile_id', $p->id)->get(['id', 'kind', 'number', 'service_id', 'relation']);
            $this->line('Saved numbers:');
            $this->table(['id', 'kind', 'number', 'wallet', 'whose'], $accs->map(fn ($a) => [$a->id, $a->kind, $a->number, $a->service_id, $a->relation])->all());

            $this->line('Chips each panel service would show:');
            $this->table(['action', 'product', 'len', 'kinds', 'chips'], $tiles->map(function ($tile) use ($p) {
                $product = $tile->product;
                if (! $product) {
                    return [$tile->id, '(no product)', '', '', ''];
                }
                $used = Transaction::where('profile_id', $p->id)->where('product_id', $product->id)->whereNotNull('customer_number')
                    ->whereNotIn('status', [Transaction::FAILED, Transaction::CANCELLED])->latest('id')->limit(40)->pluck('customer_number');
                $saved = CustomerAccount::where('profile_id', $p->id)->whereIn('kind', CustomerBook::kindsFor($product))->pluck('number');
                $chips = $used->concat($saved)->map(fn ($n) => TransactionService::numberFor($product, (string) $n))->filter()->unique();

                return [$tile->id, "{$product->id} {$product->name} ({$product->category})", (string) $product->number_length,
                    implode('/', CustomerBook::kindsFor($product)), $chips->implode(', ') ?: '— (used ' . $used->count() . ', saved ' . $saved->count() . ')'];
            })->all());
        }

        return self::SUCCESS;
    }
}
