<?php

namespace Tests\Feature;

use App\Livewire\Admin\Shops\Commissions;
use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\CommissionAssignment;
use App\Models\CommissionEntry;
use App\Models\CommissionRule;
use App\Models\Device;
use App\Models\FundEntry;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceAction;
use App\Models\Shop;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Agents\IncomingSms;
use App\Services\Agents\PhoneConnections;
use App\Services\Shops\CommissionBook;
use App\Services\Shops\Shops;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionService;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Commission the admin gives the shops: saved rules, who gets them, targets, paying. */
class ShopCommissionTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $staff;   // works in Banani only
    protected Shop $main;
    protected Shop $banani;
    protected AgentDevice $phone;
    protected AgentSimService $bkash;
    protected ServiceAction $cashIn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ServiceSeeder::class, ProductSeeder::class, \Database\Seeders\ProfileTypeSeeder::class]);

        $this->main = Shop::where('is_default', true)->sole();
        $this->banani = Shop::create(['code' => 'BAN', 'name' => 'Banani']);

        $this->owner = User::factory()->create();
        $this->owner->assignRole('superadmin');
        $this->owner->panels()->attach(1);
        $this->staff = User::factory()->create();
        $this->staff->assignRole('employee');
        $this->staff->panels()->attach(1);
        $this->staff->shops()->attach($this->banani->id, ['role' => 'staff']);
        foreach ([$this->owner, $this->staff] as $u) {
            app(ActionPin::class)->set($u, '1234');
        }

        // One phone for every shop.
        $device = Device::create(['fingerprint' => (string) Str::uuid(), 'source' => 'app', 'device_type' => 'smartphone', 'platform' => 'Android']);
        $this->phone = AgentDevice::create(['device_id' => $device->id, 'nickname' => 'Counter', 'status' => AgentDevice::APPROVED]);
        $sim = AgentSim::create(['agent_device_id' => $this->phone->id, 'slot' => 1, 'msisdn' => '+8801711000001', 'reported_msisdn' => '+8801711000001',
            'present_in_device' => true, 'reported_at' => now(), 'match_status' => AgentSim::MATCHED, 'is_active' => true]);
        $wallet = Service::where('code', 'bkash')->sole();
        $this->bkash = AgentSimService::create(['agent_sim_id' => $sim->id, 'service_id' => $wallet->id, 'pin' => '12345', 'is_active' => true, 'balance' => 50000]);
        $this->cashIn = ServiceAction::create([
            'service_id' => $wallet->id, 'product_id' => Product::where('code', 'cash_in')->value('id'),
            'code' => 'cash_in', 'name' => 'Cash in', 'ussd_code' => '*247#',
            'steps' => [['action' => 'dial', 'value' => '*247#'], ['action' => 'reply', 'value' => '{{msisdn}}'], ['action' => 'reply', 'value' => '{{amount}}'], ['action' => 'reply', 'value' => '{{PIN}}', 'final' => true]],
            'rules' => [], 'requires_pin' => true,
        ]);
        $ids = [$this->phone->id];
        $this->app->instance(PhoneConnections::class, new class($ids) extends PhoneConnections {
            public function __construct(private array $ids) {}

            public function connectedIds(): ?array
            {
                return $this->ids;
            }
        });
    }

    protected function service(): TransactionService
    {
        return app(TransactionService::class);
    }

    protected function request(User $by, float $amount = 500, array $extra = []): Transaction
    {
        $this->actingAs($by);

        return $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => $amount] + $extra, $by);
    }

    protected function rule(array $data): CommissionRule
    {
        return CommissionRule::create($data + ['name' => 'Rule', 'basis' => 'per', 'value' => 2, 'unit' => 'taka', 'step' => 1000]);
    }

    protected function give(CommissionRule $rule, array $data = []): CommissionAssignment
    {
        return CommissionAssignment::create($data + ['commission_rule_id' => $rule->id, 'starts_at' => now()->subMinute()]);
    }

    protected function sell(User $by, float $amount): Transaction
    {
        $tx = $this->service()->markDoneByHand($this->request($by, $amount), $by, '1234', 'paid');
        $this->assertSame(Transaction::SUCCESSFUL, $tx->fresh()->status);

        return $tx->fresh();
    }

    protected function earned(?Shop $shop = null): float
    {
        $shop ??= $this->banani;
        $earned = round((float) CommissionEntry::where('shop_id', $shop->id)->whereIn('type', CommissionEntry::EARNED)->sum('amount'), 2);
        // All of it is in the shop's fund, nothing waits.
        $this->assertSame($earned, round((float) FundEntry::where('shop_id', $shop->id)->where('type', 'commission')->sum('amount'), 2));
        $this->assertSame(0.0, app(CommissionBook::class)->balance($shop));

        return $earned;
    }

    public function test_rules_work_out_the_commission(): void
    {
        $this->assertSame(3.0, $this->rule([])->commissionFor(1500));
        $this->assertSame(2.0, $this->rule(['full_steps' => true])->commissionFor(1999));
        $this->assertSame(0.0, $this->rule(['full_steps' => true])->commissionFor(999));
        $this->assertSame(18.5, $this->rule(['basis' => 'each', 'unit' => 'percent', 'value' => 1.85])->commissionFor(1000));
        $this->assertSame(5.0, $this->rule(['basis' => 'each', 'value' => 5])->commissionFor(20));
        $this->assertSame(10.0, $this->rule(['max_each' => 10])->commissionFor(25000));
        $r = $this->rule(['conditions' => ['min' => 1000, 'operators' => ['gp']]]);
        $this->assertTrue($r->takes(1000, 'gp'));
        $this->assertFalse($r->takes(999, 'gp'));
        $this->assertFalse($r->takes(1000, 'robi'));
        $this->assertSame('৳2 per ৳1,000 · ৳1,000 or more · Grameenphone', $r->describe());
    }

    public function test_a_shop_earns_when_it_is_done_and_not_when_it_fails(): void
    {
        $this->give($this->rule([]));
        $this->give($this->rule(['basis' => 'each', 'value' => 5, 'conditions' => ['min' => 1000]]));

        $tx = $this->service()->send($this->request($this->staff, 1000), $this->staff, '1234', 'due');
        $this->assertSame(0.0, $this->earned(), 'not done yet');
        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'successful', 'response' => 'ok']);
        $this->assertSame(7.0, $this->earned(), '৳2 per 1,000 + ৳5 bonus');
        $this->assertSame(0.0, $this->earned($this->main));

        // The rate changes, then the due is paid: what was earned stays.
        CommissionRule::query()->update(['value' => 50]);
        $this->service()->markPaid($tx->fresh(), $this->staff, '1234');
        $this->assertSame(7.0, $this->earned());

        $tx->fresh()->update(['status' => Transaction::FAILED]);
        $this->assertSame(0.0, $this->earned(), 'failed after all: exactly what was given goes back');
    }

    public function test_only_the_chosen_service_wallet_shop_and_time(): void
    {
        $product = $this->cashIn->product_id;
        $wallet = $this->cashIn->service_id;
        $this->give($this->rule(['value' => 1]), ['product_ids' => [$product], 'service_ids' => [$wallet], 'shop_ids' => [$this->banani->id]]);
        $this->give($this->rule(['value' => 10]), ['product_ids' => [$product + 1]]);
        $this->give($this->rule(['value' => 100]), ['service_ids' => [$wallet + 1]]);
        $this->give($this->rule(['value' => 1000]), ['shop_ids' => [$this->main->id]]);
        $this->give($this->rule(['value' => 10000]), ['ends_at' => now()->subSecond()]);
        $this->give($this->rule(['value' => 100000]), ['starts_at' => now()->addDay()]);
        $this->sell($this->staff, 1000);
        $this->assertSame(1.0, $this->earned());
    }

    public function test_a_shops_own_rate_can_replace_the_all_shops_one(): void
    {
        $this->give($this->rule(['value' => 2]));
        $this->give($this->rule(['value' => 3]), ['shop_ids' => [$this->banani->id], 'instead' => true]);
        $this->sell($this->staff, 1000);
        $this->actingAs($this->owner);
        Shops::choose($this->main->id);
        $this->sell($this->owner, 1000);
        $this->assertSame(3.0, $this->earned());
        $this->assertSame(2.0, $this->earned($this->main));
    }

    public function test_a_target_gives_a_bonus_each_time_it_is_reached_per_shop_and_month(): void
    {
        \App\Models\Setting::set('timezone', 'Asia/Dhaka', 'localization');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-26 10:00:00', 'UTC'));
        $this->give($this->rule(['basis' => 'total', 'value' => 100, 'step' => 10000, 'period' => 'month']));
        $this->sell($this->staff, 9000);
        $this->assertSame(0.0, $this->earned());
        $last = $this->sell($this->staff, 12000);
        $this->assertSame(200.0, $this->earned(), '21,000 = two');
        $last->update(['status' => Transaction::FAILED]);
        $this->assertSame(0.0, $this->earned(), 'back below the target');
        $this->sell($this->staff, 1000);
        $this->assertSame(100.0, $this->earned());

        $this->travelTo(\Carbon\Carbon::parse('2026-12-31 18:30:00', 'UTC'));   // 1 January in Bangladesh
        $this->sell($this->staff, 9500);
        $this->assertSame(100.0, $this->earned(), 'a new month starts from zero');
        $this->assertSame('2027-01', CommissionEntry::where('type', 'count')->latest('id')->value('period'));
    }

    public function test_a_settled_cash_out_earns_for_the_shop_that_settled_it_and_an_own_transfer_nothing(): void
    {
        $this->give($this->rule([]));
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash Out Tk 1,000.00 from 01911000222 successful. Balance Tk 51,004.10. TrxID CO' . Str::random(6) . ' at …']);
        $out = Transaction::cashOuts()->sole();
        $this->assertSame(0, CommissionEntry::count());
        $this->actingAs($this->staff);
        $this->service()->settle($out, $this->staff, '1234', null, 985, '222');
        $this->assertSame(2.0, $this->earned());

        $tx = $this->request($this->staff, 5000);
        $tx->update(['payment_status' => Transaction::PAY_TRANSFER, 'status' => Transaction::SUCCESSFUL]);
        $this->assertSame(2.0, $this->earned());
    }

    public function test_the_admin_saves_a_rule_gives_it_and_stops_it(): void
    {
        $this->actingAs($this->owner);
        $page = Livewire::test(Commissions::class)
            ->call('openRule')->call('example', 'per')->assertSee('৳5.00')->call('saveRule')->assertHasNoErrors();
        $rule = CommissionRule::sole();
        $page->call('openGive', $rule->id)->set('shopsMode', 'some')->call('saveGive')->assertHasErrors('shopIds')
            ->set('shopIds', [(string) $this->banani->id])->set('productsMode', 'some')->set('productIds', [(string) $this->cashIn->product_id])
            ->call('saveGive')->assertHasNoErrors()->assertSet('tab', 'given')->assertSee('Banani')->assertSee('Cash in')->assertSee('All wallets')
            ->call('deleteRule', $rule->id);
        $this->assertNotNull(CommissionRule::find($rule->id), 'in use: not deleted');

        $this->sell($this->staff, 5000);
        $this->assertSame(10.0, $this->earned());

        $this->actingAs($this->owner);
        Livewire::test(Commissions::class)->call('showHistory', $this->banani->id)->assertSee('৳10.00')->assertDontSee('Added to fund');
        $page = Livewire::test(Commissions::class)->call('stop', CommissionAssignment::sole()->id)->call('openGive', null, CommissionAssignment::sole()->id)
            ->assertSet('shopIds', [(string) $this->banani->id])->set('giveModal', false)->call('deleteRule', $rule->id);
        $this->assertNull(CommissionRule::find($rule->id));
        $page->set('tab', 'given')->set('showEnded', true)->assertSee('Stopped');
        $this->get(route('admin.shops.index'))->assertOk()->assertSee('Commission this month');
        $this->travel(5)->seconds();
        $this->sell($this->staff, 5000);
        $this->assertSame(10.0, $this->earned(), 'stopped');
    }

    public function test_the_admins_own_shop_has_no_fund_so_it_is_paid_by_hand(): void
    {
        $this->main->update(['settings' => ['own_shop' => true]]);
        $this->give($this->rule([]));
        $this->actingAs($this->owner);
        Shops::choose($this->main->id);
        $this->sell($this->owner, 5000);
        $this->assertSame(0, FundEntry::where('type', 'commission')->count());
        Livewire::test(Commissions::class)
            ->call('openPay', $this->main->id)->assertSet('payAmount', '10.00')
            ->set('payPin', '9999')->call('pay')->assertHasErrors('payPin')
            ->set('payAmount', '11')->set('payPin', '1234')->call('pay')->assertHasErrors('payPin')
            ->set('payAmount', '6')->set('payPin', '1234')->call('pay')->assertHasNoErrors()
            ->call('showHistory', $this->main->id)->assertSee('Paid by hand');
        $this->assertSame(4.0, app(CommissionBook::class)->balance($this->main));
    }

    public function test_a_target_that_counted_sales_keeps_its_step(): void
    {
        $rule = $this->rule(['basis' => 'total', 'step' => 10000, 'period' => 'month']);
        $this->give($rule);
        $this->sell($this->staff, 5000);
        $this->actingAs($this->owner);
        Livewire::test(Commissions::class)
            ->call('openRule', $rule->id)->set('step', '1000')->call('saveRule')->assertHasErrors('step')
            ->set('step', '10000')->set('value', '7')->call('saveRule')->assertHasNoErrors();
        $this->assertSame(7.0, $rule->fresh()->value);
    }

    public function test_staff_see_only_their_shop_and_change_nothing(): void
    {
        $this->give($this->rule([]));
        $this->sell($this->staff, 1000);
        $this->get(route('admin.shops.commission'))->assertOk()->assertSee('Banani')->assertDontSee('Main shop');
        Livewire::test(Commissions::class)->assertSee('৳2.00')->assertDontSee('Saved rules')->set('tab', 'rules')->assertSet('tab', 'shops')
            ->set('tab', 'history')->set('shopFilter', (string) $this->main->id)->assertSee('No commission yet');
        Livewire::test(Commissions::class)->call('openPay', $this->banani->id)->assertForbidden();
        Livewire::test(Commissions::class)->call('saveGive')->assertForbidden();
        Livewire::test(Commissions::class)->call('saveRule')->assertForbidden();
    }
}
