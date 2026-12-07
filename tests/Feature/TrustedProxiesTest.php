<?php

declare(strict_types=1);

use App\Providers\ProxyServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    Route::get('/_test/client-ip', fn(Request $request) => $request->ip());
});

/**
 * Apply a TRUSTED_PROXIES value the way the provider does at boot.
 */
function trustProxies(string $value): void
{
    config(['app.trusted_proxies' => $value]);
    app()->getProvider(ProxyServiceProvider::class)->boot();
}

/**
 * Request the client address the application sees, through a peer that sends X-Forwarded-For.
 */
function clientIpSeenThrough(string $peer, string $forwardedFor): string
{
    return test()->withServerVariables(['REMOTE_ADDR' => $peer])
        ->withHeader('X-Forwarded-For', $forwardedFor)
        ->get('/_test/client-ip')
        ->assertOk()
        ->getContent();
}

test('forwarded headers are ignored when no proxy is trusted', function (): void {
    expect(config('app.trusted_proxies'))->toBe('')
        ->and(clientIpSeenThrough('10.0.0.1', '203.0.113.7'))->toBe('10.0.0.1');
});

test('forwarded headers are honoured from a trusted proxy', function (): void {
    trustProxies('10.0.0.1');

    expect(clientIpSeenThrough('10.0.0.1', '203.0.113.7'))->toBe('203.0.113.7');
});

test('a trusted range and a list of proxies are accepted', function (): void {
    trustProxies(' 192.0.2.1 , 10.0.0.0/8 ,');

    expect(clientIpSeenThrough('10.20.30.40', '203.0.113.7'))->toBe('203.0.113.7')
        ->and(clientIpSeenThrough('192.0.2.1', '203.0.113.8'))->toBe('203.0.113.8');
});

test('forwarded headers are ignored from a peer outside the trusted proxies', function (): void {
    trustProxies('10.0.0.1');

    expect(clientIpSeenThrough('198.51.100.9', '203.0.113.7'))->toBe('198.51.100.9');
});
