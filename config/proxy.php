<?php

/**
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */

// Values from .env arrive as strings, while the services read them into
// int and bool typed properties under strict_types. An unset, empty or
// unparsable value falls back to the default.
$envInt = static function (string $key, int $default): int {
    $value = env($key);

    if (is_int($value)) {
        return $value;
    }

    if (!is_string($value)) {
        return $default;
    }

    return filter_var(trim($value), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $default;
};

// Accepts true/false, 1/0, on/off and yes/no.
$envBool = static function (string $key, bool $default): bool {
    $value = env($key);

    if (is_bool($value)) {
        return $value;
    }

    if (!is_string($value) || trim($value) === '') {
        return $default;
    }

    return filter_var(trim($value), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
};

// PHP-FPM and the CLI run from different working directories, so a relative
// path is taken from the project root. An empty value falls back to the default.
$envPath = static function (string $key, string $default): string {
    $value = trim((string) env($key, ''));

    if ($value === '') {
        return $default;
    }

    return str_starts_with($value, '/') ? $value : base_path($value);
};

return [
    /*
    |--------------------------------------------------------------------------
    | API Key Authentication
    |--------------------------------------------------------------------------
    |
    | Set to true to require API key authentication for all proxy requests.
    | Only an explicit false value (false, 0, off, no) allows open access;
    | an empty or unrecognised value keeps authentication required.
    |
    */
    'require_api_key' => $envBool('PROXY_REQUIRE_API_KEY', true),

    /*
    |--------------------------------------------------------------------------
    | Proxy Base URL
    |--------------------------------------------------------------------------
    |
    | Public base URL of this proxy instance. Used to rewrite url() references
    | inside proxied CSS files so that sub-resources (images, fonts) are also
    | fetched through the proxy instead of being stripped.
    |
    | When set, CSS url("https://example.com/bg.png") becomes:
    |   url("{base_url}/i/{base64url(https://example.com/bg.png)}")
    |
    | When null, external URLs are replaced with "about:invalid".
    | Defaults to APP_URL.
    |
    */
    'base_url' => env('PROXY_BASE_URL', env('APP_URL')),

    /*
    |--------------------------------------------------------------------------
    | Allowed Content Types
    |--------------------------------------------------------------------------
    |
    | List of allowed MIME types that can be proxied.
    | Organized by category: images, stylesheets, fonts, and videos.
    |
    */
    'allowed_content_types' => [
        // Images
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/svg+xml',
        'image/bmp',
        'image/x-icon',
        'image/vnd.microsoft.icon',
        'image/avif',

        // Stylesheets
        'text/css',

        // Fonts
        'font/woff',
        'font/woff2',
        'font/ttf',
        'font/otf',
        'font/eot',
        'application/font-woff',
        'application/font-woff2',
        'application/x-font-ttf',
        'application/x-font-otf',
        'application/vnd.ms-fontobject',

        // Videos
        'video/mp4',
        'video/webm',
        'video/ogg',
        'video/quicktime',
        'video/x-msvideo',
        'video/x-matroska',
    ],

    /*
    |--------------------------------------------------------------------------
    | Maximum File Size
    |--------------------------------------------------------------------------
    |
    | Maximum allowed size for proxied files in bytes.
    | Images/CSS/Fonts default: 10 MB (10 * 1024 * 1024)
    | Videos default: 50 MB (50 * 1024 * 1024)
    |
    */
    'max_file_size' => $envInt('PROXY_MAX_FILE_SIZE', 10 * 1024 * 1024),
    'max_video_size' => $envInt('PROXY_MAX_VIDEO_SIZE', 50 * 1024 * 1024),

    /*
    |--------------------------------------------------------------------------
    | Request Timeout
    |--------------------------------------------------------------------------
    |
    | Timeout in seconds for one attempt, from connection to the last byte of
    | the body. cURL reads 0 as no timeout, so values below 1 count as 1.
    | Default: 10 seconds
    |
    */
    'timeout' => max(1, $envInt('PROXY_TIMEOUT', 10)),

    /*
    |--------------------------------------------------------------------------
    | Connect Timeout
    |--------------------------------------------------------------------------
    |
    | Timeout in seconds for initial connection (includes SSL handshake).
    | Some servers (like IBM) may need longer connection times.
    | Values below 1 count as 1, as for the request timeout.
    | Default: 10 seconds
    |
    */
    'connect_timeout' => max(1, $envInt('PROXY_CONNECT_TIMEOUT', 10)),

    /*
    |--------------------------------------------------------------------------
    | Low Speed Detection
    |--------------------------------------------------------------------------
    |
    | Detect stalled transfers. If transfer speed drops below low_speed_limit
    | bytes per second for low_speed_time seconds, the transfer is aborted.
    |
    */
    'low_speed_limit' => $envInt('PROXY_LOW_SPEED_LIMIT', 1000), // bytes per second
    'low_speed_time' => $envInt('PROXY_LOW_SPEED_TIME', 10), // seconds

    /*
    |--------------------------------------------------------------------------
    | Retry Configuration
    |--------------------------------------------------------------------------
    |
    | Number of attempts per request, with exponential backoff between them.
    | Values below 1 count as 1: the request is always sent once.
    |
    */
    'max_retries' => max(1, $envInt('PROXY_MAX_RETRIES', 3)),

    /*
    |--------------------------------------------------------------------------
    | Total Timeout
    |--------------------------------------------------------------------------
    |
    | Time budget in seconds for one proxied resource, across every redirect
    | hop, retry and backoff delay. Each attempt gets at most what remains of
    | it, and a retry that cannot start within it is not made.
    | Default: 30 seconds
    |
    */
    'total_timeout' => max(1, $envInt('PROXY_TOTAL_TIMEOUT', 30)),

    /*
    |--------------------------------------------------------------------------
    | User Agent
    |--------------------------------------------------------------------------
    |
    | User agent string to use when fetching remote images.
    | Some servers check the user agent and may block requests with default agents.
    | Default: Thunderbird user agent for better compatibility with email services.
    |
    */
    'user_agent' => env('PROXY_USER_AGENT', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:146.0) Gecko/20100101 Thunderbird/146.0.1'),

    /*
    |--------------------------------------------------------------------------
    | Blocked Domains
    |--------------------------------------------------------------------------
    |
    | List of domains that should be blocked from being proxied.
    | This helps prevent SSRF attacks and access to internal services.
    |
    */
    'blocked_domains' => [
        // Localhost variations
        'localhost',
        'localhost.localdomain',

        // Internal/private network names
        'internal',
        'local',
        'private',
        'intra',
        'lan',
        'corp',
        'home',

        // Cloud metadata endpoints (SSRF targets)
        'metadata.google.internal',
        'metadata.goog',
        'kubernetes.default.svc',
        'kubernetes.default',
    ],

    /*
    |--------------------------------------------------------------------------
    | Blocked IPs
    |--------------------------------------------------------------------------
    |
    | Individual IP addresses that must never be contacted, checked before
    | the ranges below.
    |
    */
    'blocked_ips' => [
        // Localhost
        '127.0.0.1',
        '0.0.0.0',
        '::1',
        '::',

        // Link-local addresses, all inside 169.254.0.0/16 of the ranges below.
        // Instance metadata service of AWS, Azure and Google Cloud
        '169.254.169.254',

        // Amazon VPC DNS resolver
        '169.254.169.253',

        // Other link-local addresses
        '169.254.169.252',
        '169.254.0.1',
    ],

    /*
    |--------------------------------------------------------------------------
    | Blocked Ranges
    |--------------------------------------------------------------------------
    |
    | CIDR ranges a resolved address must not fall into, with the label used
    | in the log line. Covers everything that is not globally routable:
    | private, loopback, link-local, carrier-grade NAT, documentation,
    | multicast, and the IPv6 transition prefixes that embed an IPv4 address
    | (IPv4-mapped, IPv4-translated, NAT64, 6to4, Teredo).
    |
    */
    'blocked_ranges' => [
        // IPv4
        '0.0.0.0/8' => 'this-network range',
        '10.0.0.0/8' => 'private range (RFC1918)',
        '100.64.0.0/10' => 'shared address space (CGNAT, RFC6598)',
        '127.0.0.0/8' => 'loopback range',
        '169.254.0.0/16' => 'link-local range',
        '172.16.0.0/12' => 'private range (RFC1918)',
        '192.0.0.0/24' => 'IETF protocol assignments range',
        '192.0.2.0/24' => 'documentation range (TEST-NET-1)',
        '192.88.99.0/24' => '6to4 relay anycast range',
        '192.168.0.0/16' => 'private range (RFC1918)',
        '198.18.0.0/15' => 'benchmarking range',
        '198.51.100.0/24' => 'documentation range (TEST-NET-2)',
        '203.0.113.0/24' => 'documentation range (TEST-NET-3)',
        '224.0.0.0/4' => 'multicast range',
        '240.0.0.0/4' => 'reserved range',

        // IPv6
        '::/128' => 'unspecified address',
        '::1/128' => 'loopback address',
        '::/96' => 'IPv4-compatible range',
        '::ffff:0:0/96' => 'IPv4-mapped range',
        '::ffff:0:0:0/96' => 'IPv4-translated range',
        '64:ff9b::/96' => 'NAT64 range',
        '64:ff9b:1::/48' => 'local-use NAT64 range',
        '100::/64' => 'discard-only range',
        '2001::/32' => 'Teredo range',
        '2001:db8::/32' => 'documentation range',
        '2002::/16' => '6to4 range',
        'fc00::/7' => 'unique local range',
        'fe80::/10' => 'link-local range',
        'fec0::/10' => 'site-local range',
        'ff00::/8' => 'multicast range',
    ],

    /*
    |--------------------------------------------------------------------------
    | Allowed URL Schemes
    |--------------------------------------------------------------------------
    |
    | List of allowed URL schemes for image URLs.
    | Only http and https should be allowed for security.
    |
    */
    'allowed_schemes' => ['http', 'https'],

    /*
    |--------------------------------------------------------------------------
    | Allowed Ports
    |--------------------------------------------------------------------------
    |
    | Restrict which destination ports can be contacted. Only URLs with these
    | ports (or no explicit port) are allowed. This prevents the proxy from
    | being used as a port scanner against internal services.
    |
    | Default: 80 (HTTP), 443 (HTTPS), 8080 and 8443 (common alternatives).
    | Requests to any other port are rejected and logged.
    |
    */
    'allowed_ports' => [80, 443, 8080, 8443],

    /*
    |--------------------------------------------------------------------------
    | Security Headers
    |--------------------------------------------------------------------------
    |
    | Security headers to add to all responses (images and errors).
    |
    */
    'security_headers' => [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; media-src 'self'; font-src 'self'",
        'Referrer-Policy' => 'no-referrer',
    ],

    /*
    |--------------------------------------------------------------------------
    | SVG Rasterization
    |--------------------------------------------------------------------------
    |
    | When enabled, an SVG is sanitized, rendered with rsvg-convert (librsvg)
    | and served as image/png. A document that cannot be rendered is refused:
    | no SVG is served while this is on.
    |
    | binary: name or path of rsvg-convert.
    | max_dimension: largest width or height of the PNG in pixels. A larger
    | document, or one that declares no size, is scaled to fit.
    | timeout: seconds one conversion may run.
    |
    */
    'svg' => [
        'rasterize' => $envBool('PROXY_SVG_TO_PNG', false),
        'binary' => trim((string) env('PROXY_RSVG_CONVERT', '')) ?: 'rsvg-convert',
        'max_dimension' => min(32767, max(16, $envInt('PROXY_SVG_PNG_MAX_DIMENSION', 2048))),
        'timeout' => max(1, $envInt('PROXY_SVG_PNG_TIMEOUT', 5)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting
    |--------------------------------------------------------------------------
    |
    | Configure rate limiting to prevent abuse.
    | Limits are applied per API key, or per IP when the request carries no
    | valid key. max_requests is the allowance of a key that has none of its
    | own (see apikey:create --rate-limit and apikey:limit); the window is
    | the same for every key.
    |
    */
    'rate_limit' => [
        'enabled' => $envBool('PROXY_RATE_LIMIT_ENABLED', true),
        'max_requests' => $envInt('PROXY_RATE_LIMIT_MAX_REQUESTS', 100), // requests per window
        'window_seconds' => $envInt('PROXY_RATE_LIMIT_WINDOW', 60), // time window in seconds
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging
    |--------------------------------------------------------------------------
    |
    | Configure logging verbosity and behavior.
    |
    | Levels:
    | - 'minimal': Only log errors (blocked URLs, fetch failures, exceptions)
    | - 'normal': Log errors and warnings (retries, redirects, content issues)
    | - 'verbose': Log everything including successful fetches and cache hits
    |
    | By default, errors and warnings carry a hash of the URL and its host,
    | never the URL itself, which may hold tokens or personal data.
    | PROXY_LOG_FULL_URL=true adds the full URL, for debugging.
    |
    */
    'logging' => [
        'level' => env('PROXY_LOG_LEVEL', 'normal'),
        'log_full_url_on_error' => $envBool('PROXY_LOG_FULL_URL', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Image Cache
    |--------------------------------------------------------------------------
    |
    | Configuration for image caching to improve performance and reduce load.
    |
    | respect_client_cache_headers: When true, honors client cache control headers
    | (Cache-Control: no-cache, Pragma: no-cache) to bypass cache on Ctrl+F5.
    | Set to false in production to prevent cache bypass abuse.
    |
    */
    'cache' => [
        'enabled' => $envBool('PROXY_CACHE_ENABLED', true),
        'driver' => env('PROXY_CACHE_DRIVER', 'file'), // 'file' or 'redis', anything else is read as 'file'
        'ttl' => $envInt('PROXY_CACHE_TTL', 86400), // 24 hours in seconds
        'path' => $envPath('PROXY_CACHE_PATH', storage_path('app/proxy-cache')),
        'max_size' => $envInt('PROXY_CACHE_MAX_SIZE', 100 * 1024 * 1024), // 100 MB
        'cleanup_threshold' => $envInt('PROXY_CACHE_CLEANUP_THRESHOLD', 90), // Start cleanup at 90% capacity
        'respect_client_cache_headers' => $envBool('PROXY_CACHE_RESPECT_CLIENT_HEADERS', false),
    ],
];
