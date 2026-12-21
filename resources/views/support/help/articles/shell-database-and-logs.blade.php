<p>Each environment page has tools for looking inside the running site, with nothing to install.</p>

<h2>Console</h2>
<p>On the environment's <strong>Overview</strong>, under <strong>Tools</strong>, choose <strong>Console</strong> for a terminal in the site's container.
    Shortcut
    buttons run common commands such as <code>drush cr</code>, <code>drush status</code> and <code>drush updb</code>. Production asks you to confirm first.
    Sessions are logged, with secrets removed from the history.</p>
<p>Prefer your own terminal? Use the <a href="{{ route('support.help.show', 'cli') }}">lifna command-line tool</a>.</p>

<h2>Database</h2>
<p>The <strong>Database</strong> tab runs SQL against the environment's database. Start from one of the <strong>Common queries</strong> or write your own, then
    choose <strong>Run query</strong> (or press Ctrl or Cmd and Enter). Queries that change data ask you to confirm, and every query is recorded in the activity
    log.</p>

<h2>Logs</h2>
<p>The <strong>Logs</strong> tab shows Drupal's latest log entries, grouped so repeated errors show once with a count. Start here when a page shows an error.
</p>
<p>Switch logs at the top of the tab:</p>
<ul>
    <li><strong>Access</strong> lists every request the web server answered, from <code>/var/log/lifna/access.log</code>.</li>
    <li><strong>Error</strong> holds web server and PHP errors, including fatals Drupal never got to log, from <code>/var/log/lifna/error.log</code>.</li>
    <li><strong>Cron</strong> shows the last run of each scheduled job, with its output.</li>
    <li><strong>Deploy</strong> shows the log of the latest deploy.</li>
</ul>
<p>The access and error logs are also in the container, so you can <code>tail -f</code> them from the console.</p>

<h2>Other tools</h2>
<ul>
    <li><strong>Admin login</strong> signs you in to Drupal as an administrator with a one-time link.</li>
    <li><strong>Run cron</strong> runs Drupal cron now.</li>
    <li><strong>Clear caches</strong>, at the top of the page, rebuilds Drupal's caches.</li>
</ul>
