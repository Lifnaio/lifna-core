<p>Connect Claude or another AI assistant that supports MCP, and ask it about your sites in plain language: what's deployed, why a deploy failed, what the logs
    say. You choose exactly what it can do.</p>

<h2>Connect an assistant</h2>
<ol>
    <li>In your AI app, add a custom connector (or MCP server) with this address: <code>{{ route('api.mcp') }}</code></li>
    <li>The app opens Lifna's <strong>Connect an AI assistant</strong> page. Choose what it can do:
        <ul>
            <li>Reading your sites is always allowed.</li>
            <li><strong>Deploy and maintain</strong> lets it deploy, clear caches and take backups.</li>
            <li><strong>Run Drush</strong> allows a short list of safe Drush commands.</li>
            <li>Choose which sites it can reach, and whether it may make changes on production.</li>
        </ul>
    </li>
    <li>Choose <strong>Allow</strong>.</li>
</ol>
<p>Before changing a production environment, the assistant shows you what it's about to do and waits for you to confirm.</p>

<h2>What it can't see</h2>
<p>Assistants never see passwords, environment variable values, database credentials or access tokens.</p>

<h2>Disconnect</h2>
<p>Connected assistants are listed under <a href="{{ route('account.show', ['tab' => 'connected']) }}">Connected apps</a> in your account, with what each can do
    and
    when it was last used. Choose <strong>Disconnect</strong> to remove one.</p>
