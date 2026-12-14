<% with $SiteConfig %><% if $SchemaOrganisationName %>
<script type="application/ld+json">
{
    "@context": "https://schema.org",
    "@type": <% if $SchemaOrganisationType %>$SchemaOrganisationType.JSON.RAW<% else %>"Organization"<% end_if %>,
    "@id": "{$AbsoluteBaseURL}#organization",
    "name": $SchemaOrganisationName.JSON.RAW,
    "url": "$AbsoluteBaseURL"<% if $Tagline %>,
    "description": $Tagline.JSON.RAW<% end_if %><% if $Phone %>,
    "telephone": $Phone.JSON.RAW<% end_if %><% if $SchemaOrganisationImage.exists %>,
    "image": $SchemaOrganisationImage.AbsoluteURL.JSON.RAW<% end_if %><% if $PriceRange %>,
    "priceRange": $PriceRange.JSON.RAW<% end_if %><% if $Address %>,
    "address": {
        "@type": "PostalAddress",
        "streetAddress": $Address.JSON.RAW<% if $Suburb %>,
        "addressLocality": $Suburb.JSON.RAW<% end_if %><% if $State %>,
        "addressRegion": $State.JSON.RAW<% end_if %><% if $Postcode %>,
        "postalCode": $Postcode.JSON.RAW<% end_if %><% if $Country %>,
        "addressCountry": $Country.JSON.RAW<% end_if %>
    }<% end_if %><% if $Lat && $Lng %>,
    "geo": {
        "@type": "GeoCoordinates",
        "latitude": $Lat.JSON.RAW,
        "longitude": $Lng.JSON.RAW
    }<% end_if %><% if $SchemaSameAs %>,
    "sameAs": [<% loop $SchemaSameAs %><% if not $IsFirst %>, <% end_if %>$URL.JSON.RAW<% end_loop %>]<% end_if %>
}
</script>
<% end_if %><% end_with %>
