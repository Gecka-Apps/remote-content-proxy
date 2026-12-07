# Configuration

All configuration is managed through environment variables and the `config/proxy.php` file.

## Environment Variables

Copy `.env.example` to `.env` and adjust the values:

```bash
cp .env.example .env
```

In production the configuration is cached (`php artisan optimize`, see [Deployment](deployment.md)): run it again after editing `.env`.

Boolean `PROXY_*` variables accept `true`/`false`, `1`/`0`, `on`/`off` and `yes`/`no`. A numeric variable that is empty or does not parse as an integer falls back to its default, and so does a boolean that is empty or unrecognised.

### Application Settings

| Variable | Default | Description |
|----------|---------|-------------|
| `CACHE_STORE` | `file` | Laravel cache store, which backs the rate limiter and the lock that lets one request fetch a URL while concurrent requests for it wait. The content itself goes to the content cache (`PROXY_CACHE_*`). Use `file` or `redis` (the `cache` Redis connection, database `REDIS_CACHE_DB`, `1` by default, with locks on the `default` connection): `database` needs a cache table that no migration creates, and `array` keeps nothing between requests, so nothing is rate limited |
| `DB_CONNECTION` | `sqlite` | Database holding the API keys: `sqlite` uses `database/database.sqlite` (or the path in `DB_DATABASE`); `mysql` and `mariadb` read `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`, and need `pdo_mysql` |
| `LOG_CHANNEL` | `stack` | Laravel log channel. `stack` writes to the channels listed in `LOG_STACK` (`single` by default: `storage/logs/laravel.log`); `daily` rotates that file every day |
| `LOG_LEVEL` | `debug` | Lowest level the log channel writes, applied on top of `PROXY_LOG_LEVEL` |
| `TRUSTED_PROXIES` | empty | Comma-separated addresses or CIDR ranges of the reverse proxies whose `X-Forwarded-*` headers are honoured. Empty, the headers are ignored and the client address is the peer address. `*` trusts any peer and is only safe when nothing but the proxy can reach the application |

Behind a reverse proxy that forwards HTTP to the application (HAProxy, an nginx `proxy_pass`, a load balancer), set `TRUSTED_PROXIES` to its address: otherwise every client without a valid key is seen with the proxy's address and shares its rate limit bucket. Nginx or Apache talking to PHP-FPM directly passes the client address and needs nothing.

### Proxy Settings

| Variable | Default | Description |
|----------|---------|-------------|
| `PROXY_REQUIRE_API_KEY` | `true` | Require API key authentication. Only an explicit false value (`false`, `0`, `off`, `no`) disables it; an empty or unrecognised value keeps it on |
| `PROXY_BASE_URL` | `APP_URL` | Public proxy URL for rewriting CSS `url()` references |
| `PROXY_MAX_FILE_SIZE` | `10485760` | Maximum file size for images/CSS/fonts (10 MB) |
| `PROXY_MAX_VIDEO_SIZE` | `52428800` | Maximum file size for videos (50 MB) |
| `PROXY_TIMEOUT` | `10` | Timeout in seconds for one attempt, covering the whole transfer, body included: a large video must arrive within it, and within `PROXY_TOTAL_TIMEOUT`. Values below 1 count as 1 |
| `PROXY_TOTAL_TIMEOUT` | `30` | Total time budget in seconds for one resource, across redirects, retries and backoff delays; values below 1 count as 1 |
| `PROXY_CONNECT_TIMEOUT` | `10` | Connection timeout in seconds, TLS handshake included; values below 1 count as 1 |
| `PROXY_LOW_SPEED_LIMIT` | `1000` | Abort if speed drops below (bytes/sec) |
| `PROXY_LOW_SPEED_TIME` | `10` | Time threshold for low speed detection |
| `PROXY_MAX_RETRIES` | `3` | Total number of attempts per redirect hop (1 s, then 2 s between them), on connection failures and 5xx answers only; values below 1 count as 1 |
| `PROXY_USER_AGENT` | Thunderbird UA | User agent for fetching content |

### Rate Limiting

| Variable | Default | Description |
|----------|---------|-------------|
| `PROXY_RATE_LIMIT_ENABLED` | `true` | Enable rate limiting |
| `PROXY_RATE_LIMIT_MAX_REQUESTS` | `100` | Max requests per window for a key without an allowance of its own (`apikey:limit`), and for requests without a valid key (counted per IPv4 address, or per /64 prefix for IPv6) |
| `PROXY_RATE_LIMIT_WINDOW` | `60` | Time window in seconds |

### Caching

| Variable | Default | Description |
|----------|---------|-------------|
| `PROXY_CACHE_ENABLED` | `true` | Enable content caching |
| `PROXY_CACHE_DRIVER` | `file` | Cache driver, `file` or `redis` (see below). Any other value runs the file driver and logs a warning |
| `PROXY_CACHE_TTL` | `86400` | Cache TTL in seconds (24 hours) |
| `PROXY_CACHE_PATH` | `<project>/storage/app/proxy-cache` | Cache directory of the file driver. A relative path is taken from the project root, whatever the working directory of PHP-FPM or the CLI; an empty value means the default |
| `PROXY_CACHE_MAX_SIZE` | `104857600` | Maximum cache size of the file driver (100 MB) |
| `PROXY_CACHE_CLEANUP_THRESHOLD` | `90` | Percentage of `PROXY_CACHE_MAX_SIZE` above which a write runs an inline cleanup (file driver, see below) |
| `PROXY_CACHE_RESPECT_CLIENT_HEADERS` | `false` | Honor client cache bypass (Ctrl+F5) |

**File driver:** each entry is one file under `PROXY_CACHE_PATH`, a header line holding the content type and the expiry followed by the body, written to a temporary file and moved into place in one rename. Reading an entry refreshes its modification time. A write checks the size of the cache at most once every five minutes, and when it finds it above `PROXY_CACHE_CLEANUP_THRESHOLD` it runs a cleanup inline: expired and unreadable entries are removed, and only if the live entries left still exceed `PROXY_CACHE_MAX_SIZE` are the least recently used ones evicted until the cache fits. The daily `proxy:cache:maintain` runs the same cleanup (see [CLI Commands](cli.md#cache-maintenance)). Between two checks the cache can grow past `PROXY_CACHE_MAX_SIZE`: the limit is soft.

**Redis driver:** the content cache uses the `default` Redis connection of `config/database.php`, not its `cache` connection: `REDIS_HOST`, `REDIS_PORT`, `REDIS_USERNAME`, `REDIS_PASSWORD`, `REDIS_DB` (or `REDIS_URL` for all of them), the key prefix `REDIS_PREFIX`, and `REDIS_CLIENT` (`phpredis` by default, which needs the `redis` extension; `predis` needs `composer require predis/predis`). Each entry is a key with a TTL of `PROXY_CACHE_TTL`, holding JSON with the body Base64-encoded. Reading or writing one builds several copies of the body in the PHP worker (the raw body, its Base64 form, the JSON string), so a large video takes several times its size in memory: prefer the file driver when the proxy serves many videos. `PROXY_CACHE_MAX_SIZE` and `PROXY_CACHE_CLEANUP_THRESHOLD` do not apply: the memory the cache takes is bounded by the `maxmemory` setting and eviction policy of the Redis server.

**Client Cache Control:**

When `PROXY_CACHE_RESPECT_CLIENT_HEADERS` is `true`, the proxy respects HTTP cache control headers from clients:
- `Cache-Control: no-cache` - Bypasses cache and fetches fresh content
- `Cache-Control: no-store` - Bypasses cache and fetches fresh content
- `Pragma: no-cache` - Bypasses cache (HTTP/1.0 compatibility)

This allows users to force refresh content with Ctrl+F5 in their browser. Set to `false` in production to prevent cache bypass abuse.

### SVG to PNG

| Variable | Default | Description |
|----------|---------|-------------|
| `PROXY_SVG_TO_PNG` | `false` | Serve every SVG as a PNG, rendered by `rsvg-convert` after sanitization |
| `PROXY_RSVG_CONVERT` | `rsvg-convert` | Name or path of the `rsvg-convert` binary |
| `PROXY_SVG_PNG_MAX_DIMENSION` | `2048` | Largest width or height of the PNG in pixels, between 16 and 32767 |
| `PROXY_SVG_PNG_TIMEOUT` | `5` | Seconds one conversion may run, at least 1 |

With `PROXY_SVG_TO_PNG=true`, a response that would have been `image/svg+xml` is `image/png`: the client never receives SVG markup. This needs the `rsvg-convert` binary of librsvg (`apt install librsvg2-bin` on Debian and Ubuntu) and a PHP that may start processes, so `proc_open` must not be in `disable_functions`.

- The PNG has the size the SVG declares, in CSS pixels at 96 dpi (`width` and `height`, or the `viewBox` when they are missing or relative). It is not enlarged for high density screens. A size set through CSS on the root element is ignored, and the renderer is always given the size of the output, so it cannot be led into drawing a larger image than the one computed here.
- An SVG larger than `PROXY_SVG_PNG_MAX_DIMENSION` on either side is scaled down to fit, keeping its proportions. One that declares neither a size nor a `viewBox` is scaled to fit that same square.
- An SVG that cannot be rendered (missing binary, timeout, invalid document, PNG over `PROXY_MAX_FILE_SIZE`) gets a `502`, and the cause is logged as a warning. The SVG itself is never served as a fallback.
- Animations and scripts do not survive: the PNG is the first frame. Text is drawn with the fonts installed on the server.
- The cache keeps the PNG, so a resource is rendered once. An SVG cached before the option was turned on is fetched and rendered again on its next request. Turning the option off leaves the cached PNGs in place until they expire: run `php artisan proxy:cache:clear` to serve SVG again at once.

### Logging

| Variable | Default | Description |
|----------|---------|-------------|
| `PROXY_LOG_LEVEL` | `normal` | Verbosity of the proxy controller: `minimal`, `normal`, or `verbose` |
| `PROXY_LOG_FULL_URL` | `false` | Add the full URL to errors and warnings, for debugging |

With `PROXY_LOG_FULL_URL` off, a log line carries a hash of the URL and its host, never the URL itself: URLs in cURL error messages and in malformed redirect targets are replaced with `[url hidden]`, and a path segment that does not decode is logged by its length.

`PROXY_LOG_LEVEL` filters the messages of the proxy controller only. The URL validator (blocked ports), the CSS and SVG sanitizer and the content cache write their warnings at every level, and so does the cache with the info lines of an inline cleanup. Laravel's `LOG_LEVEL` filters everything on top.

**Log Levels:**

| Level | What is logged |
|-------|----------------|
| `minimal` | Errors only (blocked URLs, fetch failures, exceptions) |
| `normal` | Errors + warnings (retries, redirects, content issues) |
| `verbose` | Everything including cache hits and successful fetches |

**Log Format Examples:**

```
# Error (always logged), with PROXY_LOG_FULL_URL on: type, reason, URL hash, the URL itself, host, and the details of the check that failed
[2026-01-14 20:39:54] production.ERROR: [Proxy] BLOCKED_URL: IP is in private range (RFC1918), 192.168.0.0/16 {"url_hash":"16e218b70a465bb9","url":"https://192.168.1.1/image.png","host":"192.168.1.1","error_type":"BLOCKED_URL","reason":"IP is in private range (RFC1918), 192.168.0.0/16","ip":"192.168.1.1"}

# Warning (normal + verbose), with PROXY_LOG_FULL_URL off
[2026-01-14 20:39:54] production.WARNING: [Proxy] Retrying fetch (attempt 2/3) {"url_hash":"16e218b70a465bb9","host":"example.com","delay_ms":1000,"reason":"HTTP 503"}

# Info (verbose only): hash and host, never the full URL
[2026-01-14 20:39:54] production.INFO: [Proxy] Fetched and cached {"url_hash":"16e218b70a465bb9","host":"example.com","content_type":"image/png","size":12345}
```

## Settings in `config/proxy.php` only

A few lists have no environment variable and are edited in `config/proxy.php`:

| Key | Default | Description |
|-----|---------|-------------|
| `allowed_ports` | `80, 443, 8080, 8443` | Destination ports accepted; a URL with any other explicit port is refused |
| `allowed_schemes` | `http, https` | URL schemes accepted |
| `allowed_content_types` | see below | MIME types served |
| `blocked_domains`, `blocked_ips`, `blocked_ranges` | see below | Destinations refused |
| `security_headers` | see below | Headers added to the responses of `/i/{base64Url}` |

In a Git checkout, such an edit is a local change to a tracked file, and `git checkout <tag>` refuses to run when the new tag changes that file too. Carry it across an update with `git stash` before the checkout and `git stash pop` after it, then settle any conflict if the new version changed the same lines. With a release tarball, apply the same edits to the file shipped with the new version rather than copying the old file over it. Run `php artisan optimize` again either way.

## Blocked Domains & IPs

The proxy blocks access to internal networks and cloud metadata endpoints by default:

**Blocked Domains:**
- `localhost`, `localhost.localdomain`
- `internal`, `local`, `private`, `intra`, `lan`, `corp`, `home`
- `metadata.google.internal`, `metadata.goog`
- `kubernetes.default.svc`, `kubernetes.default`

**Blocked IPs:**
- `127.0.0.1`, `0.0.0.0`, `::1`, `::`
- `169.254.169.254` (instance metadata service of AWS, Azure and Google Cloud)
- `169.254.169.253` (Amazon VPC DNS resolver)
- `169.254.169.252`, `169.254.0.1`

The link-local addresses are also inside `169.254.0.0/16`, which the blocked ranges refuse as a whole.

**Blocked Ranges** (`config/proxy.php`, `blocked_ranges`):
- Every range that is not globally routable: RFC1918, carrier-grade NAT (`100.64.0.0/10`), loopback, link-local, documentation, benchmarking, multicast, `240.0.0.0/4`
- IPv6 unique local, link-local, site-local, multicast, documentation, discard
- The IPv6 transition prefixes carrying an IPv4 address: IPv4-mapped, IPv4-translated, IPv4-compatible, NAT64, 6to4, Teredo

## Security Headers

Every response of `/i/{base64Url}` includes these security headers: content, errors from the controller, and the `401` and `429` answers. Responses outside that route (`/`, `/up`, a `404` for an unknown path or a segment the route refuses) do not carry them.

```
X-Content-Type-Options: nosniff
X-Frame-Options: DENY
Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; media-src 'self'; font-src 'self'
Referrer-Policy: no-referrer
```

## Allowed Content Types

### Images
- `image/jpeg`
- `image/png`
- `image/gif`
- `image/webp`
- `image/svg+xml` (sanitized, or served as `image/png` with `PROXY_SVG_TO_PNG`)
- `image/bmp`
- `image/x-icon`
- `image/vnd.microsoft.icon`
- `image/avif`

### Stylesheets
- `text/css` (sanitized)

### Fonts
- `font/woff`
- `font/woff2`
- `font/ttf`
- `font/otf`
- `font/eot`
- `application/font-woff`
- `application/font-woff2`
- `application/x-font-ttf`
- `application/x-font-otf`
- `application/vnd.ms-fontobject`

### Videos
- `video/mp4`
- `video/webm`
- `video/ogg`
- `video/quicktime`
- `video/x-msvideo` (AVI)
- `video/x-matroska` (MKV)
