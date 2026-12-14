<script type="application/ld+json">
{
    "@context": "https://schema.org",
    "@type": "BreadcrumbList",
    "itemListElement": [
        {
            "@type": "ListItem",
            "position": 1,
            "name": "Home",
            "item": "$AbsoluteBaseURL"
        }<% loop $BreadcrumbItems %>,
        {
            "@type": "ListItem",
            "position": $Pos(2),
            "name": $MenuTitle.JSON.RAW,
            "item": $AbsoluteLink.JSON.RAW
        }<% end_loop %>
    ]
}
</script>
