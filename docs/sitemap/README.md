# Sitemap

## XML Sitemap

`/sitemap.xml` lists every page that has Show in search ticked on its Settings tab. Error pages and redirector pages are not listed.

Each page has these settings in Settings > AdvancedSEO > Sitemap:

  - Priority - 0.0 to 1.0
  - Change Frequency - Daily, monthly etc

## Adding entries

Apply an Extension to `Anytech\SEO\Controller\SitemapXMLController`. `updateSitemapPages($pages)` receives the ArrayList of entries. You can push entries to it or remove entries from it.

Each entry needs `Link` (the path from the site root) and `SitemapDate` (a W3C date). `ChangeFrequency` and `Priority` are optional. When they are empty, the sitemap uses monthly and 0.5.

```php
use SilverStripe\Model\ArrayData;

public function updateSitemapPages($pages)
{
    foreach (Product::get() as $product) {
        $pages->push(ArrayData::create([
            'Link' => $product->Link(),
            'SitemapDate' => date('c', strtotime($product->LastEdited)),
        ]));
    }
}
```

To list more sitemap files, add them as Sitemap rows in the Robots.txt tab.

## Using DataObjects as XML Sitemap Pages

If you applied the SeoExtension to a DataObject, you can add its class to the sitemap config.
The DataObject MUST have a Link() method that returns its page URL.
For the HTML sitemap, also give the parent page ID, so that the objects are put under that page in the list.

```yml
Anytech\SEO\Generators\SitemapGenerator:
  objects:
    MyObject:
      parent_id: 14
```

Page classes in this config are filtered by Show in search. DataObjects do not have Show in search, so all of their records are listed.

## HTML Sitemap Generation

The HTML sitemap lists the pages that have Show in search ticked, as a nested list. Pages with the robots rule `noindex,nofollow` are not listed.

To get the HTML, call the sitemap generator from your Sitemap Page controller:

```php
use Anytech\SEO\Generators\SitemapGenerator;

class SitemapPageController extends PageController
{
    public function getSitemap()
    {
        $generator = new SitemapGenerator();
        return $generator->getSitemapHTML();
    }
}
```

In your template:

```html
$Sitemap.RAW
```
