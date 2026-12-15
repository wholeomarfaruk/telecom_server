<?php

namespace Tests\Feature;

use App\Livewire\Admin\Agents\AgentList;
use App\Models\AgentDevice;
use App\Models\Device;
use App\Models\DeviceApproval;
use App\Models\PhonePairing;
use App\Models\User;
use App\Services\Agents\PhonePairingService;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Sign the Android app in with a QR: scan → admin approves → token. */
class PhonePairingTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ServiceSeeder::class]);
        config(['devices.approval.enabled' => true, 'agents.pairing.server_url' => 'http://192.168.0.104:8000']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('superadmin');
        $this->admin->panels()->attach(1);

        $this->worker = User::factory()->create(['name' => 'Counter account']);
        $this->worker->panels()->attach(1);   // admin panel staff: a phone may sign in as it
    }

    protected function appDevice(array $overrides = []): array
    {
        return array_merge([
            'id' => (string) Str::uuid(), 'secret' => Str::random(48),
            'brand' => 'realme', 'model' => 'RMX3511', 'os_version' => '13', 'app_version' => '1.0.0',
        ], $overrides);
    }

    protected function qr(?User $for = null, bool $servicePhone = true): string
    {
        [, $code] = app(PhonePairingService::class)->create($this->admin, $for ?? $this->worker, $servicePhone);

        return $code;
    }

    protected function pair(string $code, array $device)
    {
        return $this->postJson('/api/app/pair', ['code' => $code, 'device' => $device]);
    }

    public function test_scan_waits_for_the_admin_then_the_app_gets_its_token(): void
    {
        $code = $this->qr();
        $device = $this->appDevice();

        $this->pair($code, $device)->assertStatus(202)->assertJson(['ok' => false, 'code' => 'pair_pending']);
        $this->pair($code, $device)->assertStatus(202);   // asking again while it waits
        $pairing = PhonePairing::sole();
        $this->assertSame(PhonePairing::SCANNED, $pairing->status);
        $this->assertSame('realme RMX3511 · Android 13', $pairing->phoneLabel());
        $this->assertNotSame($code, $pairing->code_hash, 'only the hash is stored');

        // Another phone can't take it.
        $this->pair($code, $this->appDevice())->assertStatus(409)->assertJson(['code' => 'pair_taken']);

        app(PhonePairingService::class)->approve($pairing, $this->admin);
        $token = $this->pair($code, $device)->assertOk()
            ->assertJson(['ok' => true, 'user' => ['id' => $this->worker->id]])->json('token');

        $this->assertSame(PhonePairing::USED, $pairing->fresh()->status);
        $this->assertSame(DeviceApproval::APPROVED, DeviceApproval::sole()->status, 'gate 1 approved for this account');
        $this->withToken($token)->getJson('/api/app/me')->assertOk()->assertJson(['user' => ['id' => $this->worker->id]]);

        // One use only.
        $this->pair($code, $device)->assertStatus(409)->assertJson(['code' => 'pair_used']);
    }

    public function test_a_service_phone_paired_by_qr_needs_no_second_approval(): void
    {
        $code = $this->qr();
        $device = $this->appDevice();
        $this->pair($code, $device);
        app(PhonePairingService::class)->approve(PhonePairing::sole(), $this->admin);
        $token = $this->pair($code, $device)->json('token');

        $this->withToken($token)->postJson('/api/phone/register', ['nickname' => 'Realme 1', 'sims' => []])->assertCreated();
        $agent = AgentDevice::sole();
        $this->assertSame(AgentDevice::APPROVED, $agent->status);
        $this->assertSame($this->admin->id, $agent->decided_by);

        // Signs-in-only (not a service phone): registering still needs approval.
        $code2 = $this->qr(servicePhone: false);
        $device2 = $this->appDevice();
        $this->pair($code2, $device2);
        app(PhonePairingService::class)->approve(PhonePairing::latest('id')->first(), $this->admin);
        $token2 = $this->pair($code2, $device2)->json('token');
        $this->app['auth']->forgetGuards();   // a fresh request: no user remembered from the one before
        $this->withToken($token2)->postJson('/api/phone/register', ['nickname' => 'Staff phone', 'sims' => []])->assertCreated();
        $this->assertSame(AgentDevice::PENDING, AgentDevice::where('nickname', 'Staff phone')->sole()->status);
    }

    public function test_the_admins_own_phone_can_be_paired_to_the_admins_account(): void
    {
        $code = $this->qr($this->admin);
        $device = $this->appDevice(['brand' => 'samsung', 'model' => 'SM-A546']);

        // A superadmin skips device approval, but a QR still waits for the approve.
        $this->pair($code, $device)->assertStatus(202);
        app(PhonePairingService::class)->approve(PhonePairing::sole(), $this->admin);
        $this->pair($code, $device)->assertOk()->assertJson(['user' => ['id' => $this->admin->id]]);
    }

    public function test_bad_rejected_and_expired_codes(): void
    {
        $this->pair(Str::random(40), $this->appDevice())->assertStatus(422)->assertJson(['code' => 'pair_invalid']);
        $this->assertSame(0, Device::count(), 'a wrong code makes no device record');

        $code = $this->qr();
        $device = $this->appDevice();
        $this->pair($code, $device);
        app(PhonePairingService::class)->reject(PhonePairing::sole(), $this->admin);
        $this->pair($code, $device)->assertForbidden()->assertJson(['code' => 'pair_rejected']);

        $late = $this->qr();
        $this->travel(11)->minutes();
        $this->pair($late, $this->appDevice())->assertStatus(410)->assertJson(['code' => 'pair_expired']);

        // Scanned but never approved in time.
        $slow = $this->qr();
        $phone = $this->appDevice();
        $this->pair($slow, $phone)->assertStatus(202);
        $this->travel(31)->minutes();
        $this->pair($slow, $phone)->assertStatus(410);
    }

    public function test_admin_makes_the_qr_and_approves_on_the_phones_page(): void
    {
        $page = Livewire::actingAs($this->admin)->test(AgentList::class)
            ->call('openPair')
            ->assertSet('pairUserId', $this->admin->id)
            ->assertSet('pairServer', 'http://192.168.0.104:8000')
            ->assertSee('Counter account')
            ->set('pairUserId', $this->worker->id)
            ->call('createPair')
            ->assertHasNoErrors()
            ->assertSeeHtml('<svg');

        $pairing = PhonePairing::sole();
        $this->assertSame($this->worker->id, $pairing->user_id);
        $this->assertTrue($pairing->service_phone);

        // The QR holds the server address and the code.
        $code = $page->get('pairCode');
        $payload = json_decode(app(PhonePairingService::class)->payload($code, 'http://192.168.0.104:8000'), true);
        $this->assertSame(['type' => 'telecom-pair', 'v' => 1, 'server' => 'http://192.168.0.104:8000', 'code' => $code], $payload);

        // A customer account is not offered.
        $customer = User::factory()->create();
        $customer->panels()->attach(3);
        $page->call('closePair')->call('openPair')->set('pairUserId', $customer->id)->call('createPair')->assertHasErrors('pairUserId');

        // Scanned → shown to approve (in the modal and on the page).
        $this->pair($code, $this->appDevice());
        Livewire::actingAs($this->admin)->test(AgentList::class)
            ->assertSee('realme RMX3511 · Android 13 scanned a QR')
            ->call('approvePairing', $pairing->id);
        $this->assertSame(PhonePairing::APPROVED, $pairing->fresh()->status);

        // Only staff who manage phones.
        $viewer = User::factory()->create();
        $viewer->panels()->attach(1);
        $viewer->givePermissionTo('agent.view');
        Livewire::actingAs($viewer)->test(AgentList::class)->call('openPair')->assertForbidden();
    }
}
