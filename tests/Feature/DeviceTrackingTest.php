<?php

namespace Tests\Feature;

use App\Livewire\Admin\Devices\ActiveNow;
use App\Livewire\Admin\Devices\BlockList;
use App\Livewire\Admin\Devices\DeviceDetail;
use App\Livewire\Admin\Devices\DeviceList;
use App\Models\Block;
use App\Models\Device;
use App\Models\DeviceIpAddress;
use App\Models\DeviceVisit;
use App\Models\RequestLog;
use App\Models\User;
use App\Services\BlockService;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class DeviceTrackingTest extends TestCase
{
    use RefreshDatabase;

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';
    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class]);
        Route::middleware('web')->get('/_dev/page', fn () => 'page')->name('dev.page');
    }

    protected function admin(): User
    {
        $admin = User::factory()->create(['password' => bcrypt('secret-pass')]);
        $admin->assignRole('superadmin');
        $admin->panels()->attach(1);

        return $admin;
    }

    protected function visit(string $ua = self::CHROME, ?string $cookie = null, string $uri = '/_dev/page')
    {
        $request = $this->withHeader('User-Agent', $ua);
        if ($cookie !== null) {
            $request = $request->withUnencryptedCookie('device_fingerprint', $cookie);
        }

        return $request->get($uri);
    }

    public function test_first_visit_creates_device_with_cookie_ip_and_visit(): void
    {
        $response = $this->visit()->assertOk();

        $device = Device::sole();
        $response->assertPlainCookie('device_fingerprint', $device->fingerprint);
        $this->assertSame('Chrome', $device->browser);
        $this->assertSame('Windows', $device->operating_system);
        $this->assertSame('desktop', $device->device_type);
        $this->assertSame(1, DeviceIpAddress::where('device_id', $device->id)->count());
        $this->assertSame('dev.page', DeviceVisit::sole()->route_name);
        $this->assertSame($device->id, RequestLog::latest('id')->first()->device_id, 'Request Monitor knows the device');
    }

    public function test_returning_browser_keeps_its_device_and_bad_cookies_are_replaced(): void
    {
        $this->visit();
        $fp = Device::sole()->fingerprint;

        $this->visit(self::CHROME, $fp)->assertCookieMissing('device_fingerprint');
        $this->visit(self::CHROME, $fp);
        $this->assertSame(1, Device::count());
        $this->assertSame(3, DeviceVisit::count());

        $this->visit(self::IPHONE, "<script>x</script>");
        $this->assertSame(2, Device::count(), 'a non-UUID cookie gets a fresh id');
        $this->assertSame('smartphone', Device::latest('id')->first()->device_type);
    }

    public function test_bots_are_not_tracked(): void
    {
        $this->visit('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');
        $this->visit('curl/8.4.0');

        $this->assertSame(0, Device::count());
    }

    public function test_signing_in_links_the_device_to_the_user(): void
    {
        $user = User::factory()->create(['email' => 'dev@example.com', 'password' => bcrypt('secret-pass')]);
        $user->panels()->attach(4);
        $this->visit();
        $fp = Device::sole()->fingerprint;

        $this->withHeader('User-Agent', self::CHROME)->withUnencryptedCookie('device_fingerprint', $fp)
            ->post('/login', ['email' => 'dev@example.com', 'password' => 'secret-pass']);

        $device = Device::sole()->fresh();
        $this->assertSame($user->id, $device->user_id);
        $this->assertNotNull($device->last_login_at);
    }

    public function test_full_site_block_hides_website_but_not_admin(): void
    {
        $admin = $this->admin();
        $this->visit();
        $device = Device::sole();

        $this->actingAs($admin);
        app(BlockService::class)->create($device, Block::SCOPE_FULL_SITE, 'spam');

        $this->visit(self::CHROME, $device->fingerprint)->assertNotFound();
        $this->visit(self::CHROME, $device->fingerprint, '/admin/dashboard')->assertOk();

        // Disabling the block lifts it immediately (cache cleared).
        app(BlockService::class)->toggle(Block::sole());
        $this->visit(self::CHROME, $device->fingerprint)->assertOk();
    }

    public function test_ip_and_user_blocks(): void
    {
        $this->actingAs($this->admin());
        app(BlockService::class)->create('10.9.8.7', Block::SCOPE_FULL_SITE);
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.8.7'])->withHeader('User-Agent', self::CHROME)->get('/_dev/page')->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.8.8'])->withHeader('User-Agent', self::CHROME)->get('/_dev/page')->assertOk();

        $member = User::factory()->create();
        app(BlockService::class)->create($member, Block::SCOPE_FULL_SITE);
        $this->actingAs($member)->withHeader('User-Agent', self::CHROME)->get('/_dev/page')->assertNotFound();
    }

    public function test_sign_in_and_registration_blocks(): void
    {
        $this->actingAs($this->admin());
        $blocked = User::factory()->create(['email' => 'blocked@example.com', 'password' => bcrypt('secret-pass')]);
        app(BlockService::class)->create($blocked, Block::SCOPE_LOGIN);
        app(BlockService::class)->create('10.1.1.1', Block::SCOPE_REGISTRATION);
        auth()->logout();

        $this->post('/login', ['email' => 'blocked@example.com', 'password' => 'secret-pass'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->withServerVariables(['REMOTE_ADDR' => '10.1.1.1'])->post('/register', [
            'name' => 'Spammer', 'email' => 'spam@example.com', 'password' => 'password', 'password_confirmation' => 'password', 'terms' => true,
        ])->assertSessionHasErrors('email');
        $this->assertNull(User::where('email', 'spam@example.com')->first());
    }

    public function test_admin_cannot_lock_themselves_out(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->expectException(InvalidArgumentException::class);
        app(BlockService::class)->create($admin, Block::SCOPE_ADMIN_PANEL);
    }

    public function test_own_ip_cannot_be_blocked_from_sign_in_via_the_page(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(BlockList::class)
            ->call('openCreate')
            ->set('newTarget', 'ip')->set('newValue', '127.0.0.1')->set('newScope', Block::SCOPE_LOGIN)
            ->call('createBlock')
            ->assertHasErrors('newValue');

        $this->assertSame(0, Block::count());
    }

    public function test_device_signal_stores_screen_and_timezone(): void
    {
        $this->visit();
        $device = Device::sole();

        $this->withHeader('User-Agent', self::CHROME)->withUnencryptedCookie('device_fingerprint', $device->fingerprint)
            ->withCredentials()
            ->postJson('/device-signal', ['screen_resolution' => '1920x1080', 'screen_density' => '1.100000023841858', 'timezone' => 'Asia/Dhaka'])
            ->assertOk();

        $device->refresh();
        $this->assertSame('1920x1080', $device->screen_resolution);
        $this->assertSame('1.1', $device->screen_density);
        $this->assertSame('Asia/Dhaka', $device->timezone);
    }

    public function test_admin_pages_render_and_need_permission(): void
    {
        $this->visit();
        $device = Device::sole();
        $this->actingAs($this->admin());

        $this->get(route('admin.devices.index'))->assertOk()->assertSee('Chrome');
        $this->get(route('admin.devices.active'))->assertOk();
        $this->get(route('admin.devices.blocks'))->assertOk();
        $this->get(route('admin.devices.show', $device))->assertOk()->assertSee($device->fingerprint);

        $detail = Livewire::test(DeviceDetail::class, ['device' => $device]);
        foreach (['ips', 'visits', 'blocks', 'info'] as $tab) {
            $detail->set('tab', $tab)->assertOk();
        }
        $detail->call('openBlockModal', 'ip', '10.2.2.2')->set('blockScope', Block::SCOPE_FULL_SITE)->call('createBlock')->assertHasNoErrors();
        $this->assertSame('10.2.2.2', Block::sole()->ip_address);

        Livewire::test(DeviceList::class)->call('toggleBlocked', $device->id);
        $this->assertTrue($device->hasActiveBlock(Block::SCOPE_FULL_SITE));
        Livewire::test(ActiveNow::class)->set('tab', 'devices')->assertSee('Chrome');

        $viewer = User::factory()->create();
        $viewer->panels()->attach(1);
        $this->actingAs($viewer)->get(route('admin.devices.index'))->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.devices.blocks'))->assertForbidden();
    }

    public function test_prune_removes_old_visits_and_stale_anonymous_devices(): void
    {
        $stale = Device::create(['fingerprint' => 'a1', 'device_type' => 'desktop', 'platform' => 'x', 'last_active_at' => now()->subYear()]);
        $owned = Device::create(['fingerprint' => 'a2', 'device_type' => 'desktop', 'platform' => 'x', 'last_active_at' => now()->subYear(), 'user_id' => User::factory()->create()->id]);
        DeviceVisit::create(['device_id' => $owned->id, 'url' => 'x', 'method' => 'GET', 'created_at' => now()->subYear()]);

        $this->artisan('devices:prune')->assertSuccessful();

        $this->assertNull(Device::find($stale->id));
        $this->assertNotNull(Device::find($owned->id));
        $this->assertSame(0, DeviceVisit::count());
    }
}
