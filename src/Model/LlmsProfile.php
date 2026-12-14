<?php

namespace Anytech\SEO\Model;

use SilverStripe\Forms\TextareaField;
use SilverStripe\ORM\DataObject;

class LlmsProfile extends DataObject
{
    private static $table_name = 'LlmsProfile';

    private static $singular_name = 'llms.txt profile';

    private static $plural_name = 'llms.txt profile';

    private static $db = [
        'SiteName' => 'Varchar(255)',
        'Description' => 'Text',
    ];

    private static $summary_fields = [
        'SiteName' => 'Site name',
        'Description' => 'Description',
    ];

    public static function current(): LlmsProfile
    {
        $profile = LlmsProfile::get()->first();
        if (!$profile) {
            $profile = LlmsProfile::create();
            $profile->write();
        }
        return $profile;
    }

    public function requireDefaultRecords()
    {
        parent::requireDefaultRecords();
        LlmsProfile::current();
    }

    public function getCMSFields()
    {
        $fields = parent::getCMSFields();
        $fields->dataFieldByName('SiteName')
            ->setDescription('Heading at the top of llms.txt.');
        $fields->replaceField('Description', TextareaField::create('Description', 'Description')
            ->setRows(4)
            ->setDescription('One-line summary shown as the "> " blockquote under the heading.'));
        return $fields;
    }
}
