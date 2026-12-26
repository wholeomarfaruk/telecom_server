<?php

namespace Tests\Feature;

use App\Livewire\Admin\Agents\AgentDetail;
use App\Livewire\Admin\Devices\AccessRequests;
use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\Device;
use App\Models\DeviceApproval;
use App\Models\Service;
use App\Models\User;
use App\Services\Agents\AgentRegistrationService;
use App\Services\Devices\DeviceApprovalService;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;
use Tests\TestCase;

class DeviceAccessAndAgentTest extends TestCase
{
    use RefreshDatabase;

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ServiceSeeder::class]);
        config(['devices.approval.enabled' => true]);
    }

    protected function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $admin->panels()->attach(1);

        return $admin;
    }

    protected function staff(): User
    {
        $staff = User::factory()->create(['password' => bcrypt('secret-pass')]);
        $staff->panels()->attach(4); // customer panel (login page default)

        return $staff;
    }

    protected function appDevice(array $overrides = []): array
    {
        return array_merge([
            'id' => (string) Str::uuid(),
            'secret' => Str::random(48),
            'brand' => 'realme',
            'model' => 'RMX3511',
            'os_version' => '13',
            'app_version' => '1.0.0',
        ], $overrides);
    }

    protected function appLogin(User $user, array $device)
    {
        return $this->postJson('/api/app/login', ['email' => $user->email, 'password' => 'secret-pass', 'device' => $device]);
    }

    /** Sign in from an app install that an admin approved. */
    protected function approvedAppToken(User $user, array $device): string
    {
        $this->appLogin($user, $device)->assertForbidden();
        app(DeviceApprovalService::class)->approve(DeviceApproval::whereNotNull('user_id')->sole(), $this->admin());

        return $this->appLogin($user, $device)->assertOk()->json('token');
    }

    // ── Gate 1: web ─────────────────────────────────────────────────────

    /** A request from one browser (its cookie). */
    protected function browser(string $cookie): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushSession()->withHeader('User-Agent', self::CHROME)->withUnencryptedCookie('device_fingerprint', $cookie);
    }

    /** Some browser of the admin is approved already, as on a site in use. */
    protected function approvedBrowser(): string
    {
        $device = Device::create(['fingerprint' => $cookie = (string) Str::uuid(), 'user_agent' => self::CHROME]);
        app(DeviceApprovalService::class)->approveBrowser($device, null);

        return $cookie;
    }

    public function test_an_unapproved_browser_opens_nothing_until_an_admin_approves_it(): void
    {
        $this->approvedBrowser();
        $admin = $this->admin();
        $admin->update(['password' => bcrypt('secret-pass')]);
        $new = (string) Str::uuid();

        // No page, no login, superadmin or not.
        foreach (['/', '/login', '/admin/login', '/admin/dashboard', '/site', '/forgot-password'] as $url) {
            $page = $this->browser($new)->get($url);
            $page->isRedirect() ? $this->browser($new)->get($page->headers->get('Location'))->assertForbidden() : $page->assertForbidden()->assertSee('Ask for approval');
        }
        $this->browser($new)->post('/login', ['email' => $admin->email, 'password' => 'secret-pass'])->assertForbidden();
        $this->assertGuest();
        $this->browser($new)->actingAs($admin)->get('/admin/dashboard')->assertForbidden();   // a session left on it
        $this->browser($new)->postJson('/face/frame')->assertUnauthorized();
        $this->withHeader('User-Agent', 'curl/8.4.0')->get('/login')->assertForbidden();
        $this->assertSame(0, DeviceApproval::where('status', 'pending')->count(), 'visitors alone fill no list');

        // It asks; the admin sees who, and approves.
        $this->browser($new)->post('/device-access', ['name' => 'Rahim Mirpur'])->assertRedirect('/');
        $approval = DeviceApproval::where('status', 'pending')->sole();
        $this->assertNull($approval->user_id);
        $this->assertStringContainsString('Rahim Mirpur', $admin->notifications()->latest()->first()->data['message']);
        $this->browser($new)->get('/login')->assertForbidden()->assertSee('#' . $approval->id);
        Livewire::actingAs($admin)->test(AccessRequests::class)->assertSee('Rahim Mirpur')->call('approve', $approval->id);

        $this->browser($new)->get('/login')->assertOk();
        $this->browser($new)->post('/login', ['email' => $admin->email, 'password' => 'secret-pass', 'panel' => 'admin'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($admin);

        // Revoked: closed again at once, and asking again changes nothing.
        app(DeviceApprovalService::class)->revoke($approval->fresh(), $admin);
        $this->browser($new)->actingAs($admin)->get('/admin/dashboard')->assertForbidden()->assertDontSee('Ask for approval');
        $this->assertGuest();

        // Approved straight in the database (migration, server command): opens at once, no old "no" remembered.
        $approval->fresh()->update(['status' => DeviceApproval::APPROVED]);
        $this->browser($new)->get('/login')->assertOk();
        app(DeviceApprovalService::class)->revoke($approval->fresh(), $admin);
        $this->browser($new)->post('/device-access', ['name' => 'Rahim'])->assertRedirect('/');
        $this->assertSame(DeviceApproval::REVOKED, $approval->fresh()->status);
    }

    public function test_the_first_browser_of_a_fresh_install_is_the_superadmins(): void
    {
        $admin = $this->admin();
        $admin->update(['password' => bcrypt('secret-pass')]);
        $user = $this->staff();

        $this->browser((string) Str::uuid())->get('/admin/login')->assertOk();
        $this->browser((string) Str::uuid())->post('/login', ['email' => $user->email, 'password' => 'secret-pass'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $first = (string) Str::uuid();
        $this->browser($first)->post('/login', ['email' => $admin->email, 'password' => 'secret-pass', 'panel' => 'admin'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($admin);
        $this->assertSame(1, DeviceApproval::whereNull('user_id')->where('status', 'approved')->count());
        $this->browser((string) Str::uuid())->get('/admin/login')->assertForbidden();
    }

    public function test_admin_cannot_lock_out_their_own_browser(): void
    {
        $cookie = $this->approvedBrowser();
        $approval = DeviceApproval::sole();
        request()->attributes->set('device', Device::where('fingerprint', $cookie)->sole());

        $this->actingAs($this->admin());
        $component = new AccessRequests();
        $component->revoke($approval->id);
        $this->assertSame(DeviceApproval::APPROVED, $approval->fresh()->status);

        // The way back in from the server.
        $approval->update(['status' => 'pending']);
        $this->artisan('devices:approve')->assertOk();
        $this->artisan('devices:approve', ['request' => $approval->id])->assertOk();
        $this->assertSame(DeviceApproval::APPROVED, $approval->fresh()->status);
    }

    public function test_approval_switch_off_lets_any_device_in(): void
    {
        app(DeviceApprovalService::class)->setEnabled(false);
        $user = $this->staff();

        $this->withHeader('User-Agent', self::CHROME)
            ->post('/login', ['email' => $user->email, 'password' => 'secret-pass'])
            ->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_revoked_device_session_is_ended(): void
    {
        $user = $this->staff();
        $cookie = (string) Str::uuid();
        $this->withHeader('User-Agent', self::CHROME)->withUnencryptedCookie('device_fingerprint', $cookie)->get('/site');
        $device = Device::sole();
        app(DeviceApprovalService::class)->approveBrowser($device, null);
        $approval = DeviceApproval::create(['device_id' => $device->id, 'user_id' => $user->id, 'status' => DeviceApproval::REVOKED]);

        $this->actingAs($user)->withHeader('User-Agent', self::CHROME)->withUnencryptedCookie('device_fingerprint', $cookie)
            ->get('/site')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNotNull($approval);
    }

    public function test_admin_page_approves_and_revokes(): void
    {
        $admin = $this->admin();
        $user = $this->staff();
        $this->appLogin($user, $this->appDevice())->assertForbidden();
        $approval = DeviceApproval::sole();

        Livewire::actingAs($admin)->test(AccessRequests::class)
            ->assertSee($user->email)
            ->call('approve', $approval->id);
        $this->assertSame(DeviceApproval::APPROVED, $approval->fresh()->status);

        Livewire::actingAs($admin)->test(AccessRequests::class, ['status' => 'approved'])
            ->call('revoke', $approval->id, 'lost phone');
        $this->assertSame(DeviceApproval::REVOKED, $approval->fresh()->status);
        $this->assertSame('lost phone', $approval->fresh()->note);
    }

    public function test_admin_is_notified_of_new_request(): void
    {
        $admin = $this->admin();
        $this->appLogin($this->staff(), $this->appDevice())->assertForbidden();

        $this->assertStringContainsString('Device access request', $admin->notifications()->sole()->data['message']);
    }

    // ── Gate 1: app ─────────────────────────────────────────────────────

    public function test_app_login_pending_then_token_after_approval(): void
    {
        $user = $this->staff();
        $device = $this->appDevice();

        $this->appLogin($user, $device)->assertForbidden()
            ->assertJson(['ok' => false, 'code' => 'device_pending'])
            ->assertJsonStructure(['request_id', 'message']);

        $row = Device::sole();
        $this->assertSame('app', $row->source);
        $this->assertSame('realme', $row->device_brand);
        $this->assertSame('app', DeviceApproval::sole()->source);

        $token = $this->approvedAppToken($user, $device);

        $this->withToken($token)->getJson('/api/app/me')->assertOk()
            ->assertJson(['ok' => true, 'user' => ['email' => $user->email], 'phone' => null]);
        $this->assertSame($row->id, PersonalAccessToken::sole()->device_id);
    }

    public function test_app_login_rejects_wrong_password_and_wrong_device_secret(): void
    {
        $user = $this->staff();
        $device = $this->appDevice();

        $this->postJson('/api/app/login', ['email' => $user->email, 'password' => 'nope', 'device' => $device])
            ->assertStatus(422)->assertJson(['code' => 'invalid_credentials']);

        $this->appLogin($user, $device)->assertJson(['code' => 'device_pending']);
        $this->appLogin($user, ['secret' => Str::random(48)] + $device)
            ->assertForbidden()->assertJson(['code' => 'device_identity_mismatch']);
    }

    public function test_revoking_app_device_kills_its_token(): void
    {
        $user = $this->staff();
        $token = $this->approvedAppToken($user, $this->appDevice());

        app(DeviceApprovalService::class)->revoke(DeviceApproval::whereNotNull('user_id')->sole(), $this->admin());

        $this->assertSame(0, PersonalAccessToken::count());
        $this->withToken($token)->getJson('/api/app/me')->assertUnauthorized();
    }

    // ── Gate 2: agent ───────────────────────────────────────────────────

    public function test_agent_registers_and_needs_approval_before_actions(): void
    {
        $admin = $this->admin();
        $user = $this->staff();
        $token = $this->approvedAppToken($user, $this->appDevice());

        // Not registered yet.
        $this->withToken($token)->getJson('/api/phone/config')->assertForbidden()->assertJson(['code' => 'phone_not_registered']);

        $this->withToken($token)->postJson('/api/phone/register', [
            'nickname' => 'Realme counter 1',
            'sims' => [
                ['slot' => 1, 'number' => '01711000001', 'carrier' => 'Grameenphone'],
                ['slot' => 2, 'number' => '01811000002', 'carrier' => 'Robi'],
            ],
        ])->assertCreated()->assertJson(['phone' => ['status' => 'pending', 'nickname' => 'Realme counter 1']])
            ->assertJsonCount(2, 'sims');

        $this->withToken($token)->getJson('/api/phone/config')->assertForbidden()->assertJson(['code' => 'phone_pending']);
        $this->withToken($token)->postJson('/api/phone/heartbeat')->assertForbidden();

        app(AgentRegistrationService::class)->approve(AgentDevice::sole(), $admin);

        $this->withToken($token)->postJson('/api/phone/heartbeat', ['battery' => 80, 'charging' => true])->assertOk();
        $this->withToken($token)->getJson('/api/phone/config')->assertOk()->assertJsonCount(2, 'sims');
        $this->assertTrue(AgentDevice::sole()->isOnline());
    }

    public function test_sim_matching_between_admin_and_app(): void
    {
        $admin = $this->admin();
        $user = $this->staff();
        $token = $this->approvedAppToken($user, $this->appDevice());

        $this->withToken($token)->postJson('/api/phone/register', ['nickname' => 'P1', 'sims' => [
            ['slot' => 1, 'number' => '01711000001'],
            ['slot' => 2, 'number' => '+8801811000002'],
        ]])->assertCreated();

        $agent = AgentDevice::sole();
        $agents = app(AgentRegistrationService::class);
        $this->assertSame(AgentSim::UNREGISTERED, $agent->sims[0]->match_status);

        // Admin registers SIM 1 correctly (different formatting) and SIM 2 wrongly.
        $this->assertSame(AgentSim::MATCHED, $agents->saveSim($agent, 1, ['msisdn' => '+880 1711-000001', 'operator' => 'gp'], $admin)->match_status);
        $this->assertSame(AgentSim::MISMATCH, $agents->saveSim($agent, 2, ['msisdn' => '01899999999', 'operator' => 'robi'], $admin)->match_status);

        // App later reports only SIM 1 → SIM 2 missing, admin alerted.
        $admin->notifications()->delete();
        $this->withToken($token)->postJson('/api/phone/register', ['nickname' => 'P1', 'sims' => [['slot' => 1, 'number' => '01711000001']]])->assertOk();
        $this->assertSame(AgentSim::MISSING, AgentSim::where('slot', 2)->sole()->match_status);
        $this->assertSame(AgentSim::MATCHED, AgentSim::where('slot', 1)->sole()->match_status);
        $this->assertStringContainsString('SIM 2', $admin->notifications()->sole()->data['message']);

        // App reports a different number in SIM 1 → mismatch, not usable.
        $this->withToken($token)->postJson('/api/phone/register', ['nickname' => 'P1', 'sims' => [['slot' => 1, 'number' => '01700000000']]])->assertOk();
        $agents->approve($agent, $admin);
        $sim1 = AgentSim::where('slot', 1)->sole();
        $this->assertSame(AgentSim::MISMATCH, $sim1->match_status);
        $this->assertFalse($sim1->isUsable());
    }

    public function test_new_device_key_on_approved_agent_requires_reapproval(): void
    {
        $admin = $this->admin();
        $token = $this->approvedAppToken($this->staff(), $this->appDevice());

        $this->withToken($token)->postJson('/api/phone/register', ['nickname' => 'P1', 'public_key' => 'key-one', 'sims' => []])->assertCreated();
        app(AgentRegistrationService::class)->approve(AgentDevice::sole(), $admin);

        $this->withToken($token)->postJson('/api/phone/register', ['nickname' => 'P1', 'public_key' => 'key-one', 'sims' => []])
            ->assertJson(['phone' => ['status' => 'approved']]);
        $this->withToken($token)->postJson('/api/phone/register', ['nickname' => 'P1', 'public_key' => 'key-two', 'sims' => []])
            ->assertJson(['phone' => ['status' => 'pending']]);
    }

    public function test_admin_assigns_service_with_write_only_encrypted_pin(): void
    {
        $admin = $this->admin();
        $token = $this->approvedAppToken($this->staff(), $this->appDevice());
        $this->withToken($token)->postJson('/api/phone/register', ['nickname' => 'P1', 'sims' => [['slot' => 1, 'number' => '01711000001']]]);
        $agent = AgentDevice::sole();
        $agents = app(AgentRegistrationService::class);
        $agents->approve($agent, $admin);
        $sim = $agents->saveSim($agent, 1, ['msisdn' => '01711000001', 'operator' => 'gp'], $admin);
        $bkash = Service::where('code', 'bkash')->sole();

        Livewire::actingAs($admin)->test(AgentDetail::class, ['agent' => $agent])
            ->call('openServices', $sim->id)
            ->set('assignServiceId', (string) $bkash->id)
            ->set('assignPin', '12345')
            ->call('saveAssignment')
            ->assertHasNoErrors()
            ->assertDontSee('12345');

        $assignment = AgentSimService::sole();
        $this->assertSame('12345', $assignment->pin);
        $this->assertNotSame('12345', $assignment->getRawOriginal('pin'), 'stored encrypted');

        // Blank PIN on edit keeps the stored one.
        Livewire::actingAs($admin)->test(AgentDetail::class, ['agent' => $agent])
            ->call('openServices', $sim->id)
            ->call('editAssignment', $assignment->id)
            ->set('assignLimit', '5000')
            ->call('saveAssignment')
            ->assertHasNoErrors();
        $this->assertSame('12345', $assignment->fresh()->pin);

        // Config lists the service but never the PIN. (Drop the Livewire
        // session so Sanctum reads the bearer token, as for the real app.)
        $this->app['auth']->forgetGuards();
        $response = $this->withToken($token)->getJson('/api/phone/config')->assertOk()
            ->assertJsonPath('sims.0.usable', true)
            ->assertJsonPath('sims.0.services.0.code', 'bkash')
            ->assertJsonPath('sims.0.services.0.pin_set', true);
        $this->assertStringNotContainsString('12345', $response->getContent());
    }

    public function test_admin_pages_render(): void
    {
        $this->withHeader('User-Agent', self::CHROME)->withUnencryptedCookie('device_fingerprint', $this->approvedBrowser());
        $admin = $this->admin();
        $token = $this->approvedAppToken($this->staff(), $this->appDevice());
        $this->withToken($token)->postJson('/api/phone/register', ['nickname' => 'Counter phone', 'sims' => [['slot' => 1, 'number' => '01711000001']]]);
        $this->app['auth']->forgetGuards();
        $agent = AgentDevice::sole();

        $this->actingAs($admin)->get(route('admin.devices.access', ['status' => 'approved']))->assertOk();
        $this->actingAs($admin)->get(route('admin.agents.index'))->assertOk()->assertSee('Counter phone');
        $this->actingAs($admin)->get(route('admin.agents.show', $agent))->assertOk()->assertSee('+8801711000001');
        $this->actingAs($admin)->get(route('admin.wallets.index'))->assertOk()->assertSee('bKash');
        $this->seed(\Database\Seeders\ProductSeeder::class);
        $this->actingAs($admin)->get(route('admin.services.index'))->assertOk()->assertSee('DPDC prepaid meter');

        Livewire::actingAs($admin)->test(\App\Livewire\Admin\Services\ServiceList::class)
            ->call('openActions', Service::where('code', 'bkash')->value('id'))
            ->set('actionCode', 'recharge')->set('actionName', 'Mobile recharge')->set('actionUssd', '*247#')
            ->set('actionSteps', '[{"action":"dial","value":"*247#","expect":"(?i)recharge"},{"action":"reply","value":"{{PIN}}","final":true}]')
            ->set('actionRules', '[{"match":"(?i)wrong pin","action":"abort"}]')
            ->call('saveAction')->assertHasNoErrors()
            ->set('actionCode', 'bad')->set('actionName', 'Bad')->set('actionSteps', '[{"action":"jump"}]')
            ->call('saveAction')->assertHasErrors('actionSteps');
        $this->assertSame(1, \App\Models\ServiceAction::count());
    }

    // ── WebSocket messaging ─────────────────────────────────────────────

    public function test_the_phone_pauses_and_resumes_its_own_jobs(): void
    {
        [$agent, $token] = $this->approvedAgent();

        $this->withToken($token)->postJson('/api/phone/pause', ['paused' => true])->assertOk()->assertJson(['ok' => true, 'jobs_paused' => true]);
        $this->assertTrue($agent->fresh()->jobsPaused());
        $this->assertNull($agent->fresh()->jobs_paused_by, 'paused from the phone');
        $this->withToken($token)->getJson('/api/phone/status')->assertJson(['phone' => ['jobs_paused' => true, 'jobs_paused_by' => 'phone']]);

        $this->withToken($token)->postJson('/api/phone/pause', ['paused' => false])->assertOk()->assertJson(['jobs_paused' => false]);
        $this->withToken($token)->getJson('/api/phone/status')->assertJson(['phone' => ['jobs_paused' => false, 'jobs_paused_by' => null]]);
        $this->withToken($token)->postJson('/api/phone/pause', [])->assertUnprocessable();
    }

    public function test_an_approved_phone_is_told_where_its_websocket_is(): void
    {
        config(['broadcasting.connections.reverb.key' => 'app-key', 'broadcasting.connections.reverb.options.port' => 8080,
            'broadcasting.connections.reverb.options.scheme' => 'http', 'agents.socket_url' => null]);
        [$agent, $token] = $this->approvedAgent();

        // The host the phone used for the API.
        $this->withToken($token)->getJson('http://192.168.0.104:8000/api/phone/status')->assertJson(['socket' => [
            'url' => 'ws://192.168.0.104:8080/app/app-key?protocol=7&client=kotlin&version=1.0',
            'key' => 'app-key',
            'channel' => "private-phone.{$agent->id}",
            'auth_url' => 'http://192.168.0.104:8000/api/broadcasting/auth',
        ]]);

        // Behind nginx.
        config(['agents.socket_url' => 'wss://example.com']);
        $this->withToken($token)->getJson('/api/phone/status')
            ->assertJsonPath('socket.url', 'wss://example.com/app/app-key?protocol=7&client=kotlin&version=1.0');

        // Not approved: no socket.
        app(AgentRegistrationService::class)->disable($agent, $this->admin());
        $this->withToken($token)->getJson('/api/phone/status')->assertJsonPath('socket', null);
    }

    protected function approvedAgent(): array
    {
        $admin = $this->admin();
        $token = $this->approvedAppToken($this->staff(), $this->appDevice());
        $this->withToken($token)->postJson('/api/phone/register', ['nickname' => 'P1', 'sims' => []])->assertCreated();
        $agent = AgentDevice::sole();
        app(AgentRegistrationService::class)->approve($agent, $admin);

        return [$agent, $token];
    }

    public function test_message_is_acked_over_http_only_by_its_agent(): void
    {
        [$agent, $token] = $this->approvedAgent();
        $messenger = app(\App\Services\Agents\AgentMessenger::class);
        $message = $messenger->send($agent, 'ping', ['x' => 1]);

        $this->assertSame('sent', $message->status);
        $this->assertSame(1, $message->attempts);

        $this->withToken($token)->postJson('/api/phone/received', ['msg_id' => (string) Str::uuid()])->assertNotFound();
        $this->withToken($token)->postJson('/api/phone/received', ['msg_id' => $message->msg_id])->assertOk()->assertJson(['status' => 'delivered']);
        $this->withToken($token)->postJson('/api/phone/received', ['msg_id' => $message->msg_id])->assertOk();   // idempotent

        $this->assertSame('http', $message->fresh()->ack_via);
    }

    // ── Pusher Channels (BROADCAST_CONNECTION=pusher) ─────────────────────

    protected function pusherWebhook(array $events, ?string $secret = 'pusher-secret')
    {
        $body = json_encode(['time_ms' => now()->getTimestampMs(), 'events' => $events]);

        return $this->call('POST', '/api/pusher/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PUSHER_KEY' => 'pusher-key',
            'HTTP_X_PUSHER_SIGNATURE' => hash_hmac('sha256', $body, (string) $secret),
        ], $body);
    }

    public function test_with_pusher_the_phone_is_told_to_connect_to_pusher(): void
    {
        config(['broadcasting.default' => 'pusher', 'broadcasting.connections.pusher.key' => 'pusher-key',
            'broadcasting.connections.pusher.options.cluster' => 'ap2', 'agents.socket_url' => null]);
        [$agent, $token] = $this->approvedAgent();

        $this->withToken($token)->getJson('/api/phone/status')->assertJson(['socket' => [
            'url' => 'wss://ws-ap2.pusher.com/app/pusher-key?protocol=7&client=kotlin&version=1.0',
            'key' => 'pusher-key',
            'channel' => "private-phone.{$agent->id}",
        ]]);
    }

    public function test_pusher_webhook_delivers_the_phones_socket_events(): void
    {
        config(['broadcasting.connections.pusher.key' => 'pusher-key', 'broadcasting.connections.pusher.secret' => 'pusher-secret']);
        [$agent] = $this->approvedAgent();
        $message = app(\App\Services\Agents\AgentMessenger::class)->send($agent, 'ping');

        // Wrong secret: refused, nothing happens.
        $this->pusherWebhook([[
            'name' => 'client_event', 'channel' => "private-phone.{$agent->id}",
            'event' => 'client-app-received', 'data' => json_encode(['msg_id' => $message->msg_id]),
        ]], 'wrong')->assertUnauthorized();
        $this->assertSame('sent', $message->fresh()->status);

        // Signed: app-received marks it delivered; other channels / events are ignored.
        $this->pusherWebhook([
            ['name' => 'client_event', 'channel' => 'private-phone.999', 'event' => 'client-app-received', 'data' => '{}'],
            ['name' => 'client_event', 'channel' => "private-phone.{$agent->id}", 'event' => 'client-other', 'data' => '{}'],
            ['name' => 'client_event', 'channel' => "private-phone.{$agent->id}",
                'event' => 'client-app-received', 'data' => json_encode(['msg_id' => $message->msg_id])],
        ])->assertOk();

        $this->assertSame('acked', $message->fresh()->status);
        $this->assertSame('socket', $message->fresh()->ack_via);

        // The phone's channel emptied: disconnect recorded.
        $this->pusherWebhook([['name' => 'channel_vacated', 'channel' => "private-phone.{$agent->id}"]])->assertOk();
        $this->assertNotNull($agent->fresh()->ws_disconnected_at);
    }

    public function test_unacked_message_is_resent_then_failed(): void
    {
        [$agent] = $this->approvedAgent();
        config(['agents.messaging.ack_timeout_seconds' => 10, 'agents.messaging.max_attempts' => 2]);
        $messenger = app(\App\Services\Agents\AgentMessenger::class);
        $message = $messenger->send($agent, 'ping');

        $this->assertSame([0, 0], $messenger->retryUnacked(), 'not overdue yet');

        $this->travel(11)->seconds();
        $this->assertSame([1, 0], $messenger->retryUnacked());
        $this->assertSame(2, $message->fresh()->attempts);
        $this->assertSame($message->msg_id, $message->fresh()->msg_id, 'resent with the same msg_id');

        $this->travel(11)->seconds();
        $this->assertSame([0, 1], $messenger->retryUnacked());
        $this->assertSame('failed', $message->fresh()->status);
    }

    public function test_channel_auth_only_for_own_approved_agent(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's', 'broadcasting.connections.reverb.app_id' => '1']);
        app(\Illuminate\Broadcasting\BroadcastManager::class)->purge('reverb');
        require base_path('routes/channels.php');   // channels were registered on the "null" driver at boot
        [$agent, $token] = $this->approvedAgent();

        $this->withToken($token)->postJson('/api/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-phone.{$agent->id}"])
            ->assertOk()->assertJsonStructure(['auth']);
        $this->withToken($token)->postJson('/api/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'private-phone.' . ($agent->id + 1)])
            ->assertForbidden();

        app(AgentRegistrationService::class)->disable($agent, User::role('superadmin')->first());
        $this->withToken($token)->postJson('/api/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-phone.{$agent->id}"])
            ->assertForbidden()->assertJson(['code' => 'phone_disabled']);
    }

    // ── Service logo + PIN rules ────────────────────────────────────────

    public function test_service_pin_rules_apply_when_assigning_to_a_sim(): void
    {
        [$agent] = $this->approvedAgent();
        $admin = User::role('superadmin')->first();
        $sim = app(AgentRegistrationService::class)->saveSim($agent, 1, ['msisdn' => '01711000001'], $admin);
        $bkash = Service::where('code', 'bkash')->sole();          // PIN required, 5 digits
        $gp = Service::where('code', 'gp_recharge')->sole();       // no PIN

        $page = fn () => Livewire::actingAs($admin)->test(AgentDetail::class, ['agent' => $agent])->call('openServices', $sim->id);

        $page()->set('assignServiceId', (string) $bkash->id)->call('saveAssignment')->assertHasErrors('assignPin');          // missing
        $page()->set('assignServiceId', (string) $bkash->id)->set('assignPin', '1234')->call('saveAssignment')->assertHasErrors('assignPin');   // 4 ≠ 5
        $this->assertSame(0, AgentSimService::count());

        $page()->set('assignServiceId', (string) $bkash->id)->set('assignPin', '12345')->call('saveAssignment')->assertHasNoErrors();
        $page()->set('assignServiceId', (string) $gp->id)->set('assignPin', '9999')->call('saveAssignment')->assertHasNoErrors();

        $this->assertTrue(AgentSimService::where('service_id', $bkash->id)->sole()->hasPin());
        $this->assertFalse(AgentSimService::where('service_id', $gp->id)->sole()->hasPin(), 'no PIN stored for a service that does not use one');
    }

    public function test_service_saves_logo_and_pin_settings(): void
    {
        $admin = $this->admin();
        $file = \App\Models\File::forceCreate(['name' => 'logo.png', 'type' => 'image', 'extension' => 'png']);

        Livewire::actingAs($admin)->test(\App\Livewire\Admin\Services\ServiceList::class)
            ->call('openService')
            ->set('name', 'SureCash')->set('code', 'surecash')->set('category', 'mobile_banking')
            ->set('pinRequired', true)
            ->call('saveService')->assertHasErrors('pinLength')
            ->set('pinLength', '6')->set('logo_id', $file->id)
            ->call('saveService')->assertHasNoErrors();

        $upay = Service::where('code', 'surecash')->sole();
        $this->assertTrue($upay->pin_required);
        $this->assertSame(6, $upay->pin_length);
        $this->assertSame($file->id, $upay->logo_id);
    }

    // ── Wallet accounts, balances and routing ───────────────────────────

    /** Phone with SIM 1 + SIM 2 (both matched), each holding a bKash account. */
    protected function phoneWithTwoBkashAccounts(): array
    {
        [$agent, $token] = $this->approvedAgent();
        $admin = User::role('superadmin')->first();
        $phones = app(AgentRegistrationService::class);
        $this->withToken($token)->postJson('/api/phone/register', ['nickname' => 'P1', 'sims' => [
            ['slot' => 1, 'number' => '01711000001'], ['slot' => 2, 'number' => '01811000002'],
        ]]);
        $sim1 = $phones->saveSim($agent, 1, ['msisdn' => '01711000001', 'operator' => 'gp'], $admin);
        $sim2 = $phones->saveSim($agent, 2, ['msisdn' => '01811000002', 'operator' => 'robi'], $admin);
        $bkash = Service::where('code', 'bkash')->sole();
        $a1 = AgentSimService::create(['agent_sim_id' => $sim1->id, 'service_id' => $bkash->id, 'pin' => '12345', 'is_active' => true]);
        $a2 = AgentSimService::create(['agent_sim_id' => $sim2->id, 'service_id' => $bkash->id, 'pin' => '54321', 'is_active' => true]);

        // The phone is "connected" (no real WebSocket server in tests).
        $this->app->instance(\App\Services\Agents\PhoneConnections::class, new class([$agent->id]) extends \App\Services\Agents\PhoneConnections {
            public function __construct(private array $ids) {}

            public function connectedIds(): ?array
            {
                return $this->ids;
            }
        });

        return [$agent, $token, $bkash, $a1, $a2];
    }

    public function test_router_picks_the_account_with_enough_balance(): void
    {
        [, , $bkash, $a1, $a2] = $this->phoneWithTwoBkashAccounts();
        $this->seed(\Database\Seeders\ProductSeeder::class);
        $dpdc = \App\Models\Product::where('code', 'dpdc_prepaid')->sole();
        \App\Models\ServiceAction::create(['service_id' => $bkash->id, 'product_id' => $dpdc->id, 'code' => 'dpdc', 'name' => 'DPDC', 'steps' => [], 'rules' => [], 'requires_pin' => true]);

        $a1->setBalance(200, 'manual');
        $a2->setBalance(1000, 'manual');
        $router = app(\App\Services\Routing\ServiceRouter::class);

        $result = $router->candidates($dpdc, 500);
        $this->assertSame([$a2->id], $result['ready']->pluck('account.id')->all());
        $this->assertSame($a1->id, $result['blocked']->sole()['account']->id);
        $this->assertStringContainsString('Low balance', $result['blocked']->sole()['reasons'][0]);

        // Both can do 100; the richer one goes first.
        $this->assertSame([$a2->id, $a1->id], $router->candidates($dpdc, 100)['ready']->pluck('account.id')->all());

        // A missing PIN blocks the account.
        $a2->forceFill(['pin' => null])->save();
        $this->assertSame([$a1->id], $router->candidates($dpdc, 100)['ready']->pluck('account.id')->all());
    }

    public function test_mobile_recharge_action_can_be_limited_to_operators(): void
    {
        [, , $bkash] = $this->phoneWithTwoBkashAccounts();
        $this->seed(\Database\Seeders\ProductSeeder::class);
        $recharge = \App\Models\Product::where('code', 'mobile_recharge')->sole();
        \App\Models\ServiceAction::create(['service_id' => $bkash->id, 'product_id' => $recharge->id, 'code' => 'recharge', 'name' => 'Recharge', 'operators' => ['gp', 'robi'], 'steps' => [], 'rules' => []]);
        $router = app(\App\Services\Routing\ServiceRouter::class);

        $this->assertCount(2, $router->candidates($recharge, 50, 'gp')['ready']);
        $this->assertCount(0, $router->candidates($recharge, 50, 'teletalk')['ready']);
    }

    public function test_phone_reports_balance_over_http_and_socket(): void
    {
        [$agent, $token, , $a1, $a2] = $this->phoneWithTwoBkashAccounts();

        $this->withToken($token)->postJson('/api/phone/balance', ['slot' => 1, 'wallet' => 'bkash', 'balance' => 1500.5])
            ->assertOk()->assertJson(['balance' => '1500.50']);
        $this->withToken($token)->postJson('/api/phone/balance', ['slot' => 1, 'wallet' => 'nagad', 'balance' => 10])->assertNotFound();
        $this->assertSame('app', $a1->fresh()->balance_source);

        app(\App\Services\Agents\AgentMessenger::class)->receive($agent, 'app-balance', ['slot' => 2, 'wallet' => 'bkash', 'balance' => '820']);
        $this->assertSame('820.00', $a2->fresh()->balance);

        $this->withToken($token)->getJson('/api/phone/config')->assertOk()
            ->assertJsonPath('sims.0.services.0.balance', '1500.50');
    }

    public function test_admin_sets_balance_and_checks_who_can_do_a_service(): void
    {
        [$agent, , $bkash, $a1] = $this->phoneWithTwoBkashAccounts();
        $admin = User::role('superadmin')->first();
        $this->seed(\Database\Seeders\ProductSeeder::class);
        $dpdc = \App\Models\Product::where('code', 'dpdc_prepaid')->sole();

        Livewire::actingAs($admin)->test(AgentDetail::class, ['agent' => $agent])
            ->call('openServices', $a1->agent_sim_id)
            ->call('editAssignment', $a1->id)
            ->set('assignBalance', '750')
            ->call('saveAssignment')->assertHasNoErrors();
        $this->assertSame('750.00', $a1->fresh()->balance);
        $this->assertSame('manual', $a1->fresh()->balance_source);

        Livewire::actingAs($admin)->test(\App\Livewire\Admin\Services\ServiceList::class)
            ->call('openActions', $bkash->id)
            ->set('actionCode', 'dpdc')->set('actionName', 'DPDC bill')
            ->set('actionProductId', (string) $dpdc->id)
            ->set('actionSteps', '[{"action":"dial","value":"*247#"}]')
            ->call('saveAction')->assertHasNoErrors();

        Livewire::actingAs($admin)->test(\App\Livewire\Admin\Services\ProductList::class)
            ->call('openCheck', $dpdc->id)
            ->set('checkAmount', '500')
            ->assertSee('will be used')
            ->assertSee('balance unknown');   // SIM 2's account has no balance yet
    }

    // ── SMS from a shop SIM ─────────────────────────────────────────────

    public function test_admin_sends_sms_from_a_sim_and_phone_reports_status(): void
    {
        [$agent, $token, , $a1] = $this->phoneWithTwoBkashAccounts();
        $admin = User::role('superadmin')->first();
        $sim = $a1->sim;

        Livewire::actingAs($admin)->test(AgentDetail::class, ['agent' => $agent])
            ->call('openSms', $sim->id)
            ->set('smsTo', '01999000111')->set('smsText', 'Hello from the shop')
            ->call('sendSms')->assertHasNoErrors();

        $message = \App\Models\AgentMessage::where('type', 'sms.send')->sole();
        $this->assertSame(['slot' => 1, 'to' => '+8801999000111', 'text' => 'Hello from the shop'], $message->payload);

        $log = \App\Models\SmsLog::sole();
        $this->assertSame('shop_phone', $log->driver_key);
        $this->assertSame('queued', $log->status);
        $this->assertSame($message->msg_id, $log->message_id);

        app(\App\Services\Agents\AgentMessenger::class)->receive($agent, 'app-sms-status', ['msg_id' => $message->msg_id, 'status' => 'sent']);
        $this->assertSame('sent', $log->fresh()->status);
        $this->assertNotNull($log->fresh()->sent_at);
    }

    public function test_sms_gateway_uses_a_connected_sim_with_sms_on(): void
    {
        [$agent, , , $a1, $a2] = $this->phoneWithTwoBkashAccounts();
        $driver = new \App\Sms\Drivers\ShopPhoneDriver();

        $this->assertFalse($driver->send(new \App\Sms\DTO\SmsMessage('+8801999000111', 'x'))->success, 'no SIM has SMS on yet');

        $a2->sim->update(['sms_enabled' => true]);
        $response = $driver->send(new \App\Sms\DTO\SmsMessage('+8801999000111', 'OTP 1234'));
        $this->assertTrue($response->success);
        $this->assertSame('queued', $response->status);
        $this->assertSame(2, \App\Models\AgentMessage::where('type', 'sms.send')->sole()->payload['slot']);

        // An unmatched SIM can't send.
        $a2->sim->update(['match_status' => \App\Models\AgentSim::MISMATCH]);
        $this->assertFalse($driver->send(new \App\Sms\DTO\SmsMessage('+8801999000111', 'x'))->success);
    }

    public function test_all_sims_page_lists_sims_with_balances_and_sends_sms(): void
    {
        [$agent, , , $a1] = $this->phoneWithTwoBkashAccounts();
        $admin = User::role('superadmin')->first();
        $a1->setBalance(1234, 'manual');

        $this->actingAs($admin)->get(route('admin.agents.sims'))->assertOk()
            ->assertSee('+8801711000001')->assertSee('+8801811000002')->assertSee('1,234.00');

        Livewire::actingAs($admin)->test(\App\Livewire\Admin\Agents\SimList::class)
            ->set('filter', 'sms')->assertDontSee('+8801711000001')
            ->set('filter', '')
            ->call('toggleSms', $a1->agent_sim_id)
            ->call('openSms', $a1->agent_sim_id)
            ->set('smsTo', '01999000111')->set('smsText', 'Hi')
            ->call('sendSms')->assertHasNoErrors();

        $this->assertTrue($a1->sim->fresh()->sms_enabled);
        $this->assertSame('queued', \App\Models\SmsLog::sole()->status);
    }

    // ── Review fixes ────────────────────────────────────────────────────

    public function test_router_respects_service_min_and_max_amount(): void
    {
        [, , $bkash] = $this->phoneWithTwoBkashAccounts();
        $this->seed(\Database\Seeders\ProductSeeder::class);
        $recharge = \App\Models\Product::where('code', 'mobile_recharge')->sole();   // 10 – 1000
        \App\Models\ServiceAction::create(['service_id' => $bkash->id, 'product_id' => $recharge->id, 'code' => 'recharge', 'name' => 'Recharge', 'steps' => [], 'rules' => []]);
        $router = app(\App\Services\Routing\ServiceRouter::class);

        $this->assertCount(2, $router->candidates($recharge, 50, 'gp')['ready']);
        $this->assertCount(2, $router->candidates($recharge, 5, 'gp')['ready']);   // the minimum is checked on the customer panel only
        $this->assertStringContainsString('Above maximum', $router->candidates($recharge, 5000, 'gp')['blocked'][0]['reasons'][0]);
    }

    public function test_switching_an_account_to_another_wallet_drops_the_old_pin(): void
    {
        [$agent, , , $a1] = $this->phoneWithTwoBkashAccounts();
        $admin = User::role('superadmin')->first();
        $nagad = Service::where('code', 'nagad')->sole();   // needs a 4-digit PIN

        $page = fn () => Livewire::actingAs($admin)->test(AgentDetail::class, ['agent' => $agent])
            ->call('openServices', $a1->agent_sim_id)->call('editAssignment', $a1->id)->set('assignServiceId', (string) $nagad->id);

        $page()->call('saveAssignment')->assertHasErrors('assignPin');   // bKash PIN must not carry over
        $this->assertSame('12345', $a1->fresh()->pin);

        $page()->set('assignPin', '1111')->call('saveAssignment')->assertHasNoErrors();
        $this->assertSame('1111', $a1->fresh()->pin);
        $this->assertSame($nagad->id, $a1->fresh()->service_id);
    }

    public function test_add_sim_cannot_overwrite_a_registered_slot(): void
    {
        [$agent] = $this->phoneWithTwoBkashAccounts();
        $admin = User::role('superadmin')->first();

        Livewire::actingAs($admin)->test(AgentDetail::class, ['agent' => $agent])
            ->call('openSim')->set('simSlot', 1)->set('simMsisdn', '01700000000')
            ->call('saveSim')->assertHasErrors('simSlot');

        $this->assertSame('+8801711000001', \App\Models\AgentSim::where('slot', 1)->sole()->msisdn);
    }

    public function test_sms_to_an_offline_phone_fails_right_away(): void
    {
        [, , , $a1] = $this->phoneWithTwoBkashAccounts();
        $this->app->instance(\App\Services\Agents\PhoneConnections::class, new class extends \App\Services\Agents\PhoneConnections {
            public function connectedIds(): ?array
            {
                return [];
            }
        });

        $response = (new \App\Sms\Drivers\ShopPhoneDriver())->send(new \App\Sms\DTO\SmsMessage('+8801999000111', 'x', meta: ['agent_sim_id' => $a1->agent_sim_id]));
        $this->assertFalse($response->success);
        $this->assertSame('phone_offline', $response->errorCode);
        $this->assertSame(0, \App\Models\AgentMessage::count());
    }

    public function test_sms_the_phone_never_got_is_marked_failed(): void
    {
        [, , , $a1] = $this->phoneWithTwoBkashAccounts();
        config(['agents.messaging.ack_timeout_seconds' => 10, 'agents.messaging.max_attempts' => 1]);
        app(\App\Sms\SmsManager::class)->sendNow(new \App\Sms\DTO\SmsMessage('01999000111', 'x', meta: ['agent_sim_id' => $a1->agent_sim_id]), 'shop_phone');
        $this->assertSame('queued', \App\Models\SmsLog::sole()->status);

        $this->travel(11)->seconds();
        app(\App\Services\Agents\AgentMessenger::class)->retryUnacked();

        $this->assertSame('failed', \App\Models\SmsLog::sole()->status);
    }

    public function test_sms_status_that_arrives_before_the_log_is_kept(): void
    {
        [$agent] = $this->phoneWithTwoBkashAccounts();
        $msgId = (string) Str::uuid();

        app(\App\Services\Agents\AgentMessenger::class)->receive($agent, 'app-sms-status', ['msg_id' => $msgId, 'status' => 'sent']);
        $log = \App\Models\SmsLog::create(['driver_key' => 'shop_phone', 'to' => '+8801999000111', 'message' => 'x', 'status' => 'queued', 'message_id' => $msgId]);

        $this->assertSame('sent', $log->fresh()->status);
    }

    public function test_phone_forwards_received_sms_to_the_inbox(): void
    {
        [$agent, $token] = $this->phoneWithTwoBkashAccounts();
        $admin = User::role('superadmin')->first();
        $messenger = app(\App\Services\Agents\AgentMessenger::class);

        $messenger->receive($agent, 'app-sms', ['id' => 'a1', 'slot' => 1, 'from' => 'bKash', 'body' => 'You have received Tk 500. TrxID ABC123', 'received_at' => 1764720000000]);
        $messenger->receive($agent, 'app-sms', ['id' => 'a1', 'slot' => 1, 'from' => 'bKash', 'body' => 'You have received Tk 500. TrxID ABC123']);   // re-sent

        $this->withToken($token)->postJson('/api/phone/sms', ['messages' => [
            ['id' => 'b1', 'slot' => 2, 'from' => 'GP', 'body' => 'Your balance is Tk 20'],
            ['id' => 'a1', 'slot' => 1, 'from' => 'bKash', 'body' => 'dup'],
        ]])->assertOk();

        $this->assertSame(2, \App\Models\PhoneSms::count());
        $first = \App\Models\PhoneSms::where('app_sms_id', 'a1')->sole();
        $this->assertSame(\App\Models\AgentSim::where('slot', 1)->value('id'), $first->agent_sim_id);
        $this->assertSame(1764720000, $first->received_at->timestamp);
        $this->assertSame(0, \App\Models\AgentMessage::where('type', 'app-sms')->count(), 'kept in the inbox, not the message log');

        $this->actingAs($admin)->get(route('admin.agents.sms-inbox'))->assertOk()->assertSee('TrxID ABC123');
    }

    public function test_old_phone_messages_are_pruned(): void
    {
        [$agent] = $this->phoneWithTwoBkashAccounts();
        $messenger = app(\App\Services\Agents\AgentMessenger::class);
        $messenger->receive($agent, 'app-sent', ['x' => 1]);
        $this->travel(31)->days();
        $messenger->receive($agent, 'app-sent', ['x' => 2]);

        $this->artisan('agents:prune-messages')->assertSuccessful();
        $this->assertSame(1, \App\Models\AgentMessage::count());
    }

    // ── SMS inbox: duplicates + conversations ───────────────────────────

    public function test_same_sms_is_recognised_without_the_phone_id(): void
    {
        [$agent] = $this->phoneWithTwoBkashAccounts();
        $sms = app(\App\Services\Agents\IncomingSms::class);
        $one = ['slot' => 1, 'from' => 'bKash', 'body' => "Cash In Tk 500.00  TrxID AB12CD34", 'received_at' => 1764720000];

        $this->assertSame('stored', $sms->record($agent, ['id' => 'x1'] + $one)['status']);
        // App reinstalled: new id, same SMS (spacing differs) → duplicate.
        $this->assertSame('duplicate', $sms->record($agent, ['id' => 'y9', 'body' => "Cash In Tk 500.00 TrxID AB12CD34"] + $one)['status']);
        // No id at all → duplicate by content + time.
        $this->assertSame('duplicate', $sms->record($agent, $one)['status']);
        // Same text, received later → a new SMS.
        $this->assertSame('stored', $sms->record($agent, ['received_at' => 1764720600] + $one)['status']);

        $this->assertSame(2, \App\Models\PhoneSms::count());
    }

    public function test_sms_without_time_is_a_duplicate_only_within_ten_minutes(): void
    {
        [$agent] = $this->phoneWithTwoBkashAccounts();
        $sms = app(\App\Services\Agents\IncomingSms::class);
        $one = ['slot' => 1, 'from' => 'GP', 'body' => 'Your balance is Tk 20'];

        $this->assertSame('stored', $sms->record($agent, $one)['status']);
        $this->assertSame('duplicate', $sms->record($agent, $one)['status']);
        $this->travel(11)->minutes();
        $this->assertSame('stored', $sms->record($agent, $one)['status']);
        $this->assertSame('invalid', $sms->record($agent, ['from' => 'GP', 'body' => ' '])['status']);
    }

    public function test_sms_api_reports_stored_and_duplicate_per_message(): void
    {
        [, $token] = $this->phoneWithTwoBkashAccounts();

        $this->withToken($token)->postJson('/api/phone/sms', ['messages' => [
            ['id' => 'm1', 'slot' => 1, 'from' => 'bKash', 'body' => 'one', 'received_at' => 1764720000],
            ['id' => 'm1', 'slot' => 1, 'from' => 'bKash', 'body' => 'one', 'received_at' => 1764720000],
            ['id' => 'm2', 'slot' => 1, 'from' => 'bKash', 'body' => 'two', 'received_at' => 1764720005],
        ]])->assertOk()->assertJson([
            'stored' => 2,
            'duplicates' => 1,
            'results' => [['id' => 'm1', 'status' => 'stored'], ['id' => 'm1', 'status' => 'duplicate'], ['id' => 'm2', 'status' => 'stored']],
        ]);
    }

    public function test_inbox_groups_conversations_and_marks_them_read(): void
    {
        [$agent] = $this->phoneWithTwoBkashAccounts();
        $admin = User::role('superadmin')->first();
        $sms = app(\App\Services\Agents\IncomingSms::class);
        $sms->record($agent, ['slot' => 1, 'from' => 'bKash', 'body' => 'You have received Tk 500.00 from 01711. TrxID ABC12345', 'received_at' => 1764720000]);
        $sms->record($agent, ['slot' => 1, 'from' => 'bKash', 'body' => 'Cash Out Tk 200 TrxID ZZZ99999', 'received_at' => 1764720100]);
        $sms->record($agent, ['slot' => 2, 'from' => 'Robi', 'body' => 'Balance Tk 15', 'received_at' => 1764720200]);
        $key = \App\Models\PhoneSms::makeConversationKey($agent->id, 1, 'bKash');

        $page = Livewire::actingAs($admin)->test(\App\Livewire\Admin\Agents\SmsInbox::class)
            ->assertSee('bKash')->assertSee('Robi')->assertSee('2 SMS');
        $this->assertSame(3, \App\Models\PhoneSms::whereNull('read_at')->count());

        $page->call('openConversation', $key)
            ->assertSee('TrxID ABC12345')->assertSee('৳500.00')->assertSee('TrxID ZZZ99999');
        $this->assertSame(1, \App\Models\PhoneSms::whereNull('read_at')->count(), 'only the Robi SMS is still unread');

        Livewire::actingAs($admin)->test(\App\Livewire\Admin\Agents\SmsInbox::class, ['tab' => 'all'])
            ->assertSee('Balance Tk 15')
            ->call('markAllRead');
        $this->assertSame(0, \App\Models\PhoneSms::whereNull('read_at')->count());
    }

    public function test_inbox_keeps_the_receiving_number_and_filters_by_it_and_by_date(): void
    {
        [$agent] = $this->phoneWithTwoBkashAccounts();
        $admin = User::role('superadmin')->first();
        $sms = app(\App\Services\Agents\IncomingSms::class);
        $sms->record($agent, ['slot' => 1, 'from' => 'bKash', 'body' => 'to sim one', 'received_at' => '2026-11-01 10:00:00']);
        $sms->record($agent, ['slot' => 2, 'from' => 'bKash', 'body' => 'to sim two', 'received_at' => '2026-11-20 10:00:00']);
        $sms->record($agent, ['from' => 'GP', 'body' => 'no slot but app said', 'to' => '01555000000', 'received_at' => '2026-11-21 10:00:00']);

        $this->assertSame(['+8801711000001', '+8801811000002', '+8801555000000'], \App\Models\PhoneSms::orderBy('id')->pluck('receiver')->all());

        // The SIM changes later — old SMS keep the number they arrived on.
        \App\Models\AgentSim::where('slot', 1)->update(['msisdn' => '+8801700000000']);
        $this->assertSame('+8801711000001', \App\Models\PhoneSms::where('body', 'to sim one')->value('receiver'));

        $inbox = fn (array $params) => Livewire::actingAs($admin)->test(\App\Livewire\Admin\Agents\SmsInbox::class, ['tab' => 'all'] + $params);

        $inbox(['number' => '+8801811000002'])->assertSee('to sim two')->assertDontSee('to sim one')->assertSee('To +8801811000002');
        $inbox(['dateFrom' => '2026-11-15'])->assertSee('to sim two')->assertSee('no slot but app said')->assertDontSee('to sim one');
        $inbox(['dateFrom' => '2026-11-01', 'dateTo' => '2026-11-01'])->assertSee('to sim one')->assertDontSee('to sim two');
        $inbox(['dateTo' => 'not-a-date'])->assertSee('to sim one')->assertSee('to sim two');   // bad input = no limit
    }
}
