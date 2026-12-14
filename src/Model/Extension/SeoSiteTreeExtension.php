<?php

namespace Anytech\SEO\Model\Extension;

use SilverStripe\Core\Extension;

class SeoSiteTreeExtension extends Extension
{
    private static $db = [
        'MetaTitle' => 'Varchar(512)',
    ];
}
