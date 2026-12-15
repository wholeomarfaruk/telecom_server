<?php

namespace Tests\Feature\Auth;

use App\Livewire\Admin\Devices\Sessions;
use App\Models\User;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Admin → Devices → Signed-in sessions: log a session out remotely. */
class RemoteLogoutTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);

        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('superadmin');
        $this->admin->panels()->attach([1, 4]);
    }

    private function addSession(User $user, string $panel, string $id): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '10.0.0.5',
            'user_agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/120.0 Mobile Safari/537.36',
            'payload' => base64_encode(serialize(['_token' => 'x', 'auth_panel' => $panel])),
            'last_activity' => now()->getTimestamp(),
        ]);
    }

    public function test_admin_logs_out_own_customer_session_on_another_device(): void
    {
        $this->addSession($this->admin, 'customer', 'phone-session');
        $this->admin->forceFill(['remember_token' => 'old-token'])->saveQuietly();

        Livewire::actingAs($this->admin)->test(Sessions::class)
            ->assertSee('Customer')
            ->call('logout', 'phone-session');

        $this->assertDatabaseMissing('sessions', ['id' => 'phone-session']);
        // "Remember me" on that phone can't sign it back in.
        $this->assertNotSame('old-token', $this->admin->fresh()->remember_token);
    }

    public function test_log_out_all_sessions_of_a_user(): void
    {
        $customer = User::factory()->create();
        $customer->panels()->attach(4);
        $this->addSession($customer, 'customer', 'a');
        $this->addSession($customer, 'customer', 'b');
        $this->addSession($this->admin, 'admin', 'keep');

        Livewire::actingAs($this->admin)->test(Sessions::class)->call('logoutAll', $customer->id);

        $this->assertSame(['keep'], DB::table('sessions')->pluck('id')->all());
    }

    public function test_panel_filter(): void
    {
        $customer = User::factory()->create(['name' => 'Karim Customer']);
        $this->addSession($customer, 'customer', 'c');
        $staff = User::factory()->create(['name' => 'Rahim Staff']);
        $this->addSession($staff, 'admin', 'd');

        Livewire::actingAs($this->admin)->test(Sessions::class)
            ->set('panel', 'customer')
            ->assertSee('Karim Customer')->assertDontSee('Rahim Staff');
    }

    public function test_admin_cannot_log_out_a_superadmin(): void
    {
        $staff = User::factory()->create();
        $staff->assignRole('admin');
        $staff->panels()->attach(1);
        $this->addSession($this->admin, 'admin', 'super-session');

        $staff->givePermissionTo(['device.view', 'device.manage']);

        Livewire::actingAs($staff)->test(Sessions::class)->call('logout', 'super-session');

        $this->assertDatabaseHas('sessions', ['id' => 'super-session']);
    }

    public function test_user_without_permission_cannot_log_out(): void
    {
        $customer = User::factory()->create();
        $customer->panels()->attach(4);
        $this->addSession($this->admin, 'admin', 's');

        Livewire::actingAs($customer)->test(Sessions::class)->assertForbidden();
        $this->assertDatabaseHas('sessions', ['id' => 's']);
    }
}
