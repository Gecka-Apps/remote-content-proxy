<?php

declare(strict_types=1);

test('the cache store defaults to a driver that needs no migration', function (): void {
    // phpunit.xml sets CACHE_STORE; the config file is read with it removed
    // from every place the env() repository looks.
    $saved = [$_ENV['CACHE_STORE'] ?? null, $_SERVER['CACHE_STORE'] ?? null, getenv('CACHE_STORE')];
    unset($_ENV['CACHE_STORE'], $_SERVER['CACHE_STORE']);
    putenv('CACHE_STORE');

    try {
        $config = require base_path('config/cache.php');
    } finally {
        [$env, $server, $putenv] = $saved;
        if ($env !== null) {
            $_ENV['CACHE_STORE'] = $env;
        }
        if ($server !== null) {
            $_SERVER['CACHE_STORE'] = $server;
        }
        if ($putenv !== false) {
            putenv("CACHE_STORE={$putenv}");
        }
    }

    expect($config['default'])->toBe('file');
});
