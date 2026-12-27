<p>Export a copy of a site to keep, to move it, or to work on it locally with DDEV. Choose <strong>Export</strong> in the site sidebar.</p>

<h2>Export a site</h2>
<ol>
    <li>Choose the environment to export.</li>
    <li>Choose what to include: a <strong>Lifna local dev kit</strong>, the <strong>Complete site</strong>, the <strong>Database only</strong>, <strong>Public
            files only</strong>, or the <strong>Source code</strong>.</li>
    <li>Confirm you understand the export may contain personal data, and choose <strong>Prepare export</strong>.</li>
</ol>
<p>Lifna emails you when the export is ready. Exports are encrypted, kept for 7 days and only downloadable by you. Download links last ten minutes, so reopen
    the page for a fresh link. Private files, secrets and settings files are never included.</p>

<h2>Work locally with DDEV</h2>
<ol>
    <li>Clone the site's repository and open it with DDEV. No repository? Prepare a <strong>Lifna local dev kit</strong> export, unpack it and run
        <code>./lifna-local-setup.sh</code>.
    </li>
    <li>In the project, run <code>ddev add-on get lifnaio/ddev-lifna</code>.</li>
    <li>Create a <strong>DDEV access token</strong> on the Export page, choose what it can do, and run the <code>ddev lifna connect</code> command it shows.
        The token is shown once and lasts 90 days.</li>
    <li>Run <code>ddev pull lifna</code> whenever you want a fresh database and files.</li>
</ol>
<p>A database pulled from production has personal data removed before it leaves Lifna: email addresses, passwords, sessions, logs and form submissions.
    Private files are never copied. Code travels through Git, never through DDEV.</p>

<h2>Send a database and files to Lifna</h2>
<p>Run <code>ddev push lifna</code> with a token that is allowed to push. Lifna takes a backup, checks the upload, imports it and checks that Drupal starts. If
    anything fails, it puts the backup back. If your connection drops, run the command again and it carries on where it stopped.</p>
<p>Production is locked. The site's owner can allow uploads for an hour under <strong>Uploads to production</strong> on the Export page, for example when moving
    a site in.</p>
<p>The <a href="{{ route('support.help.show', 'cli') }}">lifna command-line tool</a> can also pull a database or files without a full export.</p>
