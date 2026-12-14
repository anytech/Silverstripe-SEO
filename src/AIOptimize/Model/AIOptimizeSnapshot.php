<?php

namespace Anytech\SEO\AIOptimize\Model;

use SilverStripe\ORM\DataObject;

/**
 * A point-in-time copy of a record's Search Console metrics, written once per
 * record per data-window date by the sync. Powers the per-record AI History tab,
 * so click/position trends can be read against when AI content went live
 * (AIApplied). Not versioned - plain rows, queried by RecordClass + RecordID.
 */
class AIOptimizeSnapshot extends DataObject {
    private static $table_name = 'AIOptimizeSnapshot';

    private static $db = [
        'Date' => 'Date',
        'GSCClicks' => 'Int',
        'GSCImpressions' => 'Int',
        'GSCCtr' => 'Decimal(6,4)',
        'GSCPosition' => 'Decimal(6,2)',
        'AIApplied' => 'Boolean',
        'RecordClass' => 'Varchar(255)',
        'RecordID' => 'Int',
    ];

    private static $indexes = [
        'RecordLookup' => ['RecordClass', 'RecordID', 'Date'],
    ];

    private static $default_sort = 'Date DESC';

    private static $summary_fields = [
        'Date.Nice' => 'Date',
        'GSCPosition' => 'Position',
        'GSCImpressions' => 'Impressions',
        'GSCClicks' => 'Clicks',
    ];
}
