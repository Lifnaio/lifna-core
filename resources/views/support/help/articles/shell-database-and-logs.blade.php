<p>Lifna has tools for looking inside the running site, with nothing to install.</p>

<h2>Console</h2>
<p>Open the environment, then choose <strong>Console</strong> under <strong>Tools</strong>. It opens in a popup. What you get depends on the server:</p>
<ul>
    <li><strong>One command at a time.</strong> Type a command such as <code>drush status</code> or <code>composer outdated --direct</code> and press
        Enter. It runs in the project folder for up to 15 minutes, then shows its output. It can't answer questions, so add <code>-y</code> where
        a command asks. The up arrow brings back earlier commands.
    </li>
    <li><strong>A live terminal.</strong> Where the server supports it, it starts a terminal in the site's container, with shortcut
        buttons for common commands.</li>
</ul>
<p>Production asks you to confirm first. The activity log records what was run, with secrets removed. There is no SSH access.</p>
<p>Prefer your own terminal? Where the live terminal is available, you can use the <a href="{{ route('docs.guides.show', 'cli') }}">lifna command-line tool</a>.
</p>

<h2>Database</h2>
<p><strong>Database console</strong>, under <strong>Tools</strong> on the environment's page, opens in a popup and runs SQL against the environment's database.
    Start from one of the
    <strong>Common
        queries</strong> or write your own, then
    choose <strong>Run query</strong> (or press Ctrl or Cmd and Enter). Queries that change data ask you to confirm, and every query is recorded in the activity
    log.
</p>

<h2>Logs</h2>
<p>Open <strong>Monitoring</strong> in the site sidebar, then <strong>Logs</strong>, for Drupal's latest log entries, grouped so repeated errors show once with
    a count. Start here when a page shows an error.
</p>
<p>Switch logs at the top of the page:</p>
<ul>
    <li><strong>Access</strong> lists every request the web server answered, from <code>/var/log/lifna/access.log</code>.</li>
    <li><strong>Error</strong> holds web server and PHP errors, including fatals Drupal never got to log, from <code>/var/log/lifna/error.log</code>.</li>
    <li><strong>Cron</strong> shows the last run of each scheduled job, with its output.</li>
    <li><strong>Deploy</strong> shows the log of the latest deploy.</li>
</ul>
<p>The access and error logs are also in the container, so you can <code>tail -f</code> them from the console.</p>

<h2>Other tools</h2>
<ul>
    <li><strong>Admin login</strong>, at the top of the environment's page, signs you in to Drupal as an administrator with a one-time link.</li>
    <li><strong>Run cron now</strong>, in the menu beside it, runs Drupal cron.</li>
    <li><strong>Clear caches</strong>, in the same menu and on the Logs page, rebuilds Drupal's caches.</li>
</ul>
