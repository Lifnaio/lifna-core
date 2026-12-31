<p>Services run beside your site and connect to it by themselves. Turn them on in the site's <strong>Settings</strong>, under <strong>Runtime</strong>.
    MariaDB,
    the database, is always on.</p>
<dl>
    <dt>Valkey</dt>
    <dd>Keeps Drupal's cache in memory so pages answer faster, most of all for signed-in visitors. Free.</dd>
    <dt>Meilisearch</dt>
    <dd>A fast site search that copes with typos.</dd>
    <dt>RabbitMQ</dt>
    <dd>A message broker for sites with a lot of background work.</dd>
</dl>

<h2>Turn a service on or off</h2>
<ol>
    <li>Open <strong>Settings</strong>, then <strong>Runtime</strong>.</li>
    <li>Choose <strong>Turn on</strong> or <strong>Turn off</strong> beside the service and confirm. Every environment restarts.</li>
    <li>Add the Drupal module for the service, as shown below. </li>
</ol>
<p>Each environment gets its own private copy of Meilisearch and RabbitMQ, so Test never touches Production's data. Turning a service off empties it: Valkey
    loses its cache, Meilisearch its search indexes and RabbitMQ any messages still waiting. None of them is included in backups or exports.</p>
<p>On your own server services cost nothing extra. They use its memory: up to
    {{ \Illuminate\Support\Number::fileSize(\App\Services\RealSiteProvisioningService::memoryBytes(config('lifna.meilisearch.memory'))) }} for Meilisearch
    and
    {{ \Illuminate\Support\Number::fileSize(\App\Services\RealSiteProvisioningService::memoryBytes(config('lifna.rabbitmq.memory'))) }} for RabbitMQ in every
    environment. See <a href="{{ route('pricing') }}">pricing</a> for what servers and plans cost.</p>

<h2>Share memory between services</h2>
<p>On a server with memory to spare, live sites get more than the standard amount. <strong>Settings</strong>, <strong>Runtime</strong>, <strong>Memory and
        CPU</strong> decides how a site's share is split. If the site doesn't show it, its server doesn't support it yet.</p>
<ul>
    <li><strong>Balanced</strong> suits most sites.</li>
    <li><strong>Database-heavy</strong> gives MariaDB more. Choose it for big catalogues and complex listings.</li>
    <li><strong>Traffic-heavy</strong> gives PHP more. Choose it for lots of visitors at once.</li>
</ul>
<p>Changing it takes a few minutes and nothing restarts. If several sites are on the server, each live site gets the same share, and a choice only moves
    memory within that site. When Valkey reaches its limit it drops the cache entries used least.</p>

<h2>Use Valkey</h2>
<p>Valkey is an open-source fork of Redis, so Drupal's <a href="https://www.drupal.org/project/redis" target="_blank" rel="noopener">Redis module</a> works with
    it unchanged. Drupal uses Valkey once the module is in your code:</p>
<ol>
    <li>Add and turn on the module in your local copy, export the configuration, then commit and deploy:
        <pre tabindex="0"><code>composer require drupal/redis
drush en redis -y
drush cex -y</code></pre>
    </li>
    <li>Turn Valkey on. Lifna adds the connection settings. An environment without the module keeps its cache in the database.</li>
</ol>

<h2>Use Meilisearch</h2>
<ol>
    <li>Turn Meilisearch on.</li>
    <li>In your local copy, add and turn on the module, export the configuration, then commit and deploy:
        <pre tabindex="0"><code>composer require 'drupal/meilisearch:^1.0@alpha'
drush en meilisearch -y
drush cex -y</code></pre>
    </li>
    <li>In Drupal, open Configuration, Search and metadata, <strong>Search API</strong> and add a server that uses Meilisearch. Give it the machine name
        <code>meilisearch</code>, so Lifna can fill in its address and key.
    </li>
    <li>Add an index to that server, then index your content.</li>
</ol>
<p>Your own code can read <code>MEILISEARCH_URL</code> and <code>MEILISEARCH_API_KEY</code>. After you restore a backup or copy data between environments,
    rebuild the index:</p>
<pre tabindex="0"><code>drush search-api:reset-tracker
drush search-api:index</code></pre>

<h2>Use RabbitMQ</h2>
<p>Most sites don't need it: Drupal's queues work without it. It helps when a site has a lot of queued work, or shares messages with another system.</p>
<ol>
    <li>Turn RabbitMQ on.</li>
    <li>Add the module in the same way:
        <pre tabindex="0"><code>composer require 'drupal/bunny:^1.0'
drush en bunny -y
drush cex -y</code></pre>
    </li>
    <li>Queues stay in the database until you move them. Follow the <a href="{{ route('docs.setting-up-a-site') }}#use-rabbitmq">setup guide</a> to move one or
        all of them.</li>
    <li>Add a <a href="{{ route('docs.guides.show', 'workers') }}">worker or scheduled job</a> to work through the queue.</li>
</ol>
<p>Your own code can read the connection from <code>RABBITMQ_URL</code>, or from <code>RABBITMQ_HOST</code>, <code>RABBITMQ_PORT</code>,
    <code>RABBITMQ_VHOST</code>, <code>RABBITMQ_USER</code> and <code>RABBITMQ_PASSWORD</code>.
</p>

<h2>PHP version</h2>
<p>The PHP version is on the same page. See <a href="{{ route('docs.guides.show', 'upgrade-php') }}">Upgrade PHP</a> before you change it.</p>
