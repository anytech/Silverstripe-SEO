<?php

namespace Anytech\SEO\Controller;

use Anytech\SEO\Model\Extension\SeoPageExtension;
use Anytech\SEO\Model\RobotsRule;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Environment;

class RobotsTxtController extends Controller
{
    public function init()
    {
        parent::init();

        $this->response->addHeader('Content-Type', 'text/plain');
    }

    public function index(HTTPRequest $request)
    {
        if (SeoPageExtension::excludeSiteFromIndexing() || Environment::getEnv('SS_ENVIRONMENT_TYPE') != 'live') {
            return $this->customise([
                'Host' => Director::absoluteBaseUrl()
            ])->renderWith('RobotsTxtDisallowAll');
        }

        $baseURL = rtrim(Director::absoluteBaseURL(), '/') . '/';

        $rules = RobotsRule::get()->sort('SortOrder');
        if (!$rules->exists()) {
            return $this->customise([
                'Host' => $baseURL
            ])->renderWith('RobotsTxt');
        }

        $lines = [];
        foreach ($rules as $rule) {
            if ($rule->Directive === 'Blank') {
                $lines[] = '';
                continue;
            }
            $value = $rule->Value;
            if ($rule->Directive === 'Sitemap') {
                if (preg_match('#^https?://#i', $value)) {
                    $value = parse_url($value, PHP_URL_PATH);
                }
                $value = $baseURL . ltrim($value, '/');
            }
            $lines[] = $rule->Directive . ': ' . $value;
        }

        return implode("\n", $lines) . "\n";
    }
}
