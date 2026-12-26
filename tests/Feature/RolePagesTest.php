<?php

namespace Tests\Feature;

use App\Livewire\Admin\Permissions\RoleCreate;
use App\Livewire\Admin\Permissions\RoleList;
use App\Models\Panel;
use App\Models\User;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Permissions → Roles: make, change and delete a role. */
class RolePagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_is_created_edited_and_deleted(): void
    {
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class]);
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $admin->panels()->attach(Panel::where('slug', 'admin')->value('id'));
        $this->actingAs($admin);

        $this->get(route('admin.roles.create'))->assertOk()->assertSee('Role Details');
        Livewire::test(RoleCreate::class)->set('name', 'Counter')
            ->call('toggleModule', ['role.view', 'role.create'])->call('save')
            ->assertHasNoErrors()->assertRedirect(route('admin.roles.list'));
        $role = Role::findByName('Counter');
        $this->assertEqualsCanonicalizing(['role.view', 'role.create'], $role->permissions->pluck('name')->all());

        $this->get(route('admin.roles.edit', $role->id))->assertOk()->assertSee('Update Role');
        Livewire::test(RoleCreate::class, ['id' => $role->id])->assertSet('name', 'Counter')
            ->set('name', 'Counter staff')->set('permissions', ['role.view'])->call('save')->assertHasNoErrors();
        $this->assertSame(['role.view'], Role::findByName('Counter staff')->permissions->pluck('name')->all());

        $this->get(route('admin.roles.list'))->assertOk()->assertSee('Counter staff');
        Livewire::test(RoleList::class)->call('deleteRole', $role->id);
        $this->assertNull(Role::find($role->id));
    }
}
