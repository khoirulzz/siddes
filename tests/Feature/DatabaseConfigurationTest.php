<?php

namespace Tests\Feature;

use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Support\ConfigurationUrlParser;
use Tests\TestCase;

class DatabaseConfigurationTest extends TestCase
{
    public function test_postgres_defaults_to_server_verification_and_passes_ca_to_connector(): void
    {
        $config = $this->databaseConfiguration([
            'DB_SSLMODE' => null,
            'DB_SSLROOTCERT' => '/run/secrets/siddes-pg-ca.pem',
            'PGSSLROOTCERT' => '/unused-ca.pem',
        ])['connections']['pgsql'];

        $connector = new class extends PostgresConnector
        {
            public function dsn(array $config): string
            {
                return $this->getDsn($config);
            }
        };

        $dsn = $connector->dsn($config);
        $this->assertStringContainsString(';sslmode=verify-full', $dsn);
        $this->assertStringContainsString(';sslrootcert=/run/secrets/siddes-pg-ca.pem', $dsn);
        $this->assertStringNotContainsString('/unused-ca.pem', $dsn);
    }

    public function test_postgres_accepts_libpq_ca_variable_and_explicit_local_tls_mode(): void
    {
        $config = $this->databaseConfiguration([
            'DB_SSLMODE' => 'disable',
            'DB_SSLROOTCERT' => null,
            'PGSSLROOTCERT' => 'C:/synthetic/pgsql-ca.pem',
        ])['connections']['pgsql'];

        $this->assertSame('disable', $config['sslmode']);
        $this->assertSame('C:/synthetic/pgsql-ca.pem', $config['sslrootcert']);
    }

    public function test_database_url_overrides_fields_and_can_override_tls_options(): void
    {
        $config = $this->databaseConfiguration([
            'DB_SSLMODE' => 'verify-full',
            'DB_SSLROOTCERT' => '/synthetic-ca.pem',
            'DB_URL' => 'postgresql://test:test@127.0.0.1:15432/synthetic_url_test?sslmode=disable',
        ])['connections']['pgsql'];
        $resolved = (new ConfigurationUrlParser)->parseConfiguration($config);

        $this->assertSame('pgsql', $resolved['driver']);
        $this->assertSame('synthetic_url_test', $resolved['database']);
        $this->assertSame(15432, $resolved['port']);
        $this->assertSame('disable', $resolved['sslmode']);
        $this->assertSame('/synthetic-ca.pem', $resolved['sslrootcert']);
    }

    public function test_empty_ca_is_omitted_from_the_postgres_dsn(): void
    {
        $config = $this->databaseConfiguration([
            'DB_SSLMODE' => 'disable',
            'DB_SSLROOTCERT' => '',
            'PGSSLROOTCERT' => null,
        ])['connections']['pgsql'];
        $connector = new class extends PostgresConnector
        {
            public function dsn(array $config): string
            {
                return $this->getDsn($config);
            }
        };
        $this->assertNull($config['sslrootcert']);
        $this->assertStringNotContainsString(';sslrootcert=', $connector->dsn($config));
    }

    private function databaseConfiguration(array $overrides): array
    {
        $original = [];
        foreach ($overrides as $key => $value) {
            $original[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
                putenv($key.'='.$value);
            }
        }

        try {
            return require config_path('database.php');
        } finally {
            foreach ($original as $key => [$env, $server, $process]) {
                unset($_ENV[$key], $_SERVER[$key]);
                if ($env !== null) {
                    $_ENV[$key] = $env;
                }
                if ($server !== null) {
                    $_SERVER[$key] = $server;
                }
                putenv($process === false ? $key : $key.'='.$process);
            }
        }
    }
}
