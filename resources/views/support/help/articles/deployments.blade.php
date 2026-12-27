<p>A deploy builds the environment's branch and applies it to the running site. Only one deploy runs at a time for each environment.</p>

<h2>What starts a deploy</h2>
<ul>
    <li><strong>A push to the branch.</strong> On an environment set to <strong>On every push</strong>, it goes live straight away. On a <strong>Manual</strong>
        one, pushes wait until someone releases them.</li>
    <li><strong>The Deploy button</strong> on the environment page. A deploy you start yourself always runs, whatever the setting.</li>
</ul>
<p>Production environments default to Manual, so nothing reaches your live site until you say so. When changes are waiting, the environment shows how many are
    ready. Open <strong>Deployments</strong> and choose <strong>Release to Production</strong> to release the newest one. It includes the older changes, so
    those show as <strong>Replaced</strong> rather than deploying one by one.</p>
<p>Change this on the environment's page, under <strong>Environment settings</strong>, <strong>Releases</strong>.</p>

<h2>What runs during a deploy</h2>
<ol>
    <li>Lifna fetches the latest commit from GitHub.</li>
    <li>It checks that your packages work with the environment's PHP version, and stops here if they don't.</li>
    <li>On a paid production site, it takes a backup first.</li>
    <li>It runs the <strong>build commands</strong>. By default that's <code>composer install --no-dev --optimize-autoloader</code> with a few more flags for
        speed.</li>
    <li>It runs the <strong>deploy commands</strong>. By default: <code>drush updb -y</code>, <code>drush cim -y</code> (skipped while <code>config/sync</code>
        is empty) and <code>drush cr</code>.</li>
    <li>It checks the site responds.</li>
</ol>
<p>Change the commands in the site's <strong>Settings</strong>, under <strong>Build and deploy</strong>. A test or preview environment can use Production's
    commands or its own, separately for build and for deploy. That never changes when it releases or which variables it gets. Each line runs on its own. Lines
    starting with <code>#</code> are comments. The first line that fails stops the deploy. <strong>Restore defaults</strong> puts Lifna's commands back.</p>

<h2>When a deploy fails</h2>
<p>Open <strong>Deployments</strong> in the site sidebar and open the failed one. Its log opens at the line that stopped it. If the build fails, Lifna puts the
    previous code back and the live site stays as it was. Common causes:</p>
<ul>
    <li>A PHP version that doesn't match: see <a href="{{ route('support.help.show', 'upgrade-php') }}">Upgrade PHP</a>.</li>
    <li>A Composer error: run <code>composer install</code> locally and commit the updated <code>composer.lock</code>.</li>
    <li>A missing setting: check the <a href="{{ route('support.help.show', 'environment-variables') }}">environment variables</a>.</li>
    <li>A failed database update or config import: run the same Drush command from the <a
            href="{{ route('support.help.show', 'shell-database-and-logs') }}">console</a> to see the full error.</li>
</ul>
<p>Once you have fixed it, choose <strong>Deploy again</strong> on the failed deploy, or push the fix.</p>
<p>There's no one-click rollback. To undo a change, revert it in Git and deploy, or <a href="{{ route('support.help.show', 'backups') }}">restore a backup</a>.
</p>
