<?php

namespace Anytech\SEO\AIOptimize\Tasks;

use Anytech\SEO\AIOptimize\Service\SearchConsoleService;
use Psr\SimpleCache\CacheInterface;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\SiteConfig\SiteConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Pulls Google Search Console performance and caches it against matching records.
 * Schedule hourly.
 */
class SyncSearchConsoleTask extends BuildTask {
    protected static string $commandName = 'SyncSearchConsoleTask';

    protected string $title = 'AI Optimize: Sync Search Console';

    protected static string $description = 'Pulls per-record clicks/impressions/CTR/position from Google Search Console.';

    // Crash safety net only; the lock is released in finally on every normal exit.
    private const LOCK_TTL = 3600;

    protected function execute(InputInterface $input, PolyOutput $output): int {
        if (!SiteConfig::current_site_config()->EnableAIOptimize) {
            $output->writeln('AI Optimize is disabled in SiteConfig.');
            return Command::SUCCESS;
        }

        $cache = Injector::inst()->get(CacheInterface::class . '.aiOptimize');
        $lockKey = 'SyncSearchConsoleTask_Lock';

        if (($_GET['clearlock'] ?? null)) {
            $cache->delete($lockKey);
            $output->writeln('Lock cleared.');
            return Command::SUCCESS;
        }

        if ($cache->has($lockKey)) {
            $output->writeln('Task is already running (lock active). Skipping. Use ?clearlock=1 to clear.');
            return Command::SUCCESS;
        }
        $cache->set($lockKey, true, self::LOCK_TTL);

        try {
            $progress = fn(string $message) => $output->writeln('    ' . $message);
            $service = SearchConsoleService::create();
            $updated = $service->syncAll($progress);
            $output->writeln("Updated metrics for {$updated} records.");

            // Snapshot housekeeping once a day; the task itself runs hourly
            if (!$cache->has('SnapshotPrune_Daily')) {
                $cache->set('SnapshotPrune_Daily', true, 86400);
                $service->pruneSnapshots($progress);
            }
        } catch (\Exception $e) {
            $output->writeln('FAILED: ' . $e->getMessage());
            return Command::FAILURE;
        } finally {
            $cache->delete($lockKey);
        }

        return Command::SUCCESS;
    }
}
