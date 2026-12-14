<?php

namespace Anytech\SEO\AIOptimize\Service;

use Anytech\SEO\AIOptimize\Extensions\AIOptimizeExtension;
use Anytech\SEO\AIOptimize\Model\AIOptimizeTarget;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DataObjectSchema;

/**
 * Resolves which classes are optimizable, their text fields, and the configured
 * target rows. Single source of truth shared by the CMS config UI and the engine.
 */
class TargetRegistry {
    // db field types whose content is worth optimizing / usable as a query source
    private const TEXT_FIELD_TYPES = ['Varchar', 'Text', 'HTMLText', 'HTMLVarchar'];

    /**
     * Concrete classes carrying AIOptimizeExtension, as className => human title.
     *
     * @return array<string,string>
     */
    public static function targetableClasses(): array {
        $classes = [];
        foreach (ClassInfo::subclassesFor(DataObject::class) as $class) {
            if (is_a($class, TestOnly::class, true)) {
                continue;
            }
            if (DataObject::has_extension($class, AIOptimizeExtension::class)) {
                $classes[$class] = self::classTitle($class);
            }
        }
        asort($classes);
        return $classes;
    }

    /**
     * Optimizable text fields on a class, as fieldName => fieldName.
     *
     * @return array<string,string>
     */
    public static function textFields(string $class): array {
        if (!class_exists($class)) {
            return [];
        }

        $fields = [];
        $specs = DataObject::getSchema()->fieldSpecs($class, DataObjectSchema::DB_ONLY);
        foreach ($specs as $name => $spec) {
            if ($name === 'ID'
                || str_starts_with($name, 'AIOptimize')
                || str_starts_with($name, 'AIContent')
                || str_starts_with($name, 'GSC')
            ) {
                continue;
            }
            $type = strtok($spec, '(');
            if (in_array($type, self::TEXT_FIELD_TYPES, true)) {
                $fields[$name] = $name;
            }
        }
        return $fields;
    }

    /**
     * Every DB field on a class usable as read-only prompt context, as
     * fieldName => "fieldName (Type)". Excludes the engine's own bookkeeping
     * and the cached Search Console metrics.
     *
     * @return array<string,string>
     */
    public static function contextFields(string $class): array {
        if (!class_exists($class)) {
            return [];
        }

        $fields = [];
        $specs = DataObject::getSchema()->fieldSpecs($class, DataObjectSchema::DB_ONLY);
        foreach ($specs as $name => $spec) {
            if ($name === 'ID'
                || str_starts_with($name, 'AIOptimize')
                || str_starts_with($name, 'AIContent')
                || str_starts_with($name, 'GSC')
            ) {
                continue;
            }
            $type = strtok($spec, '(');
            $fields[$name] = "{$name} ({$type})";
        }
        return $fields;
    }

    /**
     * All enabled target rows.
     */
    public static function configuredTargets(): iterable {
        return AIOptimizeTarget::get()->filter('Enabled', true);
    }

    /**
     * The target row governing a record - matched on its class or nearest ancestor.
     */
    public static function targetFor(DataObject $record): ?AIOptimizeTarget {
        $ancestry = ClassInfo::ancestry($record);
        foreach (self::configuredTargets() as $target) {
            if ($target->TargetClass && isset($ancestry[strtolower($target->TargetClass)])) {
                return $target;
            }
        }
        return null;
    }

    private static function classTitle(string $class): string {
        $singular = singleton($class)->i18n_singular_name();
        return $singular ? "{$singular} ({$class})" : $class;
    }
}
