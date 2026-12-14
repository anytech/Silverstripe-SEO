# Robots

## Default Robots.txt

By default the module contains a Robots.txt template that will render a robots file when you visit /robots.txt

```
User-agent: *
User-agent: GPTBot
User-agent: ClaudeBot
User-agent: PerplexityBot
User-agent: anthropic-ai
User-agent: Google-Extended
User-agent: Googlebot
Allow: /
Content-Signal: search=yes, ai-input=yes, ai-train=yes

Sitemap: {YOUR_DOMAIN}/sitemap.xml
```

## Editing Robots.txt in the CMS

Settings has a Robots.txt tab. Each row is one line of the file (User-agent, Allow, Disallow, Crawl-delay, Content-Signal, Sitemap or Blank), output in the order shown. Sitemap values are paths relative to the site root; the host is added automatically. When the tab has no rows the default template above is used. Non-live environments and excluded domains always get a disallow-all file.

## Creating a Robots.txt File

If you would like to override the file create a template called RobotsTxt.ss and place it within your /themes/{YOUR_THEME}/templates/ folder.

## Exclude entire site from indexing robots

You can configure the site to be excluded from indexing engines like Google based on domain. This is useful for ensuring that development or UAT instances of your site do not get indexed. For example, you may have a UAT instance of a site at `mysite.myhost-uat.co`. To exclude this site from being indexed you would add `.myhost-uat.co` to the configuration settings. Add the following to your `config.yml`:

```Anytech\SEO:
  noindex_domains:
    - .myhost-uat.co
```

This will update the `robots.txt` file to disallow all. It will also set the robots meta tag on each page to `noindex,nofollow`.




