<?php

declare(strict_types=1);

use App\Services\ImageCache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Redis as RedisFacade;

/*
 * Runs against a live Redis or Valkey on 127.0.0.1:6379 and is skipped when
 * none answers. It works in database 14 under a per-run key prefix and
 * deletes only the keys carrying the prefixes it made up.
 */

beforeEach(function (): void {
    if (!extension_loaded('redis')) {
        $this->markTestSkipped('phpredis is not loaded');
    }

    $this->run = bin2hex(random_bytes(6));
    $this->prefix = "rcp-test-{$this->run}:";
    $this->foreignPrefix = "rcp-test-{$this->run}-other:";

    $raw = new Redis();
    try {
        $raw->connect('127.0.0.1', 6379, 0.5);
        $raw->select(14);
    } catch (RedisException) {
        $this->markTestSkipped('no Redis server on 127.0.0.1:6379');
    }
    $this->raw = $raw;

    Config::set('database.redis.client', 'phpredis');
    Config::set('database.redis.options.prefix', $this->prefix);
    Config::set('database.redis.default', [
        'host' => '127.0.0.1',
        'port' => 6379,
        'database' => 14,
    ]);
    $this->app->forgetInstance('redis');
    RedisFacade::clearResolvedInstances();

    Config::set('proxy.cache.enabled', true);
    Config::set('proxy.cache.driver', 'redis');
    Config::set('proxy.cache.ttl', 3600);
});

afterEach(function (): void {
    if (!isset($this->raw)) {
        return;
    }

    foreach ([$this->prefix, $this->foreignPrefix] as $prefix) {
        $keys = $this->raw->keys($prefix . '*');
        if ($keys !== []) {
            $this->raw->del($keys);
        }
    }
    $this->raw->close();
});

test('redis put and get roundtrip', function (): void {
    $cache = new ImageCache();

    $cache->put('https://example.com/a.png', "\x89PNG body", 'image/png');

    expect($cache->get('https://example.com/a.png'))->toBe(['content' => "\x89PNG body", 'content_type' => 'image/png']);
});

test('redis clear deletes the proxy keys under the connection prefix and nothing else', function (): void {
    $cache = new ImageCache();
    $cache->put('https://example.com/a.png', 'a', 'image/png');
    $cache->put('https://example.com/b.png', 'b', 'image/png');
    $this->raw->set($this->foreignPrefix . 'proxy_keep', 'x');

    $cache->clear();

    expect($this->raw->keys($this->prefix . 'proxy_*'))->toBe([]);
    expect($this->raw->get($this->foreignPrefix . 'proxy_keep'))->toBe('x');
    expect($cache->get('https://example.com/a.png'))->toBeNull();
});
