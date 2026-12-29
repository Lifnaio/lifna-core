<p>Your sites run on servers you order through Lifna. One server can hold several sites, each with its own test and preview environments, and nobody else's
    sites share it.</p>

<h2>Add a server</h2>
<ol>
    <li>Open <strong>Servers</strong> and choose <strong>Add a server</strong>. You can also do this while you create a site, without losing what you have
        filled in.</li>
    <li>Say what you will run on it. Lifna suggests a size, and you can pick another.</li>
    <li>Choose a <strong>Region</strong> near your visitors.</li>
    <li>Check the monthly price in the summary, then choose <strong>Continue</strong>.</li>
</ol>
<p>The server is created at Hetzner and set up for Drupal. Some orders are confirmed by Lifna first. The price covers the server, its IP address, daily server
    backups and tax. Your <a href="{{ route('docs.guides.show', 'billing') }}">plan</a> decides how many servers you can have.</p>

<h2>See how a server is doing</h2>
<p>Choose a server to open its page:</p>
<ul>
    <li><strong>Is the server healthy?</strong> says whether it is online and names anything that needs attention.</li>
    <li><strong>Capacity</strong> shows memory, processor and disk use, with graphs over time.</li>
    <li><strong>Hetzner backups</strong> lists the daily copies of the whole server, kept for 7 days. They are separate from each site's own <a
            href="{{ route('docs.guides.show', 'backups') }}">backups</a>, which are the ones you restore from.</li>
    <li><strong>Tech stack</strong> lists the versions it runs, and <strong>What runs here</strong> lists its sites and environments.</li>
</ul>

<h2>When a server is getting full</h2>
<ul>
    <li><strong>Memory or processor:</strong> <a href="{{ route('docs.guides.show', 'resize-a-server') }}">move to a bigger size</a>, delete previews you have
        finished with, or put new sites on another server. Meilisearch and RabbitMQ use memory in every environment.</li>
    <li><strong>Disk:</strong> look for large uploaded files on each site's <strong>Usage</strong> page.</li>
</ul>

<h2>Keep staging on its own server</h2>
<p>Test and preview copies run on the live site's server unless you choose another. With a second server, they never use the live site's memory.</p>
<ol>
    <li>In the site's <strong>Settings</strong>, open <strong>Plan and details</strong> and find <strong>Staging and previews</strong>.</li>
    <li>Pick the <strong>Server for staging and previews</strong>.</li>
    <li>To take the copies you already have, leave <strong>Move the copies you already have</strong> ticked. Each one shows its maintenance page while it is
        copied. The live site isn't touched.</li>
    <li>Choose <strong>Save staging server</strong>.</li>
</ol>
<p>You can also choose it while you create a site.</p>

<h2>Move a server to a new owner</h2>
<p>On the server's page you can move it to another of your workspaces, or offer it to someone by email. Its sites and its billing move with it once they accept.
    The new owner may have to connect GitHub again for the sites to deploy.</p>

<h2>Delete a server</h2>
<p>A server can only be deleted once nothing runs on it, so delete its sites and environments first. Then choose <strong>Delete</strong> on
    the <strong>Servers</strong> page and type the server's name to confirm. Its billing stops and it can't be undone.
    <a href="{{ route('docs.guides.show', 'exports-and-local-development') }}">Export</a> what you want to keep first.
</p>
