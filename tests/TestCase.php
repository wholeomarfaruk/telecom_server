<?php

namespace Tests;

use App\Services\Shops\Shops;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Shops::flush();   // its per-request memo must not leak between tests
    }
}
