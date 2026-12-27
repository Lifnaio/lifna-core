<p>The <code>lifna</code> command-line tool opens shells, runs Drush, pulls databases and files, and clones code from your terminal. It talks to Lifna over
    HTTPS, so there are no SSH keys to manage.</p>

<h2>Install</h2>
<p>On macOS or Linux, with Homebrew:</p>
<pre tabindex="0"><code>brew install lifnaio/tap/lifna</code></pre>
<p>For the install script and Windows downloads, see the <a href="https://github.com/Lifnaio/lifna-cli#install" target="_blank" rel="noopener">lifna-cli
        README</a>.</p>

<h2>Sign in</h2>
<ol>
    <li>Run <code>lifna login</code>. It prints a short code and opens Lifna in your browser.</li>
    <li>Check the code matches, then choose <strong>Approve</strong>.</li>
</ol>
<p>The computer stays signed in for 90 days. See and sign out computers under <a href="{{ route('account.show', ['tab' => 'connected']) }}">Connected apps</a> in
    your account, or run <code>lifna logout</code>.</p>

<h2>Common commands</h2>
<p>Environments are named <code>site.environment</code>, such as <code>my-site.main</code> for production. Each environment's <strong>Work on it
        locally</strong> card shows the exact commands.</p>
<pre tabindex="0"><code>lifna sites                        # your sites and environments
lifna shell my-site.main           # open a shell
lifna drush my-site.main status    # run any Drush command
lifna db pull my-site.main         # download a database dump
lifna files pull my-site.main      # download public files
lifna git clone my-site            # clone the site's repository</code></pre>
<p>Opening a shell or running a command needs permission to manage the site. Every session appears in the environment's activity log.</p>
<p>Shells, Drush and downloads use the console, which isn't available on every server yet. If the tool says the console isn't available, use <a
        href="{{ route('support.help.show', 'exports-and-local-development') }}">DDEV</a> to copy the database and files.</p>

<h2>Scripts and CI</h2>
<p>Set <code>LIFNA_TOKEN</code> to run without signing in interactively. The CLI exits with the remote command's exit code, so it works in scripts.</p>
