<?php

namespace Anytech\SEO\AIOptimize\Service;

use Anytech\SEO\AIOptimize\Model\AIOptimizeChange;
use Anytech\SEO\AIOptimize\Model\AIOptimizeTarget;
use Anytech\SEO\AIOptimize\Model\AISettings;
use Anytech\SEO\AIOptimize\Providers\AbstractAIProvider;
use RuntimeException;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Orchestrates a content optimization run: gather signal, prompt the provider,
 * stage suggestions on the draft record, and apply/reject them.
 */
class ContentOptimizer {
    use Injectable;

    /**
     * Generate suggestions for a record's target fields and stage them (draft).
     * Auto-applies when the target is in auto mode and global auto-apply is on.
     * Pass $progress to narrate each step (e.g. a task writing to its output).
     *
     * @param callable(string):void|null $progress
     */
    public function generate(DataObject $record, AIOptimizeTarget $target, ?callable $progress = null): bool {
        $wasQueued = (bool)$record->AIOptimizeQueuedAt;
        $items = ElementFieldResolver::optimizeItems($record, $target);
        $keys = array_column($items, 'key');
        if (!$keys) {
            throw new RuntimeException('Target has no fields configured to optimize.');
        }
        $this->report($progress, 'Fields to optimize: ' . implode(', ', array_column($items, 'label')));

        $config = SiteConfig::current_site_config();

        $brief = CompetitorAnalysisService::create()->analyze($record, $target, $progress);
        if ($brief) {
            $this->report($progress, 'Competitor brief ready (' . strlen($brief) . ' chars).');
        }

        $provider = AbstractAIProvider::current();
        $this->report($progress, 'Requesting ' . count($keys) . ' field(s) from ' . $provider->describe() . '...');
        $prompts = PromptBuilder::create();
        $result = $provider->chat(
            $prompts->systemPrompt($config),
            $prompts->userPrompt($record, $target, $brief),
            $prompts->schema($keys)
        );

        if (!is_array($result)) {
            throw new RuntimeException('Provider did not return structured content.');
        }

        $negatives = AISettings::current()->getNegativeKeywordList();
        $staged = [];
        foreach ($keys as $key) {
            if (isset($result[$key]) && trim((string)$result[$key]) !== '') {
                $value = $this->stripMarkdownEmphasis($this->stripCodeFences(trim((string)$result[$key])));
                $staged[$key] = $negatives ? $this->stripNegativeKeywords($value, $negatives) : $value;
            }
        }
        if (!$staged) {
            throw new RuntimeException('Provider returned no usable content.');
        }

        $contextFields = $target->getContextFieldList();
        foreach ($staged as $key => $value) {
            $refusal = $this->refusalIn((string)$value, $contextFields);
            if ($refusal === null) {
                continue;
            }
            $record->AIOptimizeAttemptedAt = date('Y-m-d H:i:s');
            $record->AIOptimizeQueuedAt = null;
            $record->write();
            throw new RuntimeException(sprintf(
                'Discarded: %s came back describing the rules instead of the content ("%s"). Nothing staged or applied.',
                $key,
                $refusal
            ));
        }

        $this->report($progress, 'Staged ' . count($staged) . ' field(s): ' . implode(', ', array_keys($staged)));

        $record->AIOptimizeData = json_encode($staged);
        $record->AIOptimizeGeneratedAt = date('Y-m-d H:i:s');
        // Cooldown anchor; deliberately NOT cleared by reject() so a rejected
        // record waits out the cooldown before it can be regenerated.
        $record->AIOptimizeAttemptedAt = date('Y-m-d H:i:s');
        $record->AIOptimizeSourceHash = self::sourceHash($record, $target);
        $record->AIOptimizeQueuedAt = null;
        $record->write();

        if ($wasQueued) {
            $this->report($progress, 'Content was replaced from outside; applying to draft so the live copy is AI content again...');
            $this->apply($record, true, $progress);
        } elseif ($config->AIAutoApply && $target->Mode === 'auto') {
            $this->report($progress, 'Auto-apply on (target in auto mode); applying to draft...');
            $this->apply($record, true, $progress);
        }

        return true;
    }

    /**
     * Write staged suggestions onto the record's draft fields and flag them.
     * Logs an AIOptimizeChange (before/after per field) for the History tab and
     * revert; $auto marks cron/auto-apply runs apart from a manual Apply.
     *
     * @param callable(string):void|null $progress
     */
    public function apply(DataObject $record, bool $auto = false, ?callable $progress = null): bool {
        $decoded = json_decode((string)$record->AIOptimizeData, true);
        if (!is_array($decoded) || !$decoded) {
            $this->report($progress, 'Nothing staged to apply.');
            return false;
        }
        $this->report($progress, 'Applying ' . count($decoded) . ' field(s): ' . implode(', ', array_keys($decoded)));

        $previous = [];
        $applied = [];
        foreach ($decoded as $field => $value) {
            $before = ElementFieldResolver::getValue($record, $field);
            if (!ElementFieldResolver::setValue($record, $field, (string)$value)) {
                $this->report($progress, sprintf('  %s: skipped (block no longer present)', $field));
                continue;
            }
            $previous[$field] = $before;
            $applied[$field] = $value;
            $this->report($progress, sprintf('  %s: %d -> %d chars', $field, strlen((string)$before), strlen((string)$value)));
        }

        if (!$applied) {
            $this->report($progress, 'Nothing applied - the staged blocks no longer exist.');
            $record->AIOptimizeData = null;
            $record->write();
            return false;
        }

        $record->AIContentGenerated = true;
        $record->AIContentGeneratedFields = implode(',', array_keys($applied));
        $record->AIOptimizeAppliedAt = date('Y-m-d H:i:s');
        $record->AIOptimizeData = null;
        $record->write();

        AIOptimizeChange::record($record, $applied, $previous, $auto);

        // Let the host project react to applied content (e.g. push it upstream).
        // $previous holds each field's value before it was overwritten.
        $record->extend('onAfterAIOptimizeApply', $applied, $previous);
        $this->report($progress, 'Applied to draft and recorded in history.');

        // Capture the pre-AI Search Console baseline now, while the record's recent
        // performance still predates this content, so the impact panel has a genuine
        // "before". Best-effort: never fail an apply because GSC is down or unset.
        try {
            if (SearchConsoleService::create()->backfillPreAIBaseline($record)) {
                $this->report($progress, 'Captured pre-AI Search Console baseline.');
            }
        } catch (\Throwable $e) {
            $this->report($progress, 'Pre-AI baseline skipped: ' . $e->getMessage());
        }

        return true;
    }

    /**
     * Emit a progress line when a narration callback was supplied.
     *
     * @param callable(string):void|null $progress
     */
    private function report(?callable $progress, string $message): void {
        if ($progress) {
            $progress($message);
        }
    }

    /**
     * Discard staged suggestions without applying.
     */
    public function reject(DataObject $record): void {
        $record->AIOptimizeData = null;
        $record->AIOptimizeGeneratedAt = null;
        $record->AIOptimizeSourceHash = null;
        $record->write();
    }

    /**
     * Hash of the source content that fed a generation - lets the report flag
     * staged suggestions that went stale after the record was edited.
     */
    public static function sourceHash(DataObject $record, AIOptimizeTarget $target): string {
        $parts = [];
        foreach (ElementFieldResolver::optimizeItems($record, $target) as $item) {
            $parts[] = (string)$item['value'];
        }
        if ($target->QueryField) {
            $parts[] = (string)$record->getField($target->QueryField);
        }
        return md5(implode('|', $parts));
    }

    private const REFUSAL_PATTERNS = [
        '/\b(?:i|we)\s+(?:cannot|can not|can\'t|am unable|are unable|will not|won\'t|must not)\b/i',
        '/\bas an ai\b/i',
        '/\bi (?:apologi[sz]e|am sorry)\b/i',
        '/\b(?:cannot|can\'t|must not|should not|will not)\s+be\s+(?:listed|optimi[sz]ed|rewritten|generated|processed|described|created)\b/i',
        '/\b(?:according to|as per|in accordance with|per|based on|under)\s+(?:the\s+)?(?:provided|supplied|given|above|preceding|these|those|system)\s+(?:rules|instructions|guidelines|prompt)\b/i',
        '/\b(?:provided|supplied|given|above|preceding)\s+rules\b/i',
        '/\breference context\b/i',
        '/\bsystem prompt\b/i',
    ];

    private function refusalIn(string $value, array $contextFields): ?string {
        $text = html_entity_decode(preg_replace('/<[^>]+>/', ' ', $value), ENT_QUOTES | ENT_HTML5);
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if ($text === '') {
            return null;
        }

        foreach (self::REFUSAL_PATTERNS as $pattern) {
            if (preg_match($pattern, $text, $match)) {
                return $match[0];
            }
        }

        foreach ($contextFields as $field) {
            if (strlen($field) <= 4) {
                continue;
            }
            if (preg_match('/\b' . preg_quote($field, '/') . '\b\s*[=:]\s*\S+/i', $text, $match)) {
                return $match[0];
            }
        }

        return null;
    }

    private function stripCodeFences(string $content): string {
        $content = preg_replace('/^```(?:html)?\s*/i', '', $content);
        $content = preg_replace('/\s*```\s*$/', '', $content);
        return trim($content);
    }

    /**
     * Strip Markdown emphasis the model sometimes emits into HTML fields - it
     * renders as literal asterisks/underscores. Removes the markers and keeps the
     * text; we don't want bold/italic introduced into the copy at all.
     */
    private function stripMarkdownEmphasis(string $content): string {
        // Paired emphasis: keep the inner text, drop the markers.
        $content = preg_replace('/\*\*(.+?)\*\*/s', '$1', $content);
        $content = preg_replace('/__(.+?)__/s', '$1', $content);
        // Orphaned markers the model leaves unbalanced (e.g. a leading ** with no closer).
        $content = str_replace('**', '', $content);
        return $content;
    }

    /**
     * Remove negative keywords from generated output - safety net behind the prompt rule.
     *
     * @param string[] $terms
     */
    private function stripNegativeKeywords(string $content, array $terms): string {
        foreach ($terms as $term) {
            $content = preg_replace('/\b' . preg_quote($term, '/') . '\b/i', '', $content);
        }
        return trim(preg_replace('/ {2,}/', ' ', $content));
    }
}
