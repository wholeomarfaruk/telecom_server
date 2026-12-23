<?php

namespace Tests\Feature;

use App\Livewire\Admin\Services\WalletDetail;
use App\Models\Transaction;
use App\Services\Transactions\TransactionService;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\LibrarySeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WalletDetailPageTest extends TestCase
{
    use Concerns\NagadPhone;
    use RefreshDatabase;

    public function test_every_tab_renders(): void
    {
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ServiceSeeder::class, ProductSeeder::class, LibrarySeeder::class, \Database\Seeders\ProfileTypeSeeder::class]);
        [$phone, $account, $action, $admin] = $this->nagadSetup();
        $account->update(['account_kind' => 'agent']);
        $this->actingAs($admin);
        $wallet = $account->service;
        foreach ([['+', Transaction::SUCCESSFUL, null], ['-', Transaction::FAILED, 'Insufficient balance'], ['-', Transaction::SUCCESSFUL, null]] as $i => [$dir, $st, $resp]) {
            Transaction::forceCreate(['reference' => 'T' . $i, 'kind' => $dir === '+' ? Transaction::KIND_CASH_OUT : Transaction::KIND_REQUEST, 'direction' => $dir, 'status' => $st,
                'service_id' => $wallet->id, 'agent_sim_service_id' => $account->id, 'product_id' => $action->product_id, 'service_action_id' => $action->id,
                'customer_number' => '01711000002', 'amount' => 100 + $i, 'fee' => 1, 'commission' => 0.5, 'balance_after' => 4900, 'trx_id' => 'ABC' . $i, 'response' => $resp]);
        }
        \App\Models\BalanceCheck::forceCreate(['agent_sim_service_id' => $account->id, 'status' => 'gap', 'our_balance' => 5000, 'real_balance' => 4800, 'gap' => -200, 'covered' => 50]);
        $this->get(route('admin.wallets.show', $wallet))->assertOk()->assertSee('Nagad')->assertSee('Agent');
        $this->get(route('admin.wallets.index'))->assertOk()->assertSee(route('admin.wallets.show', $wallet), false);
        foreach (array_keys(WalletDetail::TABS) as $tab) {
            Livewire::test(WalletDetail::class, ['wallet' => $wallet])->call('show', $tab)->assertOk()->tap(fn ($t) => $tab === 'errors' ? $t->assertSee('Insufficient balance') : ($tab === 'ledger' ? $t->assertSee('ABC1') : null))->assertSet('tab', $tab);
        }
        Livewire::test(WalletDetail::class, ['wallet' => $wallet])->call('ledgerOf', $account->id)->assertSet('tab', 'ledger')->set('ledgerDays', 'all')->set('ledgerDir', '+')->assertOk();
    }
}
