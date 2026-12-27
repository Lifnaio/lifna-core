<p>These options are in the site's <strong>Settings</strong> and apply to every environment of the site.</p>

<h2>PHP version</h2>
<p>Under <strong>Services</strong>, choose <strong>Change runtime</strong> and pick a PHP version. Every environment restarts to use it, so tick
    the box to confirm and choose <strong>Save site runtime</strong>. Test the new version on a test environment first. <a href="{{ route('docs.php') }}">PHP on
        Lifna</a> lists the supported versions.</p>

<h2>Valkey, Meilisearch and RabbitMQ</h2>
<dl>
    <dt>Valkey cache</dt>
    <dd>Free. Speeds up Drupal's cache. It is an open-source fork of Redis, so Drupal's Redis module works with it unchanged.</dd>
    <dt>Meilisearch</dt>
    <dd>A fast search server for Drupal's Search API.</dd>
    <dt>RabbitMQ</dt>
    <dd>A message broker for Drupal queues and background jobs.
    </dd>
</dl>
<p>On your own server these cost nothing extra and use the server's memory. On the earlier per-site plan, Meilisearch is
    £{{ number_format(config('lifna.meilisearch.price_pence') / 100, 2) }} a month and RabbitMQ
    £{{ number_format(config('lifna.rabbitmq.price_pence') / 100, 2) }}.</p>
<p>Choose <strong>Turn on</strong> or <strong>Turn off</strong> beside a service. Changing one restarts every environment. Turning Meilisearch off deletes its
    search indexes, and turning RabbitMQ off
    deletes any messages still queued.</p>

<h2>Who can see the site</h2>
<p>Under <strong>Access</strong>:</p>
<ul>
    <li><strong>Hide this site from search engines</strong> asks search engines not to index it. Useful before launch.</li>
    <li><strong>Allowed viewer IPs</strong> limits the site to the addresses you list, one per line. IPv4, IPv6 and ranges such as <code>203.0.113.0/24</code>
        all work.</li>
</ul>
<p>Choose <strong>Save access settings</strong>.</p>
