<?php

namespace Tests\Feature\Settings;

use App\Livewire\Admin\Advance\MediaSettings;
use App\Livewire\Admin\Profiles\ProfileTypes;
use App\Livewire\Admin\SiteSettings\SiteSettings;
use App\Models\User;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Clearing a number input must give a validation error, not a 500. */
class EmptyNumberFieldsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class]);
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $this->actingAs($admin);
    }

    public function test_security_numbers(): void
    {
        Livewire::test(SiteSettings::class)->call('setGroup', 'security')
            ->set('otp_length', '')->call('save')->assertHasErrors('otp_length');
    }

    public function test_media_numbers(): void
    {
        Livewire::test(MediaSettings::class)
            ->set('thumbnail_width', '')->call('save')->assertHasErrors('thumbnail_width');
    }

    public function test_profile_type_numbers(): void
    {
        Livewire::test(ProfileTypes::class)->call('create')
            ->set('name', 'Patient')->set('code_padding', '')->call('save')->assertHasErrors('code_padding');
    }
}
