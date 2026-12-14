<?php

namespace Anytech\SEO\AIOptimize\Model;

use SilverStripe\ORM\DataObject;

/** Site-wide Search Console totals for one day, from the sync's ['date'] pull. */
class SiteSearchSnapshot extends DataObject {
    private static $table_name = 'SiteSearchSnapshot';

    private static $db = [
        'Date' => 'Date',
        'Clicks' => 'Int',
        'Impressions' => 'Int',
        'Ctr' => 'Decimal(6,4)',
        'Position' => 'Decimal(6,2)',
    ];

    private static $indexes = [
        'Date' => ['type' => 'unique', 'columns' => ['Date']],
    ];

    private static $default_sort = 'Date ASC';

    private static $summary_fields = [
        'Date.Nice' => 'Date',
        'Clicks' => 'Clicks',
        'Impressions' => 'Impressions',
        'Position' => 'Position',
    ];
}
