<?php

namespace Anytech\SEO\Controller;

use SilverStripe\Control\Director;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Config\Config;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\ErrorPage\ErrorPage;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\CMS\Model\RedirectorPage;
use SilverStripe\CMS\Model\SiteTree;
use Anytech\SEO\Generators\SitemapGenerator;

/**
 * SitemapXML_Controller
 *
 * sitemap.xml controller
 *
 * @package silverstripe-seo
 **/
class SitemapXMLController extends Controller
{
    /**
     * Set the required content type header
     *
     * @since version 1.0.0
     *
     * @return void
     **/
    public function init()
    {
        parent::init();

        $this->response->addHeader("Content-Type", "application/xml");
    }

    /**
     * Route request to default index method
     *
     * @param SS_HTTPRequest $request
     *
     * @since version 1.0.0
     *
     * @return ViewableData
     **/
    public function index(HTTPRequest $request)
    {
        return $this->renderWith('SitemapXML');
    }

    /**
     * Get the current site URL
     *
     * @since version 2.0.0
     *
     * @return string
     **/
    public function getSitemapHost()
    {
        // remove trailing slash, if exists (ss4/ss5 compatibility)
        return rtrim(Director::absoluteBaseUrl(), '/');
    }

    /**
     * Return an encoded string compliant with XML sitemap standards
     *
     * @since version 1.0.0
     *
     * @param string $value A sitemap value to encode
     *
     * @return string
     **/
    public function EncodedValue($value)
    {
        return trim(urlencode($value));
    }

    public function getSitemapPages()
    {
        $pages = ArrayList::create();

        foreach (Config::inst()->get(SitemapGenerator::class, 'objects') as $name => $values) {
            $list = $name::get()->exclude('ClassName', [ErrorPage::class, RedirectorPage::class]);
            if (is_a($name, SiteTree::class, true)) {
                $list = $list->filter('ShowInSearch', true);
            }

            foreach ($list as $page) {
                $pages->push($page);
            }
        }

        $this->extend('updateSitemapPages', $pages);

        return $pages;
    }
}
