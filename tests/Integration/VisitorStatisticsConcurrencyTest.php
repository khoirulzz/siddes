<?php

namespace Tests\Integration;

use App\Services\VisitorStatisticsService;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

// Explicit server-only suite: Run-PostgresTests.ps1 -Engine pgsql (or mysql)
// -TestFile tests/Integration/VisitorStatisticsConcurrencyTest.php
class VisitorStatisticsConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Must precede every destructive operation, even when invoked manually.
        $this->assertContains(realpath(base_path('tests/server-bootstrap.php')), get_included_files());
        $this->assertContains(DB::getDriverName(), ['pgsql', 'mysql']);
        $this->assertSame(0, DB::transactionLevel());
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public static function visitorScenarios(): array
    {
        return [
            'same browser on an uninitialized day' => [array_fill(0, 8, 'same'), array_fill(0, 8, 'same'), false, 1, 1],
            'different browsers initializing the same day' => [range(0, 7), range(8, 15), false, 16, 16],
            'overlapping browsers with historical aggregate' => [range(0, 7), range(0, 7), true, 1257, 8],
        ];
    }

    #[DataProvider('visitorScenarios')]
    public function test_independent_sessions_do_not_double_count_or_lose_increments(
        array $left, array $right, bool $existing, int $expectedVisitors, int $expectedDetails
    ): void {
        $date = '2026-10-01';
        if ($existing) {
            app(VisitorStatisticsService::class)->record($date, hash('sha256', 'synthetic-visitor:0'));
            DB::table('website_daily_stats')->where('visit_date', $date)->update(['visitors' => 1250]);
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

        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'siddes-visitor-concurrency-'.bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        $processes = [];
        try {
            foreach ([$left, $right] as $worker => $identities) {
                $process = new Process([PHP_BINARY, '-d', 'memory_limit=96M', base_path('tests/Support/visitor-statistics-worker.php')], base_path());
                $process->setInput(json_encode(['environment' => $environment, 'directory' => $directory,
                    'worker' => $worker, 'date' => $date, 'identities' => $identities], JSON_THROW_ON_ERROR));
                $process->setTimeout(120);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 60;
            while (! is_file($directory.'/ready-0') || ! is_file($directory.'/ready-1')) {
                foreach ($processes as $process) {
                    if (! $process->isRunning()) {
                        $this->fail('Visitor worker exited before synchronization.');
                    }
                }
                if (microtime(true) >= $deadline) {
                    $this->fail('Visitor workers did not become ready.');
                }
                usleep(20000);
            }
            touch($directory.'/go');
            $sessions = [];
            foreach ($processes as $process) {
                $process->wait();
                $failure = 'Visitor worker failed';
                $error = json_decode($process->getOutput(), true);
                if (is_array($error) && isset($error['error_type'], $error['sqlstate'])) {
                    $failure .= ': '.substr(preg_replace('/[^a-zA-Z0-9_]/', '', $error['error_type']), 0, 100)
                        .' / '.substr(preg_replace('/[^A-Z0-9]/', '', $error['sqlstate']), 0, 5);
                }
                $this->assertTrue($process->isSuccessful(), $failure);
                $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
                $this->assertTrue($result['passed']);
                $this->assertSame(0, $result['transaction_level']);
                $sessions[] = $result['session_id'];
            }
            $this->assertCount(2, array_unique($sessions));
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

        $this->assertSame($expectedVisitors, (int) DB::table('website_daily_stats')->where('visit_date', $date)->value('visitors'));
        $this->assertSame($expectedDetails, DB::table('website_visitor_days')->where('visit_date', $date)->count());
        $this->assertSame(1, DB::table('website_daily_stats')->count());
        $this->assertSame(0, DB::transactionLevel());
    }
}
