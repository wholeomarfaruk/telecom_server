<?php

namespace Tests\Feature\Auth;

use App\Enums\User\Status;
use App\Livewire\Admin\Security\TwoFactorCodes;
use App\Livewire\Admin\Users\Users;
use App\Livewire\Auth\OtpChallenge;
use App\Models\OtpCode;
use App\Models\Setting;
use App\Models\SmsGatewayConfig;
use App\Models\User;
use App\Services\Otp\OtpException;
use App\Services\Otp\OtpService;
use App\Sms\DTO\SmsMessage;
use App\Sms\DTO\SmsResponse;
use App\Sms\SmsManager;
use App\Support\SecuritySettings;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class OtpTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class]);
        Mail::fake();
        OtpService::generateUsing(fn () => '123456');
    }

    protected function tearDown(): void
    {
        OtpService::generateUsing(null);
        parent::tearDown();
    }

    protected function userWith(?string $method, array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['email' => 'otp@example.com', 'password' => bcrypt('secret-pass')], $attrs));
        $user->forceFill(['two_factor_method' => $method])->save();
        $user->panels()->attach(4); // customer panel (login page default)

        return $user;
    }

    protected function fakeSms(?callable $assert = null): void
    {
        SmsGatewayConfig::create(['driver_key' => 'bulksmsbd', 'is_active' => true, 'timeout' => 30, 'retry_attempts' => 1]);

        $sms = Mockery::mock(SmsManager::class);
        $sms->shouldReceive('sendNow')->andReturnUsing(function (SmsMessage $m) use ($assert) {
            $assert && $assert($m);

            return SmsResponse::success('bulksmsbd');
        });
        $this->app->instance(SmsManager::class, $sms);
    }

    protected function startChallenge(User $user, string $channel = 'email'): void
    {
        session([
            'login.id' => $user->id,
            'login.remember' => false,
            'login.otp_channel' => $channel,
            'login.started_at' => now()->timestamp,
        ]);
    }

    /* ─────────────── Login flow ─────────────── */

    public function test_email_method_redirects_to_otp_challenge_instead_of_logging_in(): void
    {
        $user = $this->userWith('email');

        $this->post('/login', ['email' => 'otp@example.com', 'password' => 'secret-pass'])
            ->assertRedirect(route('two-factor.otp'));

        $this->assertGuest();
        $otp = OtpCode::where('user_id', $user->id)->sole();
        $this->assertSame('email', $otp->channel);
        $this->assertNotSame('123456', $otp->code_hash, 'codes must be stored hashed');
    }

    public function test_authenticator_app_users_keep_fortify_challenge_with_email_fallback(): void
    {
        $user = $this->userWith('totp');
        $user->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();

        $this->post('/login', ['email' => 'otp@example.com', 'password' => 'secret-pass'])
            ->assertRedirect(route('two-factor.login'));
        $this->assertSame(0, OtpCode::count());

        // "No access to your app?" → emailed code
        $this->get(route('two-factor.login'))->assertOk()->assertSee('Send a one-time code by email instead');
        $this->get(route('two-factor.otp', ['via' => 'email']))->assertOk();
        $this->assertSame('email', OtpCode::sole()->channel);

        // Fallback switched off → no emailed code for authenticator users
        Setting::set('two_factor_allow_fallback', '0', SecuritySettings::GROUP);
        $this->get(route('two-factor.login'))->assertDontSee('Send a one-time code by email instead');
    }

    public function test_wrong_password_never_sends_a_code(): void
    {
        $this->userWith('email');

        $this->post('/login', ['email' => 'otp@example.com', 'password' => 'wrong'])->assertSessionHasErrors('email');

        $this->assertSame(0, OtpCode::count());
    }

    public function test_users_without_two_factor_sign_in_directly(): void
    {
        $this->userWith(null);

        $this->post('/login', ['email' => 'otp@example.com', 'password' => 'secret-pass']);

        $this->assertAuthenticated();
    }

    public function test_correct_code_signs_in_and_is_single_use(): void
    {
        $user = $this->userWith('email');
        app(OtpService::class)->issue($user, OtpService::PURPOSE_LOGIN, 'email');
        $this->startChallenge($user);

        Livewire::test(OtpChallenge::class)
            ->set('code', '123 456')
            ->call('verify')
            ->assertHasNoErrors()
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull(OtpCode::first()->consumed_at);
        $this->assertFalse(app(OtpService::class)->verify($user, OtpService::PURPOSE_LOGIN, '123456'));
    }

    public function test_wrong_codes_are_limited(): void
    {
        $user = $this->userWith('email');
        app(OtpService::class)->issue($user, OtpService::PURPOSE_LOGIN, 'email');
        $this->startChallenge($user);

        $component = Livewire::test(OtpChallenge::class);
        for ($i = 0; $i < SecuritySettings::maxAttempts(); $i++) {
            $component->set('code', '000000')->call('verify')->assertHasErrors('code');
        }

        // Even the right code no longer works once the attempts are used up.
        $component->set('code', '123456')->call('verify')->assertHasErrors('code');
        $this->assertGuest();
        $this->assertTrue(app(OtpService::class)->needsNewCode($user, OtpService::PURPOSE_LOGIN));
    }

    public function test_expired_code_is_rejected(): void
    {
        $user = $this->userWith('email');
        app(OtpService::class)->issue($user, OtpService::PURPOSE_LOGIN, 'email');

        $this->travel(SecuritySettings::ttlMinutes() + 1)->minutes();

        $this->assertFalse(app(OtpService::class)->verify($user, OtpService::PURPOSE_LOGIN, '123456'));
    }

    public function test_resend_has_cooldown_and_new_code_replaces_old(): void
    {
        $user = $this->userWith('email');
        $service = app(OtpService::class);
        $service->issue($user, OtpService::PURPOSE_LOGIN, 'email');

        try {
            $service->issue($user, OtpService::PURPOSE_LOGIN, 'email');
            $this->fail('Cooldown not enforced');
        } catch (OtpException $e) {
            $this->assertSame('cooldown', $e->reason);
        }

        $this->travel(SecuritySettings::resendSeconds() + 1)->seconds();
        OtpService::generateUsing(fn () => '654321');
        $service->issue($user, OtpService::PURPOSE_LOGIN, 'email');

        $this->assertFalse($service->verify($user, OtpService::PURPOSE_LOGIN, '123456'), 'old code must stop working');
        $this->assertTrue($service->verify($user, OtpService::PURPOSE_LOGIN, '654321'));
    }

    public function test_sms_method_sends_to_international_number(): void
    {
        $sentTo = null;
        $this->fakeSms(function (SmsMessage $m) use (&$sentTo) { $sentTo = $m->to; });
        $this->userWith('sms', ['phone' => '01711000000', 'country_code' => '+880']);

        $this->post('/login', ['email' => 'otp@example.com', 'password' => 'secret-pass'])
            ->assertRedirect(route('two-factor.otp'));

        $this->assertSame('+8801711000000', $sentTo);
        $this->assertSame('sms', OtpCode::first()->channel);
    }

    public function test_sms_user_falls_back_to_email_when_sms_is_unavailable(): void
    {
        // No SMS gateway configured.
        $this->userWith('sms', ['phone' => '01711000000', 'country_code' => '+880']);

        $this->post('/login', ['email' => 'otp@example.com', 'password' => 'secret-pass'])
            ->assertRedirect(route('two-factor.otp'));

        $this->assertSame('email', OtpCode::first()->channel);
    }

    public function test_enforcement_challenges_admin_panel_users_without_a_method(): void
    {
        Setting::set('two_factor_enforce_admin', '1', SecuritySettings::GROUP);
        $user = $this->userWith(null);
        $user->panels()->attach(1); // admin panel

        $this->post('/login', ['email' => 'otp@example.com', 'password' => 'secret-pass', 'panel' => 'admin'])
            ->assertRedirect(route('two-factor.otp'));
        $this->assertGuest();
    }

    public function test_disabled_account_is_still_blocked_before_any_code(): void
    {
        $this->userWith('email', ['status' => Status::SUSPENDED]);

        $this->post('/login', ['email' => 'otp@example.com', 'password' => 'secret-pass'])->assertSessionHasErrors('email');

        $this->assertSame(0, OtpCode::count());
    }

    public function test_challenge_page_requires_a_pending_login(): void
    {
        $this->get(route('two-factor.otp'))->assertRedirect(route('login'));
    }

    public function test_challenge_page_renders_masked_destination(): void
    {
        $user = $this->userWith('email');
        app(OtpService::class)->issue($user, OtpService::PURPOSE_LOGIN, 'email');
        $this->startChallenge($user);

        $this->get(route('two-factor.otp'))->assertOk()->assertSee('ot***@ex***.com')->assertDontSee('otp@example.com');
    }

    /* ─────────────── Setup & admin ─────────────── */

    public function test_user_enables_email_codes_only_after_confirming_one(): void
    {
        $user = $this->userWith(null);
        $user->forceFill(['two_factor_secret' => encrypt('x'), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user);

        Livewire::test(TwoFactorCodes::class)
            ->call('startSetup', 'email')
            ->assertSet('setupChannel', 'email')
            ->set('setupCode', '999999')->call('confirmSetup')->assertHasErrors('setupCode')
            ->set('setupCode', '123456')->call('confirmSetup')->assertHasNoErrors();

        $user->refresh();
        $this->assertSame('email', $user->two_factor_method);
        $this->assertNull($user->two_factor_secret, 'authenticator app is replaced');
    }

    public function test_turning_off_requires_password(): void
    {
        $user = $this->userWith('email');
        $this->actingAs($user);

        Livewire::test(TwoFactorCodes::class)->set('password', 'nope')->call('disable')->assertHasErrors('password');
        $this->assertSame('email', $user->fresh()->two_factor_method);

        Livewire::test(TwoFactorCodes::class)->set('password', 'secret-pass')->call('disable')->assertHasNoErrors();
        $this->assertNull($user->fresh()->two_factor_method);
    }

    public function test_admin_can_reset_a_users_two_factor(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $admin->panels()->attach(1);
        $locked = $this->userWith('sms', ['email' => 'locked@example.com']);

        $this->actingAs($admin);
        Livewire::test(Users::class)->call('viewUser', $locked->id)->call('resetTwoFactor');

        $this->assertNull($locked->fresh()->two_factor_method);
    }

    public function test_security_settings_and_account_settings_pages_render(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $admin->panels()->attach(1);
        $this->actingAs($admin);

        $this->get(route('admin.settings'))->assertOk()->assertSee('Two-step sign-in');
        Livewire::test(\App\Livewire\Admin\SiteSettings\SiteSettings::class)
            ->call('setGroup', 'security')
            ->assertSee('Two-Step Sign-in')
            ->set('otp_ttl_minutes', 10)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(10, SecuritySettings::ttlMinutes());
    }
}
