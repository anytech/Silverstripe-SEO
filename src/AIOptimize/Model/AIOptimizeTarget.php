<?php

namespace Anytech\SEO\AIOptimize\Model;

use Anytech\SEO\AIOptimize\Forms\FieldMinLengthField;
use Anytech\SEO\AIOptimize\Service\ElementFieldResolver;
use Anytech\SEO\AIOptimize\Service\TargetRegistry;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\CheckboxSetField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\NumericField;
use SilverStripe\Forms\TextareaField;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DataObjectSchema;

/**
 * One optimizable DataObject class and how to optimize it. Configured under
 * Settings > AI Optimize. Read by the engine via TargetRegistry.
 */
class AIOptimizeTarget extends DataObject {
    private static $table_name = 'AIOptimizeTarget';

    private static $db = [
        'TargetClass' => 'Varchar(255)',
        'OptimizeFields' => 'Text',
        'ElementFields' => 'Text',
        'ContextFields' => 'Text',
        'ContextRelations' => 'Text',
        'QueryField' => 'Varchar(255)',
        'CompetitorCount' => 'Int',
        'Instructions' => 'Text',
        'Exclusions' => 'Text',
        'FieldMinLengths' => 'Text',
        'Mode' => "Enum('manual,auto','manual')",
        'Enabled' => 'Boolean',
    ];

    private static $defaults = [
        'CompetitorCount' => 3,
        'Mode' => 'manual',
        'Enabled' => true,
    ];

    private static $summary_fields = [
        'TargetClassTitle' => 'Class',
        'OptimizeFields' => 'Fields',
        'Mode' => 'Mode',
        'Enabled.Nice' => 'Enabled',
    ];

    public function getTargetClassTitle(): string {
        return $this->TargetClass ? TargetRegistry::targetableClasses()[$this->TargetClass] ?? $this->TargetClass : '(none)';
    }

    /**
     * Selected optimize fields as an array.
     *
     * @return string[]
     */
    public function getOptimizeFieldList(): array {
        return self::decodeFieldList($this->OptimizeFields);
    }

    /**
     * Minimum visible-text length expected for one optimize field, from the
     * FieldMinLengths map. Unset (or 0) means the field has no minimum.
     */
    public function minLengthForField(string $field): int {
        $map = json_decode((string)$this->FieldMinLengths, true);
        if (is_array($map) && array_key_exists($field, $map)) {
            return max(0, (int)$map[$field]);
        }
        return 0;
    }

    /**
     * Read-only context fields on the record itself, as an array.
     *
     * @return string[]
     */
    public function getContextFieldList(): array {
        return self::decodeFieldList($this->ContextFields);
    }

    /**
     * Elemental block fields to optimize on each page of this type, as
     * blockClass => [field, ...]. Stored as a flat "FQCN::Field" checkbox
     * selection and unpacked here; empty when the class has no blocks configured
     * (or Elemental isn't installed).
     *
     * @return array<string,string[]>
     */
    public function getElementFieldMap(): array {
        $map = [];
        foreach (self::decodeFieldList($this->ElementFields) as $combo) {
            $split = strrpos($combo, '::');
            if ($split === false) {
                continue;
            }
            $class = substr($combo, 0, $split);
            $field = substr($combo, $split + 2);
            if ($class !== '' && $field !== '') {
                $map[$class][] = $field;
            }
        }
        return $map;
    }

    /**
     * CheckboxSetField stores its selection as a JSON array; splitting that on
     * commas yields broken tokens like ["Name" and "Description"]. Decode the
     * JSON, falling back to a legacy comma-separated value.
     *
     * @return string[]
     */
    private static function decodeFieldList(?string $raw): array {
        $raw = trim((string)$raw);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        $values = is_array($decoded) ? $decoded : explode(',', $raw);
        return array_values(array_filter(array_map('trim', $values)));
    }

    /**
     * Read-only context relation paths (dot notation, e.g. Brand.Name), as an array.
     *
     * @return string[]
     */
    public function getContextRelationList(): array {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', (string)$this->ContextRelations))));
    }

    // Operator token -> SearchFilter modifier suffix for DB-column rules.
    // Multi-char operators are listed first so the parser matches "<=" before "<".
    private const EXCLUSION_OPERATORS = [
        '!=' => ':not',
        '<=' => ':LessThanOrEqual',
        '>=' => ':GreaterThanOrEqual',
        '<' => ':LessThan',
        '>' => ':GreaterThan',
        '=' => '',
    ];

    // Inverse SQL comparison for relation-count rules: each rule excludes, so the
    // query KEEPS rows where the count does NOT match (the negated comparison).
    private const EXCLUSION_KEEP_OPERATORS = [
        '!=' => '=',
        '<=' => '>',
        '>=' => '<',
        '<' => '>=',
        '>' => '<=',
        '=' => '<>',
    ];

    /**
     * Parsed exclusion rules. A record matching any rule is skipped. Each rule is
     * either a DB-column filter or a has_many/many_many row-count comparison:
     *   ['kind' => 'field',    'key' => 'Active', 'value' => 0]
     *   ['kind' => 'relation', 'sql' => '(SELECT COUNT(*) ...) <> 0']
     * Lines that don't parse, or whose name is neither a real column nor a
     * resolvable relation, are dropped so a typo can't crash the cron.
     *
     * @return array<int,array<string,mixed>>
     */
    public function getExclusionRules(): array {
        $raw = trim((string)$this->Exclusions);
        if ($raw === '' || !$this->TargetClass || !class_exists($this->TargetClass)) {
            return [];
        }

        $operators = implode('|', array_map('preg_quote', array_keys(self::EXCLUSION_OPERATORS)));
        $pattern = '/^([A-Za-z0-9_]+)\s*(' . $operators . ')\s*(.+)$/';
        $schema = DataObject::getSchema();

        $rules = [];
        foreach (preg_split('/[\r\n]+/', $raw) as $line) {
            if (!preg_match($pattern, trim($line), $m)) {
                continue;
            }
            [, $name, $operator, $value] = $m;
            $value = trim($value);

            // Real DB column: exclude via the ORM SearchFilter modifier.
            if ($name === 'ID' || $schema->fieldSpec($this->TargetClass, $name, DataObjectSchema::DB_ONLY)) {
                $rules[] = [
                    'kind' => 'field',
                    'key' => $name . self::EXCLUSION_OPERATORS[$operator],
                    'value' => is_numeric($value) ? $value + 0 : $value,
                ];
                continue;
            }

            // has_many / many_many relation: compare its row count. Counts are
            // numeric, so a non-numeric value can never apply - drop it.
            if (is_numeric($value)) {
                $subquery = $this->relationCountSubquery($name);
                if ($subquery !== null) {
                    $rules[] = [
                        'kind' => 'relation',
                        'sql' => $subquery . ' ' . self::EXCLUSION_KEEP_OPERATORS[$operator] . ' ' . ($value + 0),
                    ];
                }
            }
        }
        return $rules;
    }

    /**
     * Correlated COUNT subquery for a has_many / many_many relation on the target
     * class, e.g. (SELECT COUNT(*) FROM "Product" WHERE "Product"."BrandID" =
     * "Brand"."ID"). Returns null when the relation can't be resolved to a single
     * key (e.g. a polymorphic has_many) so the rule is dropped, not guessed at.
     * All identifiers come from the schema - nothing from the rule reaches SQL.
     */
    private function relationCountSubquery(string $relation): ?string {
        $schema = DataObject::getSchema();
        $class = $this->TargetClass;
        $base = '"' . $schema->baseDataTable($class) . '"';

        $remoteClass = $schema->hasManyComponent($class, $relation);
        if ($remoteClass) {
            $polymorphic = false;
            $joinField = $schema->getRemoteJoinField($class, $relation, 'has_many', $polymorphic);
            if ($polymorphic) {
                return null;
            }
            $table = '"' . $schema->tableName($remoteClass) . '"';
            return "(SELECT COUNT(*) FROM {$table} WHERE {$table}.\"{$joinField}\" = {$base}.\"ID\")";
        }

        $mm = $schema->manyManyComponent($class, $relation);
        if ($mm) {
            $join = '"' . (class_exists($mm['join']) ? $schema->tableName($mm['join']) : $mm['join']) . '"';
            return "(SELECT COUNT(*) FROM {$join} WHERE {$join}.\"{$mm['parentField']}\" = {$base}.\"ID\")";
        }

        return null;
    }

    /**
     * Remove every record matching an exclusion rule from a candidate list. Each
     * rule narrows the list independently, so they combine as OR - skip if any
     * match. Column rules use exclude(); relation rules add the negated count.
     */
    public function applyExclusions(DataList $list): DataList {
        foreach ($this->getExclusionRules() as $rule) {
            $list = $rule['kind'] === 'field'
                ? $list->exclude([$rule['key'] => $rule['value']])
                : $list->where($rule['sql']);
        }
        return $list;
    }

    /**
     * True when a single record matches any exclusion rule. Runs the same ORM
     * filters as the batch over just this record, so manual Generate and the
     * cron always agree on what's excluded.
     */
    public function isRecordExcluded(DataObject $record): bool {
        if (!$this->getExclusionRules()) {
            return false;
        }
        $class = $record->ClassName;
        $list = $this->applyExclusions($class::get()->filter('ID', (int)$record->ID));
        return !$list->exists();
    }

    /**
     * Block-field options for the element picker: "FQCN::Field" => "Block name - Field",
     * across every block class the page allows. Empty when the class has no Elemental
     * area (or Elemental isn't installed), which hides the picker.
     *
     * @return array<string,string>
     */
    private function elementFieldOptions(string $pageClass): array {
        $options = [];
        foreach (ElementFieldResolver::blockClassesFor($pageClass) as $blockClass) {
            $blockName = singleton($blockClass)->i18n_singular_name() ?: $blockClass;
            foreach (TargetRegistry::textFields($blockClass) as $field) {
                $options["{$blockClass}::{$field}"] = "{$blockName} - {$field}";
            }
        }
        return $options;
    }

    public function getCMSFields(): FieldList {
        $fields = FieldList::create();

        $fields->push(
            DropdownField::create('TargetClass', 'DataObject class', TargetRegistry::targetableClasses())
                ->setEmptyString('Select a class...')
                ->setDescription('Only classes with the AI Optimize extension applied appear here.')
        );

        // Field pickers depend on the chosen class, which must be saved first.
        if ($this->TargetClass) {
            $textFields = TargetRegistry::textFields($this->TargetClass);
            $fields->push(
                CheckboxSetField::create('OptimizeFields', 'Fields to optimize', $textFields)
                    ->setDescription('The content fields the AI is allowed to rewrite.')
            );
            $selectedFields = $this->getOptimizeFieldList();
            if ($selectedFields) {
                $storedLengths = json_decode((string)$this->FieldMinLengths, true);
                $storedLengths = is_array($storedLengths) ? $storedLengths : [];
                $fields->push(
                    LiteralField::create(
                        'FieldMinLengthsIntro',
                        '<p class="message notice">Minimum visible-text length per selected field. '
                            . 'Leave blank or enter 0 for a field that needs no minimum.</p>'
                    )
                );
                foreach ($selectedFields as $optField) {
                    $lengthField = FieldMinLengthField::create('FieldMinLength' . $optField, $optField . ' - minimum length', $optField);
                    if (array_key_exists($optField, $storedLengths)) {
                        $lengthField->setValue($storedLengths[$optField]);
                    }
                    $fields->push($lengthField);
                }
            }
            $fields->push(
                CheckboxSetField::create('ContextFields', 'Context fields', TargetRegistry::contextFields($this->TargetClass))
                    ->setDescription('Read-only fields sent to the AI for context. Their values inform the rewrite but are never changed.')
            );
            $fields->push(
                TextareaField::create('ContextRelations', 'Context relations')
                    ->setRows(3)
                    ->setDescription('Optional related values for context, one dot-notation path per line (e.g. Brand.Name, Category.Title).')
            );
            $fields->push(
                DropdownField::create('QueryField', 'Target query field', $textFields)
                    ->setEmptyString('(no competitor analysis)')
                    ->setDescription('Field holding this record\'s target search term. When set, the top organic results for that term are analysed and fed into the prompt.')
            );
            $fields->push(
                NumericField::create('CompetitorCount', 'Competitors to analyse')
                    ->setDescription('Top organic results to summarise. Leave 0 to use the global default set in AI Optimize settings.')
            );

            $elementOptions = $this->elementFieldOptions($this->TargetClass);
            if ($elementOptions) {
                $fields->push(
                    LiteralField::create(
                        'ElementFieldsIntro',
                        '<p class="message notice">Optimise the content of Elemental blocks on this page type. '
                            . 'Selected block fields are rewritten together with the page fields above, in page order, '
                            . 'driven by the page\'s own search signal - so the whole page is optimised as one.</p>'
                    )
                );
                $fields->push(
                    CheckboxSetField::create('ElementFields', 'Elemental block fields', $elementOptions)
                        ->setDescription('Block fields the AI may rewrite on each page of this type. '
                            . 'Applies to every block of the chosen type on the page.')
                );
            }
        } else {
            $fields->push(
                LiteralField::create(
                    'PickClassFirst',
                    '<p class="message notice">Choose a class and save to pick its fields.</p>'
                )
            );
        }

        $fields->push(
            TextareaField::create('Instructions', 'Instructions')
                ->setRows(5)
                ->setDescription('What good content looks like for this class. Combined with the global context and competitor brief.')
        );
        $fields->push(
            TextareaField::create('Exclusions', 'Exclude records')
                ->setRows(4)
                ->setDescription('Records matching any rule are skipped - both the automated run and the manual Generate button. '
                    . 'One rule per line: a field name, an operator, and a value, e.g. <code>Active = 0</code> or <code>StockLevel &lt;= 0</code>. '
                    . 'You can also count a relation, e.g. <code>Product = 0</code> to skip records with none. '
                    . 'Operators: = != &lt; &lt;= &gt; &gt;=. Unknown names are ignored.')
        );
        $fields->push(
            DropdownField::create('Mode', 'Mode', [
                'manual' => 'Manual - stage suggestions for review',
                'auto' => 'Auto - apply automatically (requires global auto-apply on)',
            ])
        );
        $fields->push(CheckboxField::create('Enabled', 'Enabled'));

        return $fields;
    }
}
