<?php

namespace Anytech\SEO\Model;

use SilverStripe\ORM\DataObject;

class LlmsLink extends DataObject
{
    private static $table_name = 'LlmsLink';

    private static $singular_name = 'llms.txt optional link';

    private static $plural_name = 'llms.txt optional links';

    private static $db = [
        'Label' => 'Varchar(255)',
        'URL' => 'Varchar(255)',
        'SortOrder' => 'Int',
    ];

    private static $summary_fields = [
        'Label' => 'Label',
        'URL' => 'Path',
    ];

    private static $default_sort = 'SortOrder ASC';

    public function getCMSFields()
    {
        $fields = parent::getCMSFields();
        $fields->removeByName('SortOrder');
        $fields->dataFieldByName('URL')
            ->setDescription('Path relative to the site root; the host is added automatically.');
        return $fields;
    }
}
