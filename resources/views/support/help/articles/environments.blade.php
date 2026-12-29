<p>Each environment is a running copy of the site, built from one Git branch, with its own database, files and address.</p>
<dl>
    <dt>Production</dt>
    <dd>The live site, built from the production branch, usually <code>main</code>.</dd>
    <dt>Test</dt>
    <dd>A lasting copy for trying changes, usually built from <code>develop</code>.</dd>
    <dt>Preview</dt>
    <dd>A short-lived copy of one feature branch. Lifna removes it when its pull request is merged.</dd>
</dl>

<h2>Add an environment</h2>
<ol>
    <li>Open <strong>Environments</strong> in the site sidebar.</li>
    <li>For a test copy, choose <strong>Create Test</strong>. For a branch that isn't running yet, choose <strong>Activate</strong> beside it.</li>
    <li>To start from somewhere other than Production, open <strong>Create a preview</strong>, then pick the branch and the environment to copy from.
        The list shows the branches on GitHub that have no environment yet. If yours is missing, push it first.</li>
</ol>
<p>A new environment starts as a full copy of Production's code, database and files, on the same PHP version. Lifna removes personal data from the copy. A site
    can have up to 5 test and preview environments, and a branch can run in only one of them. Delete one to make room.</p>
<p>A site needs a <a href="{{ route('docs.guides.show', 'connect-a-repository') }}">connected repository</a> before you can work with its branches.</p>

<h2>A simple way of working</h2>
<ol>
    <li>Push your change to <code>develop</code> and check it on Test.</li>
    <li>Merge it into <code>main</code>.</li>
    <li>Choose <strong>Release to Production</strong> when you are ready. See <a href="{{ route('docs.guides.show', 'deployments') }}">Deploys</a>.</li>
</ol>

<h2>Copy data between environments</h2>
<p>On an environment's page, open <strong>Copy data</strong> under <strong>Tools</strong>. Pick where to copy from and what to copy: code, database and files;
    only the database and files;
    or only the code. It replaces what the environment has now. When you copy from Production into Test or a preview, Lifna removes personal data
    afterwards.</p>

<h2>Environment settings</h2>
<p>Further down the environment's page:</p>
<ul>
    <li><strong>Releases</strong>: on every push, or manual.</li>
    <li><strong>Copied from</strong>: the environment it takes commands and variables from.</li>
    <li><strong>PHP version</strong>: for this environment only. See <a href="{{ route('docs.guides.show', 'upgrade-php') }}">Upgrade PHP</a>.</li>
    <li><strong>Custom domain</strong>: for test and preview environments.</li>
    <li><strong>Remove personal data</strong>: replaces email addresses and passwords, and clears sessions, logs, form submissions and contact messages.</li>
    <li><strong>Delete</strong>: removes the environment and its data, once you type its name to confirm. Production can't be deleted on its own.</li>
</ul>
<p>Variables, workers, jobs and commands are in the site's <strong>Settings</strong>, where you pick the environment.</p>
