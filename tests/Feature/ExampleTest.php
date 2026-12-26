<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_a_successful_response(): void
    {
        // No public website: "/" is the customer panel, so a guest signs in first.
        $this->get('/')->assertRedirect(route('login'));
        $this->get('/site')->assertRedirect('/');
        $this->get(route('login'))->assertOk();
    }
}
