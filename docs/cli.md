# CLI Commands

## API Key Management

### Create API Key

```bash
php artisan apikey:create "Key Name"

# With an allowance of its own instead of PROXY_RATE_LIMIT_MAX_REQUESTS
php artisan apikey:create "Webmail" --rate-limit=5000
```

Creates a new API key. The key is displayed only once and cannot be retrieved later. The output shows the name, the key and the limit, not the ID: `apikey:list` gives the ID that `apikey:limit` and `apikey:revoke` take.

The name is trimmed and must be non-empty, at most 255 characters. `--rate-limit` takes a number of requests per window from 1 to 4294967295.

### Set the Rate Limit of an API Key

```bash
# Requests per window for this key
php artisan apikey:limit <id> 5000

# Back to the global PROXY_RATE_LIMIT_MAX_REQUESTS
php artisan apikey:limit <id> default
```

The limit is a number from 1 to 4294967295. The window length (`PROXY_RATE_LIMIT_WINDOW`) is the same for every key.

### List API Keys

```bash
# List active keys
php artisan apikey:list

# List revoked keys
php artisan apikey:list --revoked

# List all keys
php artisan apikey:list --all
```

### Revoke API Key

```bash
php artisan apikey:revoke <id>

# Without confirmation, for scripts
php artisan apikey:revoke <id> --force
```

Revokes an API key by its ID, after confirmation unless `--force` is given. Without `--force`, a run that cannot read a confirmation (`-n` or `-q`, or standard input closed or empty: cron, `ssh -n`, `< /dev/null`) fails with exit code 1 and leaves the key active. Answering "no" at the prompt exits with code 0.

## Cache Management

### View Cache Info

```bash
php artisan proxy:cache:info
```

Displays cache statistics:

```
Proxy Cache Information:
  Total items: 1342
  Total size: 87.41 MB
  Max size: 100.00 MB
  Cache driver: file
  Cache path: /var/www/remote-content-proxy/storage/app/proxy-cache
  Cache TTL: 86400 seconds (24 hours)
  Least recently used entry: 2026-12-06 03:12:45
  Most recently used entry: 2026-12-07 09:41:02
```

`Total items` counts the readable entries, expired ones included; `Total size` adds up every entry file, unreadable ones included. Reading an entry refreshes its modification time, which the last two lines report, in UTC like every date the application prints or logs (the timezone is fixed in `config/app.php`). With the Redis driver, only the driver and the TTL are shown.

### Clear Cache

```bash
# Clear all entries (with confirmation)
php artisan proxy:cache:clear

# Clear all entries without confirmation
php artisan proxy:cache:clear --force

# Remove expired and unreadable entries, leave the size limit alone
php artisan proxy:cache:clear --expired
```

Clearing everything asks for confirmation unless `--force` is given. A run that cannot read one (`-n` or `-q`, or standard input closed or empty: cron, `ssh -n`, `< /dev/null`) fails with exit code 1 and clears nothing; answering "no" exits with code 0. `--expired` never asks.

With the Redis driver, `proxy:cache:clear` deletes the `proxy_*` keys under the connection prefix, and `--expired` has nothing to do: Redis drops an entry when its TTL runs out.

### Cache Maintenance

```bash
# Full maintenance
php artisan proxy:cache:maintain

# Preview changes (dry run)
php artisan proxy:cache:maintain --dry-run

# List every file removed
php artisan proxy:cache:maintain --details
```

Maintenance removes expired, unreadable and orphaned entries, evicts the least recently used entries until the cache fits `PROXY_CACHE_MAX_SIZE`, and removes temporary files older than one hour, left by a worker killed during a write. It only has work to do on the file driver: on Redis, which expires entries through their TTL, it prints `Nothing to maintain: the redis driver expires entries on its own.` and exits with code 0.

```
Starting proxy cache maintenance...

Cache maintenance completed:
  Expired entries removed: 213
  Orphaned entries removed: 2
  Entries evicted for size: 0
  Cache size after maintenance: 71.06 MB
  Max cache size: 100.00 MB
```

With `--details`, every removal is listed before the summary, as in `Removed proxy_3f9a… (14.27 KB): expired`, with the reason `expired`, `orphaned` or `over the size limit`.

## Scheduled Tasks

`proxy:cache:maintain` is scheduled daily at 03:00 UTC (`routes/console.php`; the application timezone is fixed to UTC in `config/app.php`), with `withoutOverlapping()` and its output appended to `storage/logs/proxy-cache-maintenance.log`. It runs once the Laravel scheduler is in the crontab:

```bash
* * * * * cd /path/to/project && php artisan schedule:run >> /dev/null 2>&1
```

Without it, expired entries are still ignored on read and a cache above `PROXY_CACHE_CLEANUP_THRESHOLD` is cleaned inline by the write that notices it, but below that threshold expired entries, orphaned files and leftover temporary files stay on disk. See [Deployment](deployment.md#scheduled-maintenance).
