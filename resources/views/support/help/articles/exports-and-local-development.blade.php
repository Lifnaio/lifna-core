<p>Export a copy of a site to keep, to move it, or to work on it locally with DDEV. Open the site and choose
    <strong>Data and local development</strong> in the sidebar. It has three tabs: DDEV, Import and Export.
</p>

<h2>Export a site</h2>
<ol>
    <li>Open <strong>Export</strong> and choose the environment.</li>
    <li>Choose what to include: the <strong>Complete site</strong>, the <strong>Database</strong> or the <strong>Public files</strong>. <strong>More
            choices</strong> has a <strong>Local dev kit</strong> that runs the site in DDEV, and the <strong>Code</strong>. An option marked <strong>Waiting
            for a server
            update</strong> becomes available once Lifna has updated the server the site runs on.
    </li>
    <li>Confirm you understand the export may contain personal data, and choose <strong>Prepare export</strong>.</li>
</ol>
<p>Lifna emails you when the export is ready. Exports are encrypted, kept for 7 days and only downloadable by you. Download links last ten minutes, so reopen
    the page for a fresh link. Private files, secrets and settings files are never included. The <strong>Complete site</strong>
    and <strong>Database</strong> exports keep the personal data in the database. A <strong>Local dev kit</strong> of production has it removed, the same as
    <code>ddev pull lifna</code>.
</p>

<h2>Work locally with DDEV</h2>
<ol>
    <li>Clone the site's repository and open it with DDEV. No repository? <a href="{{ route('docs.guides.show', 'connect-a-repository') }}">Connect one</a>
        first, and Lifna puts the site's code in it.</li>
    <li>In the project, run <code>ddev add-on get lifnaio/ddev-lifna</code>, then <code>ddev restart</code>.</li>
    <li>On the <strong>DDEV</strong> tab, create an access token and run the <code>ddev lifna connect</code> command it shows. The token is shown once and can
        only pull unless you allow more.</li>
    <li>Run <code>ddev lifna status</code>. The tab says <strong>Connected</strong> once Lifna has heard from your project.</li>
    <li>Run <code>ddev pull lifna</code> whenever you want a fresh database and files. It replaces the ones in your project.</li>
</ol>
<p>A database pulled from production has personal data removed before it leaves Lifna: email addresses, passwords, sessions, logs and form submissions.
    Private files are never copied. Code travels through Git, never through DDEV.</p>

<h2>Send a database and files to Lifna</h2>
<p>Allow your project to push on the <strong>Import</strong> or <strong>DDEV</strong> tab, then run <code>ddev push lifna</code>. Lifna takes a backup, checks
    the upload, imports it and checks that Drupal starts. If
    anything fails, it puts the backup back. If your connection drops, run the command again and it carries on where it stopped.</p>
<p>Production is locked. The site's owner can allow uploads for an hour on the <strong>Import</strong> tab, for example when moving
    a site in.</p>
<p>The <a href="{{ route('docs.guides.show', 'cli') }}">lifna command-line tool</a> can also pull a database or files without a full export.</p>
