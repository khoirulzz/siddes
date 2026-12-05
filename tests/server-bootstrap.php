<?php

require dirname(__DIR__).'/vendor/autoload.php';

use Illuminate\Support\Env;

// Run only on newly provisioned loopback instances. The application is not
// booted until the database's independent marker/instance identity is checked.
$expected = [
    'APP_ENV' => 'testing',
    'DB_HOST' => '127.0.0.1',
    'DB_URL' => '',
    'DB_SOCKET' => '',
    'DB_USERNAME' => 'migration_test',
    'APP_CONFIG_CACHE' => 'bootstrap/cache/siddes-server-tests-config.php',
    'APP_ROUTES_CACHE' => 'bootstrap/cache/siddes-server-tests-routes.php',
];

foreach ($expected as $key => $value) {
    if (Env::get($key) !== $value) {
        throw new RuntimeException('Unsafe server test configuration: '.$key.'.');
    }
}
foreach (['APP_CONFIG_CACHE', 'APP_ROUTES_CACHE'] as $key) {
    if (file_exists(dirname(__DIR__).'/'.$expected[$key])) {
        throw new RuntimeException('Refusing cached server test application: '.$key.'.');
    }
}

$engine = Env::get('DB_CONNECTION');
$port = (string) Env::get('DB_PORT');
$database = (string) Env::get('DB_DATABASE');
$token = (string) Env::get('SIDDES_TEST_TOKEN');
$password = (string) Env::get('DB_PASSWORD');
if (! in_array($engine, ['pgsql', 'mysql'], true)
    || $port !== ($engine === 'pgsql' ? '15432' : '14316')
    || ! preg_match('/^siddes_test_[a-f0-9]{16}$/D', $database)
    || ! preg_match('/^[a-f0-9]{32}$/D', $token)
    || strlen($password) < 32) {
    throw new RuntimeException('Unsafe server test identity or missing disposable credentials.');
}

try {
    $dsn = $engine === 'pgsql'
        ? "pgsql:host=127.0.0.1;port=15432;dbname={$database};sslmode=disable;connect_timeout=5"
        : "mysql:host=127.0.0.1;port=14316;dbname={$database};charset=utf8mb4";
    $pdo = new PDO($dsn, 'migration_test', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    if ($engine === 'pgsql') {
        $identity = $pdo->query("SELECT current_database() AS db, host(inet_server_addr()) AS host, inet_server_port() AS port, current_setting('server_version_num')::int AS version, shobj_description(oid,'pg_database') AS marker FROM pg_database WHERE datname=current_database()")->fetch(PDO::FETCH_ASSOC);
        $valid = $identity['db'] === $database && $identity['host'] === '127.0.0.1'
            && (int) $identity['port'] === 15432 && intdiv((int) $identity['version'], 10000) === 17
            && hash_equals('siddes-disposable-tests:'.$token, $identity['marker'] ?? '');
    } else {
        $identity = $pdo->query('SELECT DATABASE() AS db, @@port AS port, @@server_uuid AS server_id, @@datadir AS data_dir, VERSION() AS version')->fetch(PDO::FETCH_ASSOC);
        $valid = $identity['db'] === $database && (int) $identity['port'] === 14316
            && str_starts_with($identity['version'], '8.4.')
            && hash_equals((string) Env::get('SIDDES_TEST_SERVER_ID'), $identity['server_id'])
            && strtolower(rtrim(str_replace('\\', '/', $identity['data_dir']), '/'))
                === strtolower(rtrim(str_replace('\\', '/', (string) Env::get('SIDDES_TEST_DATA_DIR')), '/'));
    }
    if (! $valid) {
        throw new RuntimeException('Identity mismatch');
    }
    $pdo = null;
} catch (Throwable) {
    throw new RuntimeException('Disposable test database identity check failed; application was not booted.');
}
unset($password, $dsn, $token, $identity);
