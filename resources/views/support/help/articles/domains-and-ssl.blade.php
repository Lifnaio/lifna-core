<p>Every site works at its <code>lifna.io</code> address. To go live on your own domain, add it to the site and point your DNS at Lifna. Lifna gets a free Let's
    Encrypt certificate once DNS is in place.</p>

<h2>Add a domain</h2>
<ol>
    <li>Open the site's <strong>Settings</strong> and go to <strong>Domains</strong>. Custom domains are part of the Live plan, so <a
            href="{{ route('support.help.show', 'billing') }}">activate Live</a> first if you're asked to.</li>
    <li>Enter the domain, such as <code>www.example.com</code>, and choose <strong>Add domain</strong>.</li>
    <li>At your DNS provider, add the record shown under <strong>Point your DNS here</strong>: a <strong>CNAME</strong> to your site's <code>lifna.io</code>
        address.</li>
    <li>Choose <strong>Verify</strong>. Lifna also checks every 30 minutes, so you can come back later.</li>
</ol>
<p>A root domain such as <code>example.com</code> can't usually have a CNAME. Use your provider's ALIAS, ANAME or CNAME flattening record instead.</p>

<h2>Certificates and redirects</h2>
<p>Each domain shows a DNS status and an SSL status. Once DNS is verified, the certificate is issued automatically, usually within a few minutes. The first
    domain you add becomes the default. When the default domain is verified, the <code>lifna.io</code> address and your other domains redirect to it. Choose
    <strong>Set default</strong> on another verified domain to change it.
</p>

<h2>Test environments</h2>
<p>To give a test environment its own domain, such as <code>staging.example.com</code>, open the environment's <strong>Settings</strong> tab, add it under
    <strong>Custom domain</strong>, point a CNAME at the address shown, and choose <strong>Verify</strong>.
</p>

<h2>If verification fails</h2>
<ul>
    <li>DNS changes can take time to spread. Wait, then choose <strong>Verify</strong> again.</li>
    <li>Check there isn't an old A or AAAA record for the same name.</li>
    <li>If your DNS provider proxies traffic, such as Cloudflare's orange cloud, switch it to DNS only until the certificate is issued.</li>
</ul>
