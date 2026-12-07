<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Services\ImageCache;
use App\Services\UrlValidator;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Config::set('proxy.require_api_key', true);
    Config::set('proxy.cache.enabled', false);
    Config::set('proxy.rate_limit.enabled', false);
    Config::set('proxy.logging.level', 'minimal');

    $apiKey = ApiKey::generate('Test');
    $this->validApiKey = $apiKey->getPlainKey();
});

// The ImageCache singleton is built while RefreshDatabase boots artisan,
// before beforeEach() changes the configuration.
test('the cache built for the endpoint stays out of the application cache directory', function (): void {
    $cache = app(ImageCache::class);

    expect($cache->getCachePath())->not->toBe(storage_path('app/proxy-cache'))
        ->and($cache->getCachePath())->toContain('storage/framework/testing/');
});

// --- Health Check ---

test('health check returns json', function (): void {
    $response = $this->getJson('/');

    $response->assertOk();
    $response->assertJson([
        'name' => 'Remote Content Proxy',
        'status' => 'ok',
    ]);
});

// --- Authentication ---

test('proxy requires api key', function (): void {
    $encoded = base64url('https://example.com/image.png');

    $response = $this->get('/i/' . $encoded);

    $response->assertStatus(401);
});

test('proxy rejects invalid api key', function (): void {
    $encoded = base64url('https://example.com/image.png');

    $response = $this->get('/i/' . $encoded . '?api_key=invalid');

    $response->assertStatus(401);
});

test('proxy accepts valid api key in query', function (): void {
    Http::fake([
        'example.com/*' => Http::response(
            "\xFF\xD8\xFF\xE0" . random_bytes(50),
            200,
            ['Content-Type' => 'image/jpeg'],
        ),
    ]);

    $encoded = base64url('https://example.com/image.jpg');

    $response = $this->get('/i/' . $encoded . '?api_key=' . $this->validApiKey);

    $response->assertOk();
    $response->assertHeader('Content-Type', 'image/jpeg');
});

test('proxy accepts valid bearer token', function (): void {
    Http::fake([
        'example.com/*' => Http::response(
            "\x89PNG\r\n\x1A\n" . random_bytes(50),
            200,
            ['Content-Type' => 'image/png'],
        ),
    ]);

    $encoded = base64url('https://example.com/image.png');

    $response = $this->withHeader('Authorization', 'Bearer ' . $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertOk();
});

test('proxy accepts x api key header', function (): void {
    Http::fake([
        'example.com/*' => Http::response(
            "\x89PNG\r\n\x1A\n" . random_bytes(50),
            200,
            ['Content-Type' => 'image/png'],
        ),
    ]);

    $encoded = base64url('https://example.com/image.png');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertOk();
});

// --- API key not required ---

test('proxy works without key when not required', function (): void {
    Config::set('proxy.require_api_key', false);

    Http::fake([
        'example.com/*' => Http::response(
            "\xFF\xD8\xFF\xE0" . random_bytes(50),
            200,
            ['Content-Type' => 'image/jpeg'],
        ),
    ]);

    $encoded = base64url('https://example.com/image.jpg');

    $response = $this->get('/i/' . $encoded);

    $response->assertOk();
});

// --- Invalid Base64 ---

test('proxy rejects invalid base64', function (): void {
    // The route constraint only allows [A-Za-z0-9_-]+
    // An empty string or invalid chars will get a 404 from the router
    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/!!!invalid!!!');

    $response->assertStatus(404);
});

// --- Blocked URLs ---

test('proxy blocks localhost', function (): void {
    $encoded = base64url('http://localhost/secret');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertStatus(400);
});

test('proxy blocks private ip', function (): void {
    $encoded = base64url('http://192.168.1.1/image.png');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertStatus(400);
});

test('proxy blocks metadata endpoint', function (): void {
    $encoded = base64url('http://169.254.169.254/latest/meta-data/');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertStatus(400);
});

// --- Content Type Validation ---

test('proxy rejects unsupported content type', function (): void {
    Http::fake([
        'example.com/*' => Http::response(
            '<html><body>Hello</body></html>',
            200,
            ['Content-Type' => 'text/html'],
        ),
    ]);

    $encoded = base64url('https://example.com/page.html');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    // Should be rejected (unsupported content type)
    expect([400, 502])->toContain($response->getStatusCode());
});

// --- Security Headers ---

test('proxy includes security headers', function (): void {
    Http::fake([
        'example.com/*' => Http::response(
            "\xFF\xD8\xFF\xE0" . random_bytes(50),
            200,
            ['Content-Type' => 'image/jpeg'],
        ),
    ]);

    $encoded = base64url('https://example.com/image.jpg');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertOk();
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('X-Frame-Options', 'DENY');
    $response->assertHeader('Referrer-Policy', 'no-referrer');
});

test('proxy keeps authenticated responses out of shared caches', function (): void {
    Http::fake([
        'example.com/*' => Http::response("\xFF\xD8\xFF\xE0" . random_bytes(50), 200, ['Content-Type' => 'image/jpeg']),
    ]);

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . base64url('https://example.com/image.jpg'));

    $response->assertOk();
    expect($response->headers->hasCacheControlDirective('private'))->toBeTrue();
    expect($response->headers->hasCacheControlDirective('public'))->toBeFalse();
    expect($response->headers->getCacheControlDirective('max-age'))->toBe('86400');
});

// --- Content cache ---

test('proxy takes no lock when the cache is off', function (): void {
    $this->mock(ImageCache::class, function ($mock) {
        $mock->shouldReceive('isEnabled')->andReturn(false);
        $mock->shouldReceive('get')->andReturn(null);
        $mock->shouldReceive('put')->once();
        $mock->shouldReceive('acquireLock')->never();
    });

    Http::fake([
        'example.com/*' => Http::response("\x89PNG\r\n\x1A\n" . random_bytes(50), 200, ['Content-Type' => 'image/png']),
    ]);

    $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . base64url('https://example.com/image.png'))
        ->assertOk();
});

test('proxy fetches a cached url again on a client cache bypass', function (): void {
    $cachePath = storage_path('framework/testing/proxy-cache-' . uniqid());
    Config::set('proxy.cache.enabled', true);
    Config::set('proxy.cache.path', $cachePath);
    Config::set('proxy.cache.respect_client_cache_headers', true);
    $this->app->instance(ImageCache::class, new ImageCache());

    $stale = "\x89PNG\r\n\x1A\n" . str_repeat('a', 50);
    $fresh = "\x89PNG\r\n\x1A\n" . str_repeat('b', 50);
    app(ImageCache::class)->put('https://example.com/image.png', $stale, 'image/png');

    Http::fake([
        'example.com/*' => Http::response($fresh, 200, ['Content-Type' => 'image/png']),
    ]);

    try {
        $response = $this->withHeaders(['X-API-Key' => $this->validApiKey, 'Cache-Control' => 'no-cache'])
            ->get('/i/' . base64url('https://example.com/image.png'));
    } finally {
        removeDirectory($cachePath);
    }

    $response->assertOk();
    expect($response->getContent())->toBe($fresh);
    Http::assertSentCount(1);
});

// --- Remote server errors ---

test('proxy returns 502 on remote failure', function (): void {
    Http::fake([
        'example.com/*' => Http::response('Server Error', 500),
    ]);

    $encoded = base64url('https://example.com/image.jpg');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertStatus(502);
});

// --- CSS proxying ---

test('proxy serves css content', function (): void {
    Http::fake([
        'example.com/*' => Http::response(
            'body { color: red; }',
            200,
            ['Content-Type' => 'text/css'],
        ),
    ]);

    $encoded = base64url('https://example.com/style.css');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('text/css');
});

// --- File size limit ---

test('proxy rejects oversized file', function (): void {
    Config::set('proxy.max_file_size', 100);

    Http::fake([
        'example.com/*' => Http::response(
            "\xFF\xD8\xFF\xE0" . str_repeat('x', 200),
            200,
            ['Content-Type' => 'image/jpeg'],
        ),
    ]);

    $encoded = base64url('https://example.com/big.jpg');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertStatus(502);
});

test('proxy caps a non-video download at the file size as soon as headers arrive', function (): void {
    Config::set('proxy.max_file_size', 1000);
    Config::set('proxy.max_video_size', 5000);

    $refused = false;
    $limit = null;
    Http::fake(function ($request, array $options) use (&$refused, &$limit) {
        try {
            $options['on_headers'](new Psr7Response(200, ['Content-Type' => 'image/png; charset=binary', 'Content-Length' => '3000']));
        } catch (\RuntimeException) {
            $refused = true;
        }
        $limit = $options['sink']->limit();

        return Http::response('', 200, ['Content-Type' => 'image/png']);
    });

    $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . base64url('https://example.com/big.png'));

    expect($refused)->toBeTrue();
    expect($limit)->toBe(1000);
});

test('proxy allows a video download up to the video size', function (): void {
    Config::set('proxy.max_file_size', 1000);
    Config::set('proxy.max_video_size', 5000);

    $refused = false;
    $limit = null;
    Http::fake(function ($request, array $options) use (&$refused, &$limit) {
        try {
            $options['on_headers'](new Psr7Response(200, ['Content-Type' => 'video/mp4', 'Content-Length' => '3000']));
        } catch (\RuntimeException) {
            $refused = true;
        }
        $limit = $options['sink']->limit();

        return Http::response('', 200, ['Content-Type' => 'video/mp4']);
    });

    $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . base64url('https://example.com/clip.mp4'));

    expect($refused)->toBeFalse();
    expect($limit)->toBe(5000);
});

// --- Error handling ---

test('proxy catches throwable errors', function (): void {
    // Mock ImageCache to throw a TypeError (extends \Error, not \Exception)
    $this->mock(ImageCache::class, function ($mock) {
        $mock->shouldReceive('get')->andThrow(new \TypeError('Simulated type error'));
        $mock->shouldReceive('acquireLock')->never();
        $mock->shouldReceive('releaseLock')->never();
    });

    $encoded = base64url('https://example.com/image.jpg');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    // Should return 500 instead of crashing with an unhandled TypeError
    $response->assertStatus(500);
    expect($response->getContent())->toContain('Error fetching content');
});

// --- Retries ---

test('proxy does not retry client errors', function (): void {
    Sleep::fake();
    Config::set('proxy.max_retries', 3);

    Http::fake([
        'example.com/*' => Http::response('Not Found', 404),
    ]);

    $encoded = base64url('https://example.com/gone.jpg');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertStatus(502);
    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
});

test('proxy retries server errors with backoff', function (): void {
    Sleep::fake();
    Config::set('proxy.max_retries', 3);

    Http::fake([
        'example.com/*' => Http::response('Server Error', 503),
    ]);

    $encoded = base64url('https://example.com/flaky.jpg');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertStatus(502);
    Http::assertSentCount(3);
    Sleep::assertSequence([
        Sleep::for(1000)->milliseconds(),
        Sleep::for(2000)->milliseconds(),
    ]);
});

// --- Request URL ---

test('proxy sends braces in the url instead of expanding them as a template', function (): void {
    $sent = null;
    Http::fake(function ($request) use (&$sent) {
        $sent = $request->url();

        return Http::response("\x89PNG\r\n\x1A\n" . random_bytes(50), 200, ['Content-Type' => 'image/png']);
    });

    $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . base64url('https://example.com/a{x}b.png?q={"k":1}'))
        ->assertOk();

    expect($sent)->toBe('https://example.com/a%7Bx%7Db.png?q=%7B%22k%22:1%7D');
});

// --- Total time budget ---

test('proxy shrinks the attempt timeout to what remains of the budget', function (): void {
    $this->freezeTime();
    Config::set('proxy.total_timeout', 15);
    Config::set('proxy.timeout', 10);
    Config::set('proxy.connect_timeout', 10);

    $timeouts = [];
    Http::fake(function ($request, array $options) use (&$timeouts) {
        $timeouts[] = [$options['timeout'], $options['connect_timeout']];

        if (str_contains($request->url(), 'moved')) {
            $this->travel(8)->seconds();

            return Http::response('', 302, ['Location' => 'https://example.com/final.png']);
        }

        return Http::response("\x89PNG\r\n\x1A\n" . random_bytes(50), 200, ['Content-Type' => 'image/png']);
    });

    $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . base64url('https://example.com/moved.png'))
        ->assertOk();

    expect($timeouts)->toEqual([[10, 10], [7, 7]]);
});

test('proxy does not follow a redirect once the budget is spent', function (): void {
    $this->freezeTime();
    Config::set('proxy.total_timeout', 15);

    Http::fake(function ($request) {
        $this->travel(16)->seconds();

        return Http::response('', 302, ['Location' => 'https://example.com/final.png']);
    });

    $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . base64url('https://example.com/moved.png'))
        ->assertStatus(502);

    Http::assertSentCount(1);
});

test('proxy skips a backoff that would overrun the budget', function (): void {
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    Config::set('proxy.total_timeout', 4);
    Config::set('proxy.max_retries', 3);

    Http::fake(function () {
        $this->travel(1)->seconds();

        return Http::response('Server Error', 503);
    });

    $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . base64url('https://example.com/flaky.png'))
        ->assertStatus(502);

    Http::assertSentCount(2);
    Sleep::assertSequence([Sleep::for(1000)->milliseconds()]);
});

// --- Redirects ---

test('proxy follows redirect to allowed host', function (): void {
    Http::fake([
        'example.com/*' => Http::response('', 302, ['Location' => 'https://example.org/final.png']),
        'example.org/*' => Http::response(
            "\x89PNG\r\n\x1A\n" . random_bytes(50),
            200,
            ['Content-Type' => 'image/png'],
        ),
    ]);

    $encoded = base64url('https://example.com/moved.png');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('image/png');
    Http::assertSentCount(2);
});

test('proxy resolves relative redirect against current url', function (): void {
    Http::fake([
        'example.com/images/moved.png' => Http::response('', 301, ['Location' => '../static/final.png']),
        'example.com/static/final.png' => Http::response(
            "\x89PNG\r\n\x1A\n" . random_bytes(50),
            200,
            ['Content-Type' => 'image/png'],
        ),
    ]);

    $encoded = base64url('https://example.com/images/moved.png');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertOk();
    Http::assertSent(fn($request) => $request->url() === 'https://example.com/static/final.png');
});

test('proxy refuses redirect to blocked address', function (): void {
    Http::fake([
        'example.com/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/latest/meta-data']),
        '127.0.0.1/*' => Http::response('secret', 200, ['Content-Type' => 'image/png']),
    ]);

    $encoded = base64url('https://example.com/moved.png');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertStatus(502);
    Http::assertSentCount(1);
    Http::assertNotSent(fn($request) => str_contains($request->url(), '127.0.0.1'));
});

test('proxy stops after too many redirects', function (): void {
    Http::fake([
        'example.com/*' => Http::response('', 302, ['Location' => 'https://example.com/loop.png']),
    ]);

    $encoded = base64url('https://example.com/loop.png');

    $response = $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . $encoded);

    $response->assertStatus(502);
    Http::assertSentCount(6);
});

// --- Rate limiting ---

test('rate limit ignores unknown api keys and counts per ip', function (): void {
    Config::set('proxy.rate_limit.enabled', true);
    Config::set('proxy.rate_limit.max_requests', 2);

    $encoded = base64url('https://example.com/image.png');

    foreach (['bogus-1', 'bogus-2'] as $key) {
        $this->withHeader('X-API-Key', $key)
            ->get('/i/' . $encoded)
            ->assertStatus(401);
    }

    $this->withHeader('X-API-Key', 'bogus-3')
        ->get('/i/' . $encoded)
        ->assertStatus(429);
});

test('rate limit gives each valid api key its own bucket', function (): void {
    Config::set('proxy.rate_limit.enabled', true);
    Config::set('proxy.rate_limit.max_requests', 1);

    Http::fake([
        'example.com/*' => Http::response(
            "\xFF\xD8\xFF\xE0" . random_bytes(50),
            200,
            ['Content-Type' => 'image/jpeg'],
        ),
    ]);

    $otherKey = ApiKey::generate('Other')->getPlainKey();
    $encoded = base64url('https://example.com/image.jpg');

    $this->withHeader('X-API-Key', $this->validApiKey)->get('/i/' . $encoded)->assertOk();
    $this->withHeader('X-API-Key', $this->validApiKey)->get('/i/' . $encoded)->assertStatus(429);
    $this->withHeader('X-API-Key', $otherKey)->get('/i/' . $encoded)->assertOk();
});

test('rate limit uses the allowance of the key', function (): void {
    Config::set('proxy.rate_limit.enabled', true);
    Config::set('proxy.rate_limit.max_requests', 1);

    Http::fake([
        'example.com/*' => Http::response(
            "\xFF\xD8\xFF\xE0" . random_bytes(50),
            200,
            ['Content-Type' => 'image/jpeg'],
        ),
    ]);

    $generousKey = ApiKey::generate('Webmail', rateLimit: 3)->getPlainKey();
    $encoded = base64url('https://example.com/image.jpg');

    for ($i = 0; $i < 3; $i++) {
        $this->withHeader('X-API-Key', $generousKey)->get('/i/' . $encoded)->assertOk();
    }
    $this->withHeader('X-API-Key', $generousKey)->get('/i/' . $encoded)->assertStatus(429);

    $this->withHeader('X-API-Key', $this->validApiKey)->get('/i/' . $encoded)->assertOk();
    $this->withHeader('X-API-Key', $this->validApiKey)->get('/i/' . $encoded)->assertStatus(429);
});

// --- URLs in logs ---

/**
 * Let the proxy reach the loopback on port 1, where nothing listens, so a
 * request fails at once with a real cURL error.
 */
function allowUnreachableLoopback(): void
{
    app()->instance(UrlValidator::class, new UrlValidator(
        blockedDomains: [],
        blockedIps: [],
        allowedSchemes: ['http', 'https'],
        allowedPorts: [1],
        blockedRanges: [],
    ));
}

/**
 * Collect every log record written while the callback runs.
 *
 * @return array<int, string> Each record as its message followed by its JSON context
 */
function captureLogs(callable $callback): array
{
    $records = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$records): void {
        $records[] = $event->message . ' ' . json_encode($event->context, JSON_UNESCAPED_SLASHES);
    });

    $callback();

    return $records;
}

test('the default configuration logs a hash and the host, not the url', function (): void {
    Sleep::fake();
    Config::set('proxy.logging.level', 'normal');
    Config::set('proxy.max_retries', 2);

    Http::fake([
        'example.com/*' => Http::response('Server Error', 503),
    ]);

    $records = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$records): void {
        $records[] = $event;
    });

    $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . base64url('https://example.com/private-token-4242/a.png'))
        ->assertStatus(502);

    expect(array_map(fn(MessageLogged $r) => $r->level, $records))->toBe(['warning', 'error']);
    foreach ($records as $record) {
        expect($record->context)
            ->toHaveKey('url_hash')
            ->toHaveKey('host', 'example.com')
            ->not->toHaveKey('url');
        expect($record->message . json_encode($record->context))->not->toContain('private-token-4242');
    }
});

test('cURL errors keep the url out of the log when full url logging is off', function (): void {
    Sleep::fake();
    Config::set('proxy.logging.level', 'normal');
    Config::set('proxy.logging.log_full_url_on_error', false);
    Config::set('proxy.max_retries', 2);
    allowUnreachableLoopback();

    $logs = captureLogs(function (): void {
        $this->withHeader('X-API-Key', $this->validApiKey)
            ->get('/i/' . base64url('http://127.0.0.1:1/private-token-4242/a.png'))
            ->assertStatus(502);
    });

    expect($logs)->toHaveCount(2);
    expect(implode("\n", $logs))
        ->toContain('cURL error')
        ->not->toContain('private-token-4242');
});

test('cURL errors carry the url when full url logging is on', function (): void {
    Sleep::fake();
    Config::set('proxy.logging.log_full_url_on_error', true);
    Config::set('proxy.max_retries', 1);
    allowUnreachableLoopback();

    $logs = captureLogs(function (): void {
        $this->withHeader('X-API-Key', $this->validApiKey)
            ->get('/i/' . base64url('http://127.0.0.1:1/private-token-4242/a.png'))
            ->assertStatus(502);
    });

    expect(implode("\n", $logs))->toContain('private-token-4242');
});

test('a malformed redirect target stays out of the log when full url logging is off', function (): void {
    Config::set('proxy.logging.log_full_url_on_error', false);

    Http::fake([
        'example.com/*' => Http::response('', 302, ['Location' => 'http://:80/private-token-4242']),
    ]);

    $logs = captureLogs(function (): void {
        $this->withHeader('X-API-Key', $this->validApiKey)
            ->get('/i/' . base64url('https://example.com/moved.png'))
            ->assertStatus(502);
    });

    expect(implode("\n", $logs))
        ->toContain('Malformed redirect target')
        ->not->toContain('private-token-4242');
});

test('proxy answers 400 to a segment that is not base64', function (): void {
    Config::set('proxy.logging.log_full_url_on_error', false);

    $segment = base64url('https://private-host.example/a.png');
    while (strlen($segment) % 4 !== 1) {
        $segment .= 'A';
    }

    $logs = captureLogs(function () use ($segment): void {
        $this->withHeader('X-API-Key', $this->validApiKey)
            ->get('/i/' . $segment)
            ->assertStatus(400)
            ->assertSee('Invalid Base64 encoded URL');
    });

    expect($logs)->toHaveCount(1);
    expect($logs[0])->not->toContain(substr($segment, 0, 12));
});

// --- cURL options ---

test('proxy restricts protocols through the guzzle option, not raw curl options', function (): void {
    $options = null;
    Http::fake(function ($request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response("\x89PNG\r\n\x1A\n" . random_bytes(50), 200, ['Content-Type' => 'image/png']);
    });

    $this->withHeader('Authorization', 'Bearer ' . $this->validApiKey)
        ->get('/i/' . base64url('https://example.com/image.png'))
        ->assertOk();

    expect($options['protocols'])->toBe(['http', 'https']);
    expect($options['allow_redirects'])->toBeFalse();
    expect($options['curl'])
        ->not->toHaveKey(CURLOPT_PROTOCOLS)
        ->not->toHaveKey(CURLOPT_PROTOCOLS_STR)
        ->not->toHaveKey(CURLOPT_REDIR_PROTOCOLS)
        ->not->toHaveKey(CURLOPT_REDIR_PROTOCOLS_STR)
        ->not->toHaveKey(CURLOPT_TLSAUTH_USERNAME)
        ->not->toHaveKey(CURLOPT_TLSAUTH_PASSWORD);
});

test('the curl handler enforces the protocols option before any transfer', function (): void {
    $send = fn(string $url, array $protocols) => (new CurlHandler())(new Psr7Request('GET', $url), ['protocols' => $protocols])->wait();

    expect(fn() => $send('ftp://127.0.0.1:1/file', ['http', 'https']))
        ->toThrow(GuzzleRequestException::class, "The scheme 'ftp' is not supported.");
    expect(fn() => $send('https://127.0.0.1:1/file', ['http']))
        ->toThrow(GuzzleRequestException::class, 'The scheme "https" is not allowed by the protocols request option.');
});

test('proxy sends a real request without guzzle deprecations', function (): void {
    Sleep::fake();
    Config::set('proxy.max_retries', 1);
    allowUnreachableLoopback();

    $deprecations = [];
    set_error_handler(function (int $level, string $message) use (&$deprecations): bool {
        if (str_starts_with($message, 'Since guzzlehttp/')) {
            $deprecations[] = $message;
        }

        return true;
    }, E_USER_DEPRECATED);

    try {
        $this->withHeader('X-API-Key', $this->validApiKey)
            ->get('/i/' . base64url('http://127.0.0.1:1/a.png'))
            ->assertStatus(502);
    } finally {
        restore_error_handler();
    }

    expect($deprecations)->toBe([]);
});

test('proxy pins every hop to the address it validated', function (): void {
    $this->mock(UrlValidator::class, function ($mock): void {
        $mock->shouldReceive('resolveAndValidateHost')->andReturnUsing(fn(string $url): array => [
            'valid' => true,
            'ip' => str_contains($url, 'cdn.example.net') ? '2001:db8::10' : '192.0.2.10',
        ]);
        $mock->shouldReceive('validateUrl')->andReturn(['valid' => true]);
    });

    $resolve = [];
    Http::fake(function ($request, array $options) use (&$resolve) {
        $resolve[] = $options['curl'][CURLOPT_RESOLVE];

        if (str_contains($request->url(), 'example.com')) {
            return Http::response('', 302, ['Location' => 'https://cdn.example.net:8443/final.png']);
        }

        return Http::response("\x89PNG\r\n\x1A\n" . random_bytes(50), 200, ['Content-Type' => 'image/png']);
    });

    $this->withHeader('X-API-Key', $this->validApiKey)
        ->get('/i/' . base64url('https://example.com/moved.png'))
        ->assertOk();

    expect($resolve)->toBe([
        ['example.com:443:192.0.2.10'],
        ['cdn.example.net:8443:[2001:db8::10]'],
    ]);
});
