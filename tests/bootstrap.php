<?php

// This profile permits only an in-process SQLite database. Server-engine tests
// need a separate guarded profile; never point this suite at a restored clone.
require dirname(__DIR__).'/vendor/autoload.php';

$expected = [
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'DB_URL' => '',
    'APP_CONFIG_CACHE' => 'bootstrap/cache/siddes-tests-config.php',
    'APP_ROUTES_CACHE' => 'bootstrap/cache/siddes-tests-routes.php',
];

foreach ($expected as $key => $value) {
    if (Illuminate\Support\Env::get($key) !== $value) {
        throw new RuntimeException('Unsafe test configuration: '.$key.'. Use the isolated phpunit.xml profile.');
    }
}

foreach (['APP_CONFIG_CACHE', 'APP_ROUTES_CACHE'] as $key) {
    if (file_exists(dirname(__DIR__).'/'.$expected[$key])) {
        throw new RuntimeException('Refusing to load a cached test application: '.$key.'.');
    }
}
