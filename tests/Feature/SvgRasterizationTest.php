<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Services\ImageCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Config::set('proxy.require_api_key', true);
    Config::set('proxy.cache.enabled', false);
    Config::set('proxy.rate_limit.enabled', false);
    Config::set('proxy.logging.level', 'minimal');

    $this->key = ApiKey::generate('Test')->getPlainKey();
    // Process::result() ends its output with a line feed.
    $this->png = "\x89PNG\r\n\x1A\n" . str_repeat('p', 40) . "\n";
    $this->svg = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24">'
        . '<script>alert(1)</script><rect width="24" height="24"/></svg>';

    Http::fake([
        'example.com/logo.svg' => Http::response($this->svg, 200, ['Content-Type' => 'image/svg+xml']),
    ]);
});

test('an svg is served as svg by default', function (): void {
    Process::fake();

    $response = $this->withHeader('X-API-Key', $this->key)
        ->get('/i/' . base64url('https://example.com/logo.svg'));

    $response->assertOk();
    $response->assertHeader('Content-Type', 'image/svg+xml');
    Process::assertNothingRan();
});

test('an svg is served as png when rasterization is on', function (): void {
    Config::set('proxy.svg.rasterize', true);
    Process::fake(['*' => Process::result($this->png)]);

    $response = $this->withHeader('X-API-Key', $this->key)
        ->get('/i/' . base64url('https://example.com/logo.svg'));

    $response->assertOk();
    $response->assertHeader('Content-Type', 'image/png');
    $response->assertHeader('Content-Length', (string) strlen($this->png));
    expect($response->getContent())->toBe($this->png);
});

test('the renderer receives the sanitized document', function (): void {
    Config::set('proxy.svg.rasterize', true);
    Process::fake(['*' => Process::result($this->png)]);

    $this->withHeader('X-API-Key', $this->key)
        ->get('/i/' . base64url('https://example.com/logo.svg'))
        ->assertOk();

    Process::assertRan(fn(PendingProcess $process) => str_contains($process->input, '<rect')
        && !str_contains($process->input, 'script'));
});

test('other types are left alone when rasterization is on', function (): void {
    Config::set('proxy.svg.rasterize', true);
    Process::fake();
    Http::fake([
        'example.com/photo.jpg' => Http::response("\xFF\xD8\xFF\xE0" . random_bytes(50), 200, ['Content-Type' => 'image/jpeg']),
    ]);

    $response = $this->withHeader('X-API-Key', $this->key)
        ->get('/i/' . base64url('https://example.com/photo.jpg'));

    $response->assertOk();
    $response->assertHeader('Content-Type', 'image/jpeg');
    Process::assertNothingRan();
});

test('an svg that cannot be rendered is refused, not served as svg', function (): void {
    Config::set('proxy.svg.rasterize', true);
    Process::fake(['*' => Process::result('', 'rendering error', 1)]);

    $response = $this->withHeader('X-API-Key', $this->key)
        ->get('/i/' . base64url('https://example.com/logo.svg'));

    $response->assertStatus(502);
    expect($response->getContent())->not->toContain('<svg');
});

describe('with the cache on', function (): void {
    beforeEach(function (): void {
        $this->cachePath = storage_path('framework/testing/proxy-cache-' . uniqid());
        Config::set('proxy.cache.enabled', true);
        Config::set('proxy.cache.path', $this->cachePath);
        Config::set('proxy.svg.rasterize', true);
        $this->app->instance(ImageCache::class, new ImageCache());
    });

    afterEach(function (): void {
        removeDirectory($this->cachePath);
    });

    test('the png is what the cache keeps', function (): void {
        Process::fake(['*' => Process::result($this->png)]);

        foreach ([1, 2] as $request) {
            $this->withHeader('X-API-Key', $this->key)
                ->get('/i/' . base64url('https://example.com/logo.svg'))
                ->assertOk()
                ->assertHeader('Content-Type', 'image/png');
        }

        Http::assertSentCount(1);
        Process::assertRanTimes(fn() => true, 1);
        expect(app(ImageCache::class)->get('https://example.com/logo.svg')['content_type'])->toBe('image/png');
    });

    test('an svg cached before rasterization was enabled is replaced by its png', function (): void {
        Process::fake(['*' => Process::result($this->png)]);
        app(ImageCache::class)->put('https://example.com/logo.svg', $this->svg, 'image/svg+xml');

        $response = $this->withHeader('X-API-Key', $this->key)
            ->get('/i/' . base64url('https://example.com/logo.svg'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/png');
        expect(app(ImageCache::class)->get('https://example.com/logo.svg')['content_type'])->toBe('image/png');
    });
});
