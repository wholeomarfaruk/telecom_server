<?php

namespace Tests\Feature\Settings;

use App\Livewire\Admin\SiteSettings\SiteSettings;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Application + General were merged into one "General" tab. */
class GeneralSettingsTabTest extends TestCase
{
    use RefreshDatabase;

    public function test_general_tab_holds_identity_branding_version_and_maintenance(): void
    {
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class]);
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $admin->panels()->attach(1);
        $this->actingAs($admin);

        $this->get(route('admin.site-settings'))->assertOk()
            ->assertDontSee("setGroup('application')", false)
            ->assertSee('Short Name')->assertSee('Version Info')->assertSee('Maintenance Mode')->assertSee('Branding');

        // Short Name used to live on the Application tab, where Save ignored it.
        Livewire::test(SiteSettings::class)
            ->assertSet('activeGroup', 'general')
            ->set('site_name', 'Acme')
            ->set('site_short_name', 'ACM')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('ACM', Setting::get('site_short_name'));
    }
}
