<?php

namespace Anytech\SEO\Model\Extension;

use Anytech\SEO\Model\LlmsLink;
use Anytech\SEO\Model\LlmsProfile;
use Anytech\SEO\Model\RobotsRule;
use SilverStripe\AssetAdmin\Forms\UploadField;
use SilverStripe\Assets\Image;
use SilverStripe\Core\Config\Config;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldAddNewButton;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordEditor;
use SilverStripe\Forms\GridField\GridFieldDeleteAction;
use SilverStripe\Forms\HeaderField;
use Symbiote\GridFieldExtensions\GridFieldOrderableRows;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\TextareaField;
use SilverStripe\Forms\TextField;
use SilverStripe\Core\Extension;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;

/**
 * SeoSiteConfigExtension
 *
 * Updates the CMS site config with custom fields for SEO and Social sharing
 *
 * @package silverstripe-seo
 **/
class SeoSiteConfigExtension extends Extension
{
    private static $db = [
        'OGSiteName'             => 'Varchar(512)',
        'TwitterHandle'          => 'Varchar(512)',
        'CreatorTwitterHandle'   => 'Varchar(512)',
        'FacebookAppID'          => 'Varchar(512)',
        'UseTitleAsMetaTitle'    => 'Boolean',
        'SchemaOrganisationName' => 'Varchar(255)',
        'SchemaOrganisationType' => 'Varchar(255)',
        'PriceRange' => 'Varchar(255)',
        'Address' => 'Text',
        'Suburb' => 'Varchar(255)',
        'State' => 'Varchar(255)',
        'Postcode' => 'Varchar(255)',
        'Country' => 'Varchar(255)',
        'Lat' => 'Varchar(255)',
        'Lng' => 'Varchar(255)',
        'Phone' => 'Varchar(255)',
    ];

    /**
     * has_one relations
     *
     * @since version 1.0.0
     *
     * @config array $has_one
     **/
    private static $has_one = [
        'SchemaOrganisationImage' => Image::class,
        'DefaultSocialImage' => Image::class
    ];

    /**
     * ownership relations
     *
     * @since version 1.0.0
     *
     * @config array $has_one
     **/
    private static $owns = [
        'SchemaOrganisationImage',
        'DefaultSocialImage'
    ];

    /**
     * Defines the default values for the fields
     *
     * @var bool[]
     */
    private static $defaults = [
        'UseTitleAsMetaTitle' => true // Use the page title as the meta title by default
    ];

    public function updateCMSFields(FieldList $fields)
    {
        $fields->addFieldToTab('Root.SEO', HeaderField::create(false, 'Meta'));
        $fields->addFieldToTab('Root.SEO', CheckboxField::create('UseTitleAsMetaTitle', 'Default Meta title to page title when Meta title empty?'));

        $fields->addFieldToTab('Root.SEO', HeaderField::create(false, 'Social Meta'));
        $fields->addFieldToTab('Root.SEO', TextField::create('OGSiteName', 'Open Graph Site Name'));
        $fields->addFieldToTab('Root.SEO', TextField::create('TwitterHandle', 'Twitter handle (no @)'));
        $fields->addFieldToTab('Root.SEO', TextField::create('CreatorTwitterHandle', 'Twitter creator handle (no @)'));
        $fields->addFieldToTab('Root.SEO', TextField::create('FacebookAppID', 'Facebook APP ID'));
        $uploader = UploadField::create('DefaultSocialImage', 'Default Social Image')
            ->setFolderName(Config::inst()->get('SocialImage', 'image_folder'))
            ->setAllowedFileCategories('image', 'image/supported')
            ->setDescription('Minimum size - 1200w x 630h pixels. Used in og:image and twitter:image meta when social image not set on page / model');
        $fields->addFieldToTab('Root.SEO', $uploader);

        if (SeoPageExtension::excludeSiteFromIndexing()) {
            $noindex_domains = Config::inst()->get('Anytech\SEO', 'noindex_domains');
            $message = '<div class="message warning">This domain has been configured to be excluded from indexing by robots like Google etc. Excluded domains are:';
            $message .= '<ul>';
            foreach ($noindex_domains as $domain) {
                $message .= '<li>'.$domain.'</li>';
            }
            $message .= '</ul></div>';

            $fields->addFieldToTab('Root.SEO', HeaderField::create(false, 'Indexing'));
            $fields->addFieldToTab('Root.SEO', LiteralField::create(false, $message));
        }

        $fields->addFieldToTab('Root.SEO', HeaderField::create(false, 'Schema settings'));
        $fields->addFieldToTab('Root.SEO', HeaderField::create(false, 'Organisation', 4));
        $fields->addFieldToTab('Root.SEO', TextField::create('SchemaOrganisationName', 'Name')
            ->setDescription('The organisation schema is added to every page when a name is set.'));
        $fields->addFieldToTab('Root.SEO', TextField::create('SchemaOrganisationType', 'Type')
            ->setDescription('The schema.org type of the organisation, Organization when empty.'));
        $uploader = UploadField::create('SchemaOrganisationImage', 'Image')
            ->setFolderName(Config::inst()->get('SocialImage', 'image_folder'))
            ->setAllowedFileCategories('image', 'image/supported');
        $fields->addFieldToTab('Root.SEO', $uploader);
        $fields->addFieldToTab('Root.SEO', TextField::create('PriceRange', 'Price range'));

        $fields->addFieldsToTab(
            'Root.SEO',
            [
                HeaderField::create(false, 'Address', 4),
                TextareaField::create('Address', 'Address'),
                TextField::create('Suburb', 'Suburb'),
                TextField::create('State', 'State'),
                TextField::create('Postcode', 'Postcode'),
                TextField::create('Country', 'Country'),
                TextField::create('Phone', 'Phone'),
                TextField::create('Lat', 'Latitude'),
                TextField::create('Lng', 'Longitude'),
            ]
        );

        $robotsConfig = GridFieldConfig_RecordEditor::create();
        $robotsConfig->addComponent(new GridFieldOrderableRows('SortOrder'));
        $fields->addFieldsToTab('Root.Robots', [
            HeaderField::create('RobotsHeader', 'robots.txt', 2),
            LiteralField::create('RobotsInfo', '<div class="alert alert-secondary mb-3">Each row is one line of <code>/robots.txt</code>, output in order. Sitemap paths are relative to the site root and the correct host is added automatically. Use a "Blank" row for a spacer line.</div>'),
            GridField::create('RobotsRules', 'Lines', RobotsRule::get(), $robotsConfig)
        ]);
        $fields->fieldByName('Root.Robots')->setTitle('Robots.txt');

        $llmsProfileConfig = GridFieldConfig_RecordEditor::create();
        $llmsProfileConfig->removeComponentsByType(GridFieldAddNewButton::class);
        $llmsProfileConfig->removeComponentsByType(GridFieldDeleteAction::class);
        $llmsLinksConfig = GridFieldConfig_RecordEditor::create();
        $llmsLinksConfig->addComponent(new GridFieldOrderableRows('SortOrder'));
        $fields->addFieldsToTab('Root.Llms', [
            HeaderField::create('LlmsHeader', 'llms.txt', 2),
            LiteralField::create('LlmsInfo', '<div class="alert alert-secondary mb-3">The heading and description below open the AI-facing <code>/llms.txt</code>. The Pages section and any sections the site adds are generated automatically. The Optional links appear at the bottom; paths are relative to the site root.</div>'),
            GridField::create('LlmsProfile', 'Heading & description', LlmsProfile::get(), $llmsProfileConfig),
            GridField::create('LlmsLinks', 'Optional links', LlmsLink::get(), $llmsLinksConfig)
        ]);
        $fields->fieldByName('Root.Llms')->setTitle('llms.txt');

        return $fields;
    }

    public function getSchemaSameAs()
    {
        $urls = [];
        $this->owner->extend('updateSchemaSameAs', $urls);

        $list = ArrayList::create();
        foreach (array_filter($urls) as $url) {
            $list->push(ArrayData::create(['URL' => $url]));
        }
        return $list;
    }
}
