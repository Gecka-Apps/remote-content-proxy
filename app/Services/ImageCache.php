<?php

declare(strict_types=1);

/**
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */

namespace App\Services;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Image caching service supporting file and Redis storage drivers.
 *
 * Handles reading, writing, and lifecycle management of cached proxy content.
 * Supports cache stampede prevention via locking, LRU eviction, and automatic
 * size-based cleanup scheduling.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */
class ImageCache
{
    private bool $enabled;
    private string $driver;
    private int $ttl;
    private string $cachePath;
    private int $maxCacheSize;
    private int $cleanupThreshold;

    /** Seconds after which a leftover temporary write file is removed by cleanup() */
    private const int STALE_TEMPORARY_AGE = 3600;

    /**
     * Start of the header line of a file cache entry. The rest of the line is
     * the JSON metadata, everything after the newline is the body.
     */
    private const string ENTRY_MAGIC = "RCP1 ";

    /** Longest header line read back, newline included */
    private const int MAX_HEADER_LENGTH = 4096;

    /** Size counter file outside the entry layout, removed by cleanup() */
    private const string STRAY_SIZE_COUNTER = '.cache_size';

    /** Storage drivers this service implements */
    private const array DRIVERS = ['file', 'redis'];

    /**
     * Initialize the image cache service from configuration.
     *
     * Values set through the environment arrive as strings, hence the casts.
     * An unknown driver name falls back to the file driver, with a warning.
     *
     * @return void
     */
    public function __construct()
    {
        $this->enabled = (bool) config('proxy.cache.enabled');
        $this->driver = strtolower(trim((string) config('proxy.cache.driver')));

        if (!in_array($this->driver, self::DRIVERS, true)) {
            Log::warning('Unknown proxy cache driver, using the file driver', ['driver' => $this->driver]);
            $this->driver = 'file';
        }

        $this->ttl = (int) config('proxy.cache.ttl');
        $this->cachePath = (string) config('proxy.cache.path');
        $this->maxCacheSize = (int) config('proxy.cache.max_size');
        $this->cleanupThreshold = (int) config('proxy.cache.cleanup_threshold');

        $this->ensureCacheDirectoryExists();
    }

    /**
     * Ensure the file-based cache directory exists, creating it if necessary.
     *
     * @return void
     */
    private function ensureCacheDirectoryExists(): void
    {
        if ($this->driver === 'file' && !file_exists($this->cachePath)) {
            mkdir($this->cachePath, 0755, true);
        }
    }

    /**
     * Get cached image data for the given URL.
     *
     * @param string $url The original resource URL used as cache key basis
     * @return array{content: string, content_type: string}|null Cached data or null on miss
     */
    public function get(string $url): ?array
    {
        if (!$this->enabled) {
            return null;
        }

        $cacheKey = $this->generateCacheKey($url);

        if ($this->driver === 'file') {
            return $this->getFromFile($cacheKey);
        } elseif ($this->driver === 'redis') {
            return $this->getFromRedis($cacheKey);
        }

        return null;
    }

    /**
     * Acquire a lock for a specific URL to prevent cache stampede.
     *
     * The lock lives in Laravel's default cache store (CACHE_STORE), not in
     * the content cache, whatever its driver. It expires after 30 seconds,
     * so a worker that dies holding it does not block the URL for longer.
     *
     * @param string $url     The URL to lock on
     * @param float  $timeout Maximum seconds to wait for the lock
     * @return Lock|null The acquired lock instance, or null on failure
     */
    public function acquireLock(string $url, float $timeout = 5.0): ?Lock
    {
        $cacheKey = $this->generateCacheKey($url);
        $lock = Cache::lock('lock:' . $cacheKey, 30);

        try {
            if ($lock->block((int) $timeout)) {
                return $lock;
            }
        } catch (\Exception $e) {
            Log::warning('Failed to acquire cache lock', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Release a previously acquired lock.
     *
     * @param Lock|null $lock The lock to release, or null (no-op)
     * @return void
     */
    public function releaseLock(?Lock $lock): void
    {
        $lock?->release();
    }

    /**
     * Get cached data from file storage.
     *
     * Reads the entry header, validates expiration, and returns the body if
     * the entry is still valid. A hit refreshes the file mtime, so eviction
     * removes the least recently used entries first.
     *
     * @param string $cacheKey The hashed cache key
     * @return array{content: string, content_type: string}|null Cached data or null on miss/expiry
     */
    private function getFromFile(string $cacheKey): ?array
    {
        $path = $this->cachePath . DIRECTORY_SEPARATOR . $cacheKey;

        // A concurrent cleanup can remove the file at any point, so a failed
        // open is a miss rather than a warning. Once open, the handle keeps
        // reading the entry it opened even if the file is replaced or removed.
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            $header = $this->readEntryHeader($handle);
            // An expired entry stays until the refetch overwrites it or
            // cleanup() removes it.
            if ($header === null || !is_string($header['content_type'] ?? null) || $header['expires_at'] <= time()) {
                return null;
            }

            $content = stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        if ($content === false) {
            return null;
        }

        @touch($path);

        return [
            'content' => $content,
            'content_type' => $header['content_type'],
        ];
    }

    /**
     * Read and decode the header line of a cache entry file.
     *
     * Leaves the handle at the first byte of the body. Anything that is not
     * an entry in this format (a file of another layout, a truncated header)
     * yields null.
     *
     * @param resource $handle Handle opened at the start of the entry file
     * @return array{expires_at: int}&array<string, mixed>|null The decoded header, or null if invalid
     */
    private function readEntryHeader($handle): ?array
    {
        $line = fgets($handle, self::MAX_HEADER_LENGTH);
        if ($line === false || !str_starts_with($line, self::ENTRY_MAGIC) || !str_ends_with($line, "\n")) {
            return null;
        }

        $header = json_decode(substr($line, strlen(self::ENTRY_MAGIC)), true);
        if (!is_array($header) || !is_int($header['expires_at'] ?? null)) {
            return null;
        }

        return $header;
    }

    /**
     * Get cached data from Redis.
     *
     * Retrieves the JSON-encoded cache entry from Redis, validates expiration,
     * and decodes the base64-encoded binary content.
     *
     * @param string $cacheKey The hashed cache key
     * @return array{content: string, content_type: string}|null Cached data or null on miss/error
     */
    private function getFromRedis(string $cacheKey): ?array
    {
        try {
            $redis = app('redis');
            $cached = $redis->get($cacheKey);

            if (!$cached) {
                return null;
            }

            $data = json_decode($cached, true);

            if (!is_array($data) || !isset($data['content'], $data['content_type'])) {
                return null;
            }

            // Check expiration (Redis TTL handles this, but double-check)
            if (isset($data['expires_at']) && $data['expires_at'] <= time()) {
                return null;
            }

            $content = base64_decode($data['content'], true);
            if ($content === false) {
                return null;
            }

            return [
                'content' => $content,
                'content_type' => $data['content_type'],
            ];
        } catch (\Exception $e) {
            Log::warning('Redis cache get error', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Store image content in the cache.
     *
     * @param string $url         The original resource URL
     * @param string $content     The binary content to cache
     * @param string $contentType The MIME type of the content
     * @return void
     */
    public function put(string $url, string $content, string $contentType): void
    {
        if (!$this->enabled) {
            return;
        }

        $cacheKey = $this->generateCacheKey($url);
        $expiresAt = time() + $this->ttl;

        if ($this->driver === 'file') {
            $this->putToFile($cacheKey, $content, $contentType, $expiresAt);
        } elseif ($this->driver === 'redis') {
            $this->putToRedis($cacheKey, $content, $contentType, $expiresAt);
        }
    }

    /**
     * Store content in the file-based cache.
     *
     * An entry is one file: a header line holding the JSON metadata, then the
     * body. It lands through a single rename from a dot-prefixed temporary, so
     * a concurrent reader sees either the previous entry or the complete new
     * one, never a body with another write's content type, and a write cut
     * short by a full disk leaves nothing behind that the proxy_* globs would
     * pick up.
     *
     * @param string $cacheKey    The hashed cache key
     * @param string $content     The binary content to store
     * @param string $contentType The MIME type of the content
     * @param int    $expiresAt   Unix timestamp when this entry expires
     * @return void
     */
    private function putToFile(string $cacheKey, string $content, string $contentType, int $expiresAt): void
    {
        $header = self::ENTRY_MAGIC . json_encode([
            'content_type' => $contentType,
            'expires_at' => $expiresAt,
            'size' => strlen($content),
            'created_at' => time(),
        ], JSON_UNESCAPED_SLASHES) . "\n";

        if (strlen($header) > self::MAX_HEADER_LENGTH - 1 || !$this->writeAtomically($cacheKey, $header, $content)) {
            Log::warning('Failed to write cache file', ['cache_key' => $cacheKey]);
            return;
        }

        $this->maybeScheduleCleanup();
    }

    /**
     * Write an entry file through a temporary sibling and a rename.
     *
     * A failed write (full disk, unwritable directory) only returns false:
     * the error handler would otherwise turn PHP's notice into an exception
     * before the temporary file is removed. A temporary file left by a killed
     * worker is removed by cleanup().
     *
     * @param string $cacheKey Name of the entry file
     * @param string $header   Header line, newline included
     * @param string $content  Body
     * @return bool True when the file is in place with all its bytes
     */
    private function writeAtomically(string $cacheKey, string $header, string $content): bool
    {
        $path = $this->cachePath . DIRECTORY_SEPARATOR . $cacheKey;
        $tmpPath = $this->cachePath . DIRECTORY_SEPARATOR . '.' . $cacheKey . '.' . uniqid('', true) . '.tmp';

        // The array form writes both parts in turn without building a copy of the body.
        $written = @file_put_contents($tmpPath, [$header, $content]);
        if ($written !== strlen($header) + strlen($content) || !@rename($tmpPath, $path)) {
            @unlink($tmpPath);
            return false;
        }

        return true;
    }

    /**
     * Store content in the Redis cache.
     *
     * Encodes the binary content as base64 and stores it as a JSON payload
     * with a Redis TTL matching the configured cache TTL.
     *
     * @param string $cacheKey    The hashed cache key
     * @param string $content     The binary content to store
     * @param string $contentType The MIME type of the content
     * @param int    $expiresAt   Unix timestamp when this entry expires
     * @return void
     */
    private function putToRedis(string $cacheKey, string $content, string $contentType, int $expiresAt): void
    {
        try {
            $redis = app('redis');
            $redis->setex($cacheKey, $this->ttl, json_encode([
                'content' => base64_encode($content),
                'content_type' => $contentType,
                'expires_at' => $expiresAt,
            ]));
        } catch (\Exception $e) {
            Log::warning('Redis cache put error', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Generate a collision-resistant cache key using SHA-256.
     *
     * @param string $url The URL to hash
     * @return string The prefixed SHA-256 hash of the URL
     */
    private function generateCacheKey(string $url): string
    {
        return 'proxy_' . hash('sha256', $url);
    }

    /**
     * Whether content is read from and written to the cache.
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Get the configured cache storage driver name.
     *
     * @return string 'file' or 'redis'
     */
    public function getDriver(): string
    {
        return $this->driver;
    }

    /**
     * Get the file-based cache storage directory path.
     *
     * @return string The absolute path to the cache directory
     */
    public function getCachePath(): string
    {
        return $this->cachePath;
    }

    /**
     * Get the configured cache TTL in seconds.
     *
     * @return int The time-to-live in seconds
     */
    public function getTtl(): int
    {
        return $this->ttl;
    }

    /**
     * Get the configured maximum cache size in bytes.
     *
     * @return int The maximum cache size in bytes
     */
    public function getMaxSize(): int
    {
        return $this->maxCacheSize;
    }

    /**
     * Check if cleanup is needed and perform it inline.
     *
     * Uses a marker file to throttle size checks to every 5 minutes, which
     * keeps the full recount of the cache directory off most writes. When the
     * cache exceeds the configured threshold, expired entries are removed,
     * and above the maximum size the least recently used entries are evicted.
     *
     * @return void
     */
    private function maybeScheduleCleanup(): void
    {
        $markerFile = $this->cachePath . DIRECTORY_SEPARATOR . '.last_size_check';

        if (file_exists($markerFile)) {
            $lastCheck = (int) file_get_contents($markerFile);
            if (time() - $lastCheck < 300) {
                return;
            }
        }

        file_put_contents($markerFile, (string) time());

        $currentSize = $this->calculateCacheSize();
        $threshold = $this->maxCacheSize * ($this->cleanupThreshold / 100);

        if ($currentSize > $threshold) {
            Log::info('Cache size exceeds threshold, running inline cleanup', [
                'current_size' => $currentSize,
                'threshold' => $threshold,
                'max_size' => $this->maxCacheSize,
            ]);

            $result = $this->cleanup();

            if ($result['removed'] > 0) {
                Log::info('Inline cache cleanup completed', [
                    'removed' => $result['removed'],
                    'freed' => $result['freed'],
                ]);
            }
        }
    }

    /**
     * Calculate the actual total cache size by summing all entry files.
     *
     * @return int The total cache size in bytes
     */
    public function calculateCacheSize(): int
    {
        $currentSize = 0;

        foreach (glob($this->cachePath . DIRECTORY_SEPARATOR . 'proxy_*') ?: [] as $file) {
            $currentSize += (int) @filesize($file);
        }

        return $currentSize;
    }

    /**
     * Remove expired and invalid entries, then evict the least recently used
     * entries until the cache fits its maximum size, and remove stale
     * temporary files and a stray .cache_size file.
     *
     * The inline size check, proxy:cache:clear --expired and
     * proxy:cache:maintain all go through here, so expiry and the size limit
     * are judged the same way everywhere. Sizes are those of the entry files,
     * as calculateCacheSize() counts them.
     *
     * @param bool          $expiredOnly When true, leave the size limit alone
     * @param bool          $dryRun      When true, work out what would be removed without deleting anything
     * @param callable|null $onRemove    Called as fn(string $key, string $reason, int $size) for every file
     *                                   removed, with reason "expired", "orphaned" (a file that is not a
     *                                   readable entry, a stale temporary, .cache_size) or "evicted"
     * @return array{removed: int, freed: int, expired: int, orphaned: int, evicted: int, size: int}
     *               Files removed, bytes freed, the count per reason, and the size left afterwards
     */
    public function cleanup(bool $expiredOnly = false, bool $dryRun = false, ?callable $onRemove = null): array
    {
        $stats = ['removed' => 0, 'freed' => 0, 'expired' => 0, 'orphaned' => 0, 'evicted' => 0, 'size' => 0];

        if ($this->driver !== 'file') {
            return $stats;
        }

        $now = time();
        $kept = [];

        foreach ($this->collectEntries() as $entry) {
            if ($entry['expires_at'] === null) {
                $this->removeEntry($entry, 'orphaned', $dryRun, $onRemove, $stats);
            } elseif ($entry['expires_at'] <= $now) {
                $this->removeEntry($entry, 'expired', $dryRun, $onRemove, $stats);
            } else {
                $kept[] = $entry;
            }
        }

        $size = array_sum(array_column($kept, 'size'));

        if (!$expiredOnly && $size > $this->maxCacheSize) {
            usort($kept, fn(array $a, array $b): int => $a['mtime'] <=> $b['mtime']);

            foreach ($kept as $entry) {
                if ($size <= $this->maxCacheSize) {
                    break;
                }

                $this->removeEntry($entry, 'evicted', $dryRun, $onRemove, $stats);
                $size -= $entry['size'];
            }
        }

        // Temporaries of writes still in flight are younger than this; older
        // ones belong to a worker killed between write and rename.
        foreach (glob($this->cachePath . DIRECTORY_SEPARATOR . '.proxy_*.tmp') ?: [] as $path) {
            $stat = @stat($path);
            if ($stat !== false && $stat['mtime'] < $now - self::STALE_TEMPORARY_AGE) {
                $entry = ['key' => basename($path), 'path' => $path, 'size' => $stat['size']];
                $this->removeEntry($entry, 'orphaned', $dryRun, $onRemove, $stats);
            }
        }

        // The cache never writes this name: a file there is stray
        $counter = $this->cachePath . DIRECTORY_SEPARATOR . self::STRAY_SIZE_COUNTER;
        if (is_file($counter)) {
            $entry = ['key' => self::STRAY_SIZE_COUNTER, 'path' => $counter, 'size' => (int) @filesize($counter)];
            $this->removeEntry($entry, 'orphaned', $dryRun, $onRemove, $stats);
        }

        $stats['size'] = $size;

        return $stats;
    }

    /**
     * List the files of the file cache with what their header says.
     *
     * Only the header line of each file is read. A file that is not a
     * readable entry (another layout, a truncated header) has a null
     * expires_at.
     *
     * @return list<array{key: string, path: string, size: int, mtime: int, expires_at: ?int}>
     */
    private function collectEntries(): array
    {
        $entries = [];

        foreach (glob($this->cachePath . DIRECTORY_SEPARATOR . 'proxy_*') ?: [] as $path) {
            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                continue;
            }

            $stat = fstat($handle);
            $header = $this->readEntryHeader($handle);
            fclose($handle);

            $entries[] = [
                'key' => basename($path),
                'path' => $path,
                'size' => $stat === false ? 0 : $stat['size'],
                'mtime' => $stat === false ? 0 : $stat['mtime'],
                'expires_at' => $header['expires_at'] ?? null,
            ];
        }

        return $entries;
    }

    /**
     * Delete the file of one entry and account for it.
     *
     * @param array{key: string, path: string, size: int} $entry
     * @param string                                      $reason   "expired", "orphaned" or "evicted"
     * @param bool                                        $dryRun   When true, only account for the entry
     * @param callable|null                               $onRemove Notified of the removal
     * @param array<string, int>                          $stats    Counters updated in place
     * @return void
     */
    private function removeEntry(array $entry, string $reason, bool $dryRun, ?callable $onRemove, array &$stats): void
    {
        if (!$dryRun) {
            $this->deleteFile($entry['path']);
        }

        $stats['removed']++;
        $stats[$reason]++;
        $stats['freed'] += $entry['size'];

        if ($onRemove !== null) {
            $onRemove($entry['key'], $reason, $entry['size']);
        }
    }

    /**
     * Clear all cache entries for the configured driver.
     *
     * For file driver, removes all proxy_* files and internal marker files.
     * For Redis driver, deletes all proxy_* keys under the connection prefix.
     *
     * @return void
     */
    public function clear(): void
    {
        if ($this->driver === 'file') {
            $files = glob($this->cachePath . DIRECTORY_SEPARATOR . 'proxy_*');

            if ($files !== false) {
                foreach ($files as $file) {
                    $this->deleteFile($file);
                }
            }

            $this->deleteFile($this->cachePath . DIRECTORY_SEPARATOR . '.last_size_check');
        } elseif ($this->driver === 'redis') {
            try {
                $this->clearRedis();
            } catch (\Exception $e) {
                Log::warning('Redis cache clear error', ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Delete every proxy_* key of the default Redis connection.
     *
     * The connection prefix is added to the names given to commands but not
     * to SCAN patterns, and comes back on the names SCAN returns: the pattern
     * gets the prefix, the scanned names lose it before DEL adds it again.
     *
     * @return void
     */
    private function clearRedis(): void
    {
        $connection = app('redis')->connection();

        $prefix = match (true) {
            $connection instanceof PhpRedisConnection => (string) $connection->_prefix(''),
            $connection instanceof PredisConnection => (string) ($connection->getOptions()->prefix ?: ''),
            default => '',
        };

        // phpredis 6.1 and later start a scan from a null cursor.
        $cursor = $connection instanceof PhpRedisConnection && version_compare((string) phpversion('redis'), '6.1.0', '>=')
            ? null
            : '0';

        do {
            $result = $connection->scan($cursor, ['match' => $prefix . 'proxy_*', 'count' => 1000]);
            if (!is_array($result)) {
                break;
            }

            [$cursor, $keys] = $result;

            if (!empty($keys)) {
                $connection->del(...array_map(fn(string $key): string => substr($key, strlen($prefix)), $keys));
            }
        } while ((string) $cursor !== '0');
    }

    /**
     * Get cache statistics for the file-based driver.
     *
     * Returns the count of readable entries, the size of all entry files, and
     * the timestamps of the least and most recent uses of an entry.
     *
     * @return array{count: int, size: int, oldest: ?int, newest: ?int} Cache statistics
     */
    public function getStats(): array
    {
        $stats = ['count' => 0, 'size' => 0, 'oldest' => null, 'newest' => null];

        if ($this->driver !== 'file') {
            return $stats;
        }

        foreach ($this->collectEntries() as $entry) {
            $stats['size'] += $entry['size'];

            if ($entry['expires_at'] !== null) {
                $stats['count']++;
                $stats['oldest'] = min($stats['oldest'] ?? PHP_INT_MAX, $entry['mtime']);
                $stats['newest'] = max($stats['newest'] ?? 0, $entry['mtime']);
            }
        }

        return $stats;
    }

    /**
     * Delete a file, tolerating one that another process removed first.
     *
     * @param string $path The absolute path to the file to delete
     * @return bool True if this call deleted the file
     */
    private function deleteFile(string $path): bool
    {
        return is_file($path) && @unlink($path);
    }
}
