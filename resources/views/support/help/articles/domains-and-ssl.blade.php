@php $domain = config('lifna.pod.domain') ?: config('lifna.domain'); @endphp
<p>Every site works at its <code>{{ $domain }}</code> address. To go live on your own domain, add it to the site and point your DNS at Lifna. Lifna gets a
    free Let's
    Encrypt certificate once DNS is in place.</p>

<h2>Add a domain</h2>
<ol>
    <li>Open <strong>Domains</strong> in the site sidebar. On the earlier per-site plan, <a href="{{ route('support.help.show', 'billing') }}">activate Live</a>
        first if you're asked to.</li>
    <li>Choose <strong>Add domain</strong> and enter the domain, such as <code>www.example.com</code>. Add <code>example.com</code> too if you want both.</li>
    <li>If the page asks you to set up the address first, choose that and wait a few seconds.</li>
    <li>At your DNS provider, add the records shown on the page. Copy the type, name and value exactly as they appear.</li>
    <li>Choose <strong>Check now</strong>. Lifna also checks every 30 minutes, so you can come back later.</li>
</ol>
<p>A root domain such as <code>example.com</code> can't usually have a CNAME. Use your provider's ALIAS or ANAME record instead. On Cloudflare, add a CNAME and
    set
    it to DNS only.</p>

<h2>Certificates and redirects</h2>
<p>Each domain shows one status. Once DNS is connected, the certificate is issued automatically, usually within a few minutes. The first domain you add becomes
    the
    primary one. When the primary domain is connected, the <code>{{ $domain }}</code> address and your other domains redirect to it. Choose
    <strong>Make primary</strong> in another connected domain's menu to change it.
</p>

<h2>Speed up the site with the CDN</h2>
<p>A CDN keeps copies of images, styles and scripts close to your visitors. Choose <strong>Turn on the CDN</strong> on the <strong>Domains</strong> page. It can
    change the address your domains point at, so check your DNS records again afterwards. If visitors still see an old file, choose <strong>Clear the
        cache</strong>. Traffic over the included amount is charged, and the site's <strong>Usage</strong> page shows how much that is this month.</p>

<h2>Test environments</h2>
<p>To give a test environment its own domain, such as <code>staging.example.com</code>, open the environment, add it under <strong>Environment
        settings</strong>, <strong>Custom domain</strong>, and point a CNAME at the address shown.
</p>

<h2>If verification fails</h2>
<ul>
    <li>DNS changes can take time to spread. Wait, then choose <strong>Check now</strong>.</li>
    <li>Check there isn't an old A or AAAA record for the same name.</li>
    <li>If your DNS provider proxies traffic, such as Cloudflare's orange cloud, switch it to DNS only until the certificate is issued.</li>
</ul>
