<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Nobody opens an account by themselves: the admin adds customers and staff. */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_nobody_can_register(): void
    {
        config(['devices.approval.enabled' => false]);

        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'John Doe',
            'email' => 'test@example.com',
            'password' => 'password-123',
            'password_confirmation' => 'password-123',
        ])->assertNotFound();

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
        $this->get('/login')->assertOk();
    }
}
