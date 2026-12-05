<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $connections = $this->app && $this->app->bound('db')
            ? $this->app->make('db')->getConnections()
            : [];

        try {
            // RefreshDatabase must finish its rollback callbacks first.
            parent::tearDown();
        } finally {
            foreach ($connections as $connection) {
                $connection->disconnect();
            }
        }
    }
}
