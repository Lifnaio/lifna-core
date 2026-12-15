<p>Environment variables hold API keys, passwords and settings your Drupal code reads with <code>getenv()</code>. Values are encrypted when stored and hidden on
    screen until you reveal them.</p>

<h2>Where variables apply</h2>
<p>Variables are layered, and later layers win:</p>
<ol>
    <li><strong>Project variables</strong>, shared by every environment. Open <strong>Variables</strong> in the site sidebar.</li>
    <li>The environment's parent environments.</li>
    <li>The environment's own variables, on its <strong>Settings</strong> tab under <strong>Environment variables</strong>.</li>
</ol>
<p>On an environment, inherited rows say where they come from and are read-only. Choose <strong>Override</strong> to give that environment its own value.</p>

<h2>Add or change variables</h2>
<ul>
    <li><strong>One variable</strong>: enter a name in <code>UPPER_SNAKE_CASE</code> and a value of up to 8,192 characters.</li>
    <li><strong>Paste .env</strong>: paste <code>KEY=value</code> lines. Comments, quotes and <code>export</code> are fine. A preview shows what will be added,
        changed and removed before you choose <strong>Save variables</strong>.</li>
</ul>
<p>Existing values stay hidden while you paste. Choose <strong>Reveal secrets</strong> only if you need to see them.</p>

<h2>When changes take effect</h2>
<p>Environments pick up variables when they restart or deploy. On an Automatic environment, saving restarts it straight away. On a Manual environment, such as
    production, changes are staged under <strong>Changes waiting to be applied</strong> until you choose <strong>Apply &amp; restart</strong>, or
    <strong>Discard</strong> them.
</p>
