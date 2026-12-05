<?php

namespace Tests\Support;

use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

final class ServerConcurrency
{
    /** Child profiles only travel over stdin, never arguments, files or logs. */
    public static function run(string $workerPath, array $payload): array
    {
        if (! in_array(realpath(base_path('tests/server-bootstrap.php')), get_included_files(), true)
            || ! in_array(DB::getDriverName(), ['pgsql', 'mysql'], true)
            || DB::transactionLevel() !== 0) {
            throw new RuntimeException('Concurrency requires the guarded synthetic server profile.');
        }
        $environment = [];
        foreach (simplexml_load_file(base_path('phpunit.xml'))->php->env as $node) {
            $environment[(string) $node['name']] = (string) $node['value'];
        }
        $driver = DB::getDriverName();
        $connection = config('database.connections.'.$driver);
        foreach (['DB_CONNECTION' => $driver, 'DB_HOST' => '127.0.0.1',
            'DB_PORT' => (string) $connection['port'], 'DB_DATABASE' => $connection['database'],
            'DB_USERNAME' => $connection['username'], 'DB_PASSWORD' => $connection['password'],
            'DB_CHARSET' => $connection['charset'], 'DB_SSLMODE' => 'disable', 'DB_SSLROOTCERT' => '(null)',
            'MYSQL_ATTR_SSL_CA' => '(null)',
            'APP_CONFIG_CACHE' => 'bootstrap/cache/siddes-server-tests-config.php',
            'APP_ROUTES_CACHE' => 'bootstrap/cache/siddes-server-tests-routes.php',
        ] as $key => $value) {
            $environment[$key] = $value;
        }
        foreach (['SIDDES_TEST_TOKEN', 'SIDDES_TEST_SERVER_ID', 'SIDDES_TEST_DATA_DIR'] as $key) {
            $environment[$key] = (string) Env::get($key);
        }
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'siddes-letter-concurrency-'.bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        $processes = [];
        try {
            foreach ([0, 1] as $worker) {
                $process = new Process([PHP_BINARY, '-d', 'memory_limit=96M', base_path($workerPath)], base_path());
                $process->setInput(json_encode($payload + ['environment' => $environment,
                    'directory' => $directory, 'worker' => $worker], JSON_THROW_ON_ERROR));
                $process->setTimeout(120);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 60;
            while (! is_file($directory.'/ready-0') || ! is_file($directory.'/ready-1')) {
                foreach ($processes as $process) {
                    if (! $process->isRunning()) {
                        throw new RuntimeException('Letter worker exited before synchronization.');
                    }
                }
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Letter workers did not become ready.');
                }
                usleep(20000);
            }
            touch($directory.'/go');
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $result = json_decode($process->getOutput(), true);
                if (! $process->isSuccessful() || ! is_array($result) || empty($result['passed'])) {
                    // Avoid database error text/parameters, including credentials.
                    $state = is_array($result) ? preg_replace('/[^A-Z0-9]/', '', (string) ($result['sqlstate'] ?? '')) : '';
                    throw new RuntimeException('Letter worker failed: SQLSTATE '.substr($state, 0, 5));
                }
                $results[] = $result;
            }

            return $results;
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            foreach (['ready-0', 'ready-1', 'go'] as $file) {
                if (is_file($directory.'/'.$file)) {
                    unlink($directory.'/'.$file);
                }
            }
            rmdir($directory);
        }
    }
}
