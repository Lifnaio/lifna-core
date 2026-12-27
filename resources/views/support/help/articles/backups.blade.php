<p>Backups hold a copy of an environment's database and public files, kept away from the server and checked after they are taken. Open <strong>Backups</strong>
    in the site sidebar and pick the environment.</p>

<h2>When backups are taken</h2>
<ul>
    <li><strong>Production</strong> is backed up automatically every day at 02:00 UTC.</li>
    <li>On paid sites, production is also backed up just before each deploy.</li>
    <li>Choose <strong>Back up now</strong> on any environment, for example before a big change.</li>
</ul>
<p>Lifna keeps {{ config('lifna.backup.retention.daily') }} daily, {{ config('lifna.backup.retention.weekly') }} weekly and
    {{ config('lifna.backup.retention.monthly') }} monthly backups. <strong>Kept until</strong> shows when each one goes. Your code isn't in a backup: it is in
    Git. Search indexes and queued messages aren't either.</p>

<h2>Download a backup</h2>
<p>Open the menu beside a backup and choose <strong>Download database</strong> (<code>.sql.gz</code>) or <strong>Download files</strong>
    (<code>.tar.gz</code>). A backup of Production holds real people's details, so look after it.</p>

<h2>Restore a backup</h2>
<ol>
    <li>Open the menu beside the backup and choose <strong>Restore to</strong> the environment it came from.</li>
    <li>Check the details and choose <strong>Restore</strong>.</li>
</ol>
<p>Restoring replaces the environment's current database and files with the backup's. Anything added since is lost, though Lifna takes a backup of the current
    state first so you can go back.</p>
<p><strong>Restore to Test</strong> doesn't work on every server yet. To look inside an older backup safely, download it and open it in DDEV with
    <code>ddev import-db</code> and <code>ddev import-files</code>. To put today's Production data on Test, use <a
        href="{{ route('support.help.show', 'environments') }}">Copy data</a>.
</p>
