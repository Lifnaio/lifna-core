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
    <li>Prepare a <strong>Lifna local dev kit</strong> export and download it.</li>
    <li>Unpack it and run <code>./lifna-local-setup.sh</code> to create a DDEV project with the site's code, database and files.</li>
    <li>From then on, run <code>ddev pull lifna</code> to fetch the latest database and files.</li>
</ol>
<p>To link an existing DDEV project instead, create a <strong>DDEV access token</strong> on the Export page, choose what it can do, and run the <code>ddev lifna
        connect</code> command it shows. The token is shown once and lasts 90 days.</p>
<p>The <a href="{{ route('support.help.show', 'cli') }}">lifna command-line tool</a> can also pull a database or files without a full export.</p>
