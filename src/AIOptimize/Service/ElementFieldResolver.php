<?php

namespace Anytech\SEO\AIOptimize\Service;

use Anytech\SEO\AIOptimize\Model\AIOptimizeTarget;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DataObjectSchema;

/**
 * Lets a page target optimize the content of its Elemental blocks alongside its
 * own fields. A block field is addressed with a composite key - el_{elementID}_{Field}
 * - so the rest of the engine (staging, apply, revert, history) keeps treating
 * the optimize set as a flat field => value map, unaware some entries live on
 * related block records rather than the page itself.
 *
 * The whole integration is optional: every entry point short-circuits when
 * dnadesign/silverstripe-elemental isn't installed, so the plugin runs unchanged
 * on non-Elemental sites.
 */
class ElementFieldResolver {
    private const BASE_ELEMENT = 'DNADesign\\Elemental\\Models\\BaseElement';
    private const ELEMENTAL_EXTENSION = 'DNADesign\\Elemental\\Extensions\\ElementalPageExtension';
    private const KEY_PREFIX = 'el';
    private const KEY_PATTERN = '/^el_(\d+)_(.+)$/';

    public static function supported(): bool {
        return class_exists(self::BASE_ELEMENT);
    }

    /** True when a page class carries an Elemental area whose blocks can be optimized. */
    public static function classSupportsElements(string $class): bool {
        return self::supported()
            && class_exists($class)
            && DataObject::has_extension($class, self::ELEMENTAL_EXTENSION);
    }

    public static function isElementKey(string $key): bool {
        return (bool)preg_match(self::KEY_PATTERN, $key);
    }

    public static function makeKey(int $elementID, string $field): string {
        return self::KEY_PREFIX . '_' . $elementID . '_' . $field;
    }

    /**
     * @return array{0:int,1:string}|null [elementID, field], or null for a plain page field.
     */
    public static function parseKey(string $key): ?array {
        if (preg_match(self::KEY_PATTERN, $key, $m)) {
            return [(int)$m[1], $m[2]];
        }
        return null;
    }

    /**
     * Block classes offered for a page class' element-field config: the page's
     * allowed_elements, or every concrete block when none are restricted.
     *
     * @return string[]
     */
    public static function blockClassesFor(string $pageClass): array {
        if (!self::classSupportsElements($pageClass)) {
            return [];
        }

        $allowed = Config::inst()->get($pageClass, 'allowed_elements');
        if (is_array($allowed) && $allowed) {
            $classes = array_values(array_filter(
                $allowed,
                fn($class) => is_string($class) && is_subclass_of($class, self::BASE_ELEMENT)
            ));
        } else {
            $classes = [];
            foreach (ClassInfo::subclassesFor(self::BASE_ELEMENT) as $class) {
                if (strcasecmp($class, self::BASE_ELEMENT) === 0 || is_a($class, TestOnly::class, true)) {
                    continue;
                }
                $classes[] = $class;
            }
        }

        sort($classes);
        return $classes;
    }

    /**
     * The ordered optimize set for a record: the target's own page fields first,
     * then one entry per configured block field on the page, in page order. Each
     * item is ['key','label','value','isHtml','min','kind'].
     *
     * @return array<int,array<string,mixed>>
     */
    public static function optimizeItems(DataObject $record, AIOptimizeTarget $target): array {
        $items = [];

        foreach ($target->getOptimizeFieldList() as $field) {
            $items[] = [
                'key' => $field,
                'label' => $field,
                'value' => self::sourceValue($record, $field),
                'isHtml' => self::specIsHtml(DataObject::getSchema()->fieldSpec($record, $field, DataObjectSchema::DB_ONLY)),
                'min' => $target->minLengthForField($field),
                'kind' => 'page',
            ];
        }

        $map = $target->getElementFieldMap();
        if (!$map) {
            return $items;
        }

        $position = 0;
        foreach (self::elementsFor($record) as $element) {
            $position++;
            foreach (self::mapFieldsForElement($map, $element) as $field) {
                if (!self::elementHasField($element, $field)) {
                    continue;
                }
                $items[] = [
                    'key' => self::makeKey((int)$element->ID, $field),
                    'label' => self::elementLabel($element, $field, $position),
                    'value' => self::sourceValue($element, $field),
                    'isHtml' => self::specIsHtml(DataObject::getSchema()->fieldSpec($element, $field, DataObjectSchema::DB_ONLY)),
                    'min' => 0,
                    'kind' => 'element',
                ];
            }
        }

        return $items;
    }

    private static function sourceValue(DataObject $record, string $field): string {
        $value = (string)$record->getField($field);
        $record->invokeWithExtensions('updateAIOptimizeSourceValue', $value, $field);

        return $value;
    }

    /** Current value for a key - the page's field, or the block's field for an element key. */
    public static function getValue(DataObject $record, string $key): string {
        $parsed = self::parseKey($key);
        if ($parsed === null) {
            return (string)$record->getField($key);
        }
        $element = self::elementById($record, $parsed[0]);
        return $element ? (string)$element->getField($parsed[1]) : '';
    }

    /**
     * Apply a value for a key. Page fields are set on the record in memory (the
     * caller writes the page); block fields are written straight to their block,
     * since it's a separate record. Returns false when the block or field no
     * longer exists, so a stale staged suggestion is skipped, not fatal.
     */
    public static function setValue(DataObject $record, string $key, string $value): bool {
        $parsed = self::parseKey($key);
        if ($parsed === null) {
            $record->setField($key, $value);
            return true;
        }

        $element = self::elementById($record, $parsed[0]);
        if (!$element || !self::elementHasField($element, $parsed[1])) {
            return false;
        }
        $element->setField($parsed[1], $value);
        $element->write();
        return true;
    }

    /** DB field spec for a key (used to decide rich vs plain editor). */
    public static function fieldSpec(DataObject $record, string $key): string {
        $parsed = self::parseKey($key);
        if ($parsed === null) {
            return (string)DataObject::getSchema()->fieldSpec($record, $key, DataObjectSchema::DB_ONLY);
        }
        $element = self::elementById($record, $parsed[0]);
        return $element
            ? (string)DataObject::getSchema()->fieldSpec($element, $parsed[1], DataObjectSchema::DB_ONLY)
            : '';
    }

    /** Human label for a key, for prompts, the staged editor, and history. */
    public static function label(DataObject $record, string $key): string {
        $parsed = self::parseKey($key);
        if ($parsed === null) {
            return $key;
        }
        $element = self::elementById($record, $parsed[0]);
        return $element ? self::elementLabel($element, $parsed[1]) : $key;
    }

    /**
     * Fields to optimize on one block, merged across every map entry the block is
     * an instance of - so a rule set on a base block class also covers subclasses.
     *
     * @param array<string,string[]> $map blockClass => [field, ...]
     * @return string[]
     */
    private static function mapFieldsForElement(array $map, DataObject $element): array {
        $fields = [];
        foreach ($map as $class => $classFields) {
            if ($element instanceof $class) {
                $fields = array_merge($fields, $classFields);
            }
        }
        return array_values(array_unique($fields));
    }

    private static function elementsFor(DataObject $record): iterable {
        if (!self::recordHasElements($record)) {
            return [];
        }
        return $record->ElementalArea()->Elements()->sort('Sort');
    }

    private static function elementById(DataObject $record, int $id): ?DataObject {
        if (!self::recordHasElements($record)) {
            return null;
        }
        return $record->ElementalArea()->Elements()->byID($id);
    }

    private static function recordHasElements(DataObject $record): bool {
        if (!self::supported() || !$record->hasMethod('ElementalArea')) {
            return false;
        }
        $area = $record->ElementalArea();
        return $area && $area->exists();
    }

    private static function elementHasField(DataObject $element, string $field): bool {
        return (bool)DataObject::getSchema()->fieldSpec($element, $field, DataObjectSchema::DB_ONLY);
    }

    private static function elementLabel(DataObject $element, string $field, int $position = 0): string {
        $name = $element->i18n_singular_name() ?: ClassInfo::shortName($element);
        $title = trim((string)$element->getField('Title'));
        $prefix = $position > 0 ? "Block {$position} - " : 'Block - ';
        $named = $title !== '' ? "{$name} \"{$title}\"" : $name;
        return "{$prefix}{$named} - {$field}";
    }

    private static function specIsHtml(?string $spec): bool {
        return str_starts_with((string)$spec, 'HTML');
    }
}
