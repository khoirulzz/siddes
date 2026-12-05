<?php

use App\Services\VisitorStatisticsService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// No credential arguments or files: the parent supplies a synthetic profile on stdin.
try {
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    foreach ($input['environment'] as $key => $value) {
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }
    require dirname(__DIR__).'/server-bootstrap.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    Http::preventStrayRequests();
    $directory = realpath($input['directory']);
    if ($directory === false || dirname($directory) !== realpath(sys_get_temp_dir())
        || ! preg_match('/^siddes-visitor-concurrency-[a-f0-9]{24}$/D', basename($directory))
        || ! in_array($input['worker'], [0, 1], true)) {
        throw new RuntimeException('Invalid concurrency fixture directory');
    }
    DB::connection()->getPdo();
    $session = DB::scalar(
        DB::getDriverName() === 'pgsql'
            ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()'
    );
    touch($directory.'/ready-'.$input['worker']);
    $deadline = microtime(true) + 65;
    while (! is_file($directory.'/go')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Worker synchronization timeout');
        }
        usleep(10000);
    }
    $statistics = $app->make(VisitorStatisticsService::class);
    foreach ($input['identities'] as $identity) {
        $statistics->record($input['date'], hash('sha256', 'synthetic-visitor:'.$identity));
    }
    echo json_encode(['passed' => true, 'transaction_level' => DB::transactionLevel(), 'session_id' => $session]);
} catch (Throwable $error) {
    echo json_encode(['passed' => false, 'error_type' => $error::class, 'sqlstate' => (string) $error->getCode()]);
    exit(1);
}
