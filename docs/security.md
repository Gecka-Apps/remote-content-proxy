# Security

## Overview

Remote Content Proxy is a security-focused proxy designed for email clients (Thunderbird, Roundcube). It intercepts external resource requests from HTML emails and serves them through a controlled pipeline that validates, sanitizes, and caches content before delivering it to the client.

All external content (images, CSS, fonts, videos) loaded by the email client passes through this proxy, preventing direct contact between the email client and potentially malicious remote servers.

## Protection Layers

### 1. SSRF Prevention

Server-Side Request Forgery is the primary threat model for any server-side proxy.

**Domain Blocklist**
- Blocks `localhost`, `*.local`, `*.internal`, and other internal hostnames
- Blocks cloud metadata endpoints: `metadata.google.internal`, `kubernetes.default.svc`
- Subdomain matching: blocking `evil.com` also blocks `sub.evil.com`
- A trailing dot is ignored when matching: `localhost.` is `localhost`
- Configurable via `config('proxy.blocked_domains')`

**IP Validation**
- Blocks every range that is not globally routable, from an explicit CIDR list: RFC1918 (10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16), carrier-grade NAT (100.64.0.0/10), loopback, link-local, `0.0.0.0/8`, the documentation and benchmarking ranges, multicast (224.0.0.0/4) and `240.0.0.0/4`
- Same for IPv6: `::1`, `::`, unique local (fc00::/7), link-local (fe80::/10), site-local, multicast (ff00::/8), the documentation and discard ranges
- Blocks the IPv6 transition prefixes that embed an IPv4 address: IPv4-mapped (`::ffff:0:0/96`), IPv4-translated (`::ffff:0:0:0/96`), IPv4-compatible (`::/96`), NAT64 (`64:ff9b::/96`), 6to4 (`2002::/16`), Teredo (`2001::/32`)
- Blocks the cloud metadata address `169.254.169.254` (AWS, Azure, Google Cloud) and the rest of link-local `169.254.0.0/16`, the Amazon VPC DNS resolver `169.254.169.253` included
- Explicit blocklist for `127.0.0.1`, `0.0.0.0`, `::1`, `::` and others
- Configurable via `config('proxy.blocked_ips')` and `config('proxy.blocked_ranges')`

**Numeric Host Forms**
- A host whose last label is all digits or starts with `0x` (`2130706433`, `0x7f000001`, `017700000001`, `127.1`) is refused unless it is a plain dotted-quad address
- cURL reads these forms as IPv4 addresses and connects to them without consulting `CURLOPT_RESOLVE`, so they would bypass both the IP checks and the DNS pinning

**IPv6-Mapped IPv4 Detection**
- Detects `::ffff:127.0.0.1` (dotted-decimal mapped)
- Detects `::ffff:7f00:1` (hex-mapped) and converts to IPv4 for validation
- Detects deprecated `::127.0.0.1` (IPv4-compatible) format
- Prevents SSRF bypass via IPv6 encoding of private IPv4 addresses

**DNS Rebinding Protection**
- DNS is resolved **once** before the HTTP request
- The resolved IP is pinned via `CURLOPT_RESOLVE` for the entire request lifecycle
- Prevents time-of-check/time-of-use attacks where DNS changes between validation and fetch

**Redirect Validation**
- Redirects are never followed by the HTTP client (`allow_redirects` is off); the proxy follows them itself, one hop at a time, up to 5 hops
- Each `Location:` target (relative ones resolved against the current URL) is resolved and validated against the same SSRF rules as the original URL
- The next hop is pinned via `CURLOPT_RESOLVE` to the IP that was just validated, so the DNS pinning survives every redirect
- cURL never follows a redirect itself, so the scheme of every hop goes through the same `allowed_schemes` check
- All hops share the total time budget (`PROXY_TOTAL_TIMEOUT`)

### 2. URL Validation

**Scheme Allowlist**
- Only `http` and `https` schemes are accepted
- `ftp`, `file`, `data`, `javascript`, `vbscript`, `php` schemes are blocked
- Configurable via `config('proxy.allowed_schemes')`

**Port Restrictions**
- Only ports **80**, **443**, **8080**, and **8443** are allowed
- Prevents the proxy from being used as a port scanner against internal services
- Blocked port attempts are **logged** (`Log::warning`) with hostname and port number for monitoring
- Configurable via `config('proxy.allowed_ports')`
- Requests with no explicit port use the scheme default (80/443) and are always allowed

**URL Normalization**
- The checks run on a copy without surrounding whitespace, null bytes (`\0`) and control characters (`\x00-\x1F`, `\x7F`). The URL is requested as received: those bytes stay in it and the HTTP client percent-encodes them (a trailing newline goes out as `%0A`)
- Does NOT urldecode the URL: percent-encoded bytes reach the remote server as they are
- The whole URL must pass `filter_var(FILTER_VALIDATE_URL)`, which rejects the confusable forms (a backslash before `@`, a second `:` in the authority) where a lenient parser and cURL could disagree on the host

**Path and query are not inspected.** Once the scheme, the host and the port are settled, nothing in the rest of the URL changes what the proxy connects to, and cURL reads the authority the same way `parse_url()` does (userinfo tricks such as `https://good.com%5c@evil.com/` land on `evil.com` for both). A query value that happens to contain `data:` or `../` is the remote server's business and is passed through.

### 3. Content Security

**Content-Type Validation**
- Allowlist of MIME types: images, CSS, fonts, videos (see `config('proxy.allowed_content_types')`)
- The `Content-Type` sent by the server is parsed and kept when it is on the allowlist
- When it is missing or not on the allowlist, the type is detected from the content; content whose detected type is not on the allowlist either is refused

**Content Type Detection** (`ContentTypeDetector`)
- PHP's finfo is asked first, and its answer is kept when it names an allowed type
- When finfo names a type outside the allowlist (TrueType fonts come out as `font/sfnt`, an SVG that opens with a comment as `text/plain` or `text/html`) or nothing at all, magic bytes decide
- Binary signatures: JPEG, PNG, GIF, WebP, AVIF, BMP, ICO, WOFF/WOFF2, TTF, OTF, EOT, MP4, QuickTime, WebM, Matroska, Ogg, AVI
- SVG: `<svg` must open the document within the first 1024 bytes, preceded at most by whitespace, an XML declaration, a doctype and comments
- CSS, checked last as the loosest test: after leading comments, whitespace and a byte order mark, the text must open with a CSS at-rule, or with a selector followed by a block whose first item is a `property: value` declaration, which tells a stylesheet apart from other brace languages

**Size Limits**
- Default: 10 MB for images/CSS/fonts, 50 MB for videos
- Configurable via `PROXY_MAX_FILE_SIZE` and `PROXY_MAX_VIDEO_SIZE`
- The cap is chosen from the announced `Content-Type` as soon as the headers arrive: the video limit for `video/*`, the file limit for anything else, a missing type included
- Enforced while downloading, not after: a `Content-Length` above the cap is refused before the body starts, and cURL aborts the transfer as soon as the body crosses the cap. A server that streams without end, announces a wrong `Content-Length` or serves a compression bomb (the cap counts decompressed bytes) cannot fill the worker's memory
- The limit of the type finally retained (which magic byte detection can change) is applied to the downloaded body afterwards

**SVG Sanitization** (`enshrined/svg-sanitize`)
- Removes `<script>` tags and all JavaScript event handlers
- Removes external references (remote resources, XLink)
- Blocks XML entity injection (XXE)
- Minifies output
- Runs the CSS of `<style>` elements and `style` attributes through the CSS sanitizer below. Their `url()` references are not proxied: anything other than a `#fragment` or an embedded `data:` image or font becomes `about:invalid`, so the SVG loads nothing remote. A style the CSS sanitizer rejects removes the element or attribute that carried it

**SVG Rasterization** (optional, `rsvg-convert`)
- With `PROXY_SVG_TO_PNG=true`, the sanitized SVG is rendered to PNG and only the PNG is served, so no SVG markup reaches the client at all
- The document is piped to `rsvg-convert` and the PNG read back from it: nothing is written to disk, and the command line holds no data from the document
- librsvg fetches nothing over the network, and a document read from standard input has no base path, so it cannot load local files either
- The output is bounded in pixels (`PROXY_SVG_PNG_MAX_DIMENSION`), in time (`PROXY_SVG_PNG_TIMEOUT`) and in bytes (`PROXY_MAX_FILE_SIZE`)
- A document that fails to render is refused with a `502`, never served as SVG

**CSS Sanitization** (`sabberworm/php-css-parser`)

CSS is parsed into an Abstract Syntax Tree (AST) and each node is inspected. Every block is walked, `@media`, `@supports`, `@font-face`, `@page` and the keyframe selectors of `@keyframes` included. **Rejected** drops the whole stylesheet, **Stripped** drops the declaration.

| Threat | Action |
|---|---|
| `@import` rules | **Removed**: prevents loading external stylesheets |
| `expression()` function | **Rejected**: IE JavaScript execution in CSS |
| `javascript:` / `vbscript:` in `url()` | **Rejected**: script protocol injection |
| `behavior` property | **Stripped**: IE HTC component loading |
| `-moz-binding` property | **Stripped**: Firefox XBL binding |
| External `url()` (http/https) | **Rewritten** to proxy URL (see below) |
| Protocol-relative `url()` (`//...`) | **Rewritten** to proxy URL with `https:` prefix |
| Relative/absolute path `url()` | **Replaced** with `about:invalid` (cannot be resolved) |
| Quoted URLs in `image-set()`, `-webkit-image-set()`, `image()` and `src()` | Same treatment as `url()`; resolution units such as `2x` stay attached to their number |
| `data:image/*`, `data:font/*` URIs | **Preserved**: safe embedded content |
| `#fragment` references | **Preserved**: internal SVG/filter references |
| Items the sanitizer does not handle | **Removed**: anything other than rule sets, at-rule blocks, `@charset`, `@namespace` and semicolon-terminated at-rules such as `@layer base, components;` |
| HTML/script injection in CSS | **Rejected**: `<script>`, `</script>`, `<!--`, `-->` |
| Null bytes | **Stripped** before parsing |

**CSS URL Rewriting**: external `url()` references are rewritten to go through the proxy, under its base URL: `PROXY_BASE_URL`, or `APP_URL` when it is not set. Only when neither is set do they become `about:invalid`. For example:
```css
/* Before */
body { background: url("https://cdn.example.com/bg.png"); }
/* After */
body { background: url("https://your-proxy.com/i/{base64url}"); }
```

### 4. Network Security

**SSL/TLS**
- Certificate validation is enforced (cURL defaults)
- Only HTTP and HTTPS protocols allowed at the cURL level (Guzzle's `protocols` option, which sets `CURLOPT_PROTOCOLS_STR`, or `CURLOPT_PROTOCOLS` before cURL 7.85)

**Timeout Controls**
- Connection timeout: 10s (configurable via `PROXY_CONNECT_TIMEOUT`)
- Transfer timeout: 10s per attempt (configurable via `PROXY_TIMEOUT`)
- Total timeout: 30s for one resource, across every redirect hop, retry and backoff delay (configurable via `PROXY_TOTAL_TIMEOUT`). Each attempt gets at most what remains of it, and a retry whose backoff delay would reach it is not made
- Low-speed detection: transfer aborted if speed drops below 1000 bytes/sec for 10s

**Retry with Exponential Backoff**
- Up to 3 attempts per redirect hop (`PROXY_MAX_RETRIES`, values below 1 count as 1) with exponential delays (1s, 2s)
- Only connection failures and 5xx answers are retried; a 4xx or a redirect is handled at once, so a dead link does not hold a worker through the backoff schedule
- Each retry is logged for monitoring

### 5. Access Control

**API Key Authentication**
- 256-bit cryptographically random keys (64 hex characters)
- Keys are **hashed with SHA-256** before storage: the plaintext key is shown **once** at creation and cannot be retrieved afterwards
- Database compromise does not reveal usable API keys
- Lookup: `hash('sha256', $input)` is compared against stored hash
- Supports revocation with timestamp
- Multiple authentication methods: `Authorization: Bearer`, `X-API-Key` header, `?api_key=` query parameter
- Configurable via `PROXY_REQUIRE_API_KEY`: only an explicit false value (`false`, `0`, `off`, `no`) disables it, an empty or unrecognised value keeps it on
- A missing or invalid key gets a `text/plain` `401` with the security headers

**Rate Limiting**
- Per API key when the request carries a valid one, per client address otherwise; an unknown or revoked key does not open a bucket of its own, the attempts count against the address
- A client address is bucketed by its IPv4 address, or by its /64 prefix for IPv6, since an IPv6 subscriber usually holds a whole /64 and can pick any address in it. An IPv4-mapped address counts as its IPv4 address
- `X-Forwarded-For` is honoured only from the reverse proxies listed in `TRUSTED_PROXIES`; behind an unlisted proxy every client without a valid key shares the proxy's bucket
- Exceeding the limit gets a `text/plain` `429` with body `Too Many Requests`, `Retry-After`, the `X-RateLimit-*` headers and the security headers
- Each key may carry its own allowance (`apikey:create --rate-limit`, `apikey:limit`); a key without one uses `PROXY_RATE_LIMIT_MAX_REQUESTS`. The window is the same for every key
- Default: 100 requests per 60 seconds
- Configurable via `PROXY_RATE_LIMIT_*`

**Usage Tracking**
- `last_used_at` timestamp updated on each valid request
- Throttled to max once per 5 minutes to avoid excessive DB writes
- Enables detection of unused/abandoned keys

### 6. Response Hardening

Every response of `/i/{base64Url}` includes security headers: content, errors from the controller, `401` and `429`. Responses outside that route (`/`, `/up`, the `404` for an unknown path or a segment the route refuses) do not.

| Header | Value | Purpose |
|---|---|---|
| `X-Content-Type-Options` | `nosniff` | Prevents MIME type sniffing |
| `X-Frame-Options` | `DENY` | Prevents framing/clickjacking |
| `Content-Security-Policy` | `default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; media-src 'self'; font-src 'self'` | Restricts resource loading |
| `Referrer-Policy` | `no-referrer` | Prevents referer header leakage |

Successful responses also include:
- `Cache-Control: immutable, max-age=86400, private`, so the browser keeps the content for a day, whatever `PROXY_CACHE_TTL` says, and a shared cache does not replay a response served behind an API key

### 7. Cache Security

- Cache keys are derived from URL hashes (SHA-256)
- Cache bypass via client headers (`Cache-Control: no-cache`) is **disabled by default** to prevent abuse
- Configurable via `PROXY_CACHE_RESPECT_CLIENT_HEADERS`
- Cache stampede protection: concurrent misses for one URL wait on a lock (in the `CACHE_STORE` store) while one request fetches it, then read its result from the cache. A waiter gives up after 5 seconds, looks in the cache once more and otherwise fetches the URL itself, and the lock expires after 30 seconds if its holder dies. No lock is taken when the cache is off or on a client cache bypass, since no other request would read that result
- Only sanitized content is cached, and an expired entry is never served
- File driver: one file per entry, a header line followed by the body, written to a temporary file and renamed into place, so a concurrent reader gets the previous entry or the complete new one and a write cut short (full disk) leaves no partial entry. A file that is not a readable entry is a miss and is removed by the cleanup
- The size limit (`PROXY_CACHE_MAX_SIZE`) applies to the file driver, which evicts the least recently used entries first. Redis entries expire through their TTL, and the memory they take is bounded by the `maxmemory` setting of the Redis server
- The Laravel cache store refuses to unserialize objects (`serializable_classes` set to `false` in `config/cache.php`); the content cache stores JSON and raw bodies only

## Logging

Security events are logged with structured context:

| Event | Level | Details |
|---|---|---|
| Blocked URL | ERROR | URL hash, host, block reason |
| Blocked port | WARNING | Port number, hostname |
| Invalid URL | ERROR | URL hash, validation details |
| Fetch failure | ERROR | URL hash, HTTP status, attempts |
| `CSS contains HTML injection attempt` | WARNING | No URL hash; the URL is on the `FETCH_FAILED` line that follows |
| `Malicious CSS value detected` | WARNING | The property; the URL is on the `FETCH_FAILED` line that follows |
| Redirect to blocked URL | ERROR | Original URL hash, block reason, target host or address |
| Too many redirects | ERROR | Original URL hash, hop limit |
| Total timeout reached | ERROR | URL hash, attempts made |

Authentication failures (`401`) and rate limit rejections (`429`) are not logged by the application; they appear in the web server access log.

By default, logs carry a hash of the URL and its host, never the URL itself: URLs in cURL error messages and in malformed redirect targets are replaced with `[url hidden]`, and a path segment that does not decode is logged by its length. `PROXY_LOG_FULL_URL=true` adds the full URL, for debugging.

## Limitations

- **Port restrictions**: Only ports 80, 443, 8080, 8443 are allowed. Resources served on non-standard ports (e.g. `:3000`, `:8888`) will be blocked. Adjust `proxy.allowed_ports` if needed.
- **@import in CSS**: All `@import` rules are stripped. CSS that relies on `@import` for loading other stylesheets will lose those imports.
- **Relative URLs in CSS**: Relative and absolute-path URLs (`/images/bg.png`, `images/bg.png`) cannot be resolved without knowing the original base URL. They are replaced with `about:invalid`.
- **SVG remote references**: All remote references in SVGs are removed by the sanitizer, `url()` references in their styles included.
- **No WebSocket support**: The proxy only handles HTTP/HTTPS requests.
- **API key in CSS sub-resources**: When CSS URLs are rewritten to proxy URLs, the client (Thunderbird extension) is responsible for adding authentication to those sub-requests.
- **API key in the query string**: `?api_key=` is accepted for clients that cannot set headers, but it ends up in the web server access log and in browser history. Prefer `Authorization: Bearer` or `X-API-Key` whenever the client can send a header.

## Best Practices

1. **Always enable API key authentication** in production (`PROXY_REQUIRE_API_KEY=true`)
2. **Set `PROXY_BASE_URL`** to the proxy's public URL when it differs from `APP_URL`, which CSS URL rewriting uses otherwise
3. **Use HTTPS** for the proxy itself
4. **Monitor logs** for recurring blocked ports: they may indicate legitimate resources on non-standard ports
5. **Keep dependencies updated** (`enshrined/svg-sanitize`, `sabberworm/php-css-parser`)
6. **Keep full URL logging off** in production (`PROXY_LOG_FULL_URL`, off by default): URLs may carry tokens or personal data
7. **Configure rate limits** based on expected usage patterns, with a larger allowance for a key shared by many users (a webmail) than for a personal one
8. **Review blocked domains** and add organization-specific entries
9. **Disable client cache bypass** in production (`PROXY_CACHE_RESPECT_CLIENT_HEADERS=false`)
