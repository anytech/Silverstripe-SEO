<?php

namespace Anytech\SEO\AIOptimize\Tasks;

use Anytech\SEO\AIOptimize\Model\AISettings;
use Anytech\SEO\AIOptimize\Model\AIOptimizeTarget;
use Anytech\SEO\AIOptimize\Providers\AbstractAIProvider;
use Anytech\SEO\AIOptimize\Service\ContentOptimizer;
use Anytech\SEO\AIOptimize\Service\TargetRegistry;
use SilverStripe\ORM\DataObject;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\SiteConfig\SiteConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Generates (and, for auto-mode targets with global auto-apply on, applies)
 * AI content for prioritised records. Schedule staggered after the GSC sync.
 */
class GenerateOptimizationsTask extends BuildTask {
    protected static string $commandName = 'GenerateOptimizationsTask';

    protected string $title = 'AI Optimize: Generate optimizations';

    protected static string $description = 'Generates AI content suggestions for prioritised records, worst-first by search opportunity.';

    private const CHUNK_SIZE = 5;
    private const CHUNK_PAUSE_US = 100000;
    private const QUEUED_FIRST_SQL = 'CASE WHEN "AIOptimizeQueuedAt" IS NULL THEN 1 ELSE 0 END';

    protected function execute(InputInterface $input, PolyOutput $output): int {
        $config = SiteConfig::current_site_config();
        if (!$config->EnableAIOptimize) {
            $output->writeln('AI Optimize is disabled in SiteConfig.');
            return Command::SUCCESS;
        }

        // OS-level lock so two runs can't overlap (e.g. cron firing over a manual
        // run). flock is shared across processes regardless of the cache backend,
        // and the kernel releases it if the process dies, so a crash can't wedge it.
        $lockHandle = fopen(TEMP_PATH . '/GenerateOptimizationsTask.lock', 'c');
        if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
            if ($lockHandle) {
                fclose($lockHandle);
            }
            $output->writeln('Task is already running (lock held). Skipping.');
            return Command::SUCCESS;
        }

        try {
            $budget = (int)$config->AIBatchSize ?: 10;
            $optimizer = ContentOptimizer::create();
            $provider = AbstractAIProvider::current();
            $processed = 0;
            $errors = 0;

            $output->writeln("Budget {$budget} record(s) this run; provider " . $provider->describe() . '.');

            // Pool each target's most urgent candidates (capped at the budget so a
            // large catalogue can't be hydrated all at once), then rank the whole
            // pool together so the budget is spent on the genuine highest-opportunity
            // records across every type - not whichever target is configured first.
            $pool = [];
            foreach (TargetRegistry::configuredTargets() as $target) {
                $added = 0;
                foreach ($this->candidates($target, $budget) as $record) {
                    $pool[] = [
                        'target' => $target,
                        'record' => $record,
                        'queued' => $record->AIOptimizeQueuedAt ? 1 : 0,
                        'shortfall' => (int)$record->Shortfall,
                        'growth' => (float)$record->AIOptimizeGrowth,
                        'impressions' => (int)$record->GSCImpressions,
                    ];
                    $added++;
                }
                $output->writeln("Target {$target->TargetClass}: {$added} candidate(s).");
            }

            if (!$pool) {
                $output->writeln('No candidates need optimizing right now. Done.');
                return Command::SUCCESS;
            }

            // Records whose content was replaced underneath the module go first - what it
            // believes is live is wrong until they regenerate, so they can't wait behind a
            // ranking. Then emptiest / furthest below the minimum length, the biggest click
            // drop, and the most impressions - the same worst-first signals candidates()
            // sorts on, now compared across all targets.
            usort($pool, fn($a, $b) =>
                [$b['queued'], $b['shortfall'], $a['growth'], $b['impressions']]
                <=> [$a['queued'], $a['shortfall'], $b['growth'], $a['impressions']]);

            $batch = array_slice($pool, 0, $budget);
            $total = count($batch);
            $output->writeln('Pooled ' . count($pool) . " candidate(s); optimizing the worst {$total} this run.");

            // Generate in small chunks with a pause between them so a big batch
            // doesn't peg a core; the provider rate-limits each API call itself.
            $n = 0;
            foreach (array_chunk($batch, self::CHUNK_SIZE) as $i => $chunk) {
                if ($i > 0) {
                    usleep(self::CHUNK_PAUSE_US);
                }
                foreach ($chunk as $item) {
                    $n++;
                    $record = $item['record'];
                    $output->writeln(sprintf(
                        '[%d/%d] %s #%d "%s" - shortfall %d, %d impressions, position %.1f',
                        $n,
                        $total,
                        $item['target']->TargetClass,
                        $record->ID,
                        $record->getTitle(),
                        $item['shortfall'],
                        $item['impressions'],
                        (float)$record->GSCPosition
                    ));
                    $progress = fn(string $message) => $output->writeln('    ' . $message);
                    $start = microtime(true);
                    try {
                        $optimizer->generate($record, $item['target'], $progress);
                        $processed++;
                        $output->writeln(sprintf('    Done in %.1fs.', microtime(true) - $start));
                    } catch (\Exception $e) {
                        $errors++;
                        $output->writeln('    FAILED: ' . $e->getMessage());
                    }
                }
            }

            $output->writeln("Done. Processed: {$processed}, Errors: {$errors}");
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }

        return Command::SUCCESS;
    }

    /**
     * Candidate records with nothing currently staged, picked two ways:
     *
     *  - First pass (never AI-applied): empty or below-minimum-length content, or no
     *    search signal yet, or sitting in the opportunity band with enough
     *    impressions.
     *  - Re-optimization (AI already applied): still has demand and isn't in the
     *    top ranks, and the last change isn't working - clicks grew less than the
     *    growth threshold since it went live (see SearchConsoleService::computeGrowth).
     *
     * Either way a record is held for the cooldown window after it was last
     * touched, so a recent (or rejected) attempt isn't regenerated before there's
     * enough data to judge it. Each row carries a Shortfall column so the caller
     * can rank emptiest / furthest-below-minimum first across every target.
     */
    private function candidates(AIOptimizeTarget $target, int $limit): iterable {
        $class = $target->TargetClass;
        if (!$class || !class_exists($class)) {
            return [];
        }

        $settings = AISettings::current();
        $minImpr = (int)$settings->AIMinImpressions;
        $posMin = (int)$settings->AIPositionMin;
        $posMax = (int)$settings->AIPositionMax;
        $cooldownDays = (int)$settings->AICooldownDays;
        $growthThreshold = (int)$settings->AIGrowthThreshold;
        $incompleteSql = $this->incompleteSql($target);
        $shortfallSql = $this->shortfallSql($target);

        $list = $class::get()
            ->where('"AIOptimizeData" IS NULL OR "AIOptimizeData" = \'\'')
            ->where([
                '"AIOptimizeQueuedAt" IS NOT NULL '
                    . 'OR ("AIContentGenerated" = 0 '
                    . 'AND ("GSCSyncedAt" IS NULL OR "GSCImpressions" = 0 OR "GSCPosition" >= ?) '
                    . 'AND ((' . $incompleteSql . ') '
                    . 'OR ("GSCSyncedAt" IS NULL OR "GSCImpressions" = 0) '
                    . 'OR ("GSCImpressions" >= ? AND "GSCPosition" BETWEEN ? AND ?))) '
                    . 'OR '
                    . '("AIContentGenerated" = 1 '
                    . 'AND "GSCImpressions" >= ? AND "GSCPosition" >= ? '
                    . 'AND "AIOptimizeGrowthAt" IS NOT NULL AND "AIOptimizeGrowth" < ?)'
                    => [$posMin, $minImpr, $posMin, $posMax, $minImpr, $posMin, $growthThreshold],
            ])
            ->alterDataQuery(function ($query) use ($shortfallSql) {
                $query->selectField($shortfallSql, 'Shortfall');
                $query->sort([
                    self::QUEUED_FIRST_SQL => 'ASC',
                    $shortfallSql => 'DESC',
                    'COALESCE("AIOptimizeGrowth", 0)' => 'ASC',
                    'GSCImpressions' => 'DESC',
                ]);
            });

        if ($cooldownDays > 0) {
            $cutoff = date('Y-m-d H:i:s', strtotime("-{$cooldownDays} days"));
            $list = $list->where([
                '"AIOptimizeQueuedAt" IS NOT NULL OR "AIOptimizeAttemptedAt" IS NULL OR "AIOptimizeAttemptedAt" < ?'
                    => [$cutoff],
            ]);
        }

        $list = $target->applyExclusions($list);

        return $list->limit($limit);
    }

    /**
     * SQL that is true when any of the target's optimize fields is empty or
     * thinner than that field's own minimum length. Length is measured on the
     * visible text (HTML stripped), matching the "visible-text length" the
     * per-field minimum advertises - otherwise short copy wrapped in markup
     * reads as full and never gets flagged.
     */
    private function incompleteSql(AIOptimizeTarget $target): string {
        $conditions = [];
        foreach ($target->getOptimizeFieldList() as $field) {
            $col = $this->qualifiedColumn($target->TargetClass, $field);
            if ($col === null) {
                continue;
            }
            $minLength = $target->minLengthForField($field);
            $condition = "{$col} IS NULL OR {$col} = ''";
            if ($minLength > 0) {
                $condition .= ' OR ' . $this->visibleLengthSql($col) . " < {$minLength}";
            }
            $conditions[] = $condition;
        }
        return $conditions ? '(' . implode(') OR (', $conditions) . ')' : '0=1';
    }

    /**
     * CHAR_LENGTH of a field's visible text - HTML tags stripped before counting -
     * so markup doesn't inflate the length. The per-field minimum is expressed in
     * visible characters, so the comparison must be too.
     */
    private function visibleLengthSql(string $col): string {
        return "CHAR_LENGTH(REGEXP_REPLACE({$col}, '<[^>]+>', ''))";
    }

    /**
     * Table-qualified, quoted column for an optimize field, e.g. "SiteTree"."MetaTitle".
     * Targets that span joined tables (any SiteTree subclass) make a bare column
     * name ambiguous, so resolve the declaring table from the schema. Returns null
     * when the field isn't a real DB column.
     */
    private function qualifiedColumn(string $class, string $field): ?string {
        $field = preg_replace('/[^A-Za-z0-9_]/', '', $field);
        $table = DataObject::getSchema()->tableForField($class, $field);
        return $table ? "\"{$table}\".\"{$field}\"" : null;
    }

    /**
     * Total deficit summed across every optimize field, so a record missing many
     * fields outranks one missing a single field (the full picture, not just the
     * worst field). Per field: empty/NULL scores that field's minimum length + 1
     * (so empties lead even when the minimum is 0), otherwise the character
     * deficit below its minimum length floored at 0 (complete content scores 0).
     * The caller sorts on this so the emptiest / shortest records overall are
     * generated first.
     */
    private function shortfallSql(AIOptimizeTarget $target): string {
        $exprs = [];
        foreach ($target->getOptimizeFieldList() as $field) {
            $col = $this->qualifiedColumn($target->TargetClass, $field);
            if ($col === null) {
                continue;
            }
            $minLength = $target->minLengthForField($field);
            $exprs[] = "CASE WHEN {$col} IS NULL OR {$col} = '' THEN " . ($minLength + 1)
                . " ELSE GREATEST({$minLength} - " . $this->visibleLengthSql($col) . ", 0) END";
        }
        if (!$exprs) {
            return '0';
        }
        return count($exprs) === 1 ? $exprs[0] : '(' . implode(' + ', $exprs) . ')';
    }
}
