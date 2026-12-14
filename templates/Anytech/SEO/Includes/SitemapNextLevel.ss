<% if $AllChildren %>
<ul>
	<% loop $AllChildren %>
		<% if not $ExcludeFromSitemap %>
			<li>
				<a href="$Link" title="{$Title}">$MenuTitle.XML</a>
				<% include Anytech\\SEO\\Includes\\SitemapNextLevel %>
			</li>
		<% end_if %>
	<% end_loop %>
</ul>
<% end_if %>