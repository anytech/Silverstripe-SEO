<?php

namespace Anytech\SEO\AIOptimize\Forms;

use SilverStripe\Forms\NumericField;
use SilverStripe\ORM\DataObjectInterface;

/**
 * One per-field minimum-length input. On save it writes its value into one key
 * of the target's FieldMinLengths JSON map (the display value is seeded in
 * AIOptimizeTarget::getCMSFields, since the field name has no matching column on
 * the record for the form to load from). A blank input clears the key (no
 * minimum); an explicit 0 is a real value, which is why the key's presence in
 * the map - not truthiness - is what matters.
 */
class FieldMinLengthField extends NumericField {

    private string $targetField;

    public function __construct(string $name, ?string $title, string $targetField) {
        $this->targetField = $targetField;
        parent::__construct($name, $title);
        $this->setScale(0);
    }

    public function saveInto(DataObjectInterface $record): void {
        $map = json_decode((string)$record->FieldMinLengths, true);
        if (!is_array($map)) {
            $map = [];
        }

        if (trim((string)$this->value) === '') {
            unset($map[$this->targetField]);
        } else {
            $map[$this->targetField] = max(0, (int)$this->value);
        }

        $record->FieldMinLengths = $map ? json_encode($map) : null;
    }
}
