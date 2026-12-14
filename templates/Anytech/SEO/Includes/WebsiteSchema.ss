<script type="application/ld+json">
{
    "@context": "https://schema.org",
    "@type": "WebSite",
    "@id": "{$AbsoluteBaseURL}#website",
    "name": $SiteConfig.Title.JSON.RAW,
    "url": "$AbsoluteBaseURL"<% if $SiteConfig.SchemaOrganisationName %>,
    "publisher": {
        "@id": "{$AbsoluteBaseURL}#organization"
    }<% end_if %>
}
</script>
