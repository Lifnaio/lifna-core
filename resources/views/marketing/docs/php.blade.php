<x-docs-shell title="PHP on Lifna" description="Supported PHP versions, runtime settings, extensions, and compatibility notes for Drupal sites on Lifna.">
    @php
        $sections = [
            ['supported-php-versions', 'Supported versions'],
            ['change-the-php-version', 'Change PHP version'],
            ['test-before-changing', 'Test before changing'],
            ['included-extensions-and-tools', 'Extensions and tools'],
            ['runtime-limits', 'Runtime limits'],
            ['database-compatibility', 'Database compatibility'],
            ['upgrade-checklist', 'Upgrade checklist'],
        ];
    @endphp

    <section class="border-b border-line bg-surface px-5 py-10 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-7xl">
            <a href="{{ route('docs.index') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-fg-muted hover:text-fg">
                <iconify-icon icon="lucide:arrow-left"></iconify-icon>
                Docs home
            </a>
            <div class="mt-8 max-w-3xl">
                <p class="text-sm font-bold uppercase tracking-wider text-accent-fg">Reference</p>
                <h1 class="mt-3 text-4xl font-black tracking-tight text-fg sm:text-5xl">PHP on Lifna</h1>
                <p class="mt-5 text-lg leading-8 text-fg-muted">
                    Lifna runs Drupal sites in managed Apache PHP runner containers. Choose the PHP version for each environment, test changes in development
                    and preview
                    environments, then deploy with confidence.
                </p>
            </div>
        </div>
    </section>

    <section class="px-5 py-10 sm:px-6 lg:px-8">
        <div class="mx-auto grid max-w-7xl gap-8 lg:grid-cols-[240px_minmax(0,1fr)]">
            <aside class="hidden lg:block">
                <div class="sticky top-24 rounded-xl border border-line bg-surface p-4 shadow-sm">
                    <p class="mb-3 text-xs font-bold uppercase tracking-wider text-fg-subtle">On this page</p>
                    <nav class="space-y-1 text-sm">
                        @foreach ($sections as [$id, $label])
                            <a href="#{{ $id }}"
                                class="block rounded-lg px-3 py-2 text-fg-muted hover:bg-subtle hover:text-fg">{{ $label }}</a>
                        @endforeach
                    </nav>
                </div>
            </aside>

            <article
                class="docs-prose min-w-0 prose prose-slate dark:prose-invert max-w-none rounded-xl border border-line bg-surface p-6 shadow-sm prose-headings:font-bold prose-headings:tracking-tight prose-headings:text-fg prose-h2:scroll-mt-24 prose-a:text-accent-fg prose-code:rounded prose-code:bg-subtle prose-code:px-1 prose-code:before:content-none prose-code:after:content-none sm:p-10">
                <h2 id="supported-php-versions">Supported PHP versions</h2>
                <p>
                    Lifna supports the PHP versions below for Drupal tenant containers. PHP 8.4 is the default for new sites.
                </p>
                <div class="not-prose overflow-hidden rounded-xl border border-line">
                    <table class="min-w-full divide-y divide-line text-sm">
                        <thead class="bg-subtle">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold text-fg-muted">Version</th>
                                <th class="px-4 py-3 text-left font-semibold text-fg-muted">Lifna status</th>
                                <th class="px-4 py-3 text-left font-semibold text-fg-muted">Upstream lifecycle</th>
                                <th class="px-4 py-3 text-left font-semibold text-fg-muted">Recommended use</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr>
                                <td class="px-4 py-3 font-semibold text-fg">PHP 8.5</td>
                                <td class="px-4 py-3 text-fg-muted">Supported</td>
                                <td class="px-4 py-3 text-fg-muted">Active support until 31 Dec 2027; security support until 31 Dec 2029.</td>
                                <td class="px-4 py-3 text-fg-muted">New sites whose modules support it, and projects moving to Drupal 12.</td>
                            </tr>
                            <tr>
                                <td class="px-4 py-3 font-semibold text-fg">PHP 8.4</td>
                                <td class="px-4 py-3 text-fg-muted">Default and recommended</td>
                                <td class="px-4 py-3 text-fg-muted">Active support until 31 Dec 2026; security support until 31 Dec 2028.</td>
                                <td class="px-4 py-3 text-fg-muted">New Drupal sites and upgraded projects.</td>
                            </tr>
                            <tr>
                                <td class="px-4 py-3 font-semibold text-fg">PHP 8.3</td>
                                <td class="px-4 py-3 text-fg-muted">Existing sites only</td>
                                <td class="px-4 py-3 text-fg-muted">Security support until 31 Dec 2027.</td>
                                <td class="px-4 py-3 text-fg-muted">Sites already on 8.3 keep running while module, theme, or dependency upgrades are
                                    completed. New sites can't choose it.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p>
                    Lifna follows supported upstream PHP branches and gives advance notice before removing a runtime from the platform.
                </p>

                <h2 id="change-the-php-version">Change the PHP version</h2>
                <p>
                    Each environment runs its own PHP version, so a test environment can move to a new version while production stays where it is. New
                    environments start on the version of the environment they are copied from.
                </p>
                <ol>
                    <li>Open the site, choose <strong>Environments</strong>, then the test environment.</li>
                    <li>Under <strong>Environment settings</strong>, pick the new <strong>PHP version</strong> and confirm. Only that environment restarts.</li>
                    <li>Check the site, then do the same for production.</li>
                </ol>
                <p>
                    To move every environment at once, open the site's <strong>Settings</strong>, then <strong>Services</strong>. An environment that leaves PHP
                    8.3 can't go back to it.
                </p>

                <h2 id="test-before-changing">Test before changing</h2>
                <p>
                    Match your local development PHP version to the target Lifna runtime whenever possible. Before switching a live site, run the same update
                    flow you expect Lifna to run during deploy.
                </p>
                <pre tabindex="0" role="region" aria-label="Command"><code>composer install
drush updb
drush cim
drush cr</code></pre>
                <p>
                    If your Drupal project uses DDEV, set the project PHP version locally, restart DDEV, and run Composer plus the Drupal update commands
                    before changing the version on Lifna.
                </p>

                <h2 id="included-extensions-and-tools">Included extensions and tools</h2>
                <p>
                    Lifna tenant images include the PHP extensions and command-line tools expected by modern Drupal projects.
                </p>
                <div class="not-prose grid gap-4 md:grid-cols-2">
                    <div class="rounded-xl border border-line bg-subtle p-5">
                        <h3 class="text-sm font-bold uppercase tracking-wider text-fg-muted">PHP extensions</h3>
                        <p class="mt-3 text-sm leading-6 text-fg-muted">
                            <code>pdo_mysql</code>, <code>mysqli</code>, <code>zip</code>, <code>bcmath</code>, <code>gd</code>, <code>intl</code>,
                            <code>mbstring</code>, <code>opcache</code>, and <code>xml</code>.
                        </p>
                    </div>
                    <div class="rounded-xl border border-line bg-subtle p-5">
                        <h3 class="text-sm font-bold uppercase tracking-wider text-fg-muted">Runtime tools</h3>
                        <p class="mt-3 text-sm leading-6 text-fg-muted">
                            Composer 2, Git, curl, unzip, zip, Node.js, npm, MariaDB/MySQL client tools, and per-project Drush from
                            <code>vendor/bin/drush</code>.
                        </p>
                    </div>
                </div>

                <h2 id="runtime-limits">Runtime limits</h2>
                <p>
                    Tenant containers are tuned for Drupal CMS installs and long deploy-time maintenance tasks.
                </p>
                <ul>
                    <li><code>memory_limit</code>: <code>1024M</code></li>
                    <li><code>max_execution_time</code>: <code>600</code> seconds</li>
                    <li><code>max_input_time</code>: <code>600</code> seconds</li>
                    <li><code>upload_max_filesize</code>: <code>64M</code></li>
                    <li><code>post_max_size</code>: <code>64M</code></li>
                </ul>
                <p>
                    Apache runs with clean URL support through <code>rewrite</code>, response header support through <code>headers</code>, and proxy IP
                    handling through <code>remoteip</code>.
                </p>

                <h2 id="database-compatibility">Database compatibility</h2>
                <p>
                    New Lifna sites use MariaDB 11 by default, with a per-site database sidecar and per-environment database/user isolation.
                </p>
                <p>
                    The PHP runtime includes MySQL/MariaDB drivers for managed tenant databases, so Drupal can use Lifna's database sidecar without custom
                    PHP extension changes.
                </p>

                <h2 id="upgrade-checklist">Upgrade checklist</h2>
                <ul>
                    <li>Confirm Drupal core, contributed modules, custom modules, and custom themes support the target PHP version.</li>
                    <li>Run <code>composer update --dry-run</code> or an equivalent dependency check locally.</li>
                    <li>Deploy the branch to development or a preview environment before production.</li>
                    <li>Run database updates, configuration import, and cache rebuild.</li>
                    <li>Check logs for PHP deprecations, fatal errors, and missing extensions.</li>
                    <li>Test authenticated paths, forms, cron, queues, and email delivery.</li>
                </ul>
            </article>
        </div>
    </section>
</x-docs-shell>
