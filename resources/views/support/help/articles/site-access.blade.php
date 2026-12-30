<p>Keep a site out of search engines, or let only certain addresses open it, while you build it. Both are in the site's <strong>Settings</strong>, under
    <strong>Access and security</strong>, and apply to every environment.
</p>

<h2>Hide it from search engines</h2>
<p>Turn on <strong>Hide this site from search engines</strong> and choose <strong>Save access settings</strong>. Search engines are asked not to list the site.
    People with the link can still open it. Turn it off when you launch, or the site won't appear in search results.</p>

<h2>Limit who can open it</h2>
<ol>
    <li>Find the public IP address of everyone who needs access. An office usually has one address for the whole building.</li>
    <li>Add them under <strong>Allowed viewer IPs</strong>, one per line. IPv4, IPv6 and ranges such as <code>203.0.113.0/24</code> all work.</li>
    <li>Choose <strong>Save access settings</strong>.</li>
</ol>
<p>Everyone else is refused. Services that call your site, such as payment providers, are refused too unless their addresses are listed. Empty the list to open
    the site to everyone.</p>

<h2>Who can change the site in Lifna</h2>
<p>That is decided by each person's <a href="{{ route('docs.guides.show', 'teams') }}">role in the team</a>, not by this list.</p>
