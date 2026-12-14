<?php

namespace Anytech\SEO\AIOptimize\Extensions;

use LeKoala\CmsActions\CmsInlineFormAction;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\CompositeField;
use SilverStripe\Forms\FieldList;

class GenerateMetaTagsExtension extends Extension
{
    public function updateCMSFields(FieldList $fields)
    {
        $fields->insertBefore('MetaTitle', CompositeField::create(CmsInlineFormAction::create('generateTags', 'Generate SEO Tags')
                ->setParams(['ID' => $this->owner->ID])
                ->addExtraClass('generate-seo-button')
            )
            ->setDescription('NOTE: Publish the page before generating. The results are generated from the published page to ensure accuracy.')
        );
    }
}
