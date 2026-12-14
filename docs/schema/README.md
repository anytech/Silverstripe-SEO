# Schema

`$PageMetaTags` outputs the schema.org JSON-LD blocks with the other head tags. You do not add another template variable.

The blocks are output in this order:

1. Organisation (every page, when the organisation name is set)
2. WebSite (home page) or BreadcrumbList (every other page)
3. Manual schema (when the page has one)
4. The page or model `getStructuredData()` array
5. The page type `_Schema` template

## Organisation

Settings > SEO has the organisation and address fields. When Name is set, every page gets one block with:

- `@type`: the Type field. When Type is empty, `Organization` is used. Any schema.org type can be used, such as `LocalBusiness` or `SportingGoodsStore`.
- `@id`: the site URL followed by `#organization`
- `name`, `url`, and `description` from the site tagline
- `telephone`, `image` and `priceRange`
- `address` (PostalAddress) from Address, Suburb, State, Postcode and Country
- `geo` (GeoCoordinates) when Latitude and Longitude are both set
- `sameAs` from the `updateSchemaSameAs` hook

Empty fields are not output.

To add the `sameAs` URLs, apply an Extension to `SilverStripe\SiteConfig\SiteConfig`. Empty values are skipped:

```php
public function updateSchemaSameAs(array &$urls)
{
    $urls[] = $this->owner->FacebookURL;
    $urls[] = $this->owner->InstagramURL;
}
```

## WebSite and BreadcrumbList

The home page gets a WebSite block with the site title and URL. When the organisation name is set, `publisher` links the WebSite block to the organisation block.

Every other page gets a BreadcrumbList: Home, then the parent pages that show in menus, then the page.

## Manual schema

Settings > AdvancedSEO > Schema has a Manual schema field. Its content is output as it is, inside a `<script type="application/ld+json">` tag, so it must be valid JSON.

## Per model

When the page, or the DataObject given to `setSeoObject()`, has a `getStructuredData()` method that returns an array, the array is output as a JSON-LD block:

```php
public function getStructuredData()
{
    return [
        '@context' => 'https://schema.org',
        '@type' => 'Article',
        'headline' => $this->Title,
        'url' => $this->AbsoluteLink(),
    ];
}
```

Return an empty array or null to output nothing.

## Per page type

The module looks for a template with the class name of the page (or of the DataObject given to `setSeoObject()`) followed by `_Schema`. When there is no template for that class, it tries the parent class, up to `DataObject`. It renders the first template that it finds.

| Class | Template |
|---|---|
| `Page` | `templates/Page_Schema.ss` |
| `App\Pages\GuidePage` | `templates/App/Pages/GuidePage_Schema.ss` |

The same names also work in an `Includes` folder: `templates/Includes/Page_Schema.ss` and `templates/App/Pages/Includes/GuidePage_Schema.ss`.

A `Page_Schema.ss` template applies to every page type that does not have its own template.

In the template, the page fields come first, then the controller methods. Write the JSON-LD and encode each value with `.JSON.RAW`:

```html
<script type="application/ld+json">
{
    "@context": "https://schema.org",
    "@type": "Article",
    "headline": $Title.JSON.RAW,
    "url": $AbsoluteLink.JSON.RAW
}
</script>
```

## Overriding the built-in blocks

To change a built-in block, copy its template into the theme at the same path:

- `templates/Anytech/SEO/Includes/OrganisationSchema.ss`
- `templates/Anytech/SEO/Includes/WebsiteSchema.ss`
- `templates/Anytech/SEO/Includes/BreadcrumbSchema.ss`

For example, a theme copy of `WebsiteSchema.ss` can add a SearchAction.
