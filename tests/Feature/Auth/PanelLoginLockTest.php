<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Login page: Customer / Admin choice locks the session to that panel. */
class PanelLoginLockTest extends TestCase
{
    use RefreshDatabase;

    private User $both;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class]);

        // An account with both panels, so only the login choice decides.
        $this->both = User::factory()->create(['email' => 'both@example.com', 'password' => bcrypt('secret-pass')]);
        $this->both->assignRole('admin');
        $this->both->panels()->attach([1, 4]);
    }

    private function login(string $email, string $panel)
    {
        return $this->post('/login', ['email' => $email, 'password' => 'secret-pass', 'panel' => $panel]);
    }

    public function test_admin_login_cannot_open_customer_panel(): void
    {
        $this->login('both@example.com', 'admin')->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticated();

        $this->get(route('customer.home'))->assertRedirect(route('admin.dashboard'));
    }

    public function test_customer_login_cannot_open_admin_panel(): void
    {
        $this->login('both@example.com', 'customer')->assertRedirect(route('customer.home'));
        $this->assertAuthenticated();

        $this->get(route('admin.dashboard'))->assertRedirect(route('customer.home'));
        $this->get('/admin/users')->assertRedirect(route('customer.home'));
    }

    public function test_superadmin_is_locked_too(): void
    {
        $super = User::factory()->create(['email' => 'super@example.com', 'password' => bcrypt('secret-pass')]);
        $super->assignRole('superadmin');

        $this->login('super@example.com', 'customer')->assertRedirect(route('customer.home'));
        $this->get(route('admin.dashboard'))->assertRedirect(route('customer.home'));
    }

    public function test_login_refused_for_a_panel_the_account_lacks(): void
    {
        $customer = User::factory()->create(['email' => 'cust@example.com', 'password' => bcrypt('secret-pass')]);
        $customer->panels()->attach(4);

        $this->login('cust@example.com', 'admin')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_invalid_panel_value_is_refused(): void
    {
        $this->login('both@example.com', 'website')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_login_page_shows_panel_choice(): void
    {
        $this->get('/login')->assertOk()->assertSee('Customer Panel')->assertSee('Admin Panel');
    }
}
