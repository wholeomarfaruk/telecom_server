<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** db:seed on a system in use: adds what is missing, changes nothing the admin set. */
class SeedAgainTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeding_again_keeps_the_admins_changes(): void
    {
        $this->seed(DatabaseSeeder::class);
        $super = User::role('superadmin')->sole();
        $this->assertSame(['admin'], $super->panels()->pluck('slug')->all());

        Setting::where('key', 'company_name')->sole()->update(['value' => 'My Telecom']);
        Panel::where('slug', 'customer')->sole()->update(['name' => 'Shop front', 'is_active' => false]);
        Role::findByName('employee')->givePermissionTo('shop.manage');
        // A migration on the live server made this permission first, under another id.
        Permission::where('name', 'upload.manage')->sole()->delete();
        (new Permission)->forceFill(['id' => 500, 'name' => 'upload.manage', 'guard_name' => 'web'])->save();
        $super->update(['email' => 'owner@example.com']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame('My Telecom', Setting::where('key', 'company_name')->sole()->value);
        $this->assertSame(['Shop front', false], [Panel::where('slug', 'customer')->sole()->name, (bool) Panel::where('slug', 'customer')->sole()->is_active]);
        $this->assertTrue(Role::findByName('employee')->hasPermissionTo('shop.manage'));
        $this->assertSame(500, Permission::where('name', 'upload.manage')->sole()->id);
        $this->assertSame(1, User::count(), 'no second superadmin');
    }

    public function test_a_live_server_never_gets_the_password_password(): void
    {
        $this->app['env'] = 'production';
        config(['app.superadmin' => ['email' => 'boss@example.com', 'password' => null]]);
        $this->artisan('db:seed', ['--force' => true])->expectsOutputToContain('boss@example.com')->assertSuccessful();

        $user = User::where('email', 'boss@example.com')->sole();
        $this->assertFalse(\Illuminate\Support\Facades\Hash::check('password', $user->password));
        $this->assertTrue($user->hasRole('superadmin'));
    }
}
