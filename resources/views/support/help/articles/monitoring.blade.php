<p>Open <strong>Monitoring</strong> in the site sidebar to see errors, slow pages, downtime and logs. There is nothing to install in Drupal. Pick the
    environment
    at the top.</p>

<h2>Errors</h2>
<p>Repeats of the same PHP error are grouped into one issue. Open an issue to see where in the code it happened, how many people it affected and which commit
    it first appeared in.</p>
<ul>
    <li><strong>Resolve</strong> it once you have fixed it. If it happens again, it opens again.</li>
    <li><strong>Ignore</strong> it if it doesn't matter.</li>
    <li><strong>Reopen</strong> it at any time.</li>
</ul>

<h2>Performance</h2>
<p>See how long pages take to answer, how many requests the site gets and how many fail. The median is a typical page. The p95 is slower than 95 in every 100
    requests, so it shows the bad moments. The lists of slowest and busiest pages show what to improve first.</p>
<p>If pages are slow for signed-in visitors, try turning on <a href="{{ route('docs.guides.show', 'site-services') }}">Valkey</a>.</p>

<h2>Uptime</h2>
<p>Lifna opens Production from outside about once a minute. After two failed checks in a row it emails the site's owner, and it emails again when the site is
    back. Pages shown while a deploy is running don't count as downtime. The page lists each incident and how long it lasted.</p>
<p>Uptime is only checked on Production.</p>

<h2>Logs</h2>
<p>Read Drupal's own log, web requests, PHP errors, cron and deploys in one place. See <a
        href="{{ route('docs.guides.show', 'shell-database-and-logs') }}">Console, database and logs</a>.</p>

<h2>Send logs to Logz.io</h2>
<ol>
    <li>In the site's <strong>Settings</strong>, open <strong>Integrations</strong> and find <strong>Log shipping</strong>.</li>
    <li>Enter your Logz.io token, its region and the lowest level to send.</li>
    <li>Save, then choose <strong>Send test log</strong> and look for it in Logz.io.</li>
</ol>
<p>Saving restarts the site's environments. IP addresses and query strings are never sent.</p>

<h2>Get told when something breaks</h2>
<p>Turn on push notifications for your phone or computer under <strong>Account</strong>, <strong>Notifications</strong>. See <a
        href="{{ route('docs.guides.show', 'account-and-sign-in') }}">Your account and signing in</a>. Errors and performance figures are kept for 30 days.</p>
