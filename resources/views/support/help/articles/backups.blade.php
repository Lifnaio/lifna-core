<p>Backups hold a copy of an environment's database and public files. Find them on the environment's <strong>Backups</strong> tab.</p>

<h2>When backups are taken</h2>
<ul>
    <li><strong>Production</strong> is backed up automatically every day at 02:00 UTC.</li>
    <li>On paid sites, production is also backed up just before each deploy.</li>
    <li>Choose <strong>Back up now</strong> on any environment, for example before a big change.</li>
</ul>
<p>Older backups are removed automatically. The <strong>Expires</strong> column shows when each one will go.</p>

<h2>Download a backup</h2>
<p>Each finished backup has a <strong>DB</strong> link for the database (<code>.sql.gz</code>) and a <strong>Files</strong> link for public files
    (<code>.tar.gz</code>).</p>

<h2>Restore a backup</h2>
<ol>
    <li>Choose <strong>Restore</strong> beside the backup.</li>
    <li>Check the details and choose <strong>Yes, restore</strong>.</li>
</ol>
<p>Restoring replaces the environment's current database and files with the backup's. Anything added since is lost, so back up first if you might need it. If
    you're unsure, try the restore on a test environment first.</p>
