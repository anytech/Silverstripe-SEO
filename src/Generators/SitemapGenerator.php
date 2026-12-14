<?php

namespace Anytech\SEO\Generators;

use Page;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Config;
use SilverStripe\ErrorPage\ErrorPage;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Subsites\Model\SubSite;
use SilverStripe\Subsites\Model\SubsiteDomain;

/**
 * SitemapGenerator
 *
 * Generates an HTML sitemap list
 *
 * @package silverstripe-seo
 **/
class SitemapGenerator
{
    /**
     * The HTML to output
     *
     * @since version 1.0.0
     *
     * @var string $html 
     **/
    private $html;

    /**
     * The current site host and protocol
     *
     * @since version 1.1.0
     *
     * @var string $host 
     **/
    private $host;
    
    /**
     * Get subsite domains
     *
     * @since version 1.1.0
     *
     * @return array
     **/
    private function getSitemapHost()
    {
        if(class_exists(SubSite::class)) {
            $site = DataObject::get_by_id(SubsiteDomain::class, Subsite::currentSubSiteID());

            if($site) return Director::protocol().$site->Domain;
        }
        return Director::protocolAndHost();
    }

    private function getSitemapFilters()
    {
        $filters = [
            'ClassName:not' => ErrorPage::class,
            'Robots:not'    => 'noindex,nofollow'
        ];
        if(class_exists('SubSite')) {
            $filters['SubsiteID'] = Subsite::currentSubSiteID();
        }
        return $filters;
    }

    public function getSitemapHTML()
    {
        $filters = $this->getSitemapFilters();
        $filters['ParentID'] = 0;
        $filters['ShowInSearch'] = 1;

        $pages = Page::get()->filter($filters);

        $this->getChildPages($pages);

        $this->html = preg_replace('/<ul><\/ul>/', '', $this->html);

        return $this->html;
    }

    /**
     * Iterate through child Page class objects
     *
     * @since version 1.0.0
     *
     * @param object $pages
     *
     * @return void
     **/
    private function getChildPages(DataList $pages)
    {
        $this->html .= '<ul>';

        foreach($pages as $page) {
            $this->html .= sprintf('<li><a href="%s%s">%s</a>', $this->host, $page->Link(), $page->Title);

            $filters = $this->getSitemapFilters();
            $filters['ParentID'] = $page->ID;
            $filters['ShowInSearch'] = 1;

            $children = Page::get()->filter($filters);

            if($children) $this->getChildPages($children);

            $this->getObjectChildren($page->ID);

            $this->html .= '</li>';
        }
        $this->html .= '</ul>';
    }

    /**
     * Get children which are not of Page type
     *
     * @since version 1.1.0
     *
     * @param int $id
     *
     * @return void
     **/
    private function getObjectChildren($id)
    {
        foreach(Config::inst()->get(SitemapGenerator::class, 'objects') as $class => $config) {
            if($config['parent_id'] == $id) {
                $filters = $this->getSitemapFilters();
                
                $children = $class::get()->filter($filters);

                if($children) {
                    $this->html .= '<ul>';
                    foreach($children as $page) {
                        $this->html .= sprintf('<li><a href="%s%s">%s</a>', $this->host, $page->Link(), $page->Title);
                    }
                    $this->html .= '</ul>';
                }
            }
        }
    }
}