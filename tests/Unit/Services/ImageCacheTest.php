<?php

declare(strict_types=1);

use App\Services\ImageCache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    $this->cachePath = sys_get_temp_dir() . '/proxy-cache-test-' . uniqid();

    Config::set('proxy.cache.enabled', true);
    Config::set('proxy.cache.driver', 'file');
    Config::set('proxy.cache.ttl', 3600);
    Config::set('proxy.cache.path', $this->cachePath);
    Config::set('proxy.cache.max_size', 10 * 1024 * 1024);
    Config::set('proxy.cache.cleanup_threshold', 90);
});

afterEach(function (): void {
    removeDirectory($this->cachePath);
});

function entryFilesSize(string $cachePath): int
{
    return array_sum(array_map('filesize', glob($cachePath . '/proxy_*')));
}

// --- Constructor / Configuration ---

test('constructor creates cache directory', function (): void {
    expect($this->cachePath)->not->toBeDirectory();

    new ImageCache();

    expect($this->cachePath)->toBeDirectory();
});

test('constructor accepts numbers given as strings by the environment', function (): void {
    Config::set('proxy.cache.ttl', '7200');
    Config::set('proxy.cache.max_size', '1048576');
    Config::set('proxy.cache.cleanup_threshold', '80');

    $cache = new ImageCache();

    expect($cache->getTtl())->toBe(7200);
    expect($cache->getMaxSize())->toBe(1048576);
});

test('get driver returns configured driver', function (): void {
    $cache = new ImageCache();

    expect($cache->getDriver())->toBe('file');
});

test('an unknown driver falls back to the file driver with a warning', function (): void {
    Log::spy();
    Config::set('proxy.cache.driver', 'memcached');

    $cache = new ImageCache();
    $cache->put('https://example.com/image.png', 'data', 'image/png');

    expect($cache->getDriver())->toBe('file')
        ->and($cache->get('https://example.com/image.png'))->toBe(['content' => 'data', 'content_type' => 'image/png']);

    Log::shouldHaveReceived('warning')->once()->with('Unknown proxy cache driver, using the file driver', ['driver' => 'memcached']);
});

test('the driver name is read without case or surrounding spaces', function (): void {
    Config::set('proxy.cache.driver', ' File ');

    expect((new ImageCache())->getDriver())->toBe('file');
});

test('get cache path returns configured path', function (): void {
    $cache = new ImageCache();

    expect($cache->getCachePath())->toBe($this->cachePath);
});

test('get ttl returns configured ttl', function (): void {
    $cache = new ImageCache();

    expect($cache->getTtl())->toBe(3600);
});

test('get max size returns configured max size', function (): void {
    $cache = new ImageCache();

    expect($cache->getMaxSize())->toBe(10 * 1024 * 1024);
});

// --- Get / Put ---

test('get returns null when cache disabled', function (): void {
    Config::set('proxy.cache.enabled', false);
    $cache = new ImageCache();

    expect($cache->get('https://example.com/image.png'))->toBeNull();
});

test('get returns null on cache miss', function (): void {
    $cache = new ImageCache();

    expect($cache->get('https://example.com/nonexistent.png'))->toBeNull();
});

test('put and get roundtrip', function (): void {
    $cache = new ImageCache();
    $url = 'https://example.com/image.png';
    $content = random_bytes(100);
    $contentType = 'image/png';

    $cache->put($url, $content, $contentType);
    $result = $cache->get($url);

    expect($result)->not->toBeNull();
    expect($result['content'])->toBe($content);
    expect($result['content_type'])->toBe($contentType);
});

test('put does nothing when cache disabled', function (): void {
    Config::set('proxy.cache.enabled', false);
    $cache = new ImageCache();

    $cache->put('https://example.com/image.png', 'content', 'image/png');

    // Re-enable to check nothing was stored
    Config::set('proxy.cache.enabled', true);
    $cache2 = new ImageCache();
    expect($cache2->get('https://example.com/image.png'))->toBeNull();
});

test('get returns null for expired entry', function (): void {
    Config::set('proxy.cache.ttl', -100);
    $cache = new ImageCache();
    $url = 'https://example.com/image.png';

    $cache->put($url, 'content', 'image/png');

    expect($cache->get($url))->toBeNull();
});

test('different urls have different cache entries', function (): void {
    $cache = new ImageCache();

    $cache->put('https://example.com/a.png', 'content-a', 'image/png');
    $cache->put('https://example.com/b.png', 'content-b', 'image/jpeg');

    $resultA = $cache->get('https://example.com/a.png');
    $resultB = $cache->get('https://example.com/b.png');

    expect($resultA['content'])->toBe('content-a');
    expect($resultA['content_type'])->toBe('image/png');
    expect($resultB['content'])->toBe('content-b');
    expect($resultB['content_type'])->toBe('image/jpeg');
});

// --- Clear ---

test('clear removes all cached entries', function (): void {
    $cache = new ImageCache();

    $cache->put('https://example.com/a.png', 'content-a', 'image/png');
    $cache->put('https://example.com/b.png', 'content-b', 'image/jpeg');

    $cache->clear();

    expect($cache->get('https://example.com/a.png'))->toBeNull();
    expect($cache->get('https://example.com/b.png'))->toBeNull();
});

// --- Cleanup ---

test('cleanup removes expired entries', function (): void {
    Config::set('proxy.cache.ttl', -100);
    $cache = new ImageCache();
    $url = 'https://example.com/old.png';

    $cache->put($url, 'old-content', 'image/png');

    $result = $cache->cleanup(expiredOnly: true);

    expect($result['removed'])->toBeGreaterThanOrEqual(1);
    expect($result['freed'])->toBeGreaterThan(0);
});

test('cleanup keeps valid entries', function (): void {
    $cache = new ImageCache();
    $url = 'https://example.com/fresh.png';

    $cache->put($url, 'fresh-content', 'image/png');

    $result = $cache->cleanup(expiredOnly: true);

    expect($result['removed'])->toBe(0);
    expect($cache->get($url))->not->toBeNull();
});

test('cleanup returns zero for non file driver', function (): void {
    Config::set('proxy.cache.driver', 'redis');
    $cache = new ImageCache();

    $result = $cache->cleanup();

    expect($result['removed'])->toBe(0);
    expect($result['freed'])->toBe(0);
});

// --- Stats ---

test('get stats with empty cache', function (): void {
    $cache = new ImageCache();

    $stats = $cache->getStats();

    expect($stats['count'])->toBe(0);
    expect($stats['size'])->toBe(0);
    expect($stats['oldest'])->toBeNull();
    expect($stats['newest'])->toBeNull();
});

test('get stats with entries', function (): void {
    $cache = new ImageCache();
    $content = str_repeat('x', 1000);

    $cache->put('https://example.com/a.png', $content, 'image/png');
    $cache->put('https://example.com/b.png', $content, 'image/jpeg');

    $stats = $cache->getStats();

    expect($stats['count'])->toBe(2);
    expect($stats['size'])->toBeGreaterThan(2000);
    expect($stats['size'])->toBe(entryFilesSize($this->cachePath));
    expect($stats['oldest'])->not->toBeNull();
    expect($stats['newest'])->not->toBeNull();
});

test('get stats returns zero for non file driver', function (): void {
    Config::set('proxy.cache.driver', 'redis');
    $cache = new ImageCache();

    $stats = $cache->getStats();

    expect($stats['count'])->toBe(0);
});

// --- Calculate Cache Size ---

test('calculate cache size', function (): void {
    $cache = new ImageCache();
    $content = str_repeat('a', 500);

    $cache->put('https://example.com/a.png', $content, 'image/png');
    $cache->put('https://example.com/b.png', $content, 'image/jpeg');

    $size = $cache->calculateCacheSize();

    expect($size)->toBeGreaterThan(1000);
    expect($size)->toBe(entryFilesSize($this->cachePath));
});

// --- Lock ---

test('acquire and release lock', function (): void {
    $cache = new ImageCache();

    $lock = $cache->acquireLock('https://example.com/image.png', 1.0);

    expect($lock)->not->toBeNull();

    $cache->releaseLock($lock);
});

test('release lock handles null', function (): void {
    $cache = new ImageCache();

    // Should not throw
    $cache->releaseLock(null);
    expect(true)->toBeTrue();
});

// --- Size Enforcement ---

test('cleanup enforces size limit', function (): void {
    Config::set('proxy.cache.max_size', 500);
    $cache = new ImageCache();

    // Put entries that exceed the limit
    $cache->put('https://example.com/a.png', str_repeat('a', 300), 'image/png');
    sleep(1); // Ensure different mtime
    $cache->put('https://example.com/b.png', str_repeat('b', 300), 'image/png');

    $result = $cache->cleanup(expiredOnly: false);

    // Should have removed the oldest entry to get under limit
    expect($result['removed'])->toBeGreaterThanOrEqual(1);
});

test('cleanup evicts the least recently used entry, not the oldest written', function (): void {
    Config::set('proxy.cache.max_size', 500);
    $cache = new ImageCache();
    $path = fn(string $url): string => $this->cachePath . DIRECTORY_SEPARATOR . 'proxy_' . hash('sha256', $url);

    $cache->put('https://example.com/read.png', str_repeat('a', 300), 'image/png');
    $cache->put('https://example.com/unread.png', str_repeat('b', 300), 'image/png');
    touch($path('https://example.com/read.png'), time() - 100);
    touch($path('https://example.com/unread.png'), time() - 50);

    $cache->get('https://example.com/read.png');
    $cache->cleanup();

    expect($cache->get('https://example.com/read.png'))->not->toBeNull();
    expect($cache->get('https://example.com/unread.png'))->toBeNull();
});

test('an entry is one file holding its content type with its body', function (): void {
    $cache = new ImageCache();

    $cache->put('https://example.com/a.svg', '<svg/>', 'image/svg+xml');

    $files = glob($this->cachePath . '/{,.}proxy_*', GLOB_BRACE);
    expect($files)->toHaveCount(1);
    expect(file_get_contents($files[0]))->toContain('image/svg+xml')->toEndWith("\n<svg/>");
});

test('a body that starts like a header is returned as written', function (): void {
    $cache = new ImageCache();
    $body = "RCP1 {\"expires_at\":1}\nrest";

    $cache->put('https://example.com/a.css', $body, 'text/css');

    expect($cache->get('https://example.com/a.css'))->toBe(['content' => $body, 'content_type' => 'text/css']);
});

test('files in another layout are a miss and cleanup removes them', function (): void {
    $cache = new ImageCache();
    $url = 'https://example.com/legacy.png';
    $dataFile = $this->cachePath . DIRECTORY_SEPARATOR . 'proxy_' . hash('sha256', $url);
    file_put_contents($dataFile, 'raw body');
    file_put_contents($dataFile . '.meta', json_encode(['content_type' => 'image/png', 'expires_at' => time() + 3600]));

    expect($cache->get($url))->toBeNull();

    $result = $cache->cleanup();

    expect($result['orphaned'])->toBe(2);
    expect(glob($this->cachePath . '/proxy_*'))->toBeEmpty();
});

test('cleanup removes stale temporary files and keeps fresh ones', function (): void {
    $cache = new ImageCache();
    $stale = $this->cachePath . DIRECTORY_SEPARATOR . '.proxy_' . str_repeat('a', 64) . '.1234.tmp';
    $fresh = $this->cachePath . DIRECTORY_SEPARATOR . '.proxy_' . str_repeat('b', 64) . '.5678.tmp';
    file_put_contents($stale, 'partial');
    file_put_contents($fresh, 'in flight');
    touch($stale, time() - 7200);

    $cache->cleanup();

    expect($stale)->not->toBeFile();
    expect($fresh)->toBeFile();
});

test('cleanup removes a stray size counter as orphaned', function (): void {
    $cache = new ImageCache();
    $counter = $this->cachePath . DIRECTORY_SEPARATOR . '.cache_size';
    file_put_contents($counter, '123456');

    $dryRun = $cache->cleanup(dryRun: true);
    expect($counter)->toBeFile()
        ->and($dryRun['orphaned'])->toBe(1);

    $result = $cache->cleanup(expiredOnly: true);
    expect($counter)->not->toBeFile()
        ->and($result['orphaned'])->toBe(1);
});

test('a read that fails after the entry was listed is a miss', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('root reads files whatever their mode');
    }

    $cache = new ImageCache();
    $url = 'https://example.com/image.png';
    $cache->put($url, 'content', 'image/png');
    $dataFile = $this->cachePath . DIRECTORY_SEPARATOR . 'proxy_' . hash('sha256', $url);
    chmod($dataFile, 0);

    try {
        expect($cache->get($url))->toBeNull();
    } finally {
        chmod($dataFile, 0644);
    }
});

test('a write that fails leaves no file and raises nothing', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('root writes whatever the directory mode');
    }

    $cache = new ImageCache();
    chmod($this->cachePath, 0555);

    try {
        $cache->put('https://example.com/image.png', 'content', 'image/png');
    } finally {
        chmod($this->cachePath, 0755);
    }

    expect(glob($this->cachePath . '/{,.}proxy_*', GLOB_BRACE))->toBeEmpty();
});

test('writes keep the cache under its maximum size', function (): void {
    Config::set('proxy.cache.max_size', 1000);
    $cache = new ImageCache();
    $marker = $this->cachePath . DIRECTORY_SEPARATOR . '.last_size_check';

    for ($i = 0; $i < 8; $i++) {
        // Each write lands after the 5-minute throttle has run out.
        if (file_exists($marker)) {
            file_put_contents($marker, (string) (time() - 301));
        }
        $cache->put("https://example.com/{$i}.png", str_repeat('x', 400), 'image/png');
    }

    expect($cache->calculateCacheSize())->toBeLessThanOrEqual(1000);
});
