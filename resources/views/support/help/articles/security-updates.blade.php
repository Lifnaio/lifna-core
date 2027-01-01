<p>Lifna checks your sites for known security problems and prepares the updates for you.</p>

<h2>How it works</h2>
<ol>
    <li>Every night, Lifna audits each site's Composer packages, and its npm or Yarn packages if it has a lock file, for security advisories. Choose <strong>Run
            audit</strong> on the <strong>Security</strong> page
        to check now.</li>
    <li>When an update is needed, Lifna creates a branch, updates the packages, and tries them on a temporary copy of Production with personal data removed.
    </li>
    <li>It opens a pull request on GitHub.</li>
</ol>

<h2>When Lifna merges an update for you</h2>
<p>Lifna merges the pull request itself when all of these are true:</p>
<ul>
    <li>your repository's own checks on GitHub ran and passed</li>
    <li>the update didn't change any Drupal configuration</li>
    <li>it doesn't move a package to a new major version.</li>
</ul>
<p>Otherwise the run waits as <strong>Ready for review</strong>. Read the changes, try the copy, then merge it on GitHub yourself. An update that needs a new
    major version is always yours to decide.</p>
<p>To make sure a person approves every update, turn on required reviews for the production branch in GitHub's branch protection. Lifna then can't merge
    it.</p>

<h2>When it reaches the live site</h2>
<p>With Production's <strong>Releases</strong> set to <strong>Manual</strong>, a merged update waits until someone releases it. With <strong>On every
        push</strong>, a merge deploys it straight away. See <a href="{{ route('docs.guides.show', 'deployments') }}">Deploys</a>.</p>

<h2>Follow a run</h2>
<p>Open <strong>Security</strong> in the site sidebar. Each run shows its progress. From a run you can
    <strong>Review pull request</strong>, <strong>Open preview</strong>, <strong>Rerun</strong> it or <strong>Cancel run</strong>. A run marked <strong>Needs
        attention</strong> hit a problem it couldn't solve, such as a Composer conflict; its log says what happened.
</p>
<p>If one package can't reach its fixed version, usually because another package doesn't allow it yet, Lifna carries on with the other updates and moves that
    package to a run of its own. That run names the package in the way. If it says <strong>Waiting for a release</strong>, there is nothing to do until that
    release is out.</p>

<h2>Major Drupal versions</h2>
<p>Lifna keeps Drupal up to date within its major version, but never moves a site from Drupal 10 to 11 by itself, because modules and themes may need
    changes. When a site's version reaches end of life, a warning stays on its pages until it is upgraded. See
    <a href="{{ route('docs.guides.show', 'upgrade-drupal') }}">Upgrade from Drupal 10 to Drupal 11</a>.
</p>

<h2>Turn it off</h2>
<p>Automatic preparation is on by default. To turn it off, open the site's <strong>Settings</strong>, go to <strong>Access and security</strong>, untick
    <strong>Prepare security updates automatically</strong>, and choose <strong>Save security updates setting</strong>.
</p>

<h2>Versions that are running out</h2>
<p><strong>Supported versions</strong>, on the same page, shows when your PHP, Drupal, database and Node versions stop getting security fixes. Lifna warns you
    about six months ahead. To move to a newer PHP, see <a href="{{ route('docs.guides.show', 'upgrade-php') }}">Upgrade PHP</a>.</p>
