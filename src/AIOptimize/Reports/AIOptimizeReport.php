<?php

namespace Anytech\SEO\AIOptimize\Reports;

use Anytech\SEO\AIOptimize\Service\ContentOptimizer;
use Anytech\SEO\AIOptimize\Service\TargetRegistry;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Reports\Report;

/**
 * Records ranked by search opportunity, with their AI optimization status.
 * Spans every class carrying AIOptimizeExtension - pages and DataObjects alike.
 */
class AIOptimizeReport extends Report {
    public function title(): string {
        return 'AI Optimize: content opportunities';
    }

    public function description(): string {
        return 'Records with Search Console impressions or staged AI content, highest impressions first.';
    }

    public function sourceRecords($params = null) {
        $rows = ArrayList::create();

        foreach ($this->rootClasses() as $class) {
            $records = $class::get()
                ->where('"GSCImpressions" > 0 OR ("AIOptimizeData" IS NOT NULL AND "AIOptimizeData" != \'\')');
            foreach ($records as $record) {
                $rows->push(ArrayData::create([
                    'RecordTitle' => (string)($record->Title ?: $record->Name ?: ('#' . $record->ID)),
                    'Type' => $record->i18n_singular_name(),
                    'EditLink' => $this->editLink($record),
                    'GSCImpressions' => (int)$record->GSCImpressions,
                    'GSCClicks' => (int)$record->GSCClicks,
                    'GSCCtr' => (float)$record->GSCCtr,
                    'GSCPosition' => (float)$record->GSCPosition,
                    'Growth' => $record->AIOptimizeGrowthAt ? (float)$record->AIOptimizeGrowth : null,
                    'AIStatus' => $this->status($record),
                ]));
            }
        }

        return $rows->sort('GSCImpressions', 'DESC');
    }

    public function columns(): array {
        return [
            'RecordTitle' => [
                'title' => 'Record',
                'formatting' => function ($value, $item) {
                    $title = htmlspecialchars((string)$item->RecordTitle);
                    return $item->EditLink
                        ? sprintf('<a href="%s">%s</a>', htmlspecialchars((string)$item->EditLink), $title)
                        : $title;
                },
            ],
            'Type' => 'Type',
            'GSCImpressions' => 'Impressions',
            'GSCClicks' => 'Clicks',
            'CtrDisplay' => [
                'title' => 'CTR',
                'formatting' => fn ($value, $item) => round((float)$item->GSCCtr * 100, 2) . '%',
            ],
            'GSCPosition' => 'Position',
            'Growth' => [
                'title' => 'Clicks since AI',
                'formatting' => function ($value, $item) {
                    if ($item->Growth === null) {
                        return '-';
                    }
                    $growth = (float)$item->Growth;
                    return ($growth > 0 ? '+' : '') . round($growth, 1) . '%';
                },
            ],
            'AIStatus' => 'AI status',
        ];
    }

    /**
     * Top-most targetable class per hierarchy, so a base query (e.g. SiteTree)
     * isn't double-counted by its own subclasses.
     *
     * @return string[]
     */
    private function rootClasses(): array {
        $classes = array_keys(TargetRegistry::targetableClasses());
        $roots = [];
        foreach ($classes as $class) {
            $hasTargetableAncestor = false;
            foreach (ClassInfo::ancestry($class) as $ancestor) {
                if ($ancestor !== $class && in_array($ancestor, $classes, true)) {
                    $hasTargetableAncestor = true;
                    break;
                }
            }
            if (!$hasTargetableAncestor) {
                $roots[] = $class;
            }
        }
        return $roots;
    }

    private function editLink($record): string {
        foreach (['CMSEditLink', 'linkForAdmin'] as $method) {
            if ($record->hasMethod($method)) {
                $link = (string)$record->$method();
                if ($link !== '') {
                    return $link;
                }
            }
        }
        return '';
    }

    private function status($record): string {
        if ($record->AIOptimizeData) {
            return $this->stagedIsStale($record) ? 'Staged (source changed)' : 'Staged for review';
        }
        if ($record->AIContentGenerated) {
            return 'AI applied';
        }
        return '-';
    }

    /**
     * True when the record's optimizable content changed after these suggestions
     * were generated - the staged text no longer reflects the live source.
     */
    private function stagedIsStale($record): bool {
        $target = TargetRegistry::targetFor($record);
        if (!$target || !$record->AIOptimizeSourceHash) {
            return false;
        }
        return ContentOptimizer::sourceHash($record, $target) !== $record->AIOptimizeSourceHash;
    }
}
