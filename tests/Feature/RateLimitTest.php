<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'proxy.require_api_key' => true,
        'proxy.rate_limit.enabled' => true,
        'proxy.rate_limit.max_requests' => 3,
        'proxy.rate_limit.window_seconds' => 60,
    ]);
});

/**
 * Send a keyless proxy request from the given client address.
 */
function proxyRequestFrom(string $address): Illuminate\Testing\TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $address])
        ->get('/i/' . base64url('https://example.com/image.png'));
}

test('addresses of one IPv6 /64 share a bucket', function (): void {
    proxyRequestFrom('2001:db8:1:2::1')->assertStatus(401);
    proxyRequestFrom('2001:db8:1:2::2')->assertStatus(401);
    proxyRequestFrom('2001:db8:1:2:a:b:c:d')->assertStatus(401);

    proxyRequestFrom('2001:db8:1:2:ffff:ffff:ffff:ffff')->assertStatus(429);
});

test('another IPv6 /64 gets its own bucket', function (): void {
    foreach (range(1, 3) as $host) {
        proxyRequestFrom("2001:db8:1:2::{$host}")->assertStatus(401);
    }

    proxyRequestFrom('2001:db8:1:3::1')->assertStatus(401);
});

test('an IPv4-mapped IPv6 address counts as its IPv4 address', function (): void {
    foreach (range(1, 3) as $ignored) {
        proxyRequestFrom('192.0.2.10')->assertStatus(401);
    }

    proxyRequestFrom('::ffff:192.0.2.10')->assertStatus(429);
});

test('429 responses are plain text with the security headers and the rate limit headers', function (): void {
    config(['proxy.rate_limit.max_requests' => 1]);

    proxyRequestFrom('192.0.2.10')->assertStatus(401);
    $response = proxyRequestFrom('192.0.2.10');

    $response->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0');
    expect($response->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($response->getContent())->toBe('Too Many Requests');

    foreach (config('proxy.security_headers') as $name => $value) {
        $response->assertHeader($name, $value);
    }
});

test('IPv4 addresses keep a bucket each', function (): void {
    foreach (range(1, 3) as $ignored) {
        proxyRequestFrom('192.0.2.10')->assertStatus(401);
    }

    proxyRequestFrom('192.0.2.11')->assertStatus(401);
    proxyRequestFrom('192.0.2.10')->assertStatus(429);
});
