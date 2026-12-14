<?php

namespace Anytech\SEO\AIOptimize\Service;

use Anytech\SEO\AIOptimize\Extensions\AIOptimizeExtension;
use Anytech\SEO\AIOptimize\Model\AISettings;
use Anytech\SEO\AIOptimize\Model\AIOptimizeSnapshot;
use Anytech\SEO\AIOptimize\Model\SiteSearchSnapshot;
use Google\Client as GoogleClient;
use Google\Service\SearchConsole;
use Google\Service\SearchConsole\SearchAnalyticsQueryRequest;
use RuntimeException;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;

/**
 * Pulls per-page performance from Google Search Console and caches it against
 * the matching records. Metrics are written directly to each class's base
 * table(s) to avoid creating draft/version churn just for analytics.
 *
 * Any class carrying AIOptimizeExtension is synced: SiteTree pages (matched by
 * AbsoluteLink) and configured non-page targets (matched by their Link()).
 */
class SearchConsoleService {
    use Injectable;

    private const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    private const LOOKBACK_DAYS = 28;
    private const DATA_LAG_DAYS = 3;
    private const ROW_LIMIT = 25000;
    private const MAX_QUERIES_PER_PAGE = 10;
    private const SYNC_CHUNK_SIZE = 200;
    private const SYNC_CHUNK_PAUSE_US = 100000;
    // Below this many baseline clicks, the percentage is too noisy - fall back to impressions.
    private const GROWTH_CLICKS_FLOOR = 5;

    /**
     * Sync metrics for every matched record. Returns the number updated.
     * Pass $progress to narrate each step (e.g. a task writing to its output).
     *
     * @param callable(string):void|null $progress
     */
    public function syncAll(?callable $progress = null): int {
        $report = function (string $message) use ($progress): void {
            if ($progress) {
                $progress($message);
            }
        };

        [$service, $property] = $this->resolveService();
        $endDate = $this->windowEndDate();
        $report("Property {$property}; window {$this->windowStartDate()} to {$endDate}.");

        $pageRows = $this->queryRows($service, $property, ['page']);
        $metricsByPath = $this->metricsByPath($pageRows);
        $report('Fetched ' . count($pageRows) . ' page row(s).');

        $queryRows = $this->queryRows($service, $property, ['page', 'query']);
        $queriesByPath = $this->queriesByPath($queryRows);
        $report('Fetched ' . count($queryRows) . ' page+query row(s).');

        $dateRows = $this->queryRows($service, $property, ['date']);
        $this->syncSiteSeries($dateRows);
        $report('Synced ' . count($dateRows) . ' day(s) of site-wide history.');

        $updated = 0;
        foreach ($this->syncClasses() as $class) {
            $classUpdated = $this->syncClass($class, $metricsByPath, $queriesByPath, $endDate);
            $report("Matched {$classUpdated} {$class} record(s) to GSC data.");
            $updated += $classUpdated;
        }

        $settings = AISettings::current();
        $settings->GSCLastSynced = date('Y-m-d H:i:s');
        $settings->write();

        return $updated;
    }

    /**
     * Build the GSC service and resolve the property URL from settings, or throw
     * when either is unconfigured. Shared by the full sync and the baseline backfill.
     *
     * @return array{0:SearchConsole,1:string}
     */
    private function resolveService(): array {
        $settings = AISettings::current();
        $property = trim((string)$settings->GSCProperty);
        $serviceAccountPath = AISettings::serviceAccountPath();

        if (!$property) {
            throw new RuntimeException('Search Console property URL must be set in AI Optimize settings.');
        }
        if (!$serviceAccountPath || !is_file($serviceAccountPath)) {
            throw new RuntimeException('Search Console service account JSON file not found. Set GSC_SERVICE_ACCOUNT_JSON to a file path relative to the project root.');
        }

        return [$this->searchConsoleService($serviceAccountPath), $property];
    }

    private function searchConsoleService(string $serviceAccountPath): SearchConsole {
        $client = new GoogleClient();
        $client->setAuthConfig($serviceAccountPath);
        $client->addScope(self::SCOPE);

        return new SearchConsole($client);
    }

    /**
     * All rows for the given dimensions over a date range (the live lookback window
     * by default), paginated - a single request caps at ROW_LIMIT, and ['page','query']
     * easily exceeds it.
     *
     * @param string[] $dimensions
     * @return \Google\Service\SearchConsole\ApiDataRow[]
     */
    private function queryRows(SearchConsole $service, string $property, array $dimensions, ?string $startDate = null, ?string $endDate = null): array {
        $startDate = $startDate ?: $this->windowStartDate();
        $endDate = $endDate ?: $this->windowEndDate();
        $all = [];
        $startRow = 0;

        do {
            $request = new SearchAnalyticsQueryRequest();
            $request->setStartDate($startDate);
            $request->setEndDate($endDate);
            $request->setDimensions($dimensions);
            $request->setRowLimit(self::ROW_LIMIT);
            $request->setStartRow($startRow);

            $rows = $service->searchanalytics->query($property, $request)->getRows() ?: [];
            $all = array_merge($all, $rows);
            $startRow += count($rows);
        } while (count($rows) === self::ROW_LIMIT);

        return $all;
    }

    private function windowStartDate(): string {
        return date('Y-m-d', strtotime('-' . ($this->lookbackDays() + $this->dataLagDays()) . ' days'));
    }

    private function windowEndDate(): string {
        return date('Y-m-d', strtotime('-' . $this->dataLagDays() . ' days'));
    }

    private function lookbackDays(): int {
        return (int)AISettings::current()->GSCLookbackDays ?: self::LOOKBACK_DAYS;
    }

    private function dataLagDays(): int {
        return (int)AISettings::current()->GSCDataLagDays ?: self::DATA_LAG_DAYS;
    }

    private function maxQueriesPerPage(): int {
        return (int)AISettings::current()->GSCMaxQueriesPerPage ?: self::MAX_QUERIES_PER_PAGE;
    }

    private function growthClicksFloor(): int {
        return (int)AISettings::current()->GSCGrowthClicksFloor ?: self::GROWTH_CLICKS_FLOOR;
    }

    /**
     * Normalised path => metrics for every GSC row.
     *
     * @param \Google\Service\SearchConsole\ApiDataRow[] $rows
     * @return array<string,array{clicks:int,impressions:int,ctr:float,position:float}>
     */
    private function metricsByPath(array $rows): array {
        $map = [];
        foreach ($rows as $row) {
            $keys = $row->getKeys();
            $path = $this->normalizePath($keys[0] ?? '');
            $map[$path] = [
                'clicks' => (int)$row->getClicks(),
                'impressions' => (int)$row->getImpressions(),
                'ctr' => (float)$row->getCtr(),
                'position' => (float)$row->getPosition(),
            ];
        }
        return $map;
    }

    /**
     * Normalised path => top queries for that page, each with its own metrics,
     * highest impressions first. The per-query position is the page's actual
     * rank for that term - the signal the page-level average can't show.
     *
     * @param \Google\Service\SearchConsole\ApiDataRow[] $rows
     * @return array<string,array<int,array{query:string,clicks:int,impressions:int,ctr:float,position:float}>>
     */
    private function queriesByPath(array $rows): array {
        $map = [];
        foreach ($rows as $row) {
            $keys = $row->getKeys();
            $path = $this->normalizePath($keys[0] ?? '');
            $query = trim((string)($keys[1] ?? ''));
            if ($query === '') {
                continue;
            }
            $map[$path][] = [
                'query' => $query,
                'clicks' => (int)$row->getClicks(),
                'impressions' => (int)$row->getImpressions(),
                'ctr' => (float)$row->getCtr(),
                'position' => (float)$row->getPosition(),
            ];
        }

        foreach ($map as $path => $queries) {
            usort($queries, fn ($a, $b) => $b['impressions'] <=> $a['impressions']);
            $map[$path] = array_slice($queries, 0, $this->maxQueriesPerPage());
        }

        return $map;
    }

    /**
     * Classes to sync: SiteTree (all pages) plus each configured non-page target.
     *
     * @return string[]
     */
    private function syncClasses(): array {
        $classes = [];

        if (DataObject::singleton(SiteTree::class)->hasExtension(AIOptimizeExtension::class)) {
            $classes[SiteTree::class] = true;
        }

        foreach (TargetRegistry::configuredTargets() as $target) {
            $class = $target->TargetClass;
            // SiteTree subclasses are already covered by the SiteTree pass.
            if ($class && class_exists($class) && !is_a($class, SiteTree::class, true)) {
                $classes[$class] = true;
            }
        }

        return array_keys($classes);
    }

    /**
     * Match each record of a class to a GSC row by its public path and store the
     * metrics. Walks the class in ID-ordered chunks with a short pause between
     * them, so a large catalogue can't be hydrated all at once or peg a core -
     * the path lookup (Link/AbsoluteLink) per record is the expensive bit.
     */
    private function syncClass(string $class, array $metricsByPath, array $queriesByPath, string $endDate): int {
        $updated = 0;
        $offset = 0;

        do {
            $chunk = $class::get()->sort('ID', 'ASC')->limit(self::SYNC_CHUNK_SIZE, $offset);
            $seen = 0;
            foreach ($chunk as $record) {
                $seen++;
                $path = $this->recordPath($record);
                if ($path === '' || !isset($metricsByPath[$path])) {
                    continue;
                }
                $metrics = $metricsByPath[$path];
                $queries = $queriesByPath[$path] ?? [];
                $growth = $this->computeGrowth($record, $metrics);
                $this->storeMetrics($record, $metrics, $queries, $growth);
                $this->writeSnapshot($record, $metrics, $endDate);
                $updated++;
            }

            $offset += self::SYNC_CHUNK_SIZE;
            $full = $seen === self::SYNC_CHUNK_SIZE;
            if ($full) {
                usleep(self::SYNC_CHUNK_PAUSE_US);
            }
        } while ($full);

        return $updated;
    }

    /**
     * A record's public path: AbsoluteLink() for pages, Link() for DataObjects.
     */
    private function recordPath(DataObject $record): string {
        foreach (['AbsoluteLink', 'Link'] as $method) {
            if ($record->hasMethod($method)) {
                $url = trim((string)$record->$method());
                if ($url !== '') {
                    return $this->normalizePath($url);
                }
            }
        }
        return '';
    }

    /**
     * @param array{clicks:int,impressions:int,ctr:float,position:float} $metrics
     * @param array<int,array<string,mixed>> $queries
     */
    private function storeMetrics(DataObject $record, array $metrics, array $queries, ?float $growth = null): void {
        $class = $record->ClassName;
        $id = (int)$record->ID;
        $queriesJson = $queries ? json_encode($queries) : null;

        $table = DataObject::getSchema()->tableForField($class, 'GSCClicks');
        if (!$table) {
            return;
        }

        $tables = [$table];
        $singleton = DataObject::singleton($class);
        if ($singleton->hasExtension(Versioned::class) && $singleton->hasStages()) {
            $tables[] = $table . '_Live';
        }

        $syncedAt = date('Y-m-d H:i:s');

        // Always stamp the sync time so the per-record "last synced" tracks the run.
        // When the metrics are unchanged, stamp it alone and skip rewriting the
        // (often large) data, queries and growth columns.
        if ($this->recordMetricsUnchanged($record, $metrics, $queriesJson, $growth)) {
            foreach ($tables as $stageTable) {
                DB::prepared_query('UPDATE "' . $stageTable . '" SET "GSCSyncedAt" = ? WHERE "ID" = ?', [$syncedAt, $id]);
            }
            return;
        }

        $setCols = '"GSCClicks" = ?, "GSCImpressions" = ?, "GSCCtr" = ?, "GSCPosition" = ?, "GSCQueries" = ?, "GSCSyncedAt" = ?';
        $params = [$metrics['clicks'], $metrics['impressions'], $metrics['ctr'], $metrics['position'], $queriesJson, $syncedAt];

        // Only touch growth when it could actually be measured. The Decimal column
        // is NOT NULL (defaults to 0), so AIOptimizeGrowthAt is the real "measured"
        // marker the generate task gates re-optimization on.
        if ($growth !== null) {
            $setCols .= ', "AIOptimizeGrowth" = ?, "AIOptimizeGrowthAt" = ?';
            $params[] = round($growth, 2);
            $params[] = $syncedAt;
        }
        $params[] = $id;

        foreach ($tables as $stageTable) {
            DB::prepared_query('UPDATE "' . $stageTable . '" SET ' . $setCols . ' WHERE "ID" = ?', $params);
        }
    }

    /**
     * True when the record's stored GSC metrics already match the freshly fetched
     * ones, so the caller can stamp GSCSyncedAt alone and skip rewriting the data,
     * queries and growth columns on a re-run within the same data window. Compares
     * at each column's stored precision. Returns false on the first sync (so the
     * full row is written) and on the first growth measurement (to set the
     * AIOptimizeGrowthAt marker the generate task gates re-optimization on).
     *
     * @param array{clicks:int,impressions:int,ctr:float,position:float} $metrics
     */
    private function recordMetricsUnchanged(DataObject $record, array $metrics, ?string $queriesJson, ?float $growth): bool {
        if (!$record->GSCSyncedAt) {
            return false;
        }

        $unchanged = (int)$record->GSCClicks === $metrics['clicks']
            && (int)$record->GSCImpressions === $metrics['impressions']
            && number_format((float)$record->GSCCtr, 4, '.', '') === number_format($metrics['ctr'], 4, '.', '')
            && number_format((float)$record->GSCPosition, 2, '.', '') === number_format($metrics['position'], 2, '.', '')
            && (string)($record->GSCQueries ?: '') === (string)($queriesJson ?: '');

        if (!$unchanged) {
            return false;
        }

        if ($growth !== null) {
            if (!$record->AIOptimizeGrowthAt) {
                return false;
            }
            return number_format((float)$record->AIOptimizeGrowth, 2, '.', '') === number_format($growth, 2, '.', '');
        }

        return true;
    }

    /**
     * Percentage change in clicks since AI content went live, used by the
     * generate task to leave winners alone and re-optimize underperformers.
     * Anchored on the latest apply (AIOptimizeAppliedAt) so each re-optimization
     * resets the baseline. Falls back to impressions when baseline clicks are too
     * low to read as a percentage. Null until a record has applied AI content.
     *
     * @param array{clicks:int,impressions:int,ctr:float,position:float} $metrics
     */
    private function computeGrowth(DataObject $record, array $metrics): ?float {
        if (!$record->AIContentGenerated || !$record->AIOptimizeAppliedAt) {
            return null;
        }

        $appliedDate = date('Y-m-d', strtotime((string)$record->AIOptimizeAppliedAt));
        $baseline = AIOptimizeSnapshot::get()
            ->filter([
                'RecordClass' => $record->ClassName,
                'RecordID' => (int)$record->ID,
            ])
            ->filter('Date:GreaterThanOrEqual', $appliedDate)
            ->sort('Date', 'ASC')
            ->first();
        if (!$baseline) {
            return null;
        }

        $baseClicks = (int)$baseline->GSCClicks;
        if ($baseClicks >= $this->growthClicksFloor()) {
            $growth = ($metrics['clicks'] - $baseClicks) / $baseClicks * 100;
        } else {
            $baseImpr = (int)$baseline->GSCImpressions;
            if ($baseImpr < 1) {
                return null;
            }
            $growth = ($metrics['impressions'] - $baseImpr) / $baseImpr * 100;
        }

        // Clicks can't fall below -100%; cap the top so a tiny baseline can't overflow the column.
        return max(-100.0, min(9999.0, $growth));
    }

    /**
     * Upsert one snapshot per record per data-window date, so re-running the
     * hourly sync refreshes the day's row rather than appending duplicates.
     * Skips the write entirely when the day's row already holds the same metrics
     * - the common case on the hourly re-run - to keep the sync off the CPU.
     *
     * @param array{clicks:int,impressions:int,ctr:float,position:float} $metrics
     */
    private function writeSnapshot(DataObject $record, array $metrics, string $endDate): void {
        $existing = AIOptimizeSnapshot::get()->filter([
            'RecordClass' => $record->ClassName,
            'RecordID' => (int)$record->ID,
            'Date' => $endDate,
        ])->first();

        $aiApplied = $this->aiAppliedForWindow($record, $endDate);

        // Compare at the columns' stored precision so equal values match exactly.
        if ($existing
            && (int)$existing->GSCClicks === $metrics['clicks']
            && (int)$existing->GSCImpressions === $metrics['impressions']
            && (bool)$existing->AIApplied === $aiApplied
            && number_format((float)$existing->GSCCtr, 4, '.', '') === number_format($metrics['ctr'], 4, '.', '')
            && number_format((float)$existing->GSCPosition, 2, '.', '') === number_format($metrics['position'], 2, '.', '')
        ) {
            return;
        }

        $snapshot = $existing ?: AIOptimizeSnapshot::create();
        $snapshot->RecordClass = $record->ClassName;
        $snapshot->RecordID = (int)$record->ID;
        $snapshot->Date = $endDate;
        $snapshot->GSCClicks = $metrics['clicks'];
        $snapshot->GSCImpressions = $metrics['impressions'];
        $snapshot->GSCCtr = $metrics['ctr'];
        $snapshot->GSCPosition = $metrics['position'];
        $snapshot->AIApplied = $aiApplied;
        $snapshot->write();
    }

    /**
     * Whether a snapshot dated $endDate reflects AI content being live. This can't
     * be the record's current AIContentGenerated boolean: that stamps every snapshot
     * - including ones whose data window predates the apply - as "after AI", which
     * collapses the before/after split the AI Content Impact panel relies on. AI only
     * shows in the data from AIOptimizeAppliedAt onward, so the window's end date is
     * what decides it.
     */
    private function aiAppliedForWindow(DataObject $record, string $endDate): bool {
        if (!$record->AIContentGenerated || !$record->AIOptimizeAppliedAt) {
            return false;
        }
        return strtotime((string)$record->AIOptimizeAppliedAt) <= strtotime($endDate . ' 23:59:59');
    }

    /**
     * Capture a pre-AI baseline snapshot for one record: query GSC for the page's
     * lookback window ending the day before AI went live and store it AIApplied=false,
     * so the AI Content Impact panel has a genuine "before" to measure against.
     * No-op when the record has no apply date, no GSC match, or already holds a
     * snapshot predating its apply. Builds its own client - called from apply().
     */
    public function backfillPreAIBaseline(DataObject $record): bool {
        if (!$this->needsBaseline($record)) {
            return false;
        }
        [$service, $property] = $this->resolveService();
        $window = $this->baselineWindow($record);
        $map = $this->metricsByPath($this->queryRows($service, $property, ['page'], $window['start'], $window['end']));

        return $this->writeBaseline($record, $map, $window['end']);
    }

    /**
     * Backfill the pre-AI baseline for every applied record that lacks one. Groups
     * records by their (identical) window so one GSC fetch serves every record applied
     * the same day. Run once after deploy; apply() captures it for records going
     * forward. Returns the number backfilled.
     *
     * @param callable(string):void|null $progress
     */
    public function backfillAllBaselines(?callable $progress = null): int {
        $report = function (string $message) use ($progress): void {
            if ($progress) {
                $progress($message);
            }
        };

        [$service, $property] = $this->resolveService();

        $byWindow = [];
        foreach ($this->syncClasses() as $class) {
            foreach ($class::get()->filter('AIContentGenerated', true) as $record) {
                if (!$this->needsBaseline($record)) {
                    continue;
                }
                $window = $this->baselineWindow($record);
                $byWindow[$window['start'] . '|' . $window['end']][] = $record;
            }
        }

        $count = 0;
        foreach ($byWindow as $key => $records) {
            [$start, $end] = explode('|', $key);
            $map = $this->metricsByPath($this->queryRows($service, $property, ['page'], $start, $end));
            foreach ($records as $record) {
                if ($this->writeBaseline($record, $map, $end)) {
                    $count++;
                    $report('Backfilled baseline for ' . $record->ClassName . ' #' . $record->ID . '.');
                }
            }
        }

        return $count;
    }

    /**
     * True when the record has applied AI content but no snapshot predating the
     * apply - i.e. a pre-AI baseline is missing and recoverable.
     */
    private function needsBaseline(DataObject $record): bool {
        if (!$record->AIOptimizeAppliedAt) {
            return false;
        }
        $appliedDate = date('Y-m-d', strtotime((string)$record->AIOptimizeAppliedAt));

        return !AIOptimizeSnapshot::get()
            ->filter([
                'RecordClass' => $record->ClassName,
                'RecordID' => (int)$record->ID,
            ])
            ->filter('Date:LessThan', $appliedDate)
            ->exists();
    }

    /**
     * The lookback window ending the day before AI went live, so its data is
     * entirely pre-AI.
     *
     * @return array{start:string,end:string}
     */
    private function baselineWindow(DataObject $record): array {
        $appliedDate = date('Y-m-d', strtotime((string)$record->AIOptimizeAppliedAt));

        return [
            'start' => date('Y-m-d', strtotime($appliedDate . ' -' . ($this->lookbackDays() + 1) . ' days')),
            'end' => date('Y-m-d', strtotime($appliedDate . ' -1 day')),
        ];
    }

    /**
     * Write the pre-AI baseline snapshot for a record from a fetched path=>metrics
     * map, dated to the window end (before the apply). Returns false when the record
     * has no matching GSC row.
     *
     * @param array<string,array{clicks:int,impressions:int,ctr:float,position:float}> $metricsByPath
     */
    private function writeBaseline(DataObject $record, array $metricsByPath, string $endDate): bool {
        $path = $this->recordPath($record);
        if ($path === '' || !isset($metricsByPath[$path])) {
            return false;
        }
        $metrics = $metricsByPath[$path];

        $snapshot = AIOptimizeSnapshot::create();
        $snapshot->RecordClass = $record->ClassName;
        $snapshot->RecordID = (int)$record->ID;
        $snapshot->Date = $endDate;
        $snapshot->GSCClicks = $metrics['clicks'];
        $snapshot->GSCImpressions = $metrics['impressions'];
        $snapshot->GSCCtr = $metrics['ctr'];
        $snapshot->GSCPosition = $metrics['position'];
        $snapshot->AIApplied = false;
        $snapshot->write();

        return true;
    }

    /**
     * Store one site-wide row per day from the ['date'] dimension, upserting and
     * skipping unchanged days. Recent days get revised by GSC, so re-running the
     * sync refreshes them; older days accumulate as the dashboard's history.
     *
     * @param \Google\Service\SearchConsole\ApiDataRow[] $rows
     */
    private function syncSiteSeries(array $rows): void {
        foreach ($rows as $row) {
            $date = trim((string)($row->getKeys()[0] ?? ''));
            if ($date === '') {
                continue;
            }

            $clicks = (int)$row->getClicks();
            $impressions = (int)$row->getImpressions();
            $ctr = (float)$row->getCtr();
            $position = (float)$row->getPosition();

            $existing = SiteSearchSnapshot::get()->filter('Date', $date)->first();
            if ($existing
                && (int)$existing->Clicks === $clicks
                && (int)$existing->Impressions === $impressions
                && number_format((float)$existing->Ctr, 4, '.', '') === number_format($ctr, 4, '.', '')
                && number_format((float)$existing->Position, 2, '.', '') === number_format($position, 2, '.', '')
            ) {
                continue;
            }

            $snapshot = $existing ?: SiteSearchSnapshot::create();
            $snapshot->Date = $date;
            $snapshot->Clicks = $clicks;
            $snapshot->Impressions = $impressions;
            $snapshot->Ctr = $ctr;
            $snapshot->Position = $position;
            $snapshot->write();
        }
    }

    private function normalizePath(string $url): string {
        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        return '/' . trim($path, '/');
    }

    /**
     * Snapshot housekeeping, run daily from the sync task. Two passes:
     * orphaned snapshots (record deleted, or class gone) are always removed;
     * snapshots older than SnapshotRetentionDays are removed when that setting
     * is > 0, except each applied record's growth baseline - the first snapshot
     * on/after its latest apply - which computeGrowth() anchors on.
     *
     * @param callable(string):void|null $progress
     */
    public function pruneSnapshots(?callable $progress = null): void {
        $report = function (string $message) use ($progress): void {
            if ($progress) {
                $progress($message);
            }
        };

        $classes = DB::query('SELECT DISTINCT "RecordClass" FROM "AIOptimizeSnapshot"')->column();

        // Orphan sweep
        $orphansRemoved = 0;
        foreach ($classes as $class) {
            if (!class_exists($class)) {
                DB::prepared_query('DELETE FROM "AIOptimizeSnapshot" WHERE "RecordClass" = ?', [$class]);
                $orphansRemoved += DB::affected_rows();
                continue;
            }

            $snapshotIDs = DB::prepared_query(
                'SELECT DISTINCT "RecordID" FROM "AIOptimizeSnapshot" WHERE "RecordClass" = ?',
                [$class]
            )->column();
            if (empty($snapshotIDs)) {
                continue;
            }

            $existingIDs = $class::get()->byIDs($snapshotIDs)->column('ID');
            $missingIDs = array_diff($snapshotIDs, $existingIDs);
            if (empty($missingIDs)) {
                continue;
            }

            $placeholders = implode(',', array_fill(0, count($missingIDs), '?'));
            DB::prepared_query(
                'DELETE FROM "AIOptimizeSnapshot" WHERE "RecordClass" = ? AND "RecordID" IN (' . $placeholders . ')',
                array_merge([$class], array_values($missingIDs))
            );
            $orphansRemoved += DB::affected_rows();
        }
        if ($orphansRemoved > 0) {
            $report("Removed {$orphansRemoved} orphaned snapshot(s).");
        }

        // Retention
        $days = (int)AISettings::current()->SnapshotRetentionDays;
        if ($days <= 0) {
            return;
        }
        $cutoff = date('Y-m-d', strtotime("-{$days} days"));

        // Baselines at risk: only records whose latest apply predates the cutoff
        $protectedIDs = [];
        foreach ($classes as $class) {
            if (!class_exists($class)) {
                continue;
            }
            $applied = $class::get()->filter([
                'AIContentGenerated' => true,
                'AIOptimizeAppliedAt:LessThan' => $cutoff . ' 00:00:00',
            ]);
            foreach ($applied as $record) {
                $baselineID = DB::prepared_query(
                    'SELECT "ID" FROM "AIOptimizeSnapshot"
                     WHERE "RecordClass" = ? AND "RecordID" = ? AND "Date" >= ?
                     ORDER BY "Date" ASC LIMIT 1',
                    [$record->ClassName, (int)$record->ID, date('Y-m-d', strtotime((string)$record->AIOptimizeAppliedAt))]
                )->value();
                if ($baselineID) {
                    $protectedIDs[] = (int)$baselineID;
                }
            }
        }

        if (empty($protectedIDs)) {
            DB::prepared_query('DELETE FROM "AIOptimizeSnapshot" WHERE "Date" < ?', [$cutoff]);
        } else {
            $placeholders = implode(',', array_fill(0, count($protectedIDs), '?'));
            DB::prepared_query(
                'DELETE FROM "AIOptimizeSnapshot" WHERE "Date" < ? AND "ID" NOT IN (' . $placeholders . ')',
                array_merge([$cutoff], $protectedIDs)
            );
        }
        $expired = DB::affected_rows();
        if ($expired > 0) {
            $report("Removed {$expired} snapshot(s) older than {$cutoff} (kept " . count($protectedIDs) . ' baseline(s)).');
        }
    }
}
