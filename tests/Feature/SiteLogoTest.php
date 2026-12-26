<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Logos and favicon from Site Settings show up on the pages. */
class SiteLogoTest extends TestCase
{
    use RefreshDatabase;

    private function logo(string $key, string $path): void
    {
        $file = new File;
        $file->forceFill(['name' => basename($path)])->save();
        $file->items()->forceCreate(['file_id' => $file->id, 'type' => 'original', 'path' => $path]);
        Setting::set($key, (string) $file->id);
    }

    public function test_normal_logo_is_enough_everywhere(): void
    {
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class]);
        $this->get('/login')->assertOk()->assertSee('favicon.ico');

        $this->logo('site_logo', 'uploads/normal.webp');
        $this->logo('site_favicon', 'uploads/fav.webp');
        Setting::set('site_name', 'My Shop');

        $this->get('/login')->assertSee('uploads/normal.webp')->assertSee('uploads/fav.webp');

        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $this->actingAs($admin)->withSession(['auth_panel' => 'admin'])->get(route('admin.site-settings'))->assertOk()
            ->assertSee('My Shop</title>', false)->assertSee('uploads/fav.webp')
            ->assertSee('uploads/normal.webp" alt="My Shop"', false)
            ->assertSee('leading-tight">My Shop</span>', false);

        // The white logo is made for the dark sidebar: alone, no name beside it.
        $this->logo('site_logo_white', 'uploads/white.webp');
        $this->get(route('admin.site-settings'))->assertSee('uploads/white.webp" alt="My Shop"', false)
            ->assertDontSee('leading-tight">My Shop</span>', false);
    }

    public function test_missing_file_falls_back(): void
    {
        Setting::set('site_logo', '999');
        $this->assertNull(site_logo());
        $this->logo('site_logo_white', 'uploads/white.png');
        $this->assertStringEndsWith('uploads/white.png', site_logo());
    }
}
