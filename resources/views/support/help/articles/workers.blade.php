<p>Workers run alongside an environment to process Drupal queues, run scheduled commands, or keep a long-running process going. They are in the site's
    <strong>Settings</strong>, under <strong>Workers and jobs</strong>, where you pick the environment.
</p>

<p>Scheduled jobs run on every server. Workers and custom processes don't run on every server yet: where they can't, the page says <strong>This server does not
        run
        workers yet</strong>. Use a scheduled job there instead, such as <code>drush queue:run</code> every few minutes.</p>

<h2>Kinds of worker</h2>
<dl>
    <dt>Queue worker</dt>
    <dd>Runs <code>drush queue:run</code> for the queues you name. Set a time limit per run (60 seconds by default), how long to wait before restarting, and how
        many processes to run.</dd>
    <dt>Scheduled job</dt>
    <dd>Runs a command at set times, in UTC unless you pick another time zone under <strong>Advanced</strong>. A job won't start again while its last run is
        still going. Open a job to read the output of its last 50 runs, or choose <strong>Run now</strong>.</dd>
    <dt>Custom process</dt>
    <dd>Any long-running command, restarted if it stops.</dd>
</dl>

<h2>Add a worker or a job</h2>
<ol>
    <li>In the site's <strong>Settings</strong>, open <strong>Workers and jobs</strong> and choose <strong>Add worker</strong> or <strong>Add scheduled
            job</strong>.</li>
    <li>Pick a starting point and check <strong>What will run</strong>. The usual settings suit most sites; the rest are under <strong>Advanced</strong>.</li>
    <li>To stop one for a while, choose <strong>Pause</strong> in its menu. Open a worker to read its log.</li>
</ol>
<p>Each process runs in its own container with the environment's code and variables. Workers restart after every successful deploy, so they always run the
    latest code. An environment can have up to 20 workers and jobs, and up to 10 processes in total.</p>

<h2>Drupal cron</h2>
<p>Lifna runs <code>drush cron</code> on Production every 15 minutes, and only there. Add a scheduled job if Test needs cron. If you add your own scheduled job
    that runs cron, Lifna leaves cron to that job instead.
    An environment can have only one job running Drupal cron at a time.
</p>
