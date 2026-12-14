<?php

namespace Anytech\SEO\AIOptimize\Tasks;

use Anytech\SEO\AIOptimize\Service\SearchConsoleService;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\SiteConfig\SiteConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Writes a pre-AI Search Console baseline for every record that already has AI
 * content applied but no snapshot predating the apply, so the AI Content Impact
 * panel can compare before vs after. One-off after deploy; apply() captures the
 * baseline for records optimized from here on. Idempotent - safe to re-run.
 */
class BackfillBaselinesTask extends BuildTask {
    protected static string $commandName = 'BackfillBaselinesTask';

    protected string $title = 'AI Optimize: Backfill pre-AI baselines';

    protected static string $description = 'Recovers a pre-AI Search Console baseline for already-applied records.';

    protected function execute(InputInterface $input, PolyOutput $output): int {
        if (!SiteConfig::current_site_config()->EnableAIOptimize) {
            $output->writeln('AI Optimize is disabled in SiteConfig.');
            return Command::SUCCESS;
        }

        try {
            $progress = fn(string $message) => $output->writeln('    ' . $message);
            $count = SearchConsoleService::create()->backfillAllBaselines($progress);
            $output->writeln("Backfilled baselines for {$count} record(s).");
        } catch (\Exception $e) {
            $output->writeln('FAILED: ' . $e->getMessage());
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
