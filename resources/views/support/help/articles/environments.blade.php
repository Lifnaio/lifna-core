<p>Each environment is a running copy of the site, built from one Git branch, with its own database, files and address. Production is the root, and test and
    preview environments branch from it.</p>

<dl>
    <dt>Production <span class="text-slate-500">(badge PROD)</span></dt>
    <dd>The live site, built from the production branch, at <code>your-site.lifna.io</code> or your own domain.</dd>
    <dt>Development <span class="text-slate-500">(badge TEST)</span></dt>
    <dd>A test environment for the <code>develop</code> branch, at <code>develop.your-site.lifna.io</code>.</dd>
    <dt>Preview <span class="text-slate-500">(badge PREVIEW)</span></dt>
    <dd>One per feature branch, at <code>branch-name.your-site.lifna.io</code>. Lifna removes a preview automatically when its pull request is merged.</dd>
</dl>

<h2>Add an environment</h2>
<ol>
    <li>Open the site. The <strong>Environment tree</strong> shows every environment and how they branch.</li>
    <li>Choose <strong>Add environment</strong>. Pick the <strong>Branch</strong> and the <strong>Source environment</strong> to copy from, then choose
        <strong>Add</strong>.
    </li>
    <li>Branches on GitHub that aren't running yet are listed under the tree. Choose <strong>Activate</strong> beside one to start it.</li>
</ol>
<p>A new environment starts as a full copy of production's code, database and files. Lifna scrubs personal data from the copy automatically. Each site can have
    up to 5 test and preview environments, and each branch can run in only one environment. Delete one to free a slot.</p>

<h2>Copy data between environments</h2>
<p>On an environment's <strong>Overview</strong>, use <strong>Clone data</strong>. Pick the source environment and what to copy: code, database and files, just
    the database and files, or just the code. Copying from production asks you to confirm, because it can bring personal data with it.</p>

<h2>Environment settings</h2>
<p>The <strong>Settings</strong> tab controls how an environment deploys and runs:</p>
<ul>
    <li><strong>Deploys</strong>: Automatic or Manual. See <a href="{{ route('support.help.show', 'deployments') }}">Deploys</a>.</li>
    <li><strong>Branches from</strong>: the parent environment it inherits variables from.</li>
    <li><strong>Build and deploy commands</strong> and <strong>Workers and scheduled jobs</strong>.</li>
    <li>A custom domain for test environments, and <strong>Environment variables</strong>.</li>
    <li>In the <strong>Danger zone</strong>, <strong>Sanitize</strong> scrubs personal data, and <strong>Delete</strong> removes the environment. Production
        can't be deleted.</li>
</ul>
