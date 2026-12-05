<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DiagnosticTest extends TestCase
{
    public function test_diag_endpoint_forbidden_without_secret(): void
    {
        $response = $this->get('/diag-php2shell');
        $response->assertStatus(403);
    }

    public function test_diag_endpoint_returns_json_with_valid_secret(): void
    {
        config(['security.diag_secret' => 'supersecret123']);

        $response = $this->get('/diag-php2shell?token=supersecret123');

        $response->assertOk();
        $response->assertJsonStructure([
            'status',
            'timestamp',
            'php2shell' => [
                'cve_2026_109618',
                'cve_2026_109619',
            ],
            'php' => [
                'version',
                'major_branch',
                'is_patched',
            ],
            'ini',
            'extensions',
        ]);
    }

    #[DataProvider('databaseDrivers')]
    public function test_diag_checks_the_active_database_driver(string $connection, string $driver, string $expectedDriver, string $extension, ?string $url): void
    {
        config([
            'security.diag_secret' => 'synthetic-diagnostic-token',
            'database.default' => $connection,
            'database.connections.'.$connection.'.driver' => $driver,
            'database.connections.'.$connection.'.url' => $url,
        ]);

        $this->get('/diag-php2shell?token=synthetic-diagnostic-token')
            ->assertOk()
            ->assertJsonPath('database.driver', $expectedDriver)
            ->assertJsonPath('database.required_extension', $extension)
            ->assertJsonPath('extensions.'.$extension, extension_loaded($extension));
    }

    public static function databaseDrivers(): array
    {
        return [
            'mysql' => ['mysql', 'mysql', 'mysql', 'pdo_mysql', null],
            'postgresql' => ['pgsql', 'pgsql', 'pgsql', 'pdo_pgsql', null],
            'sqlite' => ['sqlite', 'sqlite', 'sqlite', 'pdo_sqlite', null],
            'url override' => ['mysql', 'mysql', 'pgsql', 'pdo_pgsql', 'postgresql://test:test@127.0.0.1/synthetic_test'],
        ];
    }
}

