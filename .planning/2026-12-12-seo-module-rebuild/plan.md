# silverstripe-seo rebuild

Goal: one SilverStripe 6 module that owns meta tags, sitemap.xml, robots.txt, llms.txt, schema, the AI meta generator (from silverstripe-seo-ai) and the Search Console optimiser (from silverstripe-ai-optimize). Sites keep only small extensions for their own content.

Rule: the module holds only what every site uses. Anything for one site is an Extension in that site's code, on a hook the module provides (`updateLlmsPages`, `updateLlmsSections`, sitemap entries, per-type schema templates, `updateCMSFields`). No site names, page types or models in the module.

Branch: `main` of anytech/silverstripe-seo (aliased 6.x-dev in composer.json). SilverStripe 5 sites (luxurystay, barclayengravers, bigeasy) stay on their current versions until they upgrade.

## Current state (inventory 2026-12-12)

| Package | Used by | Notes |
|---|---|---|
| plasticstudio/silverstripe-seo (branch 6, ceff765) | digitalimpact.co.nz | meta tags, sitemap.xml, robots.txt template, HTML sitemap, schema builders |
| plasticstudio/silverstripe-seo-ai (94942c19, SS5) | luxurystay, barclayengravers, bigeasy | one CMS action, OpenAI only, key from env CHAT_GPT |
| anytech/silverstripe-ai-optimize (12e91e9) | anytech.ca, broncos.co.nz | Search Console sync, AI rewrites, 3 providers, keys from env |
| site code | anytech.ca, broncos.co.nz | RobotsRule, LlmsProfile, LlmsLink, robots/llms/sitemap controllers, schema services |

Known defects in the module today:
- `Admin/SEOAdmin.php` is commented out but `_config/admin.yml` still configures it.
- `MetaPreviewField` reads `MetaDescripion` (typo).
- silverstripe-seo-ai composer autoload names `SilverStripeModule\Skeleton\` while its classes use `PlasticStudio\SEOAI\Extensions`.
- silverstripe-ai-optimize requires anytech/silverstripe-secretfield but never uses it.

## Collisions to resolve

- Meta title column: module `Page.MetaTitle`; broncos `SiteTree.MetaTitle` (PageAIExtension); anytech.ca reads `MetaTitle` with no column.
- Getter clash: module and broncos `SeoAltExtension` both define `getPageMetaTitle` / `getPageMetaDescription`.
- SiteConfig columns with different types on the same name: `Phone`, `Address`, `SchemaOrganisationName`, `Suburb`, `State`, `Postcode`, `Country`, `Lat`, `Lng` (module Varchar vs broncos/anytech Text or shorter Varchar). Text to Varchar can truncate.
- Social image: module `DefaultSocialImage` vs anytech.ca `ShareImage`.
- AI brand context: seo-ai `ContextPrompt`, broncos `AIPromptContext` + `AIBrandRules`, ai-optimize `AIContext` + `AIAdditionalRules`.
- AI enable flag: broncos `EnableAIOptimization` vs ai-optimize `EnableAIOptimize`; broncos `SiteConfig.AIBatchSize` column vs ai-optimize `getAIBatchSize()` getter.
- AI keys: seo-ai env `CHAT_GPT` vs ai-optimize env `OPENAI_KEY`.
- lekoala/silverstripe-cms-actions: ^1.7 (seo-ai) vs ^2 (ai-optimize).
- Routes `robots.txt` and `sitemap.xml` claimed by both the module and the sites.
- Sitemap exclusion: module `SitemapHide` / `XMLSitemapHide` vs sites `ShowInSearch`.
- Schema: module SchemaBuilder classes vs anytech.ca SchemaService single `@graph` vs broncos SchemaListBuilder and inline JSON-LD.
- Head output: module `$PageMetaTags` vs hand-written tags in anytech.ca and broncos `Page.ss`.

## Phases

Progress: 1-8 done. Phase 7 is coded in digitalimpact, anytech.ca and broncos; composer update, dev/build and deploy are Kayne's. Phase 8: anytech/silverstripe-ai-optimize and anytech/silverstripe-seo-ai archived on GitHub 2026-12-14 (the only remaining users are the SilverStripe 5 sites barclayengravers.co.nz, bigeasy and luxurystay.co.nz).

Phase 7 notes:
- sake task names: SilverStripe 6 ignores `$segment`. The three AI tasks now set `$commandName` (`SyncSearchConsoleTask`, `GenerateOptimizationsTask`, `BackfillBaselinesTask`). Forge cron commands that used `tasks:Anytech-AiOptimize-Tasks-...` change to `tasks:SyncSearchConsoleTask` and `tasks:GenerateOptimizationsTask`.
- Suburb, State, Postcode, Country, Lat, Lng and Phone on SiteConfig are Varchar(255) as agreed in D4.
- broncos: Page.ss calls `$PageMetaTags`; the theme `HeadTags.ss` overrides the module template with the existing Broncos head markup, unchanged. Product, brand, deal, video, watch, account, checkout, payment and gift card controllers pass their `customise()` data to `$this->headData`, and `PageController::getHeadScope()` rebuilds the same scope for the template. The Organisation and WebSite JSON-LD use the module includes (WebSite is a theme copy with the SearchAction) and stay in Page.ss. The breadcrumb JSON-LD stays in Includes/BreadCrumbs.ss. The module page fields Canonical, Robots, Social image, OG type and Twitter card are not read by the Broncos head.
- broncos: sitemap.xml loses the one hour cache the old site controller had; the site SitemapDomainExtension filters by domain on `updateSitemapPages`. llms.txt sections live in the site LlmsTxtExtension.
- HTMLSitemap creates its page only when `create_default_pages` is set, which no config sets.

Phase 6 notes:
- The per-model method is `getStructuredData()`. `getSchema()` is already a static DataObject method (returns DataObjectSchema).
- Per page type templates are named `{Class}_Schema.ss` (or the same name in an Includes folder) and are found up the class hierarchy.
- No config for extra sitemap files: sites list them as Sitemap rows in the Robots.txt tab. Extra sitemap.xml entries go through `updateSitemapPages` on SitemapXMLController.
- sitemap.xml and the HTML sitemap filter page classes by ShowInSearch. DataObjects in the `objects` config are listed in full.
- New SiteConfig columns `SchemaOrganisationType` and `PriceRange`. `Address` is Text, `SchemaOrganisationName` Varchar(255). sameAs URLs come from the `updateSchemaSameAs` SiteConfig hook.
- MetaTitle is on SiteTree (SeoSiteTreeExtension) and on DataObjects with SeoExtension.
- Removed: Schema builder and type classes, Schema.ss, ArticleSchema.ss (blog post NewsArticle schema), SeoBlogPostExtension, SeoRedirectorPageExtension, SitemapHide, XMLSitemapHide.

Phase 5 notes: generator reads the brand context from AISettings.AIContext (was SiteConfig.ContextPrompt) and uses the provider and model set in AISettings; page text is read with PHP DOM instead of voku/simple_html_dom. SS5 sites using silverstripe-seo-ai must copy ContextPrompt into AIContext when they move over.

### 1. Module cleanup
- Fix the defects listed above.
- Decide namespace and composer name (decision D1).

### 2. robots.txt
- `RobotsRule` model (table `RobotsRule`, fields as in broncos: Directive enum incl. Content-Signal, Value, SortOrder) and the Robots.txt SiteConfig tab.
- Controller: non-live or `noindex_domains` serves disallow-all (module behaviour today). Live serves the rows; when there are no rows it serves the current `RobotsTxt.ss` output, so digitalimpact.co.nz keeps a working file after update.

### 3. llms.txt
- `LlmsProfile` (created on dev/build through requireDefaultRecords) and `LlmsLink`, tables as in broncos, plus the llms.txt SiteConfig tab.
- Controller outputs heading, description, Pages, Optional links.
- Hooks: `updateLlmsPages` (filter pages, broncos domain check and page-type exclusions) and `updateLlmsSections` (site sections: broncos shop sections, anytech.ca Case Studies).

### 4. Merge silverstripe-ai-optimize
- Move all classes into the module namespace. Keep every `table_name` so existing data stays.
- Remap stored ClassName values for AISettings, AIOptimizeTarget, AIOptimizeChange, AIOptimizeSnapshot, SiteSearchSnapshot through `DatabaseAdmin.classname_value_remapping`.
- Drop the unused secretfield requirement.

### 5. Port the silverstripe-seo-ai generator
- "Generate SEO Tags" CMS action rebuilt on the ai-optimize providers (OpenAI, Anthropic, Gemini) and AISettings, so one set of keys and one brand context drive both.
- Writes MetaTitle and MetaDescription.

### 6. Sitemap and schema hooks
- sitemap.xml: one controller with a hook for extra entries and config for extra sitemap files (broncos brands.xml, filters.xml, videos.xml stay site controllers unless moved later).
- Schema, the broncos way (template driven):
  - Business block rendered by the module from SiteConfig: `@type` chosen in the CMS (Organization, LocalBusiness or any subtype such as SportingGoodsStore), name, description, url, telephone, image, priceRange, PostalAddress, GeoCoordinates, sameAs from the social URLs. Shipped as an include template that a theme can override.
  - Per page type: the module looks for a `Schema` include for the page's class (falls back up the class hierarchy) so each page type owns its JSON-LD in a template, as broncos Layout templates do now.
  - Per model: any page or DataObject with a `getSchema()` method returning an array gets it printed as a JSON-LD block (the GuidePage pattern).
  - BreadcrumbList and WebSite built in.
  - Broncos product, offer, review and video blocks stay in broncos templates; they plug into the same per-type lookup.

### 7. Site migrations (one site at a time, each its own deploy)
1. digitalimpact.co.nz: composer update only; check robots.txt, sitemap.xml and head tags after.
2. anytech.ca: require the module, remove ai-optimize, remove site RobotsRule / LlmsProfile / LlmsLink / robots / llms / sitemap code, move schema nodes onto the hook, add the MetaTitle column through the module.
3. broncos.co.nz: same, plus MetaTitle data move, SeoAltExtension getter clash, SiteConfig column type changes, AI settings merge.

Per-site steps created by phases 1-4:
- composer: require `anytech/silverstripe-seo` and remove `anytech/silverstripe-ai-optimize` in the same deploy (both declare the same tables).
- ClassName remap in site config for the site's own robots/llms rows: anytech.ca `App\Models\RobotsRule`, `App\Models\LlmsProfile`, `App\Models\LlmsLink`; broncos `RobotsRule`, `LlmsProfile`, `LlmsLink` (no namespace). Target `Anytech\SEO\Model\...`. Then delete the site classes, controllers and routes.
- Site YAML that names `Anytech\AiOptimize\...` (broncos `ai-optimization.yml`, `cms-menu.yml`) changes to `Anytech\SEO\AIOptimize\...`.
- digitalimpact.co.nz: `noindex_domains` config key is now `Anytech\SEO` (site has none set).

Per-site steps created by phase 6:
- digitalimpact.co.nz, before the deploy: list the pages hidden from sitemaps with `SELECT ID, Title FROM Page WHERE SitemapHide = 1 OR XMLSitemapHide = 1;` and untick Show in search on the ones that must stay out.
- digitalimpact.co.nz, after dev/build: copy the titles with `UPDATE SiteTree s JOIN Page p ON p.ID = s.ID SET s.MetaTitle = p._obsolete_MetaTitle;` and the same on `SiteTree_Live` / `Page_Live`.
- Head output: where a site's title, description or canonical format differs from the module, the site PageController overrides the getter (`getPageMetaTitle`, `getPageMetaDescription`, `getPageCanonical`).
- anytech.ca: organisation name and type entered in Settings > SEO. Remove the site `Phone` and `Address` declarations (the module columns have the same names). `updateSchemaSameAs` from Facebook, Twitter, Instagram and LinkedIn. Remove the Organization, WebSite and breadcrumb nodes from SchemaService; the other nodes move to `getStructuredData()` or `_Schema` templates.
- broncos.co.nz: Type `SportingGoodsStore` and Price range `$$$` (now hard-coded in Page.ss) entered in Settings > SEO. `updateSchemaSameAs` from the five social URLs. Theme copy of WebsiteSchema.ss with the SearchAction. Its breadcrumbs follow ListboxCrumb, not the page tree, so a theme copy of BreadcrumbSchema.ss outputs `$Top.BreadcrumbStructuredData.RAW` and Includes/BreadCrumbs.ss drops that line. Delete the SiteConfig and WebSite JSON-LD from Page.ss. Check `MAX(CHAR_LENGTH())` of Phone, Suburb, State and SchemaOrganisationName before they go from Text to Varchar(255).

### 8. Retire
- Archive anytech/silverstripe-ai-optimize and anytech/silverstripe-seo-ai once no SilverStripe 6 site requires them.

## Decisions (Kayne, 2026-12-12)

- D1 Rename to `anytech/silverstripe-seo`, namespace `Anytech\SEO`. digitalimpact.co.nz composer.json and repositories change once.
- D2 MetaTitle lives on `SiteTree`. digitalimpact.co.nz titles copy from `Page.MetaTitle` once; broncos data stays in place.
- D3 The module outputs the head tags (`$PageMetaTags`); anytech.ca and broncos delete their hand-written tags.
- D3b Structured data follows the broncos pattern (phase 6).
- D5 sitemap.xml inclusion is core `ShowInSearch` only; `SitemapHide` and `XMLSitemapHide` are dropped.

- D4 SiteConfig business fields keep the module names (they match broncos). Address is Text, the rest Varchar(255). anytech.ca `Phone` and `Address` fold into the same columns.
