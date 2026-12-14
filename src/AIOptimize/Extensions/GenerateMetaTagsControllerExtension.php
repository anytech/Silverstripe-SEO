<?php

namespace Anytech\SEO\AIOptimize\Extensions;

use Anytech\SEO\AIOptimize\Providers\AbstractAIProvider;
use DOMDocument;
use DOMXPath;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\SiteConfig\SiteConfig;

class GenerateMetaTagsControllerExtension extends Extension
{
    private static $allowed_actions = [
        'generateTags',
    ];

    public function generateTags()
    {
        $page = $this->owner->currentRecord();
        if ($page->stagesDiffer()) {
            throw new ValidationException('Publish the page first for accurate tag generation');
        }

        $result = AbstractAIProvider::current()->chat(
            'You write search engine meta tags for web pages.',
            $this->generatePrompt($page->AbsoluteLink()),
            [
                'name' => 'metadata',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'metaTitle' => ['type' => 'string'],
                        'metaDescription' => ['type' => 'string'],
                    ],
                    'required' => ['metaTitle', 'metaDescription'],
                ],
            ]
        );

        $page->MetaTitle = $result['metaTitle'];
        $page->MetaDescription = $result['metaDescription'];
        $page->write();

        return $this->owner->redirectBack();
    }

    public function generatePrompt(string $pageLink): string
    {
        $brandContext = SiteConfig::current_site_config()->AIContext;

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . file_get_contents($pageLink));
        libxml_clear_errors();
        $xpath = new DOMXPath($dom);

        foreach ($xpath->query('descendant::header | descendant::footer | descendant::nav') as $node) {
            $node->parentNode->removeChild($node);
        }

        $parts = [];
        foreach ($xpath->query('descendant::p | descendant::h1 | descendant::h2 | descendant::h3 | descendant::h4 | descendant::h5') as $node) {
            $text = trim($node->textContent);
            if ($text !== '') {
                $parts[] = $text;
            }
        }
        $content = implode(' ', $parts);

        return <<<EOT
        Your task is to scan the following content gathered from a web page, and generate the following meta-tags which obey the character limits specified:
        - MetaTitle (60 character limit)
        - MetaDescription (160 character limit)

        Here is some background information on the brand which the web page belongs to, delimited by ---:

        ---
        $brandContext
        ---

        Here is the content for you to generate meta-tags for, deliniated by ~:

        ~
        $content
        ~

        EOT;
    }
}
