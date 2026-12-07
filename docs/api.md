# API Reference

## Endpoints

### Health Check

```
GET /
```

Returns the service name, the version from `composer.json` and a status, as JSON. No authentication and no rate limit.

**Response:**
```json
{
  "name": "Remote Content Proxy",
  "version": "2.0.0",
  "status": "ok"
}
```

```
GET /up
```

Laravel's liveness endpoint: `200` with an HTML page when the application boots, meant for uptime monitors.

### Proxy Content

```
GET /i/{base64Url}
```

Fetches and returns remote content (images, CSS, fonts, videos) through the proxy.

**Parameters:**

| Parameter | Location | Required | Description |
|-----------|----------|----------|-------------|
| `base64Url` | Path | Yes | URL-safe Base64 encoded content URL |
| `api_key` | Query/Header | If enabled | API key for authentication |

**Authentication Methods**, in the order they are looked up:

1. Header: `Authorization: Bearer your_key`
2. Header: `X-API-Key: your_key`
3. Query parameter: `?api_key=your_key`

The first credential present is the only one tried: a request with a wrong `Authorization: Bearer` key gets `401` even if its `X-API-Key` header or `api_key` parameter holds a valid key.

Prefer a header when the client can send one: a query parameter ends up in web server access logs and browser history.

**Success Response:**

- Status: `200 OK`
- Body: Content binary data
- Headers:
  ```
  Content-Type: image/jpeg
  Content-Length: 12345
  Cache-Control: immutable, max-age=86400, private
  X-RateLimit-Limit: 100
  X-RateLimit-Remaining: 99
  ```
  plus the security headers listed in [Configuration](configuration.md#security-headers). A text type is served with `; charset=utf-8` (`text/css; charset=utf-8`). The browser lifetime of one day is fixed: it does not follow `PROXY_CACHE_TTL`, which only sets how long the proxy keeps its own copy.

**Error Responses**, `text/plain` body with the message shown, plus the security headers:

| Status | Body | When |
|--------|------|------|
| `400 Bad Request` | `Invalid Base64 encoded URL` | The path segment does not decode |
| `400 Bad Request` | `Invalid or blocked URL` | Scheme, host, port or resolved address refused |
| `401 Unauthorized` | `API key required` / `Invalid API key` | Missing, unknown or revoked key |
| `429 Too Many Requests` | `Too Many Requests` | Rate limit exceeded, with `Retry-After` and the `X-RateLimit-*` headers |
| `502 Bad Gateway` | `Failed to fetch content` | Remote error, redirect refused, unsupported type, too large, sanitization failed, total timeout reached |
| `500 Internal Server Error` | `Error fetching content` | Unexpected exception |

A path segment with characters outside `[A-Za-z0-9_-]` does not match the route and gets Laravel's `404 Not Found`, without the security headers.

The `400` and `502` bodies are deliberately generic; the reason is in the application log (`PROXY_LOG_LEVEL`).

## URL Encoding

The proxy uses URL-safe Base64 encoding:

1. Standard Base64 encode the URL
2. Replace `+` with `-`
3. Replace `/` with `_`
4. Remove padding `=`

A segment that keeps its padding, or holds the standard Base64 `+` or `/`, does not match the route and gets the `404` page, not a `400`.

The decoded URL must be plain ASCII: a space or any non-ASCII character in it gets `400`. Percent-encode the path and the query, and convert an internationalized host name to Punycode (`xn--…`), before encoding. Do not leave whitespace or control characters around the URL either: a leading one gets `400`, a trailing one is percent-encoded by the HTTP client and sent to the remote server as part of the URL.

**Example:**

```php
// PHP
function encodeUrl(string $url): string {
    $base64 = base64_encode($url);
    return rtrim(strtr($base64, '+/', '-_'), '=');
}

// Usage
$encoded = encodeUrl('https://example.com/image.jpg');
// Result: aHR0cHM6Ly9leGFtcGxlLmNvbS9pbWFnZS5qcGc
```

```javascript
// JavaScript
function encodeUrl(url) {
    return btoa(url)
        .replace(/\+/g, '-')
        .replace(/\//g, '_')
        .replace(/=+$/, '');
}
```

`btoa()` only accepts characters up to U+00FF and throws on anything else, which a URL prepared as above never contains.

**Full Request Example:**

```
https://your-proxy.com/i/aHR0cHM6Ly9leGFtcGxlLmNvbS9pbWFnZS5qcGc?api_key=your_key
```

## Rate Limiting

When rate limiting is enabled, responses include these headers:

| Header | Description |
|--------|-------------|
| `X-RateLimit-Limit` | Requests per window for this key (or for the client address) |
| `X-RateLimit-Remaining` | Remaining requests in the current window |
| `Retry-After` | Seconds to wait (on 429 only) |
| `X-RateLimit-Reset` | Unix timestamp when the window resets (on 429 only) |

The bucket is the API key when the request carries a valid one, the client address otherwise: the IPv4 address, or the /64 prefix for IPv6 (an IPv4-mapped address such as `::ffff:192.0.2.1` counts as its IPv4 address). An unknown or revoked key counts against the client address. Behind a reverse proxy, the client address is only right when `TRUSTED_PROXIES` lists that proxy (see [Configuration](configuration.md#application-settings)). A key may have an allowance of its own (`apikey:limit`); others share `PROXY_RATE_LIMIT_MAX_REQUESTS`.
