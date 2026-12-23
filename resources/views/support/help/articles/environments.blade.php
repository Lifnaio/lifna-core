<p>Each environment is a running copy of the site, built from one Git branch, with its own database, files and address. Production is the root, and test and
    preview environments branch from it.</p>

<dl>
    <dt>Production <span class="text-fg-muted">(badge PROD)</span></dt>
    <dd>The live site, built from the production branch, at <code>your-site.lifna.io</code> or your own domain.</dd>
    <dt>Development <span class="text-fg-muted">(badge TEST)</span></dt>
    <dd>A test environment for the <code>develop</code> branch, at <code>develop.your-site.lifna.io</code>.</dd>
    <dt>Preview <span class="text-fg-muted">(badge PREVIEW)</span></dt>
    <dd>One per feature branch, at <code>branch-name.your-site.lifna.io</code>. Lifna removes a preview automatically when its pull request is merged.</dd>
</dl>

<h2>Add an environment</h2>
<ol>
    <li>Open <strong>Environments</strong> in the site sidebar.</li>
    <li>Choose <strong>Add environment</strong>. Pick the <strong>Branch</strong> and which environment to <strong>copy data from</strong>.
    </li>
    <li>Branches on GitHub that aren't running yet are listed below the others. Choose <strong>Activate</strong> beside one to start it.</li>
</ol>
<p>A new environment starts as a full copy of production's code, database and files. Lifna scrubs personal data from the copy automatically. Each site can have
    up to 5 test and preview environments, and each branch can run in only one environment. Delete one to free a slot.</p>

<h2>Copy data between environments</h2>
<p>On an environment's page, use <strong>Copy data</strong>. Pick the source environment and what to copy: code, database and files, just
    the database and files, or just the code. Copying from production asks you to confirm, because it can bring personal data with it.</p>

<h2>Environment settings</h2>
<p><strong>Environment settings</strong>, further down its page, controls how it deploys and runs:</p>
<ul>
    <li><strong>Releases</strong>: on every push, or by hand. See <a href="{{ route('support.help.show', 'deployments') }}">Deploys</a>.</li>
    <li><strong>Copied from</strong>: the environment it takes commands and variables from.</li>
    <li><strong>PHP version</strong>, and a custom domain for test environments.</li>
    <li>Variables, workers, jobs and commands are in the site's <strong>Settings</strong>, where you pick the environment.</li>
    <li><strong>Remove personal data</strong> scrubs its database, and <strong>Delete</strong> removes the environment. Production
        can't be deleted.</li>
</ul>
