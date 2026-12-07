# Deployment

## Prerequisites

- PHP 8.3+ with extensions: `curl`, `dom`, `fileinfo`, `libxml`, `mbstring`, `openssl`, `pdo_sqlite` (or `pdo_mysql`)
- A web server: Nginx (recommended) or Apache 2.4.10+, with PHP-FPM
- Git and Composer
- Optional: `rsvg-convert` (package `librsvg2-bin`), to serve SVG as PNG with `PROXY_SVG_TO_PNG`

## Installation

Install from a Git checkout of a release tag: updating is then a `git checkout` of the next tag, and the files on disk always match a known revision.

```bash
cd /var/www
git clone https://github.com/Gecka-Apps/remote-content-proxy.git
cd remote-content-proxy

# Latest release tag
git checkout "$(git tag --sort=-v:refname | head -n 1)"

composer install --no-dev --optimize-autoloader

cp .env.example .env
php artisan key:generate

# Production values before anything is cached: APP_ENV=production,
# APP_DEBUG=false, APP_URL (see Environment Configuration below)
editor .env

touch database/database.sqlite

# Set permissions
chown -R www-data:www-data storage bootstrap/cache database
chmod -R 775 storage bootstrap/cache database

# From here on, artisan runs as the web user
sudo -u www-data php artisan migrate --force

# Create your first API key
sudo -u www-data php artisan apikey:create "My App"

# Cache configuration and routes for production
sudo -u www-data php artisan optimize
```

`main` is the development branch; run a tag, not `main`.

Once `storage/` belongs to the web user, run every artisan command as that user (`sudo -u www-data php artisan …`): the ones above, those of the update below, and a manual `proxy:cache:maintain`. Artisan creates the cache directory, the cache entries and the log file for the user who invokes it, and PHP-FPM cannot write to a file created by root.

### Updating

```bash
cd /var/www/remote-content-proxy
git fetch --tags
git checkout X.Y.Z
composer install --no-dev --optimize-autoloader
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan optimize
systemctl reload php8.4-fpm
```

`php artisan optimize` rebuilds the configuration and route caches for the new code; the PHP-FPM reload drops the opcache so the new files are actually executed. Adjust the service name to the PHP version in use.

Updating from a revision that stored each file cache entry as two files (the body and a `.meta` file) drops the content of the file cache once: those files read as misses, the proxy fetches the resources again, and the next `proxy:cache:maintain` removes the old files as orphaned. Run it right after the update (`sudo -u www-data php artisan proxy:cache:maintain`) to reclaim the space at once. The Redis cache keeps its content.

### From a release tarball

Each release also ships `remote-content-proxy-X.Y.Z.tar.gz` on [GitHub Releases](https://github.com/Gecka-Apps/remote-content-proxy/releases/latest), with `vendor/` included, for hosts without Git or Composer. It extracts into a `remote-content-proxy/` directory; the steps after `composer install` above apply unchanged.

To update, extract the new version elsewhere and move its directory next to the running one under another name, for instance `/var/www/remote-content-proxy-X.Y.Z`, then, from that directory:

```bash
cp -a ../remote-content-proxy/.env .
cp -a ../remote-content-proxy/database/database.sqlite database/
cp -a ../remote-content-proxy/storage/. storage/
chown -R www-data:www-data storage bootstrap/cache database
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan optimize
```

Then point the web server at the new `public/` directory (nginx `root`, Apache `DocumentRoot` and `<Directory>`) and reload it, and reload PHP-FPM. If the directory name changed, update the `cd` path of the scheduler line in the web user's crontab, or the old copy keeps running the maintenance.

## Environment Configuration

Edit `.env` to set at minimum:

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://proxy.example.com
```

See [Configuration](configuration.md) for all available options. The configuration is cached by `php artisan optimize`: run it again after every change to `.env`, or the change stays invisible.

When HAProxy, an nginx `proxy_pass` or a load balancer forwards HTTP to the server running the application, list its address in `TRUSTED_PROXIES` (comma-separated addresses or CIDR ranges). Otherwise the application ignores `X-Forwarded-For`, sees every request coming from the proxy, and all clients without a valid key share one rate limit bucket. Nginx or Apache handing requests to PHP-FPM, as configured below, passes the client address and needs nothing.

```ini
TRUSTED_PROXIES=10.0.0.5
```

## Nginx

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name proxy.example.com;

    # Redirect HTTP to HTTPS
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;
    server_name proxy.example.com;

    root /var/www/remote-content-proxy/public;
    index index.php;

    ssl_certificate     /etc/ssl/certs/proxy.example.com.pem;
    ssl_certificate_key /etc/ssl/private/proxy.example.com.key;

    charset utf-8;

    # Security: deny access to dotfiles, except /.well-known/ (ACME challenges)
    location ~ /\.(?!well-known).* {
        deny all;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.4-fpm-proxy.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

`http2 on;` needs nginx 1.25.1 or later, where the `http2` parameter of `listen` is deprecated; on an older nginx, drop that line and write `listen 443 ssl http2;` instead.

`fastcgi_pass` points to the socket of the dedicated pool described in [PHP-FPM Tuning](#php-fpm-tuning). Without that pool, use the socket of the distribution's default pool:
- Debian/Ubuntu: `unix:/run/php/php8.4-fpm.sock` (or `php8.3-fpm.sock`, `php8.5-fpm.sock`)
- RHEL/Rocky: `unix:/run/php-fpm/www.sock`
- TCP fallback: `127.0.0.1:9000`

After creating the config:

```bash
nginx -t && systemctl reload nginx
```

## Apache

Apache 2.4.10 or later, with `mod_rewrite` for the `.htaccess` file in `public/`, which handles URL rewriting and passes the `Authorization` header to PHP, and `mod_proxy_fcgi` to hand PHP files to PHP-FPM.

```apache
<VirtualHost *:80>
    ServerName proxy.example.com
    Redirect permanent / https://proxy.example.com/
</VirtualHost>

<VirtualHost *:443>
    ServerName proxy.example.com

    DocumentRoot /var/www/remote-content-proxy/public

    SSLEngine on
    SSLCertificateFile    /etc/ssl/certs/proxy.example.com.pem
    SSLCertificateKeyFile /etc/ssl/private/proxy.example.com.key

    <Directory /var/www/remote-content-proxy/public>
        AllowOverride All
        Require all granted
    </Directory>

    # PHP through the dedicated PHP-FPM pool (see PHP-FPM Tuning)
    <FilesMatch "\.php$">
        SetHandler "proxy:unix:/run/php/php8.4-fpm-proxy.sock|fcgi://localhost"
    </FilesMatch>

    # Deny access to non-public directories
    <DirectoryMatch "^/var/www/remote-content-proxy/(app|bootstrap|config|database|routes|storage|vendor)">
        Require all denied
    </DirectoryMatch>

    ErrorLog ${APACHE_LOG_DIR}/proxy-error.log
    CustomLog ${APACHE_LOG_DIR}/proxy-access.log combined
</VirtualHost>
```

Enable required modules and the site:

```bash
a2enmod rewrite ssl proxy proxy_fcgi
a2ensite remote-content-proxy
apachectl configtest && systemctl reload apache2
```

## PHP-FPM Tuning

A dedicated pool keeps the proxy's workers apart from other sites. Example `/etc/php/8.4/fpm/pool.d/proxy.conf`, whose `listen` socket is the one the Nginx and Apache examples use:

```ini
[proxy]
user = www-data
group = www-data
listen = /run/php/php8.4-fpm-proxy.sock
listen.owner = www-data
listen.group = www-data

pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4

; Recycle workers to prevent memory leaks
pm.max_requests = 500
```

Size the pool from what one request costs. A cache miss holds its worker for the whole fetch, up to `PROXY_TOTAL_TIMEOUT` (30 s by default) when the remote server is slow, so `pm.max_children` bounds how many slow resources can be fetched at once before other requests queue. The worker also holds the whole body in memory, up to `PROXY_MAX_VIDEO_SIZE` for a video, with copies made while it is checked, cached and sent: `memory_limit` must leave room for several copies of the largest body, and the server's memory for `pm.max_children` workers doing so at the same time.

## Scheduled Maintenance

The scheduler runs `proxy:cache:maintain` every day at 03:00 UTC: it removes expired, unreadable and orphaned entries, evicts the least recently used entries down to `PROXY_CACHE_MAX_SIZE`, and removes temporary files older than one hour. The application timezone is fixed to UTC in `config/app.php`, whatever the server timezone, so the schedule and the log timestamps are in UTC. Add the scheduler to the crontab of the user that owns `storage/`:

```bash
crontab -u www-data -e
```

```cron
* * * * * cd /var/www/remote-content-proxy && php artisan schedule:run >> /dev/null 2>&1
```

Without the cron, the cache still evicts inline: a request that writes to the cache and finds it above `PROXY_CACHE_CLEANUP_THRESHOLD` runs the same cleanup itself, at most once every five minutes. That keeps the size near `PROXY_CACHE_MAX_SIZE` (a soft limit, which the cache can pass between two checks) but puts the work in the request path, and below the threshold expired entries, orphaned files and leftover temporary files stay on disk.

The size limit and this maintenance only apply to the file driver. With `PROXY_CACHE_DRIVER=redis`, entries expire through their Redis TTL, the memory they take is bounded only by the `maxmemory` setting and eviction policy of the Redis server, and the scheduled `proxy:cache:maintain` only writes a line saying there is nothing to maintain to `storage/logs/proxy-cache-maintenance.log`.

## Production Checklist

- [ ] A release tag checked out, not `main`
- [ ] `APP_ENV=production` and `APP_DEBUG=false` in `.env`
- [ ] `APP_URL` set to the public URL (`PROXY_BASE_URL` too if the proxy sits behind another host name)
- [ ] `TRUSTED_PROXIES` set if a reverse proxy forwards HTTP to the application
- [ ] SSL/TLS configured
- [ ] File permissions: `www-data` owns `storage/`, `bootstrap/cache/` and `database/`, and runs every artisan command
- [ ] At least one API key created (`php artisan apikey:create`), with its own allowance if it serves many users (`--rate-limit`)
- [ ] `php artisan optimize` run after every update
- [ ] Scheduler in the crontab
- [ ] Firewall allows inbound HTTPS (port 443)
- [ ] PHP extensions installed: `curl`, `dom`, `fileinfo`, `libxml`, `mbstring`, `openssl`, `pdo_sqlite`
- [ ] Log rotation configured for `storage/logs/`
- [ ] `/up` polled by your monitoring
