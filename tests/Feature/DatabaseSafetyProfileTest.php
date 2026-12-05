<?php

namespace Tests\Feature;

use Tests\TestCase;

class DatabaseSafetyProfileTest extends TestCase
{
    public function test_application_uses_the_connection_verified_before_bootstrap(): void
    {
        $driver = config('database.default');
        $config = config('database.connections.'.$driver);
        $this->assertSame(getenv('DB_CONNECTION'), $driver);
        $this->assertSame(getenv('DB_DATABASE'), $config['database']);
        $this->assertSame(getenv('DB_USERNAME'), $config['username'] ?? '');
        $this->assertSame('', $config['url'] ?? '');
    }
}
