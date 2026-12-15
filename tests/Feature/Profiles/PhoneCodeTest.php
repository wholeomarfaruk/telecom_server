<?php

namespace Tests\Feature\Profiles;

use App\Jobs\SendNotificationChannelJob;
use App\Livewire\Admin\Profiles\ProfileForm;
use App\Livewire\Admin\Users\Users;
use App\Models\Country;
use App\Models\Profile;
use App\Models\ProfileType;
use App\Models\Setting;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Sms\SmsManager;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProfileTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class PhoneCodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ProfileTypeSeeder::class]);

        $bd = Country::create(['name' => 'Bangladesh', 'code' => 'BD', 'phone_code' => '+880', 'is_active' => true]);
        Country::create(['name' => 'United Kingdom', 'code' => 'GB', 'phone_code' => '+44', 'is_active' => true]);
        Setting::set('company_country_id', (string) $bd->id, 'company');

        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $admin->panels()->attach(1);
        $this->actingAs($admin);
    }

    public function test_forms_default_to_company_country_code(): void
    {
        $this->assertSame('+880', default_phone_code());

        Livewire::test(Users::class)->assertSet('newUserCountryCode', '+880');
        Livewire::test(ProfileForm::class)
            ->assertSet('country_code', '+880')
            ->assertSet('alt_country_code', '+880');
    }

    public function test_profile_saves_separate_alt_country_code(): void
    {
        $customer = ProfileType::where('slug', 'customer')->value('id');

        Livewire::test(ProfileForm::class)
            ->call('toggleType', $customer)
            ->set('first_name', 'Dual')
            ->set('phone', '01711000000')
            ->set('alt_country_code', '+44')
            ->set('alt_phone', '07911123456')
            ->call('save')
            ->assertHasNoErrors();

        $p = Profile::where('display_name', 'Dual')->first();
        $this->assertSame('+880', $p->country_code);
        $this->assertSame('+44', $p->alt_country_code);
        $this->assertSame('+8801711000000', $p->phoneE164());
        $this->assertSame('+44 07911123456', $p->fullAltPhone());
    }

    public function test_phone_requires_a_country_code_and_code_alone_is_not_stored(): void
    {
        $user = User::factory()->create(['phone' => null, 'country_code' => null]);

        Livewire::test(Users::class)
            ->call('viewUser', $user->id)
            ->set('editCountryCode', '')
            ->set('editPhone', '01711000000')
            ->call('updateUser')
            ->assertHasErrors(['editCountryCode']);

        // Default code prefilled but no number → nothing stored.
        Livewire::test(Users::class)
            ->call('viewUser', $user->id)
            ->set('editName', 'Renamed')
            ->call('updateUser')
            ->assertHasNoErrors();
        $this->assertNull($user->fresh()->country_code);
    }

    public function test_pages_with_phone_pickers_render(): void
    {
        foreach ([
            'admin.users',
            'admin.profile',
            'admin.profiles.create',
            'admin.site-settings',
            'admin.settings.advance.sms-configuration.dashboard',
            'admin.settings.advance.sms-configuration.configuration',
        ] as $route) {
            $this->get(route($route))->assertOk();
        }
    }

    public function test_notification_sms_is_sent_in_international_form(): void
    {
        $user = User::factory()->create(['phone' => '01711-000000', 'country_code' => '+880']);
        SmsTemplate::create(['key' => 'test_event', 'label' => 'Test', 'body' => 'Hello', 'is_active' => true]);

        $sms = Mockery::mock(SmsManager::class);
        $sms->shouldReceive('send')->once()
            ->with('+8801711000000', Mockery::any(), 'test_event')
            ->andReturn(\App\Sms\DTO\SmsResponse::success('log'));
        $this->app->instance(SmsManager::class, $sms);

        (new SendNotificationChannelJob('test_event', 'sms', $user))->handle();
    }
}
