<?php

namespace Anytech\SEO\AIOptimize\Service;

use Anytech\SEO\AIOptimize\Model\AIOptimizeTarget;
use Anytech\SEO\AIOptimize\Model\AISettings;
use Anytech\SEO\AIOptimize\Providers\AbstractAIProvider;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;

/**
 * Builds a competitor brief for a record's target query using web-grounded
 * search (Agent Search). The brief summarises what the top organic pages cover
 * and is cached on the record for the optimizer and for editor review.
 */
class CompetitorAnalysisService {
    use Injectable;

    // Best-effort: once the web search hard-fails (e.g. grounding quota) stop firing it this run.
    private static bool $searchDisabledForRun = false;

    /**
     * Analyse the top organic results for the record's query field and cache a brief.
     * Returns the brief text, or null when no query field / query value is set.
     * Pass $progress to narrate whether the web search fired, reused cache, or skipped.
     *
     * @param callable(string):void|null $progress
     */
    public function analyze(DataObject $record, AIOptimizeTarget $target, ?callable $progress = null): ?string {
        $settings = AISettings::current();
        if (!$settings->CompetitorResearch) {
            $this->report($progress, 'Competitor research is disabled in settings; skipping web search.');
            return null;
        }

        $queryField = $target->QueryField;
        if (!$queryField) {
            $this->report($progress, 'No query field configured on this target; skipping competitor research.');
            return null;
        }

        $query = trim((string)$record->getField($queryField));
        if ($query === '') {
            $this->report($progress, 'Query field is empty; skipping competitor research.');
            return null;
        }

        // Reuse a still-fresh cached brief instead of spending another web search.
        $maxAgeDays = (int)$settings->CompetitorMaxAgeDays;
        $cachedBrief = trim((string)$record->AICompetitorBrief);
        if ($cachedBrief !== '' && $maxAgeDays > 0 && $record->AICompetitorAt) {
            $ageDays = (time() - strtotime((string)$record->AICompetitorAt)) / 86400;
            if ($ageDays >= 0 && $ageDays < $maxAgeDays) {
                $this->report($progress, sprintf('Reusing cached competitor brief (%.1f days old, max %d); no web search.', $ageDays, $maxAgeDays));
                return $cachedBrief;
            }
        }

        if (self::$searchDisabledForRun) {
            $this->report($progress, 'Competitor web search disabled for this run after an earlier failure; '
                . ($cachedBrief !== '' ? 'reusing existing brief.' : 'no brief available.'));
            return $cachedBrief !== '' ? $cachedBrief : null;
        }

        // Stale/missing: only research records in the band, else fall back to any existing brief.
        if (!$this->withinResearchBand($record, $settings)) {
            $this->report($progress, $cachedBrief !== ''
                ? sprintf('Outside competitor research band (position %.1f, %d impressions); reusing existing brief, no web search.', (float)$record->GSCPosition, (int)$record->GSCImpressions)
                : sprintf('Outside competitor research band (position %.1f, %d impressions); skipping web search (no brief available).', (float)$record->GSCPosition, (int)$record->GSCImpressions));
            return $cachedBrief !== '' ? $cachedBrief : null;
        }

        $count = (int)$target->CompetitorCount ?: (int)$settings->CompetitorCount ?: 3;
        $country = $settings->searchCountryName();
        $this->report($progress, sprintf('Firing competitor web search for "%s" (%d results%s)...', $query, $count, $country ? ', ' . $country : ''));
        try {
            $result = AbstractAIProvider::current()->searchAndGround($query, $count, $country, (string)$settings->CompetitorInstructions);
        } catch (\Throwable $e) {
            // Don't fail the whole generation because the web search is down/quota'd.
            self::$searchDisabledForRun = true;
            $this->report($progress, 'Competitor web search failed (' . $e->getMessage() . '); skipping it for the rest of this run.');
            return $cachedBrief !== '' ? $cachedBrief : null;
        }

        $brief = 'Query: ' . $query . ($country ? " (in {$country})" : '') . "\n\n" . trim((string)($result['summary'] ?? ''));
        if (!empty($result['queries'])) {
            $brief .= "\n\nSearches run:";
            foreach ($result['queries'] as $searchQuery) {
                $brief .= "\n- " . $searchQuery;
            }
        }
        if (!empty($result['sources'])) {
            $lines = [];
            foreach ($result['sources'] as $source) {
                $url = trim((string)($source['url'] ?? ''));
                $title = trim((string)($source['title'] ?? ''));
                // Drop sources with neither a usable URL nor a name (e.g. an
                // unresolved grounding redirect with no title).
                if ($url === '' && $title === '') {
                    continue;
                }
                $lines[] = $url !== '' ? $url . ($title ? ' - ' . $title : '') : $title;
            }
            if ($lines) {
                $brief .= "\n\nTop sources:\n- " . implode("\n- ", $lines);
            }
        }

        $record->AICompetitorBrief = $brief;
        $record->AICompetitorAt = date('Y-m-d H:i:s');

        return $brief;
    }

    /**
     * @param callable(string):void|null $progress
     */
    private function report(?callable $progress, string $message): void {
        if ($progress) {
            $progress($message);
        }
    }

    /**
     * Whether a record warrants a web search. No Search Console signal yet = always
     * eligible; otherwise it must clear the impression floor and sit in the band (0 bound = off).
     */
    private function withinResearchBand(DataObject $record, AISettings $settings): bool {
        // No ranking signal to gate on - these are often the empty records that most need a brief.
        if (!$record->GSCSyncedAt) {
            return true;
        }

        $minImpr = (int)$settings->CompetitorMinImpressions;
        if ($minImpr > 0 && (int)$record->GSCImpressions < $minImpr) {
            return false;
        }

        $position = (float)$record->GSCPosition;
        $posMin = (int)$settings->CompetitorPositionMin;
        $posMax = (int)$settings->CompetitorPositionMax;
        if ($posMin > 0 && $position < $posMin) {
            return false;
        }
        if ($posMax > 0 && $position > $posMax) {
            return false;
        }

        return true;
    }
}
