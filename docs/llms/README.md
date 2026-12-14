# llms.txt

The module serves `/llms.txt`. Settings has an llms.txt tab with the heading and description (one record, created on dev/build) and an ordered list of Optional links.

The file contains, in order:

- `# ` the site name and `> ` the description. When the llms.txt record has no name or description, the site Title and Tagline are used.
- `## Pages`: every page with Show in search ticked
- any sections the site adds
- `## Optional`: the links from the CMS

## Site-specific content

Apply an Extension to `Anytech\SEO\Controller\LlmsTxtController`.

`updateLlmsPages(&$pages)` receives the page list and can replace it, for example to drop page types or apply a domain check:

```php
public function updateLlmsPages(&$pages)
{
    $pages = $pages->exclude('ClassName', CategoryPage::class);
}
```

`updateLlmsSections(&$sections)` receives an array of heading => list lines and can add or reorder sections. Use `$this->owner->escape()` on titles:

```php
public function updateLlmsSections(&$sections)
{
    $items = [];
    foreach (CaseStudyPage::get() as $study) {
        $items[] = '- [' . $this->owner->escape($study->Title) . '](' . $study->AbsoluteLink() . ')';
    }
    $sections['Case Studies'] = $items;
}
```
