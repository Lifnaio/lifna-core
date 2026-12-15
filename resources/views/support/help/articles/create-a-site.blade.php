<p>A site is one Drupal project. Lifna gives every site a production environment, a free <code>lifna.io</code> address, Git-managed code, deploys, backups and
    security updates. A new site is usually running in a minute or two.</p>

<h2>Choose a starting point</h2>
<p>From the dashboard, choose <strong>New site</strong>, then pick one of these:</p>
<dl>
    <dt>Drupal CMS</dt>
    <dd>The recommended start: Drupal with ready-made recipes for common site features.</dd>
    <dt>Commerce Kickstart</dt>
    <dd>A Drupal Commerce starter for an online store.</dd>
    <dt>Drupal core</dt>
    <dd>Drupal's recommended project with the standard profile, to build from scratch.</dd>
    <dt>Import from GitHub</dt>
    <dd>An existing Drupal project in a GitHub repository.</dd>
</dl>

<h2>Name the site and pick PHP</h2>
<ol>
    <li>Enter a <strong>Site name</strong>. Lifna makes the site address from it, such as <code>my-site.lifna.io</code>.</li>
    <li>Choose a <strong>PHP version</strong>. You can change it later in the site's settings.</li>
    <li>Choose <strong>Create site</strong>.</li>
</ol>

<h2>Import an existing project</h2>
<ol>
    <li>Choose <strong>Import from GitHub</strong>, then <strong>Connect GitHub</strong> if you haven't already. Lifna only sees the repositories you install
        its GitHub App on.</li>
    <li>Pick the <strong>Repository</strong>, then the <strong>Production branch</strong> (usually <code>main</code>) and a <strong>Test branch</strong>
        (usually <code>develop</code>).</li>
    <li>Choose <strong>Create site</strong>. Lifna adds a webhook to the repository so pushes can deploy.</li>
</ol>
<p>Before importing, check the project builds with Composer and runs locally. The <a href="{{ route('docs.setting-up-a-site') }}#get-a-site-ready-locally">setup
        guide</a> has a checklist, and <a href="{{ route('docs.php') }}">PHP on Lifna</a> lists the supported versions.</p>

<h2>Finish installing Drupal</h2>
<p>A new site opens with <strong>Finish the Drupal installer first</strong>. Choose <strong>Open installer</strong> and complete Drupal's install steps. An
    imported site needs a database: either install Drupal in the browser, or bring your database across from your current host.</p>

<h2>Delete a site</h2>
<p>On the site page, scroll to the <strong>Danger zone</strong> and choose <strong>Delete this site</strong>. This removes every environment and can't be
    undone, so <a href="{{ route('support.help.show', 'exports-and-local-development') }}">export</a> anything you want to keep first.</p>
