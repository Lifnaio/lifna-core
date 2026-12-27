<p>Drupal 10 reached end of life on 11 December 2026. Sites still on it keep working, but new security problems in Drupal 10 no longer get fixed, so upgrade
    to Drupal 11 as soon as you can.</p>
<p>Lifna does not do this upgrade for you: modules, themes and custom code may need changes, so a person should test it. Do the work on a branch and try it
    in a test environment first.</p>

<h2>Before you start</h2>
<ul>
    <li>Update to the latest Drupal 10.6 release. You need at least Drupal 10.3.</li>
    <li>Use PHP 8.3 or later. You can change it under <strong>Services</strong> in the site's <strong>Settings</strong>.</li>
    <li>Install the <a href="https://www.drupal.org/project/upgrade_status" target="_blank" rel="noopener">Upgrade Status</a> module on a local or test copy. It
        lists
        the modules, themes and custom code that are not ready for Drupal 11.</li>
    <li>Update or replace everything it lists. Actions UI, Activity Tracker, Book, Forum, Statistics and Tour are no longer part of Drupal core, so uninstall
        them or add their contributed versions first.</li>
</ul>

<h2>Upgrade on a branch</h2>
<ol>
    <li>Create a branch, for example <code>drupal-11</code>, and <a href="{{ route('support.help.show', 'exports-and-local-development') }}">pull the site into
            DDEV</a> to work on it locally.</li>
    <li>Ask Composer for Drupal 11:
        <pre tabindex="0"><code>composer require 'drupal/core-recommended:^11' 'drupal/core-composer-scaffold:^11' 'drupal/core-project-message:^11' --no-update
composer config allow-plugins.symfony/runtime true
composer require drush/drush --no-update
composer update --dry-run</code></pre>
        If your <code>composer.json</code> also lists <code>drupal/core</code> or <code>drupal/core-dev</code>, remove the first and require <code>^11</code> of
        the second.
    </li>
    <li>If Composer reports a conflict, update or replace the package it names and try again. When the dry run is clean, run <code>composer update</code>.</li>
    <li>Run <code>drush updatedb</code>, then <code>drush config:export</code>, and check the site.</li>
    <li>Commit <code>composer.json</code>, <code>composer.lock</code> and any changed configuration, and push the branch.</li>
</ol>

<h2>Test it on Lifna</h2>
<ol>
    <li>Open <strong>Environments</strong> and choose <strong>Activate</strong> beside the branch to start a test environment with a copy of Production's data.
    </li>
    <li>Check the pages, forms, logins and editing screens that matter most, and read the Drupal logs.</li>
</ol>

<h2>Release it</h2>
<ol>
    <li>Choose <strong>Back up now</strong> on Production's <strong>Backups</strong> tab.</li>
    <li>Merge the branch and deploy Production.</li>
    <li>The end-of-life warning goes after the next security audit reads the new version. To check straight away, choose <strong>Run audit</strong> on the
        <strong>Security</strong> page.
    </li>
</ol>

<p>Drupal.org has the <a href="https://www.drupal.org/docs/upgrading-drupal/upgrading-drupal/how-to-upgrade-from-drupal-10-to-drupal-11" target="_blank"
        rel="noopener">full upgrade instructions</a>.</p>
