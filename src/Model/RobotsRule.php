<?php

namespace Anytech\SEO\Model;

use SilverStripe\ORM\DataObject;

class RobotsRule extends DataObject
{
    private static $table_name = 'RobotsRule';

    private static $singular_name = 'Robots.txt line';

    private static $plural_name = 'Robots.txt lines';

    private static $db = [
        'Directive' => "Enum('User-agent,Allow,Disallow,Crawl-delay,Content-Signal,Sitemap,Blank','Disallow')",
        'Value' => 'Varchar(512)',
        'SortOrder' => 'Int',
    ];

    private static $summary_fields = [
        'Directive' => 'Directive',
        'Value' => 'Value',
    ];

    private static $default_sort = 'SortOrder ASC';

    public function getCMSFields()
    {
        $fields = parent::getCMSFields();
        $fields->removeByName('SortOrder');
        $fields->dataFieldByName('Value')
            ->setDescription('Sitemap: enter a path relative to the site root and the host is added automatically. Blank: leaves an empty separator line and ignores this value.');
        return $fields;
    }
}
