<?php

namespace Tests\Feature\Profiles;

use App\Enums\User\Status;
use App\Livewire\Admin\Users\Users;
use App\Models\Profile;
use App\Models\ProfileType;
use App\Models\User;
use App\Services\ProfileService;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProfileTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UsersPageProfileTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ProfileTypeSeeder::class]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('superadmin');
        $this->admin->panels()->attach(1);
        $this->actingAs($this->admin);
    }

    protected function typeId(string $slug): int
    {
        return ProfileType::where('slug', $slug)->value('id');
    }

    public function test_users_page_shows_profile_codes_and_filters_by_profile(): void
    {
        $withProfile = User::factory()->create(['name' => 'Has Profile']);
        app(ProfileService::class)->createForUser($withProfile, [$this->typeId('employee')]);
        User::factory()->create(['name' => 'Plain Login']);

        $this->get(route('admin.users'))->assertOk()->assertSee('EMP-00001');

        Livewire::test(Users::class)
            ->set('filterProfile', 'employee')
            ->assertSee('Has Profile')
            ->assertDontSee('Plain Login')
            ->set('filterProfile', 'none')
            ->assertSee('Plain Login')
            ->assertDontSee('Has Profile');
    }

    public function test_add_user_can_create_linked_profile(): void
    {
        Livewire::test(Users::class)
            ->set('newUserName', 'Karim Staff')
            ->set('newUserEmail', 'karim@example.com')
            ->set('newUserPassword', 'password123')
            ->call('toggleNewUserProfileType', $this->typeId('employee'))
            ->call('registerUser')
            ->assertHasNoErrors();

        $profile = User::where('email', 'karim@example.com')->first()->profile;
        $this->assertNotNull($profile);
        $this->assertSame('EMP-00001', $profile->fresh('types')->codeFor('employee'));
    }

    public function test_view_modal_creates_links_and_unlinks_profiles(): void
    {
        $user = User::factory()->create(['phone' => '1711000000']);

        // Create from the modal
        Livewire::test(Users::class)
            ->call('viewUser', $user->id)
            ->call('createUserProfile')
            ->assertHasErrors(['profileTypeIds'])
            ->call('toggleProfileType', $this->typeId('customer'))
            ->call('createUserProfile')
            ->assertHasNoErrors();

        $profile = $user->fresh()->profile;
        $this->assertSame('1711000000', $profile->phone);

        // Unlink keeps the profile
        Livewire::test(Users::class)->call('viewUser', $user->id)->call('unlinkUserProfile');
        $this->assertNull($user->fresh()->profile);
        $this->assertNotNull(Profile::find($profile->id));

        // Link it back as an existing profile
        Livewire::test(Users::class)
            ->call('viewUser', $user->id)
            ->set('linkProfileId', (string) $profile->id)
            ->call('linkUserProfile')
            ->assertHasNoErrors();
        $this->assertSame($profile->id, $user->fresh()->profile->id);
    }

    public function test_account_status_blocks_sign_in_and_protects_superadmin(): void
    {
        $user = User::factory()->create(['email' => 'blocked@example.com', 'password' => bcrypt('password123')]);

        Livewire::test(Users::class)
            ->call('viewUser', $user->id)
            ->set('accountStatus', Status::SUSPENDED->value);

        $this->assertSame(Status::SUSPENDED, $user->fresh()->status);

        auth()->logout();
        $this->post('/login', ['email' => 'blocked@example.com', 'password' => 'password123'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($this->admin);
        Livewire::test(Users::class)
            ->call('viewUser', $this->admin->id)
            ->set('accountStatus', Status::INACTIVE->value)
            ->assertSet('accountStatus', Status::ACTIVE->value);
        $this->assertSame(Status::ACTIVE, $this->admin->fresh()->status);
    }

    public function test_editing_user_syncs_contact_fields_to_profile(): void
    {
        \App\Models\Country::create(['name' => 'Bangladesh', 'code' => 'BD', 'phone_code' => '+880', 'is_active' => true]);
        $user = User::factory()->create();
        app(ProfileService::class)->createForUser($user, [$this->typeId('employee')]);

        Livewire::test(Users::class)
            ->call('viewUser', $user->id)
            ->set('editCountryCode', '+880')
            ->set('editPhone', '1999888777')
            ->call('updateUser')
            ->assertHasNoErrors();

        $this->assertSame('1999888777', $user->fresh()->profile->phone);
        $this->assertSame('+880', $user->fresh()->profile->country_code);
    }
}
