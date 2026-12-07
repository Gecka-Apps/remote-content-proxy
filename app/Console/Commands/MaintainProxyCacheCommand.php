<?php

declare(strict_types=1);

/**
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */

namespace App\Console\Commands;

use App\Services\ImageCache;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Artisan command for scheduled cache maintenance.
 *
 * Runs ImageCache::cleanup(): removes expired and orphaned entries, then
 * evicts the least recently used entries until the cache fits the configured size limit,
 * and removes temporary files left by writes that never completed.
 * Supports dry-run mode and per-entry output. The Redis driver needs no
 * maintenance: the command says so and succeeds.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */
#[Signature('proxy:cache:maintain {--dry-run : Show what would be done without making changes} {--details : Show detailed information}')]
#[Description('Maintain the image proxy cache by cleaning expired items and checking size limits')]
class MaintainProxyCacheCommand extends Command
{
    /** @var array<string, string> Wording of each removal reason reported by ImageCache::cleanup() */
    private const array REASONS = [
        'expired' => 'expired',
        'orphaned' => 'orphaned',
        'evicted' => 'over the size limit',
    ];

    /**
     * Create a new command instance.
     *
     * @param ImageCache $cache The image cache service
     */
    public function __construct(private ImageCache $cache)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int The exit status code
     */
    public function handle(): int
    {
        // Redis drops each entry when its TTL runs out and bounds its memory itself
        if ($this->cache->getDriver() !== 'file') {
            $this->info(sprintf('Nothing to maintain: the %s driver expires entries on its own.', $this->cache->getDriver()));
            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $onRemove = null;

        if ($this->option('details')) {
            $onRemove = function (string $key, string $reason, int $size) use ($dryRun): void {
                $this->line(sprintf(
                    '%s %s (%.2f KB): %s',
                    $dryRun ? 'Would remove' : 'Removed',
                    $key,
                    $size / 1024,
                    self::REASONS[$reason] ?? $reason,
                ));
            };
        }

        $this->info('Starting proxy cache maintenance...');

        $stats = $this->cache->cleanup(dryRun: $dryRun, onRemove: $onRemove);

        $this->newLine();
        $this->info('Cache maintenance completed:');
        $this->line(sprintf('  Expired entries removed: %d', $stats['expired']));
        $this->line(sprintf('  Orphaned entries removed: %d', $stats['orphaned']));
        $this->line(sprintf('  Entries evicted for size: %d', $stats['evicted']));
        $this->line(sprintf('  Cache size after maintenance: %.2f MB', $stats['size'] / (1024 * 1024)));
        $this->line(sprintf('  Max cache size: %.2f MB', $this->cache->getMaxSize() / (1024 * 1024)));

        if ($dryRun) {
            $this->warn('This was a dry run. No changes were actually made.');
        }

        return self::SUCCESS;
    }
}
