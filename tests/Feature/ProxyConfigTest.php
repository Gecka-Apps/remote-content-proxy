<?php

declare(strict_types=1);

use App\Models\ApiKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

/**
 * Evaluate config/proxy.php with the given variables set the way phpdotenv
 * sets them from a .env file: raw strings in $_SERVER and $_ENV.
 *
 * @param array<string, string> $env
 * @return array<string, mixed>
 */
function proxyConfigFromEnv(array $env): array
{
    $saved = [];

    foreach ($env as $name => $value) {
        $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null];
        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
    }

    try {
        return require config_path('proxy.php');
    } finally {
        // phpunit.xml pins some of these variables for the whole run
        foreach ($saved as $name => [$server, $env]) {
            unset($_SERVER[$name], $_ENV[$name]);

            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
        }
    }
}

test('numeric and boolean values from .env reach the services typed', function (): void {
    Config::set('proxy', proxyConfigFromEnv([
        'PROXY_REQUIRE_API_KEY' => 'on',
        'PROXY_MAX_FILE_SIZE' => '1048576',
        'PROXY_MAX_VIDEO_SIZE' => '2097152',
        'PROXY_TIMEOUT' => '5',
        'PROXY_CONNECT_TIMEOUT' => '5',
        'PROXY_LOW_SPEED_LIMIT' => '500',
        'PROXY_LOW_SPEED_TIME' => '5',
        'PROXY_MAX_RETRIES' => '2',
        'PROXY_RATE_LIMIT_ENABLED' => 'off',
        'PROXY_RATE_LIMIT_MAX_REQUESTS' => '50',
        'PROXY_RATE_LIMIT_WINDOW' => '30',
        'PROXY_LOG_LEVEL' => 'minimal',
        'PROXY_LOG_FULL_URL' => '0',
        'PROXY_CACHE_ENABLED' => '0',
        'PROXY_CACHE_TTL' => '3600',
        'PROXY_CACHE_MAX_SIZE' => '1048576',
        'PROXY_CACHE_CLEANUP_THRESHOLD' => '80',
        'PROXY_CACHE_RESPECT_CLIENT_HEADERS' => 'false',
    ]));

    Http::fake([
        'example.com/*' => Http::response("\x89PNG\r\n\x1A\n" . random_bytes(50), 200, ['Content-Type' => 'image/png']),
    ]);

    $key = ApiKey::generate('Test')->getPlainKey();

    $this->withHeader('X-API-Key', $key)
        ->get('/i/' . base64url('https://example.com/image.png'))
        ->assertOk();

    expect(config('proxy.max_file_size'))->toBe(1048576)
        ->and(config('proxy.rate_limit.enabled'))->toBeFalse()
        ->and(config('proxy.cache.enabled'))->toBeFalse()
        ->and(config('proxy.logging.log_full_url_on_error'))->toBeFalse();
});

test('boolean values accept true/false, 1/0 and on/off', function (string $raw, bool $expected): void {
    $config = proxyConfigFromEnv([
        'PROXY_CACHE_ENABLED' => $raw,
        'PROXY_RATE_LIMIT_ENABLED' => $raw,
        'PROXY_LOG_FULL_URL' => $raw,
        'PROXY_CACHE_RESPECT_CLIENT_HEADERS' => $raw,
    ]);

    expect($config['cache']['enabled'])->toBe($expected)
        ->and($config['rate_limit']['enabled'])->toBe($expected)
        ->and($config['logging']['log_full_url_on_error'])->toBe($expected)
        ->and($config['cache']['respect_client_cache_headers'])->toBe($expected);
})->with([
    ['true', true],
    ['false', false],
    ['1', true],
    ['0', false],
    ['on', true],
    ['off', false],
    ['ON', true],
    ['Off', false],
]);

test('api key requirement fails closed', function (string $raw, bool $expected): void {
    expect(proxyConfigFromEnv(['PROXY_REQUIRE_API_KEY' => $raw])['require_api_key'])->toBe($expected);
})->with([
    'empty' => ['', true],
    'blank' => ['  ', true],
    'unparsable' => ['nope', true],
    'typo' => ['flase', true],
    'false' => ['false', false],
    'zero' => ['0', false],
    'off' => ['off', false],
]);

test('unset, empty or unparsable numbers fall back to the default', function (): void {
    expect(proxyConfigFromEnv([])['rate_limit']['max_requests'])->toBe(100)
        ->and(proxyConfigFromEnv(['PROXY_RATE_LIMIT_MAX_REQUESTS' => ''])['rate_limit']['max_requests'])->toBe(100)
        ->and(proxyConfigFromEnv(['PROXY_RATE_LIMIT_MAX_REQUESTS' => '10MB'])['rate_limit']['max_requests'])->toBe(100)
        ->and(proxyConfigFromEnv(['PROXY_TIMEOUT' => ' 7 '])['timeout'])->toBe(7);
});

test('an empty cache path falls back to the default', function (string $raw): void {
    expect(proxyConfigFromEnv(['PROXY_CACHE_PATH' => $raw])['cache']['path'])->toBe(storage_path('app/proxy-cache'));
})->with(['', '  ']);

test('a relative cache path is taken from the project root', function (): void {
    expect(proxyConfigFromEnv(['PROXY_CACHE_PATH' => 'storage/app/other-cache'])['cache']['path'])
        ->toBe(base_path('storage/app/other-cache'));
});

test('an absolute cache path is kept as is', function (): void {
    expect(proxyConfigFromEnv(['PROXY_CACHE_PATH' => '/var/cache/proxy'])['cache']['path'])->toBe('/var/cache/proxy');
});

test('max retries below one counts as one', function (string $raw): void {
    expect(proxyConfigFromEnv(['PROXY_MAX_RETRIES' => $raw])['max_retries'])->toBe(1);
})->with(['0', '-3']);

test('timeouts below one count as one', function (string $raw): void {
    $config = proxyConfigFromEnv(['PROXY_TIMEOUT' => $raw, 'PROXY_CONNECT_TIMEOUT' => $raw]);

    expect($config['timeout'])->toBe(1)
        ->and($config['connect_timeout'])->toBe(1);
})->with(['0', '-5']);

test('zero max retries still sends the request once', function (): void {
    Sleep::fake();
    Config::set('proxy.require_api_key', false);
    Config::set('proxy.cache.enabled', false);
    Config::set('proxy.rate_limit.enabled', false);
    Config::set('proxy.max_retries', 0);

    Http::fake([
        'example.com/*' => Http::response("\x89PNG\r\n\x1A\n" . random_bytes(50), 200, ['Content-Type' => 'image/png']),
    ]);

    $this->get('/i/' . base64url('https://example.com/image.png'))->assertOk();

    Http::assertSentCount(1);
});
