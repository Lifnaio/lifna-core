<p>Lifna checks your sites for Drupal security releases and prepares the updates for you, so you only need to review and release them.</p>

<h2>How it works</h2>
<ol>
    <li>Every night, Lifna audits each site's Composer packages for security advisories. Choose <strong>Run audit</strong> on the <strong>Security</strong> page
        to check now.</li>
    <li>When an update is needed, Lifna creates a branch, updates the packages, builds a preview environment and checks it works.</li>
    <li>It opens a pull request on GitHub and marks the run <strong>Ready for review</strong>.</li>
    <li>You review the changes, try the preview, and merge. Then deploy production as usual.</li>
</ol>
<p>Lifna never merges an update or deploys it to production for you.</p>

<h2>Follow a run</h2>
<p>Open <strong>Security</strong> in the site sidebar. Each run shows its progress. From a run you can
    <strong>Review pull request</strong>, <strong>Open preview</strong>, <strong>Rerun</strong> it or <strong>Cancel run</strong>. A run marked <strong>Needs
        attention</strong> hit a problem it couldn't solve, such as a Composer conflict; its log says what happened.
</p>

<h2>Major Drupal versions</h2>
<p>Lifna keeps Drupal up to date within its major version, but never moves a site from Drupal 10 to 11 by itself, because modules and themes may need
    changes. When a site's version reaches end of life, a warning stays on its pages until it is upgraded. See
    <a href="{{ route('support.help.show', 'upgrade-drupal') }}">Upgrade from Drupal 10 to Drupal 11</a>.
</p>

<h2>Turn it off</h2>
<p>Automatic preparation is on by default. To turn it off, open the site's <strong>Settings</strong>, go to <strong>Access</strong>, untick
    <strong>Prepare security updates automatically</strong>, and save.
</p>
