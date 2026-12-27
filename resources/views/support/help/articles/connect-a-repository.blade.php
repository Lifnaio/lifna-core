<p>With a GitHub repository connected, your code lives in Git and Lifna deploys it when you push. You can start a site from a repository, or connect one to a
    site you already have.</p>
<p>Lifna connects to GitHub. It doesn't connect to GitLab or Bitbucket yet, but <a href="#gitlab">a GitLab project can be mirrored to GitHub</a>.</p>

<h2>Connect your GitHub account</h2>
<ol>
    <li>Choose <strong>Connect GitHub</strong> under <strong>Account</strong>, <strong>Connected apps</strong>, or where you are asked for a repository,
        and approve Lifna on GitHub.</li>
    <li>Choose <strong>Install it on a repository</strong> and pick the repositories Lifna may use. Lifna can't use any others.</li>
</ol>
<p>In a GitHub organisation, an owner may have to approve the app first.</p>

<h2>Create a repository for a site</h2>
<p>Lifna doesn't create the repository for you. Make an empty one on GitHub first:</p>
<ol>
    <li>Go to <a href="https://github.com/new" target="_blank" rel="noopener">github.com/new</a>.</li>
    <li>Choose the owner, type a name such as <code>acme-website</code>, and choose <strong>Private</strong>.</li>
    <li>Leave the README, <code>.gitignore</code> and licence options off, so the repository is empty.</li>
    <li>Choose <strong>Create repository</strong>.</li>
    <li>If Lifna's GitHub App is limited to chosen repositories, add the new one to it.</li>
</ol>

<h2>Connect it to a site you already have</h2>
<ol>
    <li>In the site's <strong>Settings</strong>, open <strong>Build and deploy</strong> and find <strong>Repository</strong>.</li>
    <li>Type the repository as <code>owner/repository</code> and choose <strong>Connect repository</strong>.</li>
</ol>
<p>Lifna backs up every environment and checks the backups first. If anything fails, the site stays exactly as it was. Deploys wait until it finishes. What
    happens next depends on the repository:</p>
<dl>
    <dt>An empty repository</dt>
    <dd>Lifna pushes the site's current code to it, so nothing on the site changes. Dependencies, uploaded files, the database and settings files are left out.
        Nothing is pushed if the code or its history holds anything that looks like a key, token or password.</dd>
    <dt>A repository with code</dt>
    <dd>The next deploy of each environment replaces the site's code with the repository's. Uploaded files and the database stay as they are. Use this only when
        the repository really holds this site's code.</dd>
</dl>
<p>Check the repository before you connect it. Lifna has no button for swapping a connected repository for another one, so <a
        href="{{ route('support.create') }}">ask support</a> if you need to change it.</p>

<h2>Start a new site from a repository</h2>
<p>Choose <strong>New site</strong>, then <strong>Import from GitHub</strong>. <a href="{{ route('support.help.show', 'create-a-site') }}">Create a site</a> has
    the steps.</p>

<h2>What happens when you push</h2>
<ul>
    <li>A push to a branch that an environment runs either deploys straight away or waits for a release, depending on that environment's
        <strong>Releases</strong> setting. See <a href="{{ route('support.help.show', 'deployments') }}">Deploys</a>.
    </li>
    <li>A new branch doesn't start an environment by itself. Choose <strong>Activate</strong> beside it under <strong>Environments</strong>.</li>
    <li>When a preview's pull request is merged, Lifna removes the preview.</li>
</ul>

<h2 id="gitlab">Use a GitLab project</h2>
<p>GitLab can copy every push to a GitHub repository, and Lifna deploys from that copy. You keep working in GitLab.</p>
<ol>
    <li>Create an empty GitHub repository, as above.</li>
    <li>On GitHub, create a <a href="https://github.com/settings/personal-access-tokens/new" target="_blank" rel="noopener">fine-grained token</a> limited to
        that repository, with <strong>Contents</strong> set to read and write. Add <strong>Workflows</strong> too if the project has files in
        <code>.github/workflows</code>.
    </li>
    <li>In the GitLab project, open <strong>Settings</strong>, <strong>Repository</strong>, then <strong>Mirroring repositories</strong>, and add a mirror.</li>
    <li>Enter <code>https://github.com/OWNER/REPOSITORY.git</code> as the address, set the direction to push, and use the token's owner as the username and the
        token as the password.</li>
    <li>Choose <strong>Mirror repository</strong>, then <strong>Update now</strong>. Check your code has arrived on GitHub.</li>
    <li>Connect the GitHub repository to Lifna.</li>
</ol>
<ul>
    <li>GitLab can take about five minutes to copy a push, so a deploy starts a little later. <strong>Update now</strong> copies it sooner.</li>
    <li>Make changes in GitLab only. A commit made on GitHub can stop the mirror or be overwritten.</li>
    <li>Lifna opens <a href="{{ route('support.help.show', 'security-updates') }}">security updates</a> as pull requests on GitHub, and can merge them there.
        Turn
        automatic updates off for a mirrored site, and make those updates in GitLab.</li>
    <li>The token expires. Put a new one in GitLab before it does, or pushes stop arriving.</li>
</ul>
<p>GitLab's <a href="https://docs.gitlab.com/user/project/repository/mirror/push/" target="_blank" rel="noopener">guide to push mirroring</a> has more detail.
</p>

<h2>If it doesn't work</h2>
<ul>
    <li><strong>The repository isn't listed.</strong> Lifna's GitHub App isn't installed on it. Choose <strong>Install it on a repository</strong>.</li>
    <li><strong>Lifna refused to push the code.</strong> It found something that looks like a secret. Move it to an <a
            href="{{ route('support.help.show', 'environment-variables') }}">environment variable</a>, and replace the key if it was ever shared.</li>
    <li><strong>An environment's branch is missing.</strong> Create that branch on GitHub before you deploy the environment.</li>
</ul>
