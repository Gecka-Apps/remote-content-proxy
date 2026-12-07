<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\ValidateApiKey;
use App\Services\ContentSanitizer;
use App\Services\ContentTypeDetector;
use App\Services\ImageCache;
use App\Services\SvgRasterizer;
use App\Services\UrlValidator;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Service provider for the remote content proxy.
 *
 * Registers core services as singletons and configures rate limiting
 * and the trusted reverse proxies.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */
class ProxyServiceProvider extends ServiceProvider
{
    /**
     * Register application services.
     *
     * Binds ImageCache, ContentSanitizer, ContentTypeDetector as singletons,
     * and registers UrlValidator and SvgRasterizer with their configuration
     * dependencies.
     *
     * @return void
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ImageCache::class);
        $this->app->singleton(ContentTypeDetector::class);

        $this->app->singleton(ContentSanitizer::class, function () {
            return new ContentSanitizer(
                proxyBaseUrl: config('proxy.base_url'),
            );
        });

        $this->app->singleton(SvgRasterizer::class, function () {
            return new SvgRasterizer(
                binary: config('proxy.svg.binary'),
                maxDimension: config('proxy.svg.max_dimension'),
                timeout: config('proxy.svg.timeout'),
                maxOutput: config('proxy.max_file_size'),
            );
        });

        $this->app->singleton(UrlValidator::class, function () {
            return new UrlValidator(
                blockedDomains: config('proxy.blocked_domains'),
                blockedIps: config('proxy.blocked_ips'),
                blockedRanges: config('proxy.blocked_ranges'),
                allowedSchemes: config('proxy.allowed_schemes'),
                allowedPorts: config('proxy.allowed_ports'),
            );
        });
    }

    /**
     * Bootstrap application services.
     *
     * Configures the 'proxy' rate limiter, keyed on the validated API key
     * when the request carries one and on the client address otherwise
     * (the /64 prefix for IPv6, see addressBucket()). A key
     * may carry its own allowance, the window and the fallback allowance
     * come from the proxy configuration.
     *
     * Hands the configured trusted proxies to the TrustProxies middleware.
     * This happens here and not in bootstrap/app.php because the
     * withMiddleware() callback runs when the HTTP kernel is resolved,
     * before the environment file and the configuration are loaded.
     *
     * @return void
     */
    public function boot(): void
    {
        $trustedProxies = config('app.trusted_proxies');

        if (is_string($trustedProxies) && $trustedProxies !== '') {
            TrustProxies::at($trustedProxies);
        }

        RateLimiter::for('proxy', function (Request $request) {
            if (!config('proxy.rate_limit.enabled')) {
                return Limit::none();
            }

            // Only a key that exists in the database gets its own bucket:
            // anything else shares the caller's IP bucket, so a made-up
            // header cannot open a fresh allowance on every request.
            $apiKey = ValidateApiKey::resolve($request);
            $bucket = $apiKey !== null ? 'key:' . $apiKey->getKey() : self::addressBucket($request->ip());

            $maxRequests = $apiKey?->rate_limit ?? (int) config('proxy.rate_limit.max_requests');
            $windowSeconds = max(1, (int) config('proxy.rate_limit.window_seconds'));

            return (new Limit(key: $bucket, maxAttempts: $maxRequests, decaySeconds: $windowSeconds))
                ->response(self::tooManyRequests(...));
        });
    }

    /**
     * Build the plain-text 429 response of the 'proxy' rate limiter.
     *
     * The throttle middleware hands over its Retry-After and X-RateLimit-*
     * headers and sends the returned response as is, so they are merged
     * here with the configured security headers.
     *
     * @param Request               $request The throttled request
     * @param array<string, string> $headers Rate limit headers from the throttle middleware
     * @return Response The 429 response
     */
    private static function tooManyRequests(Request $request, array $headers): Response
    {
        $securityHeaders = config('proxy.security_headers');

        return new Response('Too Many Requests', 429, $headers
            + ['Content-Type' => 'text/plain']
            + (is_array($securityHeaders) ? $securityHeaders : []));
    }

    /**
     * Rate limiter bucket for a client without a valid API key.
     *
     * An IPv6 subscriber is routinely given a whole /64 and can pick any
     * address in it, so IPv6 clients are bucketed by their /64 prefix. An
     * IPv4-mapped address (::ffff:a.b.c.d, seen on dual-stack sockets)
     * counts as the IPv4 address it carries, which keeps its own bucket.
     *
     * @param string|null $ip The client address as resolved by the request
     * @return string The bucket key
     */
    private static function addressBucket(?string $ip): string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return 'ip:' . $ip;
        }

        $packed = inet_pton($ip);

        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return 'ip:' . inet_ntop(substr($packed, 12));
        }

        return 'ip:' . inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
