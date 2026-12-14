<?php

namespace Anytech\SEO\AIOptimize\Model;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;

/**
 * An audit row written each time AI suggestions are applied onto a record, with
 * the before/after value of every field changed and who applied them. Powers the
 * per-record AI History tab and one-click revert. Independent of Search Console,
 * so it exists the moment content is applied. Queried by RecordClass + RecordID.
 */
class AIOptimizeChange extends DataObject {
    private static $table_name = 'AIOptimizeChange';

    private static $db = [
        'AppliedAt' => 'Datetime',
        'Fields' => 'Varchar(255)',
        'Changes' => 'Text',
        'AutoApplied' => 'Boolean',
        'Reverted' => 'Boolean',
        'RevertedAt' => 'Datetime',
        'RecordClass' => 'Varchar(255)',
        'RecordID' => 'Int',
    ];

    private static $has_one = [
        'Member' => Member::class,
    ];

    private static $indexes = [
        'RecordLookup' => ['RecordClass', 'RecordID', 'AppliedAt'],
    ];

    private static $default_sort = 'AppliedAt DESC';

    private static $summary_fields = [
        'AppliedAt.Nice' => 'Applied',
        'Fields' => 'Fields',
        'Member.Name' => 'By',
    ];

    /**
     * Record an apply: store the before/after of each changed field against the
     * record, stamped with the current member (none for cron/auto applies).
     *
     * @param array<string,mixed> $after  field => applied value
     * @param array<string,mixed> $before field => value before applying
     */
    public static function record(DataObject $record, array $after, array $before, bool $auto): void {
        $changes = [];
        foreach ($after as $field => $value) {
            $changes[$field] = [
                'before' => (string)($before[$field] ?? ''),
                'after' => (string)$value,
            ];
        }

        $change = self::create();
        $change->AppliedAt = date('Y-m-d H:i:s');
        $change->Fields = implode(', ', array_keys($after));
        $change->Changes = json_encode($changes);
        $change->AutoApplied = $auto;
        $change->RecordClass = $record->ClassName;
        $change->RecordID = (int)$record->ID;

        $member = Security::getCurrentUser();
        if ($member) {
            $change->MemberID = $member->ID;
        }

        $change->write();
    }

    /**
     * Decoded { field: { before, after } } map.
     *
     * @return array<string,array{before:string,after:string}>
     */
    public function getChangeMap(): array {
        $decoded = json_decode((string)$this->Changes, true);
        return is_array($decoded) ? $decoded : [];
    }
}
