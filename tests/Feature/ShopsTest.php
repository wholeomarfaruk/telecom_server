<?php

namespace Tests\Feature;

use App\Livewire\Admin\Shops\CashDrawer;
use App\Livewire\Admin\Shops\ShopList;
use App\Livewire\Admin\Topbar\ShopSwitcher;
use App\Livewire\Admin\Transactions\History;
use App\Livewire\Admin\Transactions\Pos;
use App\Models\AgentDevice;
use App\Models\AgentMessage;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\CashClosing;
use App\Models\CashEntry;
use App\Models\Device;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceAction;
use App\Models\Shop;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Agents\IncomingSms;
use App\Services\Agents\PhoneConnections;
use App\Services\Customers\CustomerBook;
use App\Services\Shops\CashBook;
use App\Services\Shops\Shops;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionException;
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

/** Shops / branches: staff, requests per shop, shared phones, cash drawer. */
class ShopsTest extends TestCase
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

    protected function drawer(Shop $shop): float
    {
        return round((float) CashEntry::where('shop_id', $shop->id)->sum('amount'), 2);
    }

    protected function customer(string $name, string $phone): \App\Models\Profile
    {
        $type = \App\Models\ProfileType::where('slug', 'customer')->sole();

        return app(\App\Services\ProfileService::class)->create(['first_name' => $name, 'display_name' => $name, 'phone' => $phone, 'country_code' => '+880'], [$type->id => []]);
    }

    public function test_everything_so_far_belongs_to_the_main_shop(): void
    {
        $this->assertSame('MAIN', $this->main->code);
        $this->assertSame($this->main->id, Shops::defaultId());
        $this->assertSame(Shop::ROLES, ['manager' => 'Manager', 'staff' => 'Staff']);
        // Nobody signed in (customer panel / API): the main shop.
        auth()->logout();
        $tx = $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 500], null);
        $this->assertSame($this->main->id, $tx->shop_id);
    }

    public function test_a_request_belongs_to_the_shop_of_the_staff_and_runs_on_the_shared_phone(): void
    {
        $tx = $this->request($this->staff);
        $this->assertSame($this->banani->id, $tx->shop_id);

        // Phones are not per shop: Banani's request goes to the same phone.
        $tx = $this->service()->send($tx, $this->staff, '1234', 'paid');
        $this->assertNotNull($tx->job_msg_id);
        $this->assertSame($this->phone->id, AgentMessage::where('msg_id', $tx->job_msg_id)->sole()->agent_device_id);
    }

    public function test_staff_only_see_their_shop(): void
    {
        $this->actingAs($this->owner);
        Shops::choose($this->main->id);
        $mainTx = $this->request($this->owner);
        $this->assertSame($this->main->id, $mainTx->shop_id);
        $bananiTx = $this->request($this->staff, 600);

        Livewire::actingAs($this->staff)->test(Pos::class)
            ->assertSee($bananiTx->reference)->assertDontSee($mainTx->reference);
        Livewire::actingAs($this->staff)->test(History::class)
            ->assertSee($bananiTx->reference)->assertDontSee($mainTx->reference);

        // Opening the other shop's one by id is refused.
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::actingAs($this->staff)->test(History::class)->call('openDetail', $mainTx->id);
    }

    public function test_owner_picks_a_shop_or_looks_at_all_but_must_pick_one_to_add(): void
    {
        $this->actingAs($this->owner);
        $this->assertNull(Shops::id(), 'owner with many shops starts on all of them');

        try {
            $this->request($this->owner);
            $this->fail('a request needs a shop');
        } catch (TransactionException $e) {
            $this->assertStringContainsString('Pick a shop', $e->getMessage());
        }

        Livewire::actingAs($this->owner)->test(ShopSwitcher::class)->assertSee('All shops')->assertSee('Banani')
            ->call('choose', (string) $this->banani->id);
        $this->assertSame($this->banani->id, Shops::id());
        $this->assertSame($this->banani->id, $this->request($this->owner)->shop_id);

        // Staff can't choose a shop they don't work in.
        $this->actingAs($this->staff);
        Shops::choose($this->main->id);
        $this->assertSame($this->banani->id, Shops::id());
        Shops::choose(Shops::ALL);
        $this->assertSame($this->banani->id, Shops::id());
    }

    public function test_cash_drawer_follows_paid_and_failed_requests(): void
    {
        $tx = $this->service()->send($this->request($this->staff, 500), $this->staff, '1234', 'paid', 510);
        $this->assertSame(510.0, $this->drawer($this->banani), 'customer paid ৳510 at the counter');

        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'failed', 'response' => 'Insufficient balance']);
        $this->assertSame(Transaction::FAILED, $tx->fresh()->status);
        $this->assertSame(0.0, $this->drawer($this->banani), 'failed: the money went back to the customer');
        $this->assertSame(['sale', 'sale'], CashEntry::orderBy('id')->pluck('type')->all());
        $this->assertSame(0.0, $this->drawer($this->main));
    }

    public function test_a_due_comes_into_the_drawer_when_the_customer_pays_and_only_in_cash(): void
    {
        $karim = $this->customer('Karim', '01911223344');
        $due = $this->service()->send($this->request($this->staff, 300, ['profile_id' => $karim->id]), $this->staff, '1234', 'due', 300.0);
        $this->assertSame(0.0, $this->drawer($this->banani), 'a due brings no cash');

        app(CustomerBook::class)->takePayment($karim, 100, 'bkash', null, $this->staff, '1234');
        $this->assertSame(0.0, $this->drawer($this->banani), 'paid by bKash: not in the drawer');

        app(CustomerBook::class)->takePayment($karim, 250, 'cash', null, $this->staff, '1234');
        $this->assertSame(Transaction::PAY_PAID, $due->fresh()->payment_status);
        $this->assertSame(250.0, $this->drawer($this->banani), 'only the cash taken now (the bKash ৳100 was already credit)');
        $this->assertSame(-50.0, app(CustomerBook::class)->balance($karim), '৳50 advance');

        // A due paid at the counter (POS "due paid") is cash.
        $due2 = $this->service()->send($this->request($this->staff, 200, ['profile_id' => $karim->id]), $this->staff, '1234', 'due', 200.0);
        $due2->update(['payment_status' => Transaction::PAY_PAID]);
        $this->assertSame(450.0, $this->drawer($this->banani));
    }

    public function test_an_sms_cash_out_has_no_shop_until_a_shop_gives_the_cash(): void
    {
        auth()->logout();
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash Out Tk 1,000.00 from 01911000222 successful. Balance Tk 51,004.10. TrxID CO' . Str::random(6) . ' at …']);
        $tx = Transaction::cashOuts()->latest('id')->sole();
        $this->assertNull($tx->shop_id);

        // Both shops see it waiting.
        Livewire::actingAs($this->staff)->test(Pos::class)->set('tab', 'cashout')->assertSee($tx->reference);

        $this->actingAs($this->staff);
        $this->service()->settle($tx, $this->staff, '1234', null, 985, '222');
        $this->assertSame($this->banani->id, $tx->fresh()->shop_id);
        $this->assertSame(-985.0, $this->drawer($this->banani), 'Banani gave ৳985 cash');
    }

    public function test_counting_the_drawer_writes_the_difference_and_starts_again_from_the_count(): void
    {
        $book = app(CashBook::class);
        $book->add($this->banani, 'opening', 2000, null, $this->staff, '1234');
        $book->add($this->banani, 'expense', 150, 'Tea', $this->staff, '1234');
        $this->service()->send($this->request($this->staff, 500), $this->staff, '1234', 'paid', 505);
        $this->assertSame(2355.0, $this->drawer($this->banani));

        try {
            $book->close($this->banani, 2300, null, $this->staff, '1234');
            $this->fail('short needs a note');
        } catch (TransactionException $e) {
            $this->assertStringContainsString('short by ৳55.00', $e->getMessage());
        }
        $closing = $book->close($this->banani, 2300, 'Gave change wrong', $this->staff, '1234', [1000 => 2, 100 => 3]);
        $this->assertSame(['2355.00', '2300.00', '-55.00'], [$closing->expected, $closing->counted, $closing->difference]);
        $this->assertSame(2300.0, $this->drawer($this->banani), 'the drawer now equals what was counted');

        $since = $book->sinceLastClosing($this->banani);
        $this->assertSame([2300.0, 0.0, 0.0, 2300.0], [$since['opening'], $since['in'], $since['out'], $since['expected']]);

        $book->add($this->banani, 'adjust', -20, 'Torn note', $this->staff, '1234');
        $this->assertSame(2280.0, $book->sinceLastClosing($this->banani)['expected']);
        $this->assertSame(2280.0, $book->close($this->banani, 2280, null, $this->staff, '1234')->counted + 0.0);
        $this->assertSame(2, CashClosing::where('shop_id', $this->banani->id)->count());
    }

    public function test_cash_carried_to_another_shop_and_owner_only_entries(): void
    {
        $book = app(CashBook::class);
        $book->transfer($this->banani, $this->main, 1000, 'Rahim carried', $this->owner, '1234');
        $this->assertSame([-1000.0, 1000.0], [$this->drawer($this->banani), $this->drawer($this->main)]);

        // Staff: expense yes, owner took / transfer no.
        $page = Livewire::actingAs($this->staff)->test(CashDrawer::class)->assertSee('Banani')->assertDontSeeHtml('openEntry(&#039;owner_out&#039;)');
        $page->call('openEntry', 'owner_out')->assertSet('entryType', 'expense')
            ->set('entryType', 'owner_out')->set('entryAmount', '500')->set('entryPin', '1234')->call('saveEntry')->assertHasErrors('entryPin');
        $page->set('entryType', 'expense')->set('entryAmount', '80')->set('entryNote', 'Pen')->set('entryPin', '1234')->call('saveEntry')->assertHasNoErrors();
        $this->assertSame(-1080.0, $this->drawer($this->banani));
        $page->call('openTransfer')->assertForbidden();
    }

    public function test_cash_page_counts_by_notes(): void
    {
        app(CashBook::class)->add($this->banani, 'opening', 1700, null, $this->staff, '1234');
        Livewire::actingAs($this->staff)->test(CashDrawer::class)
            ->call('openCount')
            ->set('notes.1000', '1')->set('notes.500', '1')->set('notes.100', '2')
            ->assertSee('Matched')
            ->set('countPin', '1234')->call('saveCount')->assertHasNoErrors();
        $this->assertSame(['1000' => 1, '500' => 1, '100' => 2], CashClosing::sole()->summary['notes']);
    }

    public function test_cash_page_says_where_the_cash_came_from_and_what_to_do(): void
    {
        $page = Livewire::actingAs($this->staff)->test(CashDrawer::class)->assertSee('What is this page for?')->assertSeeHtml('{ help: false }')->assertSee('Not counted today')
            ->assertSee('Not in the drawer')->assertSee('Fund')->assertSee('Commission this month');
        $book = app(CashBook::class);
        $book->add($this->banani, 'opening', 1000, null, $this->staff, '1234');
        $book->add($this->banani, 'expense', 150, 'Tea', $this->staff, '1234');
        $this->service()->send($this->request($this->staff, 500), $this->staff, '1234', 'paid');
        $page->call('$refresh')->assertSee('৳1,350.00')->assertSee('+৳1,500.00')->assertSee('−৳150.00')->assertSee('Customer paid')
            ->call('showType', 'expense')->assertViewHas('rows', fn ($r) => $r->count() === 1)
            ->call('openCount')->set('countTotal', '1300')->assertSee('৳50.00 short')
            ->set('countNote', 'Lost')->set('countPin', '1234')->call('saveCount')->assertHasNoErrors()
            ->assertDontSee('Not counted today')->assertSee('৳1,300.00');
    }

    public function test_owner_sees_every_drawer_and_manages_shops_and_staff(): void
    {
        Livewire::actingAs($this->owner)->test(CashDrawer::class)->assertSee('Main shop')->assertSee('Banani')->assertSee('Cash in all shops')
            ->call('openShop', $this->banani->id)->assertRedirect(route('admin.cash.index'));
        $this->assertSame($this->banani->id, Shops::id());
        Livewire::test(CashDrawer::class)->assertSeeHtml('openEntry(&#039;owner_out&#039;)')->assertSee('Cash in drawer now');
        Shops::choose(Shops::ALL);

        $newbie = User::factory()->create(['name' => 'Newbie Staff']);
        $newbie->panels()->attach(1);
        Livewire::actingAs($this->owner)->test(ShopList::class)
            ->assertSee('Banani')
            ->call('openForm')->set('code', 'mirpur')->set('name', 'Mirpur 10')->call('save')->assertHasNoErrors()
            ->call('openForm')->set('code', 'MIRPUR')->set('name', 'Again')->call('save')->assertHasErrors('code');
        $mirpur = Shop::where('code', 'MIRPUR')->sole();

        Livewire::actingAs($this->owner)->test(ShopList::class)
            ->call('openStaff', $mirpur->id)->assertSee('Newbie Staff')
            ->set("staff.{$newbie->id}", 'manager')->call('saveStaff');
        $this->assertSame('manager', $newbie->shops()->sole()->pivot->role);

        // The main shop can't be closed.
        Livewire::actingAs($this->owner)->test(ShopList::class)
            ->call('openForm', $this->main->id)->set('isActive', false)->call('save')->assertHasErrors('isActive');

        // Staff don't manage shops, phones or wallets.
        Livewire::actingAs($this->staff)->test(ShopList::class)->assertForbidden();
        $this->assertFalse($this->staff->can('agent.manage'));
        $this->assertFalse($this->staff->can('service.manage'));
        $this->assertTrue($this->staff->can('transaction.manage'));
    }

    public function test_dashboard_shows_the_staff_their_shop_and_the_owner_every_shop(): void
    {
        $mine = $this->request($this->staff, 500);      // Banani
        $this->actingAs($this->owner);
        Shops::choose($this->main->id);
        $this->request($this->owner, 700);              // Main shop
        // A sale done today in Banani.
        $mine->forceFill(['status' => Transaction::SUCCESSFUL, 'completed_at' => now(), 'payment_status' => Transaction::PAY_PAID])->save();
        $this->request($this->staff, 300);

        // Staff: their shop only, no phone setup, no other shops.
        Shops::flush();
        Livewire::actingAs($this->staff)->test(\App\Livewire\Admin\Dashboard\Dashboard::class)
            ->assertOk()
            ->assertSee('Banani')
            ->assertSee('Needs attention')
            ->assertViewHas('queue', fn ($q) => $q['new'] === 1)
            ->assertViewHas('today', fn ($t) => $t['sold'] === 500.0 && $t['soldCount'] === 1)
            ->assertViewHas('week', fn ($w) => $w->count() === 7 && $w->last()['sold'] === 500.0 && $w->sum('count') === 1)
            ->assertViewHas('cash', fn ($c) => $c !== null)
            ->assertViewHas('pendingPhones', 0)
            ->assertViewHas('shops', fn ($s) => $s->isEmpty())
            ->assertDontSee('Shops today')
            ->assertDontSee(route('admin.agents.index'));

        // Owner on "All shops": both shops' work and the shop table.
        Shops::flush();
        $this->actingAs($this->owner);
        Shops::choose(Shops::ALL);
        Livewire::actingAs($this->owner)->test(\App\Livewire\Admin\Dashboard\Dashboard::class)
            ->assertOk()
            ->assertSee('All shops')
            ->assertSee('Shops today')
            ->assertViewHas('queue', fn ($q) => $q['new'] === 2)
            ->assertViewHas('cash', null)
            ->assertViewHas('shopToday', fn ($t) => $t[$this->banani->id]['sold'] === 500.0 && $t[$this->main->id]['sold'] === 0.0)
            ->assertSee(route('admin.agents.index'));
    }

    public function test_dashboard_without_permissions_shows_only_a_welcome(): void
    {
        $user = User::factory()->create();
        $user->panels()->attach(1);

        Livewire::actingAs($user)->test(\App\Livewire\Admin\Dashboard\Dashboard::class)
            ->assertOk()
            ->assertSee('Welcome!')
            ->assertDontSee('Needs attention')
            ->assertViewHas('today', null)
            ->assertViewHas('phones', null);
    }

    public function test_today_starts_at_midnight_bangladesh_time(): void
    {
        \App\Models\Setting::set('timezone', 'Asia/Dhaka', 'localization');
        // 17 Dec 2026, 09:00 in Dhaka = 03:00 UTC (stored times are UTC).
        $this->travelTo(\Carbon\Carbon::parse('2026-12-17 03:00', 'UTC'));
        $this->assertSame('2026-12-16 18:00:00', local_today()->format('Y-m-d H:i:s'));   // 12 AM Dhaka in UTC

        $early = $this->request($this->staff, 500);   // 12:30 AM Dhaka today (still "yesterday" in UTC)
        $early->forceFill(['status' => Transaction::SUCCESSFUL, 'payment_status' => Transaction::PAY_PAID,
            'completed_at' => \Carbon\Carbon::parse('2026-12-17 00:30', 'Asia/Dhaka')->utc()])->save();
        $late = $this->request($this->staff, 200);    // 11:30 PM Dhaka yesterday
        $late->forceFill(['status' => Transaction::SUCCESSFUL, 'payment_status' => Transaction::PAY_PAID,
            'completed_at' => \Carbon\Carbon::parse('2026-12-16 23:30', 'Asia/Dhaka')->utc()])->save();

        Shops::flush();
        Livewire::actingAs($this->staff)->test(\App\Livewire\Admin\Dashboard\Dashboard::class)
            ->assertViewHas('today', fn ($t) => $t['sold'] === 500.0)
            ->assertViewHas('week', fn ($w) => $w->last()['day']->toDateString() === '2026-12-17' && $w->last()['sold'] === 500.0
                && $w[5]['day']->toDateString() === '2026-12-16' && $w[5]['sold'] === 200.0);
        Livewire::actingAs($this->staff)->test(Pos::class)
            ->assertViewHas('stats', fn ($s) => $s['sold'] === 500.0);
    }

    // ── Fund ────────────────────────────────────────────────────────────

    protected function fund(Shop $shop): float
    {
        return app(\App\Services\Shops\FundBook::class)->balance($shop);
    }

    protected function expectNoFund(callable $do, string $why): void
    {
        try {
            $do();
            $this->fail($why);
        } catch (TransactionException $e) {
            $this->assertStringContainsString('Insufficient fund', $e->getMessage(), $why);
        }
    }

    public function test_a_shop_sends_only_from_its_fund_and_gets_it_back_when_it_fails(): void
    {
        config(['shops.fund_check' => true]);
        $book = app(\App\Services\Shops\FundBook::class);

        // Fund 0: the request comes in, but nobody can send it (owner too).
        $tx = $this->request($this->staff, 500);
        $this->expectNoFund(fn () => $this->service()->send($tx, $this->staff, '1234', 'paid'), 'staff: no fund');
        $this->actingAs($this->owner);
        $this->expectNoFund(fn () => $this->service()->send($tx, $this->owner, '1234', 'paid'), 'owner: no fund either');
        $this->expectNoFund(fn () => $this->service()->markDoneByHand($tx, $this->owner, '1234', 'paid'), 'done by hand: no fund either');
        $this->assertSame(Transaction::REQUESTED, $tx->fresh()->status);

        $book->add($this->banani, 1000, 'Opening fund', $this->owner, '1234');
        $this->assertSame(1000.0, $this->fund($this->banani));

        $tx = $this->service()->send($tx, $this->staff, '1234', 'paid');
        $this->assertSame(500.0, $this->fund($this->banani), 'sent: fund down, cash up');
        $this->assertSame(500.0, $this->drawer($this->banani));
        $this->expectNoFund(fn () => $this->service()->send($this->request($this->staff, 600), $this->staff, '1234', 'due'), '৳600 > ৳500 left');

        // Failed: back. Sent again: taken again, once.
        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'failed', 'response' => 'Network error']);
        $this->assertSame(1000.0, $this->fund($this->banani));
        $tx = $this->service()->retry($tx->fresh(), $this->staff, '1234');
        $this->assertSame(500.0, $this->fund($this->banani));
        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'successful', 'response' => 'Cash In Tk 500 successful']);
        $this->assertSame(500.0, $this->fund($this->banani), 'never taken twice');

        // Another shop's fund is not touched.
        $this->assertSame(0.0, $this->fund($this->main));
    }

    public function test_a_due_takes_the_fund_now_and_a_cash_out_gives_it_back(): void
    {
        config(['shops.fund_check' => true]);
        app(\App\Services\Shops\FundBook::class)->add($this->banani, 300, null, $this->owner, '1234');

        $this->service()->send($this->request($this->staff, 300), $this->staff, '1234', 'due', 300.0);
        $this->assertSame(0.0, $this->fund($this->banani), 'due: fund down now');
        $this->assertSame(0.0, $this->drawer($this->banani), 'cash comes when the customer pays');

        auth()->logout();
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash Out Tk 1,000.00 from 01911000222 successful. Balance Tk 51,004.10. TrxID CO' . Str::random(6) . ' at …']);
        $out = Transaction::cashOuts()->latest('id')->sole();
        $this->assertSame(0.0, $this->fund($this->banani), 'not settled yet: no shop');

        $this->actingAs($this->staff);
        $this->service()->settle($out, $this->staff, '1234', null, 985, '222');
        $this->assertSame(1000.0, $this->fund($this->banani), 'cash out: fund up, cash down');
        $this->assertSame(-985.0, $this->drawer($this->banani));
    }

    public function test_an_own_transfer_takes_no_shops_fund(): void
    {
        config(['shops.fund_check' => true]);
        $sim2 = AgentSim::create(['agent_device_id' => $this->phone->id, 'slot' => 2, 'msisdn' => '+8801811222333', 'reported_msisdn' => '+8801811222333',
            'present_in_device' => true, 'reported_at' => now(), 'match_status' => AgentSim::MATCHED, 'is_active' => true]);
        AgentSimService::create(['agent_sim_id' => $sim2->id, 'service_id' => $this->bkash->service_id, 'pin' => '12345', 'is_active' => true, 'balance' => 100]);

        $tx = $this->service()->send($this->request($this->staff, 500), $this->staff, '1234', 'paid');
        $this->assertSame(Transaction::PAY_TRANSFER, $tx->payment_status);
        $this->assertSame(0.0, $this->fund($this->banani));
        $this->assertSame(0, \App\Models\FundEntry::count());
    }

    public function test_the_admins_own_shop_sends_only_what_the_other_shops_do_not_have(): void
    {
        config(['shops.fund_check' => true]);
        $book = app(\App\Services\Shops\FundBook::class);
        $this->actingAs($this->owner);

        // Main = the admin's own shop (set on the Shops page).
        Livewire::test(ShopList::class)->call('openForm', $this->main->id)->set('ownShop', true)->call('save')->assertHasNoErrors();
        $this->main->refresh();
        $this->assertTrue(\App\Services\Shops\FundBook::isOwnShop($this->main));

        // Wallets ৳50,000; Banani's fund ৳49,800 → Main can send ৳200.
        $book->add($this->banani, 49800, null, $this->owner, '1234');
        $this->assertSame(200.0, $book->available($this->main));
        Shops::choose($this->main->id);
        $this->expectNoFund(fn () => $this->service()->send($this->request($this->owner, 500), $this->owner, '1234', 'paid'), 'would eat Banani\'s fund');
        $this->service()->send($this->request($this->owner, 150), $this->owner, '1234', 'paid');
        $this->assertSame(50.0, $book->available($this->main), 'the ৳150 on the way counts before the balance shows it');
        $this->assertSame(49800.0, $this->fund($this->banani), 'Banani untouched');

        // No fund is added to the own shop.
        try {
            $book->add($this->main, 100, null, $this->owner, '1234');
            $this->fail('own shop gets no fund');
        } catch (TransactionException $e) {
            $this->assertStringContainsString("admin's own shop", $e->getMessage());
        }
    }

    public function test_admin_adds_takes_back_and_moves_fund_never_below_zero(): void
    {
        $this->actingAs($this->owner);
        Livewire::test(ShopList::class)
            ->call('openFund', $this->banani->id, 'add')->set('fundAmount', '5,000')->set('fundPin', '1234')->call('saveFund')->assertHasNoErrors()
            ->call('openFund', $this->banani->id, 'take_back')->set('fundAmount', '6000')->set('fundPin', '1234')->call('saveFund')->assertHasErrors('fundPin')
            ->call('openFund', $this->banani->id, 'take_back')->set('fundAmount', '1000')->set('fundPin', '1234')->call('saveFund')->assertHasNoErrors()
            ->call('openFund', $this->banani->id, 'move')->set('fundTo', (string) $this->main->id)->set('fundAmount', '1500')->set('fundPin', '1234')->call('saveFund')->assertHasNoErrors()
            ->call('openFund', $this->banani->id, 'add')->set('fundAmount', '100')->set('fundPin', '9999')->call('saveFund')->assertHasErrors('fundPin')
            ->call('openLedger', $this->banani->id)->assertSee('Fund history')->assertSee('To Main shop');
        $this->assertSame(2500.0, $this->fund($this->banani));
        $this->assertSame(1500.0, $this->fund($this->main));

        // Cash to the shop's drawer from the same page (Owner put in / took).
        Livewire::test(ShopList::class)
            ->call('openFund', $this->banani->id, 'give_cash')->assertSee('Cash in drawer now')->set('fundAmount', '3000')->set('fundNote', 'For Rahim')->set('fundPin', '1234')->call('saveFund')->assertHasNoErrors()
            ->call('openFund', $this->banani->id, 'take_cash')->set('fundAmount', '500')->set('fundPin', '1234')->call('saveFund')->assertHasNoErrors()
            ->call('openCash', $this->banani->id)->assertRedirect(route('admin.cash.index'));
        $this->assertSame(2500.0, $this->drawer($this->banani));
        $this->assertSame(['owner_in', 'owner_out'], CashEntry::where('shop_id', $this->banani->id)->orderBy('id')->pluck('type')->all());
        $this->assertSame(2500.0, $this->fund($this->banani), 'cash is not fund');
        $this->assertSame($this->banani->id, Shops::id());

        // Staff see their shop's fund on the POS.
        Livewire::actingAs($this->staff)->test(Pos::class)->assertSee('Fund')->assertSee('৳2,500.00');
    }

    public function test_an_agents_cash_in_to_our_personal_sim_waits_to_be_settled(): void
    {
        auth()->logout();
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash In Tk 500.00 from 01605440266 successful. Fee Tk 0.00. Balance Tk 50,500.00. TrxID DLN2A1RS74 at 23/12/2026 21:47. Download App: https://bKa.sh/8app']);
        $tx = Transaction::cashOuts()->latest('id')->sole();
        $this->assertSame('cash_in_received', $tx->product?->code);
        $this->assertSame(Transaction::UNSETTLED, $tx->status);
        $this->assertSame('01605440266', $tx->customer_number);
        $this->assertSame(500.0, (float) $tx->amount);
    }

    public function test_an_entry_made_while_looking_at_all_shops_asks_which_shop(): void
    {
        $this->actingAs($this->owner);
        $this->assertNull(Shops::id());
        $text = 'Cash In Tk 500.00 from 01605440266 successful. Fee Tk 0.00. Balance Tk 50,500.00. TrxID DLN2A1RS99 at 23/12/2026 21:47.';
        $form = Livewire::test(\App\Livewire\Admin\Transactions\FromScreenshot::class)
            ->call('start', $this->bkash->id, null, null, null, $text)
            ->assertSee('Which shop?')
            ->set('direction', '+')->set('pin', '1234')->call('save')->assertHasErrors('pin');
        $this->assertSame(0, Transaction::cashOuts()->count());

        $form->set('shopId', (string) $this->banani->id)->set('pin', '1234')->call('save')->assertHasNoErrors();
        $tx = Transaction::cashOuts()->latest('id')->sole();
        $this->assertSame($this->banani->id, $tx->shop_id);
        $this->assertSame('cash_in_received', $tx->product?->code, 'the service from the SMS rule');
        $this->assertNull(Shops::id(), 'still looking at all shops');
    }

    // ── Cash out numbers: hidden from the other shops ───────────────────

    protected function hiddenCashOut(): Transaction
    {
        $this->customer('Karim', '01911000222');
        auth()->logout();
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash Out Tk 1,000.00 from 01911000222 successful. Balance Tk 51,004.10. TrxID COHIDE1 at 23/12/2026 21:47']);

        return Transaction::cashOuts()->latest('id')->sole();
    }

    public function test_another_shop_sees_the_cash_out_but_not_the_number_until_the_customer_says_it(): void
    {
        $tx = $this->hiddenCashOut();
        // This shop may see the wallet SMS (hidden unless the admin allows it): still without the number.
        Shop::all()->each(fn ($s) => $s->update(['settings' => array_merge($s->settings ?? [], ['sees' => ['sms' => true]])]));
        $this->actingAs($this->staff);

        $page = Livewire::test(Pos::class)->set('tab', 'cashout')
            ->assertSee('1,000.00')->assertSee('bKash')->assertSee(local_time($tx->created_at)->format('h:i A'))
            ->assertDontSee('01911000222')->assertDontSee('Karim')
            ->call('openDrawer', 'sms')->assertSet('drawer', 'sms')->assertDontSee('01911000222')->call('openDrawer', 'cashout')->assertDontSee('01911000222')
            ->call('openDetail', $tx->id)->assertSee('COHIDE1')->assertDontSee('01911000222')->assertDontSee('Karim')->call('closeDetail')
            ->call('openSaveNumber', $tx->id)->assertSet('numModal', false)
            ->call('openAction', $tx->id, 'done')->assertSet('newCustomerPhone', '')->assertSet('actProfileId', null);
        Livewire::test(Pos::class)->set('tab', 'cashout')->set('search', '01911')->assertViewHas('rows', fn ($r) => $r->isEmpty());
        Livewire::test(History::class)->assertSee('COHIDE1')->assertDontSee('01911000222')->assertDontSee('Karim')
            ->set('search', '222')->assertDontSee('COHIDE1');
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('01911000222');

        $page->call('openAction', $tx->id, 'settle')->assertSee('Check number')->assertDontSee('Confirm cash out')->assertSet('newCustomerPhone', '')
            ->set('actPin', '1234')->call('confirmAction')->assertHasErrors('actPin')
            ->set('actSaid', '22')->call('checkSaid')->assertHasErrors('actSaid')
            ->set('actSaid', '223')->call('checkSaid')->assertHasErrors('actSaid')->assertDontSee('Confirm cash out')
            ->set('actSaid', '222')->call('checkSaid')->assertHasNoErrors()->assertSee('Confirm cash out')->assertSee('Number matches')->assertSee('Karim')
            ->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $this->assertSame(Transaction::SETTLED, $tx->fresh()->status);
        $this->assertSame($this->banani->id, $tx->fresh()->shop_id);
    }

    public function test_the_full_number_works_too_and_guessing_is_stopped(): void
    {
        $tx = $this->hiddenCashOut();
        $this->actingAs($this->staff);
        foreach (['222', '01911000222', '+880 1911-000222', '1000222'] as $said) {
            $this->assertTrue($tx->numberMatches($said), $said);
        }
        foreach (['', '22', '019', '01911000223', '11911000222'] as $said) {
            $this->assertFalse($tx->numberMatches($said), $said);
        }

        $page = Livewire::test(Pos::class)->call('openAction', $tx->id, 'settle');
        foreach (range(1, 5) as $i) {
            $page->set('actSaid', "00{$i}")->call('checkSaid')->assertHasErrors('actSaid');
        }
        $page->set('actSaid', '222')->call('checkSaid')->assertHasErrors('actSaid')->assertSee('Too many wrong numbers');
        $this->travel(11)->minutes();
        $page->call('checkSaid')->assertHasNoErrors();
    }

    public function test_the_admins_own_shop_and_the_owner_see_the_number_and_settle_as_before(): void
    {
        $tx = $this->hiddenCashOut();
        $this->actingAs($this->owner);
        Livewire::test(Pos::class)->set('tab', 'cashout')->assertSee('01911000222')
            ->call('openAction', $tx->id, 'settle')->assertDontSee('Check number')->assertSee('Confirm cash out');

        $this->banani->update(['settings' => ['own_shop' => true]]);
        $this->actingAs($this->staff);
        Livewire::test(Pos::class)->set('tab', 'cashout')->assertSee('01911000222')
            ->call('openAction', $tx->id, 'settle')->assertDontSee('Check number')
            ->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $this->assertSame(Transaction::SETTLED, $tx->fresh()->status);
    }
}
