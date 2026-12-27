<p>Each environment runs its own PHP version, so you can try a new one on Test while Production stays where it is. Move Production once Test works.</p>

<h2>Which version to use</h2>
<dl>
    <dt>PHP 8.5</dt>
    <dd>The newest version. Drupal 12 needs it. Drupal 11 works with it from 11.3.</dd>
    <dt>PHP 8.4</dt>
    <dd>What new sites start on. Drupal 11 works with it, and so do Drupal 10.5 and 10.6.</dd>
    <dt>PHP 8.3</dt>
    <dd>Only for sites already using it. Once an environment leaves 8.3, it can't go back.</dd>
</dl>
<p>Drupal keeps the <a href="https://www.drupal.org/docs/getting-started/system-requirements/php-requirements" target="_blank" rel="noopener">full list of PHP
        versions for each Drupal release</a>. The site's <strong>Security</strong> page shows when your versions of PHP, Drupal and the database stop getting
    security fixes.</p>

<h2>1. Check your code</h2>
<p>In your local copy of the site, ask Composer what would stop the upgrade. Use the version you are moving to:</p>
<pre tabindex="0"><code>composer why-not php 8.5</code></pre>
<p>If it lists a package, update that package first. Then run the site on the new version locally. With DDEV:</p>
<pre tabindex="0"><code>ddev config --php-version=8.5
ddev restart
ddev composer update
ddev drush updb -y
ddev drush cr</code></pre>
<p>Try the main pages and forms, then commit the updated <code>composer.lock</code>. Updating packages this way can bring in other changes, so read what changed
    before you commit.</p>

<h2>2. Try it on Test</h2>
<ol>
    <li>Open <strong>Environments</strong> and choose Test. No Test yet? Choose <strong>Create Test</strong>. It starts as a copy of Production on the same PHP
        version.</li>
    <li>Under <strong>Environment settings</strong>, find <strong>PHP version</strong> and pick the new one.</li>
    <li>Confirm with <strong>Switch to PHP</strong>. Only this environment restarts.</li>
    <li>Deploy the branch with your updated code to Test.</li>
    <li>Sign in, save some content, send a form and run cron. Then open <strong>Monitoring</strong> and check <strong>Errors</strong> and
        <strong>Logs</strong> for anything new.
    </li>
</ol>

<h2>3. Move Production</h2>
<ol>
    <li>Pick a quiet time, because the site restarts.</li>
    <li>Open <strong>Backups</strong>, choose Production and then <strong>Back up now</strong>.</li>
    <li>Release code that works on both versions first, if you can.</li>
    <li>Open Production's page and change <strong>PHP version</strong> under <strong>Environment settings</strong>.</li>
    <li>Open the site and check <strong>Monitoring</strong> again.</li>
</ol>
<p>Production's version is also the one new environments and exports start from.</p>

<h2>Change every environment at once</h2>
<p>In the site's <strong>Settings</strong>, open <strong>Services</strong>. The PHP version you pick there moves every environment, Production included, and
    restarts them all. It suits a small site you have already tested locally.</p>

<h2>If something goes wrong</h2>
<ul>
    <li><strong>The site shows an error after the switch.</strong> Switch back to the version you came from in the same place, unless it was 8.3. Then read the
        <strong>Error</strong> log under <strong>Monitoring</strong>, <strong>Logs</strong>.
    </li>
    <li><strong>A deploy stops at the PHP check.</strong> Your <code>composer.lock</code> needs a different PHP version from the one the environment runs. Lifna
        stops before it touches the site. Change the environment's version, or update the lock file.</li>
    <li><strong>A module doesn't support the new version.</strong> Update or replace it before you move Production.</li>
</ul>
<p><a href="{{ route('docs.php') }}">PHP on Lifna</a> lists the extensions and limits each version comes with.</p>
