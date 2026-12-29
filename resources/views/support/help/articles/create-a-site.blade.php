@php $domain = config('lifna.pod.domain') ?: config('lifna.domain'); @endphp
<p>A site is one Drupal project. Lifna gives it a production environment, a free <code>{{ $domain }}</code> address, deploys, backups and security
    updates.</p>

<h2>Create it</h2>
<ol>
    <li>On the <strong>Sites</strong> page, choose <strong>New site</strong>.</li>
    <li>Choose what to build:
        <dl>
            <dt>Drupal CMS</dt>
            <dd>The recommended start: Drupal with ready-made recipes for common site features.</dd>
            <dt>Commerce Kickstart</dt>
            <dd>A Drupal Commerce starter for an online shop.</dd>
            <dt>Drupal core</dt>
            <dd>Plain Drupal 11, to build from scratch.</dd>
            <dt>Import from GitHub</dt>
            <dd>A Drupal project you already have in a GitHub repository.</dd>
        </dl>
    </li>
    <li>Choose where it runs. Every site runs on one of your <a href="{{ route('docs.guides.show', 'servers') }}">servers</a>, and several sites can share
        one. No server yet? Choose <strong>Add a server</strong>. Lifna keeps what you have filled in.</li>
    <li>Give it a name. Lifna makes the address from it, such as <code>acme-website.{{ $domain }}</code>.</li>
    <li>Review the choices and the cost. To pick a different PHP version or branch names, open <strong>Change PHP or branches</strong>. New sites start on PHP
        {{ config('lifna.default_php_version') }}, and you can <a href="{{ route('docs.guides.show', 'upgrade-php') }}">change it later</a>.</li>
    <li>Choose <strong>Create site</strong> and wait while Lifna builds it.</li>
</ol>

<h2>Finish installing Drupal</h2>
<p>When the site is ready, choose <strong>Open installer</strong> and complete Drupal's own setup steps. Until you do, visitors see the setup page. If the
    installer gets stuck, choose <strong>Start over</strong> to empty the database and begin again.</p>
<p>An imported site needs its database. Install Drupal in the browser for an empty site, or <a href="{{ route('docs.guides.show', 'migrate-a-site') }}">bring
        the database and files from your current host</a>.</p>

<h2>Import from GitHub</h2>
<ol>
    <li>Choose <strong>Import from GitHub</strong>, then <strong>Connect GitHub</strong> if you haven't already. Lifna can only use the repositories its GitHub
        App is installed on.</li>
    <li>Pick the <strong>Repository</strong> and the <strong>Production branch</strong>, usually <code>main</code>. The <strong>Test branch</strong> is usually
        <code>develop</code>.
    </li>
    <li>Carry on with the steps above. Lifna deploys the site from the repository from then on.</li>
</ol>
<p>Check first that the project builds with Composer and runs locally. The <a href="{{ route('docs.setting-up-a-site') }}#get-a-site-ready-locally">setup
        guide</a> has a checklist. Is the code on GitLab? See <a href="{{ route('docs.guides.show', 'connect-a-repository') }}#gitlab">how to use a GitLab
        project</a>.</p>

<h2>What to do next</h2>
<ol>
    <li><a href="{{ route('docs.guides.show', 'connect-a-repository') }}">Create a repository and connect it</a>, so your code is kept in Git.</li>
    <li><a href="{{ route('docs.guides.show', 'environments') }}">Create a test environment</a>, so you can try changes away from the live site.</li>
    <li>Turn on <a href="{{ route('docs.guides.show', 'site-services') }}">services</a> such as caching or search.</li>
    <li>Set up <a href="{{ route('docs.guides.show', 'email-delivery') }}">email</a>.</li>
    <li><a href="{{ route('docs.guides.show', 'domains-and-ssl') }}">Add your domain</a> when you are ready to go live.</li>
</ol>

<h2>Delete a site</h2>
<p>In the site's <strong>Settings</strong>, open <strong>Export and delete</strong> and choose <strong>Delete this site</strong>. Type the site's name to
    confirm. It starts straight away,
    removes every environment and can't be undone, so <a href="{{ route('docs.guides.show', 'exports-and-local-development') }}">export</a> anything you want
    to
    keep first.</p>
