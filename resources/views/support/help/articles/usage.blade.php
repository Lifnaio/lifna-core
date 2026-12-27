<p>Open <strong>Usage</strong> in the site sidebar to see how much a site is used and how much room it takes.</p>
<dl>
    <dt>Visitors and bandwidth</dt>
    <dd>How many people came, and how much data was sent to them, over the dates you pick.</dd>
    <dt>Storage</dt>
    <dd>The size of the database and uploaded files. It is measured about once an hour.</dd>
    <dt>Deployments</dt>
    <dd>How often the site was deployed.</dd>
</dl>
<p>Sites on your own servers have no visitor or bandwidth limit from Lifna. The limit is what the server can cope with, so the page links to that server's
    capacity. Sites on the earlier per-site plan show their allowance instead.</p>

<h2>Free up space</h2>
<ul>
    <li>Delete preview environments you have finished with. Each has its own copy of the database and files.</li>
    <li>Look for old uploads and unused images in Drupal.</li>
    <li>Clear old rows from large database tables. Drupal's own log is a common one: lower <strong>Database log messages to keep</strong> in Drupal under
        Configuration, Logging and errors.</li>
</ul>

<h2>Workspace usage and costs</h2>
<p><a href="{{ route('workspace.usage') }}">Usage and billing</a> in the main sidebar covers every site and server in the workspace. See <a
        href="{{ route('support.help.show', 'billing') }}">Plans and billing</a>.</p>
