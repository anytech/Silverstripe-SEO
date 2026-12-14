<?php

namespace Anytech\SEO\Controller;

use Anytech\SEO\Model\LlmsLink;
use Anytech\SEO\Model\LlmsProfile;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\SiteConfig\SiteConfig;

class LlmsTxtController extends Controller
{
    public function init()
    {
        parent::init();

        $this->response->addHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    public function index(HTTPRequest $request)
    {
        $baseUrl = rtrim(Director::absoluteBaseURL(), '/');
        $profile = LlmsProfile::current();

        $lines = [];
        $siteConfig = SiteConfig::current_site_config();
        $lines[] = '# ' . ($profile->SiteName ?: $siteConfig->Title);
        $lines[] = '';
        $lines[] = '> ' . ($profile->Description ?: $siteConfig->Tagline);
        $lines[] = '';

        $pages = SiteTree::get()->filter('ShowInSearch', true);
        $this->extend('updateLlmsPages', $pages);

        $pageItems = [];
        foreach ($pages as $page) {
            $pageItems[] = '- [' . $this->escape($page->Title) . '](' . $page->AbsoluteLink() . ')';
        }

        $sections = ['Pages' => $pageItems];
        $this->extend('updateLlmsSections', $sections);

        $linkItems = [];
        foreach (LlmsLink::get()->sort('SortOrder') as $link) {
            $linkItems[] = '- [' . $this->escape($link->Label) . '](' . $baseUrl . '/' . ltrim($link->URL, '/') . ')';
        }
        $sections['Optional'] = $linkItems;

        foreach ($sections as $heading => $items) {
            if (!$items) {
                continue;
            }
            $lines[] = '## ' . $heading;
            $lines[] = '';
            $lines = array_merge($lines, $items);
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    public function escape(string $text): string
    {
        return str_replace(
            ['\\', '[', ']', '(', ')'],
            ['\\\\', '\\[', '\\]', '\\(', '\\)'],
            $text
        );
    }
}
