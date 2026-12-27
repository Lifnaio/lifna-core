<p>Environment variables hold API keys, passwords and settings your Drupal code reads with <code>getenv()</code>. Values are encrypted when stored and hidden on
    screen until you reveal them.</p>

<h2>Where variables apply</h2>
<p>Variables are layered, and later layers win:</p>
<ol>
    <li><strong>Site-wide variables</strong>, shared by every environment, previews included. Keep Production's own passwords and keys under Production.</li>
    <li>The environment it was copied from. Previews leave these out unless you turn on <strong>Previews of pull requests</strong>.</li>
    <li>The environment's own variables.</li>
</ol>
<p>All of them are in the site's <strong>Settings</strong>, under <strong>Variables and secrets</strong>, where you pick site-wide or an environment. Inherited
    variables are listed under the editor and say where they come from. Choose <strong>Override</strong> to give that environment its own value.</p>

<h2>Add or change variables</h2>
<p>Type or paste <code>KEY=value</code> lines into the editor. Comments, quotes and <code>export</code> are fine. Names use <code>UPPER_SNAKE_CASE</code> and a
    value can be up to 8,192 characters on one line. For a key that spans lines, store it as base64 and decode it in your code. Choose <strong>Review
        changes</strong> to see what will be added, changed and removed, then save. Removing a variable asks
    you to
    confirm.</p>
<p>Existing values stay hidden while you edit, and a line left hidden keeps its value. Choose <strong>Reveal values</strong> only if you need to see them, or
    <strong>Download .env</strong> to keep a copy. That file holds real passwords, so look after it.
</p>

<h2>When changes take effect</h2>
<p>Environments pick up variables when they restart or deploy. On an environment that releases on every push, saving restarts it straight away. On a Manual one,
    such as Production, changes wait for the next release. To use them sooner choose <strong>Apply now and restart</strong>, or <strong>Discard
        changes</strong>.
</p>
