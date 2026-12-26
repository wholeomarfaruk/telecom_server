<?php

namespace Tests\Feature;

use App\Livewire\Admin\Permissions\RoleCreate;
use App\Livewire\Admin\Users\Users;
use App\Models\User;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Shop staff sign in to the admin panel but can't open users, site settings, the log or uploads. */
class StaffAccessTest extends TestCase
{
    use RefreshDatabase;

    private const CLOSED = ['admin.users', 'admin.site-settings', 'admin.settings.countries', 'admin.settings.genders', 'admin.settings.currencies',
        'admin.settings.languages', 'admin.settings.languages.create', 'admin.company.print', 'admin.activity-log', 'admin.uploads'];

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class]);
        $this->owner = $this->person('superadmin');
    }

    private function person(?string $role = null, array $permissions = []): User
    {
        $u = User::factory()->create();
        $role && $u->assignRole($role);
        $permissions && $u->givePermissionTo($permissions);
        $u->panels()->attach(1);

        return $u;
    }

    public function test_staff_cannot_open_owner_pages_and_do_not_see_them_in_the_menu(): void
    {
        $this->actingAs($this->person('employee'));
        foreach (self::CLOSED as $name) {
            $this->get(route($name))->assertForbidden();
        }
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('href="' . route('admin.dashboard') . '"', false);
        $menu = $this->get(route('admin.transactions.pos'))->assertOk()->assertSee('href="' . route('admin.dashboard') . '"', false);
        foreach (['admin.users', 'admin.site-settings', 'admin.activity-log', 'admin.uploads', 'admin.roles.list', 'admin.permissions.panels', 'admin.settings.languages'] as $name) {
            $menu->assertDontSee('href="' . route($name) . '"', false);
        }

        $this->actingAs($this->owner);
        foreach (self::CLOSED as $name) {
            $this->get(route($name))->assertOk();
        }
        $menu = $this->get(route('admin.dashboard'))->assertOk();
        foreach (['admin.users', 'admin.site-settings', 'admin.activity-log', 'admin.uploads', 'admin.roles.list', 'admin.settings.languages'] as $name) {
            $menu->assertSee('href="' . route($name) . '"', false);
        }
    }

    public function test_seeing_users_is_not_changing_them(): void
    {
        $viewer = $this->person(null, ['user.view']);
        $this->actingAs($viewer);
        $fresh = fn () => Livewire::test(Users::class)->call('viewUser', $viewer->id);
        $fresh()->set('role_name', 'superadmin')->assertForbidden();
        $fresh()->set('editPassword', 'new-password')->call('updateUser')->assertForbidden();
        $fresh()->call('togglePanel', 2)->assertForbidden();
        $fresh()->call('deleteUser', $viewer->id)->assertForbidden();
        $fresh()->call('registerUser')->assertForbidden();
        $this->assertFalse($viewer->fresh()->hasRole('superadmin'));
    }

    public function test_only_a_superadmin_touches_a_superadmin(): void
    {
        $manager = $this->person(null, ['user.view', 'user.edit', 'user.create', 'user.role_assign']);
        $other = $this->person();
        $this->actingAs($manager);
        Livewire::test(Users::class)->call('viewUser', $this->owner->id)->set('editPassword', 'new-password')->call('updateUser')->assertForbidden();
        Livewire::test(Users::class)->call('viewUser', $this->owner->id)->call('resetTwoFactor')->assertForbidden();
        Livewire::test(Users::class)->call('viewUser', $other->id)->set('role_name', 'superadmin')->assertForbidden();
        Livewire::test(Users::class)->call('viewUser', $other->id)->set('role_name', 'employee')->assertOk();
        $this->assertTrue($other->fresh()->hasRole('employee'));
        Livewire::test(RoleCreate::class)->assertForbidden();

        $this->actingAs($this->owner);
        Livewire::test(Users::class)->call('viewUser', $other->id)->set('editName', 'Renamed')->call('updateUser')->assertHasNoErrors();
        $this->assertSame('Renamed', $other->fresh()->name);
    }
}
