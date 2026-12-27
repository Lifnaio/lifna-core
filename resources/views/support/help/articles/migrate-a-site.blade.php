<p>Bring an existing Drupal site to Lifna on its own address, check it there, and move your domain last. Your current site keeps running until you change its
    DNS.</p>

<h2>Before you start</h2>
<ul>
    <li>The site's code is in a <a href="{{ route('support.help.show', 'connect-a-repository') }}">GitHub repository</a> and builds with
        <code>composer install</code>.
    </li>
    <li>It works on a <a href="{{ route('support.help.show', 'upgrade-php') }}">PHP version</a> Lifna offers.</li>
    <li>It runs on your computer in DDEV, with a recent copy of the database and files.</li>
    <li>You have a list of the API keys, cron jobs and email settings the current host provides.</li>
</ul>

<h2>Move the site</h2>
<ol>
    <li>Choose <strong>Migrate a site</strong> on the Sites page, then <strong>Connect a repository</strong>. Pick the server and the production branch.</li>
    <li>Add your API keys and settings under <strong>Settings</strong>, <strong>Variables and secrets</strong>.</li>
    <li>On the site's <strong>Export</strong> page (<strong>Settings</strong>, <strong>Export and delete</strong>, <strong>Export the site</strong>), the owner
        chooses <strong>Allow uploads for an hour</strong>. Then create a <strong>DDEV access token</strong> that can push.</li>
    <li>In your DDEV project, connect with the command shown and send the database and files:
        <pre tabindex="0"><code>ddev add-on get lifnaio/ddev-lifna
ddev restart
ddev lifna connect --site=my-site --environment=main
ddev push lifna --environment=LIFNA_CONFIRM_PUSH=my-site/main</code></pre>
    </li>
    <li>Look the site over on its Lifna address. Sign in, check images and forms, and read the logs under <strong>Monitoring</strong>.</li>
</ol>
<p>Lifna backs up the environment before a push, and puts the backup back if the import fails. Private files don't travel with a push, so
    <a href="{{ route('support.create') }}">ask support</a> if your site uses them.
</p>

<h2>Switch over</h2>
<ol>
    <li>Stop editing the old site, then pull its latest database and files into DDEV and push once more.</li>
    <li>Set up <a href="{{ route('support.help.show', 'email-delivery') }}">email</a>, and check <a href="{{ route('support.help.show', 'workers') }}">scheduled
            jobs</a>.</li>
    <li><a href="{{ route('support.help.show', 'domains-and-ssl') }}">Add your domain</a> and change its DNS records.</li>
    <li>Keep the old host until you have seen the new site working on your own domain for a few days.</li>
</ol>
<p>A day before, lower the <abbr title="time to live">TTL</abbr> on your DNS records so the change spreads faster.</p>
