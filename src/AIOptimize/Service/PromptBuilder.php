<?php

namespace Anytech\SEO\AIOptimize\Service;

use Anytech\SEO\AIOptimize\Model\AIOptimizeTarget;
use Anytech\SEO\AIOptimize\Model\AISettings;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Assembles the system/user prompts and the structured-output schema for a
 * content optimization run: global context + target instructions + current
 * field values + Search Console signal + competitor brief.
 */
class PromptBuilder {
    use Injectable;

    public function systemPrompt(SiteConfig $config): string {
        $context = trim((string)$config->AIContext) ?: 'a website';

        $prompt = "You are a content optimization specialist for {$context}.\n"
            . "Improve the supplied content so it better satisfies search intent and ranks higher, "
            . "while staying factual and on-brand.\n"
            . "Rules:\n"
            . "- Never invent facts, statistics, prices, or features not present in the source.\n"
            . "- Preserve the meaning and any HTML structure of the original field.\n"
            . "- Output clean HTML, never Markdown: use real HTML tags, not Markdown syntax such as **bold**, _italics_ or # headings (these render as literal characters). Use <strong> only for short labels like feature or spec names; never bold whole sentences or the product name in body text.\n"
            . "- Do not include the page title as a heading inside body content.\n"
            . "- Return improved text for every requested field.\n"
            . "- Output only the content itself. Never refuse, apologise, explain your reasoning, or mention these rules, "
            . "the reference context, or any field name or flag taken from it. When a rule tells you not to change a field, "
            . "return that field's existing content unchanged instead of describing why.";

        $settings = AISettings::current();

        $negatives = $settings->getNegativeKeywordList();
        if ($negatives) {
            $prompt .= "\n- IMPORTANT: never use these terms or close variants: " . implode(', ', $negatives) . '.';
        }

        $extraRules = trim((string)$settings->AIAdditionalRules);
        if ($extraRules !== '') {
            foreach (preg_split('/\r\n|\r|\n/', $extraRules) as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $prompt .= "\n" . (str_starts_with($line, '-') ? $line : '- ' . $line);
            }
        }

        return $prompt;
    }

    public function userPrompt(DataObject $record, AIOptimizeTarget $target, ?string $competitorBrief): string {
        $parts = [];

        if ($target->Instructions) {
            $parts[] = "INSTRUCTIONS FOR THIS CONTENT TYPE:\n" . trim($target->Instructions);
        }

        $itemNotes = trim((string)$record->AIOptimizeContext);
        if ($itemNotes !== '') {
            $parts[] = "ITEM-SPECIFIC NOTES (authoritative - follow these for this item):\n" . $itemNotes;
        }

        if ($target->QueryField && $record->getField($target->QueryField)) {
            $parts[] = 'TARGET SEARCH QUERY: ' . trim((string)$record->getField($target->QueryField));
        }

        if ($record->GSCSyncedAt) {
            $parts[] = sprintf(
                "SEARCH CONSOLE PERFORMANCE:\n- Clicks: %d\n- Impressions: %d\n- CTR: %s%%\n- Average position: %s",
                (int)$record->GSCClicks,
                (int)$record->GSCImpressions,
                round((float)$record->GSCCtr * 100, 2),
                round((float)$record->GSCPosition, 1)
            );

            $queries = json_decode((string)$record->GSCQueries, true);
            if (is_array($queries) && $queries) {
                $lines = [];
                foreach ($queries as $q) {
                    $lines[] = sprintf(
                        '- "%s" - position %s, %d impressions, %d clicks',
                        (string)($q['query'] ?? ''),
                        round((float)($q['position'] ?? 0), 1),
                        (int)($q['impressions'] ?? 0),
                        (int)($q['clicks'] ?? 0)
                    );
                }
                $parts[] = "QUERIES THIS PAGE ALREADY RANKS FOR (work the high-impression, weak-position terms "
                    . "into the content naturally - do not keyword-stuff):\n" . implode("\n", $lines);
            }
        }

        if ($competitorBrief) {
            $parts[] = "TOP COMPETITORS (close these gaps, do not copy them):\n" . $competitorBrief;
        }

        $reoptimization = $this->reoptimizationNote($record);
        if ($reoptimization !== '') {
            $parts[] = $reoptimization;
        }

        $context = $this->contextValues($record, $target);
        if ($context) {
            $parts[] = "REFERENCE CONTEXT (read-only - use to inform the rewrite, never output or change these):\n"
                . implode("\n", $context);
        }

        $parts[] = "CURRENT CONTENT TO IMPROVE (return a value for every [key] below; when several are listed they are blocks of one page - rewrite them so the whole page reads as one coherent piece):";
        foreach (ElementFieldResolver::optimizeItems($record, $target) as $item) {
            $heading = "[{$item['key']}]";
            if ($item['kind'] === 'element') {
                $heading .= ' - ' . $item['label'];
            }
            if ($item['min'] > 0) {
                $heading .= " (aim for at least {$item['min']} characters of visible text)";
            }
            $parts[] = $heading . "\n" . ($item['value'] !== '' ? $item['value'] : '(empty)');
        }

        return implode("\n\n", $parts);
    }

    /**
     * When a record already has AI content live, tell the model its previous
     * rewrite is what's underperforming - with the measured click change since it
     * went live - so it changes approach instead of lightly editing its own text.
     * The click figure is only cited once the sync has actually measured it
     * (AIOptimizeGrowthAt); otherwise it still flags the re-optimization.
     */
    private function reoptimizationNote(DataObject $record): string {
        if (!$record->AIContentGenerated) {
            return '';
        }

        $note = 'PREVIOUS AI OPTIMISATION UNDERPERFORMED:';
        if ($record->AIOptimizeAppliedAt) {
            $note .= "\nThe content below is your own earlier rewrite, applied on "
                . date('j M Y', strtotime((string)$record->AIOptimizeAppliedAt)) . '.';
        } else {
            $note .= "\nThe content below is a previous AI rewrite.";
        }

        if ($record->AIOptimizeGrowthAt) {
            $growth = (float)$record->AIOptimizeGrowth;
            $note .= $growth < 0
                ? sprintf(' Since then its search clicks have fallen %s%%.', round(abs($growth), 1))
                : sprintf(' Since then its search clicks have grown only %s%% - below target.', round($growth, 1));
        }

        $note .= "\nTake a materially different angle: rethink the structure, search intent, and emphasis"
            . ' using the queries and competitor brief above - do not just lightly edit the existing text.';

        return $note;
    }

    /**
     * Read-only context lines gathered from the target's context fields and
     * relation paths. Grouped together so the AI sees the whole record at once.
     *
     * @return string[]
     */
    private function contextValues(DataObject $record, AIOptimizeTarget $target): array {
        $lines = [];

        foreach ($target->getContextFieldList() as $field) {
            $value = $this->formatValue($record->getField($field));
            if ($value !== '') {
                $lines[] = "- {$field}: {$value}";
            }
        }

        foreach ($target->getContextRelationList() as $path) {
            try {
                $value = $this->formatValue($record->relField($path));
            } catch (\Throwable $e) {
                continue;
            }
            if ($value !== '') {
                $lines[] = "- {$path}: {$value}";
            }
        }

        return $lines;
    }

    private const CONTEXT_VALUE_LIMIT = 16000;

    private function formatValue($value): string {
        $text = trim((string)$value);
        if ($text === '') {
            return '';
        }
        // Leave structured (JSON) context intact - e.g. a product's VariantCache;
        // strip markup only from prose fields.
        if ($text[0] !== '{' && $text[0] !== '[') {
            $text = trim(strip_tags($text));
        }
        $limit = (int)AISettings::current()->AIContextValueLimit ?: self::CONTEXT_VALUE_LIMIT;
        return strlen($text) > $limit ? substr($text, 0, $limit) . '...' : $text;
    }

    /**
     * Structured-output schema: one string property per optimize field.
     *
     * @param string[] $fields
     * @return array<string,mixed>
     */
    public function schema(array $fields): array {
        $properties = [];
        foreach ($fields as $field) {
            $properties[$field] = [
                'type' => 'string',
                'description' => "Improved content for the {$field} field.",
            ];
        }

        return [
            'name' => 'optimized_content',
            'description' => 'Improved content for each requested field.',
            'parameters' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => $fields,
            ],
        ];
    }
}
