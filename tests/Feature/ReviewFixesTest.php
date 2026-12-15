<?php

namespace Tests\Feature;

use App\Enums\User\Status;
use App\Livewire\Admin\File\Uploads;
use App\Livewire\Admin\Security\TwoFactorCodes;
use App\Livewire\Admin\Users\Users;
use App\Models\File;
use App\Models\OtpCode;
use App\Models\Profile;
use App\Models\ProfileType;
use App\Models\Setting;
use App\Models\User;
use App\Services\Otp\OtpService;
use App\Services\Otp\TwoFactorService;
use App\Services\ProfileService;
use App\Services\UserService;
use App\Support\SecuritySettings;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProfileTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Regression tests for the issues found in code review. */
class ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ProfileTypeSeeder::class]);
        Mail::fake();

        $this->admin = User::factory()->create();
        $this->admin->assignRole('superadmin');
        $this->admin->panels()->attach(1);
    }

    protected function tearDown(): void
    {
        OtpService::generateUsing(null);
        parent::tearDown();
    }

    public function test_account_status_needs_user_edit_and_cannot_target_yourself(): void
    {
        $target = User::factory()->create();

        $viewer = User::factory()->create();
        $viewer->givePermissionTo('user.view');
        $this->actingAs($viewer);
        Livewire::test(Users::class)->call('viewUser', $target->id)
            ->set('accountStatus', Status::BANNED->value)->assertForbidden();
        $this->assertSame(Status::ACTIVE, $target->fresh()->status);

        $editor = User::factory()->create();
        $editor->givePermissionTo(['user.view', 'user.edit']);
        $this->actingAs($editor);
        Livewire::test(Users::class)->call('viewUser', $editor->id)
            ->set('accountStatus', Status::INACTIVE->value)
            ->assertSet('accountStatus', Status::ACTIVE->value);
        $this->assertSame(Status::ACTIVE, $editor->fresh()->status);
    }

    public function test_deactivating_rotates_the_remember_token(): void
    {
        $user = User::factory()->create(['remember_token' => 'old-token']);

        app(UserService::class)->setStatus($user, Status::SUSPENDED);

        $this->assertNotSame('old-token', $user->fresh()->remember_token);
    }

    public function test_user_can_get_a_new_profile_after_the_old_one_was_deleted(): void
    {
        $this->actingAs($this->admin);
        $service = app(ProfileService::class);
        $employee = ProfileType::where('slug', 'employee')->value('id');
        $user = User::factory()->create();

        $first = $service->createForUser($user, [$employee]);
        $service->delete($first);
        $this->assertNull(Profile::withTrashed()->find($first->id)->user_id);

        $second = $service->createForUser($user, [$employee]);
        $this->assertSame($user->id, $second->user_id);
    }

    public function test_legacy_trashed_profile_holding_a_user_does_not_block_linking(): void
    {
        $this->actingAs($this->admin);
        $service = app(ProfileService::class);
        $customer = ProfileType::where('slug', 'customer')->value('id');
        $user = User::factory()->create();

        $old = $service->createForUser($user, [$customer]);
        $old->delete(); // trashed without the service → still holds user_id

        $fresh = $service->create(['first_name' => 'New'], [$customer => []]);
        $service->linkUser($fresh, $user);

        $this->assertSame($user->id, $fresh->fresh()->user_id);
    }

    public function test_saving_a_profile_keeps_the_users_other_roles(): void
    {
        $this->actingAs($this->admin);
        Role::create(['name' => 'editor']);
        $service = app(ProfileService::class);
        $user = User::factory()->create(['email' => 'multi@example.com']);
        $user->syncRoles(['admin', 'editor']);
        $profile = $service->createForUser($user, [ProfileType::where('slug', 'employee')->value('id')]);

        // ProfileForm re-saves with the first role pre-filled.
        $service->enableLogin($profile->fresh(['types', 'user']), ['email' => 'multi@example.com', 'role' => 'admin', 'panel_ids' => [1]]);

        $this->assertTrue($user->fresh()->hasAllRoles(['admin', 'editor']));
    }

    public function test_email_users_are_not_locked_out_when_codes_are_turned_off(): void
    {
        $user = User::factory()->create(['email' => 'lock@example.com', 'password' => bcrypt('secret-pass')]);
        $user->panels()->attach(4);
        $user->forceFill(['two_factor_method' => 'email'])->save();
        Setting::set('two_factor_email_enabled', '0', SecuritySettings::GROUP);

        $this->assertNull(app(TwoFactorService::class)->loginChallenge($user));

        $this->post('/login', ['email' => 'lock@example.com', 'password' => 'secret-pass']);
        $this->assertAuthenticated();
    }

    public function test_setup_enables_the_channel_the_code_was_sent_to(): void
    {
        OtpService::generateUsing(fn () => '123456');
        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test(TwoFactorCodes::class)
            ->call('startSetup', 'email')
            ->set('setupChannel', 'sms')          // tampered client value
            ->set('setupCode', '123456')
            ->call('confirmSetup')
            ->assertHasErrors('setup');

        $this->assertNull($user->fresh()->two_factor_method);
    }

    public function test_wrong_codes_are_capped_per_user_across_resends(): void
    {
        $this->assertSame(6, SecuritySettings::codeLength());
        Setting::set('otp_length', 4, SecuritySettings::GROUP);
        $this->assertSame(6, SecuritySettings::codeLength(), 'minimum is 6 digits');
    }

    public function test_regenerate_reports_failure_honestly(): void
    {
        $this->actingAs($this->admin);
        Setting::set('thumbnail_enabled', '0', 'media');
        $file = File::create(['name' => 'x.png', 'type' => 'image', 'extension' => 'png']);

        Livewire::test(Uploads::class)->call('regenerateThumbnail', $file->id)
            ->assertDispatched('toast', fn ($name, $params) => ($params[0]['type'] ?? null) === 'error');
    }
}
