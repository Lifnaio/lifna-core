<p>Workers run alongside an environment to process Drupal queues, run scheduled commands, or keep a long-running process going. Open the environment's
    <strong>Settings</strong> tab, then <strong>Workers and scheduled jobs</strong>, <strong>Configure</strong>.
</p>

<h2>Kinds of worker</h2>
<dl>
    <dt>Queue worker</dt>
    <dd>Runs <code>drush queue:run</code> for the queues you name. Set a time limit per run (60 seconds by default), how long to wait before restarting, and how
        many processes to run.</dd>
    <dt>Scheduled job</dt>
    <dd>Runs a command on a cron schedule in UTC, such as <code>*/15 * * * *</code> for every 15 minutes. A job won't start again while its last run is still
        going, and the last run's output is shown on the page.</dd>
    <dt>Custom process</dt>
    <dd>Any long-running command, restarted if it stops.</dd>
</dl>

<h2>Add a worker</h2>
<ol>
    <li>Under <strong>Add a worker or scheduled job</strong>, choose the kind and fill in its fields.</li>
    <li>Choose <strong>Add</strong>. Untick <strong>Enabled</strong> to pause one without removing it.</li>
</ol>
<p>Each process runs in its own container with the environment's code and variables. Workers restart after every successful deploy, so they always run the
    latest code. An environment can have up to 20 workers and jobs, and up to 10 processes in total.</p>

<h2>Drupal cron</h2>
<p>Lifna runs <code>drush cron</code> on production every 15 minutes. If you add your own scheduled job that runs cron, Lifna leaves cron to that job instead.
</p>
