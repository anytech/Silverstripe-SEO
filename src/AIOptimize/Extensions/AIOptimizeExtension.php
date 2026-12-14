<?php

namespace Anytech\SEO\AIOptimize\Extensions;

use Anytech\SEO\AIOptimize\Model\AIOptimizeChange;
use Anytech\SEO\AIOptimize\Model\AIOptimizeSnapshot;
use Anytech\SEO\AIOptimize\Model\AIOptimizeTarget;
use Anytech\SEO\AIOptimize\Service\ContentOptimizer;
use Anytech\SEO\AIOptimize\Service\ElementFieldResolver;
use Anytech\SEO\AIOptimize\Service\TargetRegistry;
use LeKoala\CmsActions\CustomAction;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\HeaderField;
use SilverStripe\Forms\HTMLEditor\HTMLEditorField;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\Tab;
use SilverStripe\Forms\TabSet;
use SilverStripe\Forms\TextareaField;
use SilverStripe\ORM\DataObject;

/**
 * Applied to every optimizable class. Holds staged AI suggestions, the
 * AI-generated flag, cached Search Console metrics and the competitor brief,
 * and adds the per-record "AI Optimize" tab plus Generate / Apply / Reject.
 */
class AIOptimizeExtension extends Extension {
    private static $db = [
        'AIOptimizeData' => 'Text',
        'AIOptimizeGeneratedAt' => 'Datetime',
        'AIOptimizeAttemptedAt' => 'Datetime',
        'AIOptimizeAppliedAt' => 'Datetime',
        'AIOptimizeSourceHash' => 'Varchar(64)',
        'AIOptimizeGrowth' => 'Decimal(8,2)',
        'AIOptimizeGrowthAt' => 'Datetime',
        'AIOptimizeContext' => 'Text',
        'AIOptimizeQueuedAt' => 'Datetime',
        'AIContentGenerated' => 'Boolean',
        'AIContentGeneratedFields' => 'Text',
        'GSCClicks' => 'Int',
        'GSCImpressions' => 'Int',
        'GSCCtr' => 'Decimal(6,4)',
        'GSCPosition' => 'Decimal(6,2)',
        'GSCQueries' => 'Text',
        'GSCSyncedAt' => 'Datetime',
        'AICompetitorBrief' => 'Text',
        'AICompetitorAt' => 'Datetime',
    ];

    /**
     * Staged suggestions as field => value.
     *
     * @return array<string,string>
     */
    public function getStagedSuggestions(): array {
        $decoded = json_decode((string)$this->getOwner()->AIOptimizeData, true);
        return is_array($decoded) ? $decoded : [];
    }

    public function hasStagedSuggestions(): bool {
        return !empty($this->getStagedSuggestions());
    }

    public function queueAIRegeneration(): void {
        $owner = $this->getOwner();

        $owner->AIOptimizeQueuedAt = date('Y-m-d H:i:s');
        $owner->AIOptimizeAttemptedAt = null;
        $owner->AIOptimizeData = null;
        $owner->AIOptimizeSourceHash = null;
        $owner->AIOptimizeAppliedAt = null;
        $owner->AIOptimizeGrowth = null;
        $owner->AIOptimizeGrowthAt = null;
        $owner->AIContentGenerated = false;
        $owner->AIContentGeneratedFields = null;
    }

    public function updateCMSFields(FieldList $fields): void {
        $owner = $this->getOwner();

        // Internal bookkeeping and cached metrics - hidden everywhere. Curated
        // readonly versions are shown on the AI Optimize tab below.
        $fields->removeByName([
            'AIOptimizeData',
            'AIOptimizeGeneratedAt',
            'AIOptimizeAttemptedAt',
            'AIOptimizeAppliedAt',
            'AIOptimizeGrowth',
            'AIOptimizeGrowthAt',
            'AIOptimizeSourceHash',
            'AIOptimizeContext',
            'AIOptimizeQueuedAt',
            'AIContentGenerated',
            'AIContentGeneratedFields',
            'GSCClicks',
            'GSCImpressions',
            'GSCCtr',
            'GSCPosition',
            'GSCQueries',
            'GSCSyncedAt',
            'AICompetitorBrief',
            'AICompetitorAt',
        ]);

        $target = TargetRegistry::targetFor($owner);

        // Only surface the tab where it's meaningful.
        if (!$target && !$this->hasStagedSuggestions() && !$owner->GSCSyncedAt) {
            return;
        }

        $tab = 'Root.AIOptimize';

        $fields->addFieldToTab($tab, TextareaField::create('AIOptimizeContext', 'Notes for the AI about this item')
            ->setRows(3)
            ->setDescription('Used only when optimising this item - e.g. correct spelling of a name, what to emphasise, or what to avoid.'));

        $fields->addFieldsToTab($tab, [
            HeaderField::create('AIOPerfHeader', 'Search Console (last synced ' . ($owner->GSCSyncedAt ?: 'never') . ')', 3),
            ReadonlyField::create('GSCClicks', 'Clicks'),
            ReadonlyField::create('GSCImpressions', 'Impressions'),
            ReadonlyField::create('GSCCtrDisplay', 'CTR', round((float)$owner->GSCCtr * 100, 2) . '%'),
            ReadonlyField::create('GSCPosition', 'Average position'),
        ]);
        $fields->addFieldToTab($tab, $this->queriesTable($owner));

        if ($owner->AICompetitorBrief) {
            $fields->addFieldToTab($tab, $this->competitorBriefField($owner));
        }

        $staged = $this->getStagedSuggestions();
        if ($staged) {
            $fields->addFieldToTab($tab, HeaderField::create('AIOStagedHeader', 'Staged suggestions (edit, then Apply)', 3));
            if ($this->stagedIsStale($owner, $target)) {
                $fields->addFieldToTab($tab, LiteralField::create(
                    'AIOStale',
                    '<p class="message warning">This record was edited after these suggestions were generated, '
                        . 'so they no longer reflect the current content. Regenerate to refresh them.</p>'
                ));
            }
            foreach ($staged as $field => $value) {
                $editor = $this->stagedEditor($owner, $field, (string)$value);
                $fields->addFieldToTab($tab, $editor);
            }
        } elseif ($target) {
            $fields->addFieldToTab($tab, LiteralField::create(
                'AIONoStaged',
                '<p class="message notice">No staged content. Use <strong>Generate AI content</strong> to create suggestions.</p>'
            ));
        }

        if ($owner->AIContentGenerated) {
            $fields->addFieldToTab($tab, ReadonlyField::create(
                'AIContentGeneratedDisplay',
                'AI generated',
                'Yes - fields: ' . ($owner->AIContentGeneratedFields ?: 'unknown')
                    . ($owner->AIOptimizeAppliedAt ? ' (' . $owner->AIOptimizeAppliedAt . ')' : '')
            ));
        }

        $fields->addFieldToTab($tab, ReadonlyField::create(
            'AIOAttemptedDisplay',
            'Last AI attempt',
            $owner->AIOptimizeAttemptedAt ? (string)$owner->dbObject('AIOptimizeAttemptedAt')->Nice() : 'Never'
        ));

        $growth = (float)$owner->AIOptimizeGrowth;
        $fields->addFieldToTab($tab, ReadonlyField::create(
            'AIOGrowthDisplay',
            'Clicks since AI applied',
            $owner->AIOptimizeGrowthAt
                ? ($growth > 0 ? '+' : '') . round($growth, 1) . '% (measured ' . $owner->dbObject('AIOptimizeGrowthAt')->Nice() . ')'
                : 'Not measured yet'
        ));

        $titled = $fields->fieldByName($tab);
        if ($titled) {
            $titled->setTitle('AI Optimize');
        }

        $fields->addFieldToTab('Root.AIHistory', $this->changesTable($owner));
        $fields->addFieldToTab('Root.AIHistory', $this->historyTable($owner));
        $historyTab = $fields->fieldByName('Root.AIHistory');
        if ($historyTab) {
            $historyTab->setTitle('AI History');
        }

        $this->positionTab($fields);
    }

    /**
     * Move the AI Optimize tab to the end of the tab bar - it's a low-traffic
     * tool tab. Only the AI Optimize tab is touched: reordering the whole list
     * (e.g. changeFieldOrder) can promote a nested field that shares a tab's
     * name (such as a "Reviews" GridField inside a "Reviews" tab) to the root.
     */
    private function positionTab(FieldList $fields): void {
        $root = $fields->fieldByName('Root');
        if (!$root instanceof TabSet) {
            return;
        }

        foreach (['AIOptimize', 'AIHistory'] as $name) {
            $tab = $root->fieldByName($name);
            if ($tab instanceof Tab) {
                $root->removeByName($name);
                $root->push($tab);
            }
        }
    }

    /**
     * Readonly, formatted competitor brief. The stored value is the model's raw
     * markdown-ish text; render it to clean HTML so editors read sections, not
     * literal ** and 1. markup.
     */
    private function competitorBriefField(DataObject $owner): LiteralField {
        $html = '<div class="form-group field readonly">'
            . '<label class="form__field-label">Competitor brief</label>'
            . '<div class="form__field-holder">'
            . '<style>'
            . '.ai-competitor-brief{font-size:13px;line-height:1.55;color:#3b4a61;width:100%;overflow-wrap:anywhere}'
            . '.ai-competitor-brief .brief-query{font-weight:600;color:#1f2d3d;margin:0 0 16px}'
            . '.ai-competitor-brief h4{margin:20px 0 6px;font-size:14px;font-weight:600;color:#1f2d3d}'
            . '.ai-competitor-brief h4:first-of-type{margin-top:0}'
            . '.ai-competitor-brief p{margin:0 0 12px}'
            . '.ai-competitor-brief ul{margin:0 0 14px;padding-left:0;list-style:none}'
            . '.ai-competitor-brief li{margin:0 0 5px;padding-left:14px;position:relative}'
            . '.ai-competitor-brief li:before{content:"\\2013";position:absolute;left:0;color:#8a96a8}'
            . '.ai-competitor-brief strong{color:#1f2d3d;font-weight:600}'
            . '.ai-competitor-brief a{color:#2563eb;text-decoration:underline;overflow-wrap:anywhere;word-break:break-word}'
            . '</style>'
            . '<div class="ai-competitor-brief">' . $this->renderBrief((string)$owner->AICompetitorBrief) . '</div>'
            . '</div></div>';

        return LiteralField::create('AICompetitorBriefDisplay', $html);
    }

    /**
     * Convert the brief's light markdown to HTML: bold-only lines become section
     * headings (leading "1." rank numbers stripped so they don't read as a
     * ranking), bullets become a list, everything else a paragraph.
     */
    private function renderBrief(string $text): string {
        $html = '';
        $listOpen = false;
        $closeList = function () use (&$html, &$listOpen): void {
            if ($listOpen) {
                $html .= '</ul>';
                $listOpen = false;
            }
        };

        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $trimmed = trim($line);

            if ($trimmed === '') {
                $closeList();
                continue;
            }

            if (str_starts_with($trimmed, 'Query:')) {
                $closeList();
                $html .= '<p class="brief-query">' . $this->briefInline($trimmed) . '</p>';
                continue;
            }

            // Bold-only line -> section heading, minus any leading rank number.
            if (preg_match('/^\*\*(.+?)\*\*:?$/', $trimmed, $m)) {
                $closeList();
                $heading = preg_replace('/^\d+\.\s*/', '', trim($m[1]));
                $html .= '<h4>' . $this->briefInline($heading) . '</h4>';
                continue;
            }

            // Short "Label:" line (e.g. Top sources:) -> heading.
            if (preg_match('/^[A-Z][A-Za-z ]{1,30}:$/', $trimmed)) {
                $closeList();
                $html .= '<h4>' . htmlspecialchars(rtrim($trimmed, ':')) . '</h4>';
                continue;
            }

            if (preg_match('/^[*-]\s+(.*)$/', $trimmed, $m)) {
                if (!$listOpen) {
                    $html .= '<ul>';
                    $listOpen = true;
                }
                $html .= '<li>' . $this->briefInline($m[1]) . '</li>';
                continue;
            }

            $closeList();
            $html .= '<p>' . $this->briefInline($trimmed) . '</p>';
        }
        $closeList();

        return $html;
    }

    /**
     * Escape a line, turn **bold** spans into <strong>, and linkify any URL so
     * the cited pages are clickable (new tab). Escaping runs first; the URL match
     * stops at whitespace and the &lt; introduced by escaping, so tags are safe.
     */
    private function briefInline(string $text): string {
        $html = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', htmlspecialchars($text));
        return preg_replace(
            '~(https?://[^\s<]+)~',
            '<a href="$1" target="_blank" rel="noopener">$1</a>',
            $html
        );
    }

    /**
     * Readonly table of the queries this record ranks for, with the per-query
     * position (its actual Google rank for that term), impressions, clicks, CTR.
     */
    private function queriesTable(DataObject $owner): LiteralField {
        $queries = json_decode((string)$owner->GSCQueries, true);
        $rows = '';
        if (is_array($queries) && $queries) {
            foreach ($queries as $q) {
                $rows .= sprintf(
                    '<tr><td>%s</td><td class="text-end">%s</td><td class="text-end">%d</td>'
                        . '<td class="text-end">%d</td><td class="text-end">%s%%</td></tr>',
                    htmlspecialchars((string)($q['query'] ?? '')),
                    round((float)($q['position'] ?? 0), 1),
                    (int)($q['impressions'] ?? 0),
                    (int)($q['clicks'] ?? 0),
                    round((float)($q['ctr'] ?? 0) * 100, 1)
                );
            }
        } else {
            $rows = '<tr><td colspan="5" class="text-muted">No query data yet. Run the Search Console sync to populate this.</td></tr>';
        }

        $html = '<div class="form-group field readonly"><label class="form__field-label">Queries this record ranks for</label>'
            . '<div class="form__field-holder"><table class="table"><thead><tr>'
            . '<th>Query</th><th class="text-end">Position</th><th class="text-end">Impressions</th>'
            . '<th class="text-end">Clicks</th><th class="text-end">CTR</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div></div>';

        return LiteralField::create('GSCQueriesTable', $html);
    }

    /**
     * Readonly log of every applied AI change, newest first, with the before/after
     * of each field, who applied it, manual vs auto, and a reverted marker. Built
     * from AIOptimizeChange rows so it exists the moment content is applied,
     * independent of Search Console.
     */
    private function changesTable(DataObject $owner): LiteralField {
        $changes = AIOptimizeChange::get()
            ->filter(['RecordClass' => $owner->ClassName, 'RecordID' => (int)$owner->ID])
            ->sort('AppliedAt', 'DESC')
            ->toArray();

        $rows = '';
        foreach ($changes as $change) {
            $fieldsHtml = '';
            foreach ($change->getChangeMap() as $field => $vals) {
                $fieldsHtml .= '<div class="ai-change-field"><div class="ai-change-name">' . htmlspecialchars($field) . '</div>'
                    . '<div class="ai-change-cols">'
                    . '<div class="ai-change-before"><span>Before</span>' . $this->changeValue((string)($vals['before'] ?? '')) . '</div>'
                    . '<div class="ai-change-after"><span>After</span>' . $this->changeValue((string)($vals['after'] ?? '')) . '</div>'
                    . '</div></div>';
            }

            $member = $change->Member();
            $by = ($member && $member->exists()) ? $member->Name : ($change->AutoApplied ? 'Auto-apply' : 'System');
            $status = $change->Reverted
                ? '<div class="ai-change-reverted">Reverted ' . htmlspecialchars((string)$change->dbObject('RevertedAt')->Nice()) . '</div>'
                : '';

            $rows .= sprintf(
                '<tr%s><td>%s</td><td>%s</td><td>%s</td><td>%s%s</td></tr>',
                $change->Reverted ? ' class="ai-change-row-reverted"' : '',
                htmlspecialchars((string)$change->dbObject('AppliedAt')->Nice()),
                htmlspecialchars((string)$by),
                $change->AutoApplied ? 'Auto' : 'Manual',
                $fieldsHtml,
                $status
            );
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="4" class="text-muted">No AI content has been applied to this record yet.</td></tr>';
        }

        $html = '<div class="form-group field readonly"><label class="form__field-label">Content changes (AI applied)</label>'
            . '<div class="form__field-holder">'
            . '<style>'
            . '.ai-change-name{font-weight:600;color:#1f2d3d;margin:0 0 4px}'
            . '.ai-change-cols{display:flex;gap:12px}'
            . '.ai-change-cols>div{flex:1;font-size:12px;line-height:1.45;overflow-wrap:anywhere}'
            . '.ai-change-cols span{display:block;font-weight:600;color:#8a96a8;text-transform:uppercase;font-size:10px;letter-spacing:.04em}'
            . '.ai-change-before{color:#b3261e}.ai-change-after{color:#1a7f37}'
            . '.ai-change-text{position:relative}'
            . '.ai-change-text.is-clamped{max-height:7.5em;overflow:hidden;cursor:zoom-in;transition:max-height .2s ease}'
            . '.ai-change-text.is-clamped:hover,.ai-change-text.is-clamped:focus{max-height:none;cursor:auto;outline:none}'
            . '.ai-change-text.is-clamped::after{content:"";position:absolute;left:0;right:0;bottom:0;height:2em;background:linear-gradient(rgba(255,255,255,0),#fff);pointer-events:none;transition:opacity .2s ease}'
            . '.ai-change-text.is-clamped:hover::after,.ai-change-text.is-clamped:focus::after{opacity:0}'
            . '.ai-change-field{margin:0 0 10px}'
            . '.ai-change-row-reverted{opacity:.55}'
            . '.ai-change-reverted{margin-top:6px;font-size:11px;color:#8a96a8}'
            . '</style>'
            . '<table class="table"><thead><tr><th>Applied</th><th>By</th><th>Mode</th><th>Changes</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div></div>';

        return LiteralField::create('AIChangesTable', $html);
    }

    /**
     * Render a before/after value in full. Long values are clamped to a few lines
     * and expand on hover or keyboard focus, so nothing is cropped but the rows
     * stay readable.
     */
    private function changeValue(string $text): string {
        $text = trim($text);
        $rendered = nl2br(htmlspecialchars($text));
        if (strlen($text) <= 400) {
            return '<div class="ai-change-text">' . $rendered . '</div>';
        }
        return '<div class="ai-change-text is-clamped" tabindex="0">' . $rendered . '</div>';
    }

    /**
     * Readonly trend of synced snapshots, newest first, with the change in
     * average position each step and a "Live" marker for when AI content was
     * applied - so a rank shift can be read against the optimization.
     */
    private function historyTable(DataObject $owner): LiteralField {
        $snapshots = AIOptimizeSnapshot::get()
            ->filter(['RecordClass' => $owner->ClassName, 'RecordID' => (int)$owner->ID])
            ->sort('Date', 'ASC')
            ->toArray();

        $built = [];
        $prevPosition = null;
        $prevImpressions = null;
        $prevClicks = null;
        foreach ($snapshots as $snap) {
            $position = (float)$snap->GSCPosition;
            $impressions = (int)$snap->GSCImpressions;
            $clicks = (int)$snap->GSCClicks;
            $built[] = sprintf(
                '<tr><td>%s</td><td class="text-end">%s</td><td class="text-end">%s</td>'
                    . '<td class="text-end">%d</td><td class="text-end">%s</td>'
                    . '<td class="text-end">%d</td><td class="text-end">%s</td>'
                    . '<td class="text-end">%s%%</td><td class="text-center">%s</td></tr>',
                htmlspecialchars((string)$snap->dbObject('Date')->Nice()),
                round($position, 1),
                $this->positionDelta($prevPosition, $position),
                $impressions,
                $this->countDelta($prevImpressions, $impressions),
                $clicks,
                $this->countDelta($prevClicks, $clicks),
                round((float)$snap->GSCCtr * 100, 1),
                $snap->AIApplied ? 'Live' : ''
            );
            $prevPosition = $position;
            $prevImpressions = $impressions;
            $prevClicks = $clicks;
        }

        if (!$built) {
            $built[] = '<tr><td colspan="9" class="text-muted">No performance snapshots yet. The Search Console sync writes one per day.</td></tr>';
        }

        $html = $this->aiImpactSummary($snapshots)
            . '<div class="form-group field readonly"><label class="form__field-label">Performance history</label>'
            . '<div class="form__field-holder"><table class="table"><thead><tr>'
            . '<th>Date</th><th class="text-end">Position</th><th class="text-end">Change</th>'
            . '<th class="text-end">Impressions</th><th class="text-end">+/-</th>'
            . '<th class="text-end">Clicks</th><th class="text-end">+/-</th>'
            . '<th class="text-end">CTR</th><th class="text-center">AI content</th>'
            . '</tr></thead><tbody>' . implode('', array_reverse($built)) . '</tbody></table></div></div>';

        return LiteralField::create('AIHistoryTable', $html);
    }

    /**
     * Day-over-day change in a raw count (impressions, clicks). More is better, so
     * a rise reads green; mirrors positionDelta but without the inverted polarity.
     */
    private function countDelta(?int $previous, int $current): string {
        if ($previous === null) {
            return '-';
        }
        $diff = $current - $previous;
        if ($diff > 0) {
            return '<span class="text-success">+' . $diff . '</span>';
        }
        if ($diff < 0) {
            return '<span class="text-danger">' . $diff . '</span>';
        }
        return '<span class="text-muted">0</span>';
    }

    /**
     * Before/after-AI comparison of average position, impressions and CTR, so the
     * optimization's impact reads at a glance. Snapshots split on the AIApplied flag
     * the sync stamps per data-window; only shown once both sides have data.
     *
     * @param array<int,DataObject> $snapshots
     */
    private function aiImpactSummary(array $snapshots): string {
        $before = array_values(array_filter($snapshots, fn($s) => !$s->AIApplied));
        $after = array_values(array_filter($snapshots, fn($s) => (bool)$s->AIApplied));
        if (!$before || !$after) {
            return '';
        }

        $avg = function (array $rows, string $field): float {
            $sum = 0.0;
            foreach ($rows as $row) {
                $sum += (float)$row->$field;
            }
            return $rows ? $sum / count($rows) : 0.0;
        };

        $posBefore = $avg($before, 'GSCPosition');
        $posAfter = $avg($after, 'GSCPosition');
        $imprBefore = $avg($before, 'GSCImpressions');
        $imprAfter = $avg($after, 'GSCImpressions');
        $ctrBefore = $avg($before, 'GSCCtr') * 100;
        $ctrAfter = $avg($after, 'GSCCtr') * 100;

        $rows = $this->summaryRow('Average position', round($posBefore, 1), round($posAfter, 1), $this->positionDelta($posBefore, $posAfter))
            . $this->summaryRow('Average impressions/day', round($imprBefore, 1), round($imprAfter, 1), $this->countDelta((int)round($imprBefore), (int)round($imprAfter)))
            . $this->summaryRow('Average CTR', round($ctrBefore, 2) . '%', round($ctrAfter, 2) . '%', $this->ctrDelta($ctrBefore, $ctrAfter));

        return '<div class="form-group field readonly"><label class="form__field-label">AI impact (before vs after AI went live)</label>'
            . '<div class="form__field-holder"><table class="table"><thead><tr>'
            . '<th>Metric</th><th class="text-end">Before AI</th><th class="text-end">After AI</th>'
            . '<th class="text-end">Change</th></tr></thead><tbody>' . $rows . '</tbody></table></div></div>';
    }

    /**
     * @param string|float|int $before
     * @param string|float|int $after
     */
    private function summaryRow(string $label, $before, $after, string $change): string {
        return sprintf(
            '<tr><td>%s</td><td class="text-end">%s</td><td class="text-end">%s</td><td class="text-end">%s</td></tr>',
            htmlspecialchars($label),
            htmlspecialchars((string)$before),
            htmlspecialchars((string)$after),
            $change
        );
    }

    /**
     * Change in CTR expressed in percentage points - a rise is better (green).
     */
    private function ctrDelta(float $beforePct, float $afterPct): string {
        $diff = round($afterPct - $beforePct, 2);
        if ($diff > 0) {
            return '<span class="text-success">+' . $diff . ' pts</span>';
        }
        if ($diff < 0) {
            return '<span class="text-danger">' . $diff . ' pts</span>';
        }
        return '<span class="text-muted">no change</span>';
    }

    /**
     * Position change between two snapshots. A lower position number is a better
     * rank, so a drop in the number reads as "improved".
     */
    private function positionDelta(?float $previous, float $current): string {
        if ($previous === null) {
            return '-';
        }
        $diff = round($previous - $current, 1);
        if ($diff > 0) {
            return '<span class="text-success">improved ' . $diff . '</span>';
        }
        if ($diff < 0) {
            return '<span class="text-danger">worse ' . abs($diff) . '</span>';
        }
        return '<span class="text-muted">flat</span>';
    }

    /**
     * True when the optimizable source content changed after the staged
     * suggestions were generated - they no longer reflect the live record.
     */
    private function stagedIsStale(DataObject $owner, ?AIOptimizeTarget $target): bool {
        if (!$target || !$owner->AIOptimizeSourceHash) {
            return false;
        }
        return ContentOptimizer::sourceHash($owner, $target) !== $owner->AIOptimizeSourceHash;
    }

    public function updateCMSActions(FieldList $actions): void {
        $owner = $this->getOwner();
        $target = TargetRegistry::targetFor($owner);
        if (!$target || !$this->aiOptimizeAllowed()) {
            return;
        }

        // Excluded records can't be generated; staged Apply/Reject/Revert below stay available.
        if (!$target->isRecordExcluded($owner)) {
            $actions->push(
                CustomAction::create('doAIOptimizeGenerate', 'Generate AI content')
                    ->addExtraClass('btn-secondary')
                    ->setConfirmation(
                        'Generate AI content? This sends this record to an external AI provider and runs '
                            . 'live web searches to rewrite its copy, using paid API calls. The result is staged '
                            . 'for review - nothing on the record changes until you click Apply.'
                    )
            );
        }

        if ($this->hasStagedSuggestions()) {
            $actions->push(
                CustomAction::create('doAIOptimizeApply', 'Apply AI content')
                    ->addExtraClass('btn-primary')
            );
            $actions->push(
                CustomAction::create('doAIOptimizeReject', 'Reject AI content')
                    ->addExtraClass('btn-danger')
            );
        }

        if ($this->hasRevertableChange()) {
            $actions->push(
                CustomAction::create('doAIOptimizeRevert', 'Revert last AI change')
                    ->addExtraClass('btn-secondary')
                    ->setConfirmation('Revert the last AI change, restoring the pre-AI content on this record\'s draft?')
            );
        }
    }

    /**
     * The most recent applied change that hasn't been reverted yet, if any.
     */
    private function revertableChange(): ?AIOptimizeChange {
        $owner = $this->getOwner();
        return AIOptimizeChange::get()
            ->filter([
                'RecordClass' => $owner->ClassName,
                'RecordID' => (int)$owner->ID,
                'Reverted' => 0,
            ])
            ->sort('AppliedAt', 'DESC')
            ->first();
    }

    private function hasRevertableChange(): bool {
        return $this->revertableChange() !== null;
    }

    /**
     * Lets the host project veto AI Optimize for the current user/record via a
     * canUseAIOptimize() extension hook (e.g. to lock it from restricted staff).
     * Allowed by default when nothing objects.
     */
    private function aiOptimizeAllowed(): bool {
        foreach ($this->getOwner()->extend('canUseAIOptimize') as $result) {
            if ($result === false) {
                return false;
            }
        }
        return true;
    }

    public function doAIOptimizeGenerate(): string {
        if (!$this->aiOptimizeAllowed()) {
            return 'You do not have permission to use AI Optimize on this record.';
        }

        $owner = $this->getOwner();
        $target = TargetRegistry::targetFor($owner);
        if (!$target) {
            return 'This record has no configured AI Optimize target.';
        }
        if ($target->isRecordExcluded($owner)) {
            return 'This record is excluded from AI Optimize by the target\'s exclusion rules.';
        }

        try {
            ContentOptimizer::create()->generate($owner, $target);
            return 'AI content generated. Review the staged suggestions on the AI Optimize tab, then Apply.';
        } catch (\Exception $e) {
            return 'Generation failed: ' . $e->getMessage();
        }
    }

    public function doAIOptimizeApply($data, $form): string {
        if (!$this->aiOptimizeAllowed()) {
            return 'You do not have permission to use AI Optimize on this record.';
        }

        $owner = $this->getOwner();

        // Capture any edits the user made to the staged fields before applying.
        if (!empty($data['AIStaged']) && is_array($data['AIStaged'])) {
            $edited = [];
            foreach ($data['AIStaged'] as $field => $value) {
                $edited[$field] = $value;
            }
            $owner->AIOptimizeData = json_encode($edited);
            $owner->write();
        }

        try {
            ContentOptimizer::create()->apply($owner);
            return 'AI content applied to this record\'s draft.';
        } catch (\Exception $e) {
            return 'Apply failed: ' . $e->getMessage();
        }
    }

    public function doAIOptimizeReject(): string {
        if (!$this->aiOptimizeAllowed()) {
            return 'You do not have permission to use AI Optimize on this record.';
        }

        ContentOptimizer::create()->reject($this->getOwner());
        return 'Staged AI content cleared.';
    }

    public function doAIOptimizeRevert(): string {
        if (!$this->aiOptimizeAllowed()) {
            return 'You do not have permission to use AI Optimize on this record.';
        }

        $owner = $this->getOwner();
        $change = $this->revertableChange();
        if (!$change) {
            return 'No AI change to revert.';
        }

        foreach ($change->getChangeMap() as $field => $vals) {
            ElementFieldResolver::setValue($owner, $field, (string)($vals['before'] ?? ''));
        }

        $remaining = AIOptimizeChange::get()
            ->filter(['RecordClass' => $owner->ClassName, 'RecordID' => (int)$owner->ID, 'Reverted' => 0])
            ->exclude('ID', $change->ID)
            ->count();
        if ($remaining === 0) {
            $owner->AIContentGenerated = false;
        }
        $owner->write();

        $change->Reverted = true;
        $change->RevertedAt = date('Y-m-d H:i:s');
        $change->write();

        return 'Reverted "' . $change->Fields . '" to the pre-AI content on this record\'s draft.';
    }

    /**
     * Editable field for a staged suggestion - rich editor for HTML fields.
     */
    private function stagedEditor(DataObject $owner, string $field, string $value) {
        $isHtml = str_starts_with(ElementFieldResolver::fieldSpec($owner, $field), 'HTML');
        $label = ElementFieldResolver::label($owner, $field);
        $name = "AIStaged[{$field}]";

        if ($isHtml) {
            return HTMLEditorField::create($name, $label)->setValue($value)->setRows(12);
        }
        return TextareaField::create($name, $label)->setValue($value)->setRows(4);
    }
}
