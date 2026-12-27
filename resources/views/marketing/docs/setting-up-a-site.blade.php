<x-docs-shell title="Setting up a Drupal site" description="Create a Drupal site on your own server, connect GitHub, deploy branches, and prepare for launch.">
    @php
        $sections = [
            ['choose-how-the-site-starts', 'Choose a start path'],
            ['supported-runtimes-and-databases', 'Supported versions'],
            ['get-a-site-ready-locally', 'Local readiness'],
            ['connect-github-for-existing-projects', 'Connect GitHub'],
            ['pick-branches-and-runtime', 'Branches and runtime'],
            ['wait-for-provisioning', 'Provisioning'],
            ['finish-drupal-installation', 'Drupal installation'],
            ['add-environment-variables', 'Environment variables'],
            ['set-up-email-delivery', 'Email delivery'],
            ['configure-site-services', 'Site services'],
            ['use-preview-environments', 'Preview environments'],
            ['go-live', 'Go live'],
            ['keep-the-site-healthy', 'Keep it healthy'],
        ];
        $emailDnsRecords = 'SPF, DKIM, and DMARC';
    @endphp

    <section class="border-b border-line bg-surface px-5 py-10 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-7xl">
            <a href="{{ route('docs.index') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-fg-muted hover:text-fg">
                <iconify-icon icon="lucide:arrow-left"></iconify-icon>
                Docs home
            </a>
            <div class="mt-8 max-w-3xl">
                <p class="text-sm font-bold uppercase tracking-wider text-accent-fg">Guide</p>
                <h1 class="mt-3 text-4xl font-black tracking-tight text-fg sm:text-5xl">Setting up a Drupal site on Lifna</h1>
                <p class="mt-5 text-lg leading-8 text-fg-muted">
                    Create a Drupal site on a server of your own, connect a Git repository, configure environments, and check that deploys, backups, and updates
                    are
                    ready before launch.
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
                <h2 id="choose-how-the-site-starts">1. Choose how the site starts</h2>
                <p>
                    From the Lifna dashboard, choose <strong>New site</strong>. Lifna can either create a fresh Drupal codebase or import an existing Drupal
                    project from GitHub.
                </p>
                <ul>
                    <li><strong>New Drupal site</strong>: starts from Drupal CMS or Drupal core and leaves the Drupal installer available at the site URL.</li>
                    <li><strong>Import from GitHub</strong>: clones an existing repository and deploys it into a Lifna environment.</li>
                </ul>
                <p>Then pick where it runs: a server Lifna creates and sets up for you at Hetzner. Several sites can share one server, and Lifna shows the
                    server's monthly
                    cost before you create anything. With a second server, you can keep staging and previews there, away from the live site.</p>

                <h2 id="supported-runtimes-and-databases">2. Supported runtimes and databases</h2>
                <p>
                    Lifna runs Drupal sites in managed runner containers. The PHP version is selected per site and applies to every environment for that
                    site. For the full PHP compatibility matrix, see <a href="{{ route('docs.php') }}">PHP on Lifna</a>.
                </p>
                <div class="not-prose overflow-hidden rounded-xl border border-line">
                    <table class="min-w-full divide-y divide-line text-sm">
                        <thead class="bg-subtle">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold text-fg-muted">Area</th>
                                <th class="px-4 py-3 text-left font-semibold text-fg-muted">Supported</th>
                                <th class="px-4 py-3 text-left font-semibold text-fg-muted">Notes</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr>
                                <td class="px-4 py-3 font-medium text-fg">PHP</td>
                                <td class="px-4 py-3 text-fg-muted">8.4 and 8.5</td>
                                <td class="px-4 py-3 text-fg-muted">Choose during site creation or change it later for each environment. Existing sites on 8.3
                                    keep running.</td>
                            </tr>
                            <tr>
                                <td class="px-4 py-3 font-medium text-fg">Drupal package</td>
                                <td class="px-4 py-3 text-fg-muted">Drupal CMS, Commerce Kickstart or Drupal core</td>
                                <td class="px-4 py-3 text-fg-muted">New sites can start from <code>drupal/cms</code>,
                                    <code>centarro/commerce-kickstart-project</code> or <code>drupal/recommended-project</code>.
                                </td>
                            </tr>
                            <tr>
                                <td class="px-4 py-3 font-medium text-fg">Default database</td>
                                <td class="px-4 py-3 text-fg-muted">MariaDB 11</td>
                                <td class="px-4 py-3 text-fg-muted">Managed per site with isolated database credentials for each environment.</td>
                            </tr>
                            <tr>
                                <td class="px-4 py-3 font-medium text-fg">Cache</td>
                                <td class="px-4 py-3 text-fg-muted">Valkey
                                    {{ \Illuminate\Support\Str::of(config('lifna.redis.image'))->afterLast(':')->before('-') }}</td>
                                <td class="px-4 py-3 text-fg-muted">Optional managed cache. It works with Drupal’s Redis module.</td>
                            </tr>
                            <tr>
                                <td class="px-4 py-3 font-medium text-fg">Search</td>
                                <td class="px-4 py-3 text-fg-muted">Meilisearch {{ \Illuminate\Support\Str::after(config('lifna.meilisearch.image'), ':v') }}
                                </td>
                                <td class="px-4 py-3 text-fg-muted">Optional search engine, one per environment.</td>
                            </tr>
                            <tr>
                                <td class="px-4 py-3 font-medium text-fg">Queues</td>
                                <td class="px-4 py-3 text-fg-muted">RabbitMQ
                                    {{ \Illuminate\Support\Str::of(config('lifna.rabbitmq.image'))->after(':')->before('-') }}
                                </td>
                                <td class="px-4 py-3 text-fg-muted">Optional message broker, one per environment.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <h2 id="get-a-site-ready-locally">3. Get a site ready locally</h2>
                <p>
                    Before importing an existing Drupal project, make sure it can install or boot outside Lifna. A clean local run catches most issues before
                    the first hosted deploy.
                </p>
                <ul>
                    <li>Run <code>composer install</code> successfully from the repository root.</li>
                    <li>Confirm the project works on the PHP version you plan to select in Lifna.</li>
                    <li>Commit <code>composer.json</code> and <code>composer.lock</code>.</li>
                    <li>Commit Drupal configuration under <code>config/sync/*.yml</code> if you expect config imports during deploys.</li>
                    <li>Keep uploaded files, local database dumps, and generated caches out of Git.</li>
                    <li>List required environment variables so they can be added to Lifna before the first deploy.</li>
                    <li>Check that custom modules/themes do not depend on machine-specific paths or local-only services.</li>
                </ul>
                <p>
                    If you use DDEV locally, a good readiness check is: install dependencies, import or install a database, run <code>drush updb</code>,
                    run <code>drush cim</code> if the project has committed config, then run <code>drush cr</code>.
                </p>

                <h2 id="connect-github-for-existing-projects">4. Connect GitHub for existing projects</h2>
                <p>
                    If the site already has code in GitHub, connect GitHub before creating the Lifna site. Lifna uses the connection to list repositories,
                    clone private projects, and deploy the selected branches. GitHub tokens are encrypted at rest.
                </p>
                <p>
                    When importing a repository, make sure the project has a <code>composer.json</code> file at the repository root. If the project uses Drupal
                    configuration management, keep committed configuration in <code>config/sync/*.yml</code> so Lifna can run configuration imports during
                    deploys.
                </p>

                <h2 id="pick-branches-and-runtime">5. Pick branches and runtime</h2>
                <p>
                    Lifna asks for the production branch and the test branch. The production environment tracks the production branch, while the development
                    environment tracks the test branch.
                </p>
                <p>
                    Choose the PHP version during site creation. Every environment starts on it. Later, each environment can move to another version by itself
                    under <strong>Environment settings</strong>, so you can try a new PHP on the test environment before production. <a
                        href="{{ route('docs.php') }}">PHP on Lifna</a> has the steps.
                </p>

                <h2 id="wait-for-provisioning">6. Wait for provisioning</h2>
                <p>
                    After creation, Lifna provisions the production environment and records progress in the site activity feed. A new Drupal site opens the
                    browser installer once the container is ready. An imported project runs the deploy pipeline against the imported code.
                </p>
                <p>
                    A normal deploy runs Composer, Drupal database updates, configuration import when config files exist, cache rebuild, and a health check.
                </p>

                <h2 id="finish-drupal-installation">7. Finish Drupal installation</h2>
                <p>
                    For a fresh Drupal site, open the production environment and complete the Drupal installer. Once Drupal is installed, future Lifna deploys
                    can run database updates, import configuration, and rebuild caches automatically.
                </p>
                <p>
                    For imported projects, check the deployment log after the first deploy. Missing Composer dependencies, invalid Drupal config, or
                    unavailable environment variables will be shown there.
                </p>

                <h2 id="add-environment-variables">8. Add environment variables</h2>
                <p>
                    Use site-wide variables for values shared by every environment, such as API keys or third-party service credentials. Use
                    environment-specific variables when production, development, or preview environments need different values.
                </p>
                <p>
                    Secrets are encrypted at rest. On manual-deploy environments, changes can be staged as pending variables until you apply them.
                </p>

                <h2 id="set-up-email-delivery">9. Set up email delivery</h2>
                <p>
                    Lifna can manage outbound email for Drupal sites, or you can provide your own SMTP provider. Email settings are site-wide and are applied
                    to each environment through the generated Drupal settings file.
                </p>
                <ul>
                    <li><strong>Lifna relay</strong>: use Lifna's configured SMTP relay for straightforward transactional email.</li>
                    <li><strong>Custom SMTP</strong>: enter the SMTP host, port, username, password, encryption mode, from address, and from name.</li>
                    <li><strong>Email disabled</strong>: block outbound delivery while still letting Drupal collect test mail safely.</li>
                </ul>
                <p>
                    Most client sites should use the Lifna relay. Custom SMTP is only for sites that need to send through a separate provider that is not
                    managed by Lifna.
                </p>
                <h3>Use the Lifna relay with Drupal</h3>
                <ol>
                    <li>Open the site's <strong>Settings</strong>, then <strong>Email</strong>, and choose <strong>Lifna</strong>.</li>
                    <li>Under <strong>Sending domain</strong>, enter the domain to send from. Add the records Lifna shows at the domain's DNS provider, then
                        choose
                        <strong>Verify records</strong>.
                    </li>
                    <li>Set a from address on that domain, such as <code>info@example.com</code>.</li>
                    <li>Save the email settings or restart/redeploy the environment so Lifna rewrites Drupal's managed settings file.</li>
                </ol>
                <p>
                    These records are for sending only. Keep the client's existing incoming mail records, such as their normal MX records for hosted
                    mailboxes, unless their mail provider tells them to change those records.
                </p>
                <p>
                    Lifna writes a Symfony Mailer transport for Drupal automatically. In Drupal, the Symfony Mailer transport page should show the Lifna SMTP
                    transport after the environment has picked up the latest settings. In Mail System, the sender should be <strong>Symfony Mailer</strong>.
                    Webform can still use the Webform PHP mailer as the formatter; the important part is that sending goes through Symfony Mailer instead of
                    the Default PHP Mailer.
                </p>
                <p>
                    A successful Webform test normally creates Drupal log entries for the submission plus the confirmation and notification emails. If the log
                    mentions <code>/usr/sbin/sendmail</code>, Drupal is still using PHP mail and the environment needs its Lifna-managed settings refreshed.
                </p>
                <p>
                    SMTP passwords are encrypted at rest. If you use custom SMTP, configure that provider's DNS records, such as {{ $emailDnsRecords }}, before
                    relying on production email delivery.
                </p>
                <div class="not-prose rounded-xl border border-line bg-subtle p-5">
                    <h3 class="text-sm font-bold uppercase tracking-wider text-fg-muted">Email checks before launch</h3>
                    <ul class="mt-3 space-y-2 text-sm text-fg-muted">
                        <li class="flex gap-2"><iconify-icon icon="lucide:check-circle-2" class="mt-0.5 text-success-fg"></iconify-icon><span>Send a Drupal
                                password reset or contact form test email.</span></li>
                        <li class="flex gap-2"><iconify-icon icon="lucide:check-circle-2" class="mt-0.5 text-success-fg"></iconify-icon><span>Confirm the from
                                address uses the expected site or customer domain.</span></li>
                        <li class="flex gap-2"><iconify-icon icon="lucide:check-circle-2" class="mt-0.5 text-success-fg"></iconify-icon><span>Verify the
                                sender domain in Lifna, or verify {{ $emailDnsRecords }} with the custom SMTP provider.</span></li>
                        <li class="flex gap-2"><iconify-icon icon="lucide:check-circle-2" class="mt-0.5 text-success-fg"></iconify-icon><span>Confirm Drupal's
                                sender is Symfony Mailer so messages are not sent through PHP mail.</span></li>
                        <li class="flex gap-2"><iconify-icon icon="lucide:check-circle-2" class="mt-0.5 text-success-fg"></iconify-icon><span>Check spam/junk
                                placement for the first real messages.</span></li>
                    </ul>
                </div>
                <p>
                    In local development, Lifna routes tenant mail to the DDEV Mailpit inbox at <code>https://lifna.ddev.site:8026</code>, so test messages do
                    not leave your machine.
                </p>

                <h2 id="configure-site-services">10. Configure site services</h2>
                <p>Site settings control platform-managed services and access controls:</p>
                <ul>
                    <li><strong>Valkey</strong>: optional managed cache for Drupal, used through the Redis module.</li>
                    <li><strong>Meilisearch</strong>: optional search engine for Drupal Search API, with its own index in every environment.</li>
                    <li><strong>RabbitMQ</strong>: optional message broker for Drupal queues, with its own broker in every environment.</li>
                    <li><strong>Access</strong>: hide environments from search engines or restrict viewer IP addresses.</li>
                    <li><strong>PHP</strong>: move every environment to another PHP version at once.</li>
                </ul>
                <p>
                    Lifna writes platform-managed Drupal settings into <code>web/sites/default/lifna.settings.php</code> inside each tenant environment.
                </p>

                <h3 id="use-meilisearch">Use Meilisearch for site search</h3>
                <p>
                    Meilisearch runs on your server and uses its memory. Turn it on under <em>Settings → Services</em>. Every environment then gets its own
                    private Meilisearch, so
                    reindexing a preview never touches production. Only that environment's containers can reach it, and Lifna sets two environment
                    variables in the Drupal container:
                </p>
                <ul>
                    <li><code>MEILISEARCH_URL</code>: the address of the environment's Meilisearch.</li>
                    <li><code>MEILISEARCH_API_KEY</code>: its key, generated by Lifna and stored encrypted.</li>
                </ul>
                <p>
                    Install the official <a href="https://www.drupal.org/project/meilisearch">Meilisearch module for Search API</a> and add a Search API
                    server with the machine name <code>meilisearch</code>:
                </p>
                <pre tabindex="0" role="region" aria-label="Command"><code>composer require 'drupal/meilisearch:^1.0@alpha'
drush en meilisearch -y</code></pre>
                <p>
                    Lifna fills in that server's URL and key from the variables above, so they never end up in your exported config. If your server has
                    another machine name, read them with <code>getenv('MEILISEARCH_URL')</code> and <code>getenv('MEILISEARCH_API_KEY')</code> in
                    <code>settings.php</code>. To use your own Meilisearch Cloud project instead, set both variables yourself under environment variables;
                    yours take priority.
                </p>
                <p>
                    Search indexes are rebuilt from Drupal, so they are not included in backups or exports. After restoring a backup, copying a database
                    between environments or importing a site, rebuild the index with <code>lifna drush &lt;site&gt;.&lt;env&gt; search-api:reset-tracker</code>
                    followed by <code>search-api:index</code>. Turning Meilisearch off deletes its indexes.
                </p>

                <h3 id="use-rabbitmq">Use RabbitMQ for queues</h3>
                <p>
                    RabbitMQ runs on your server and uses its memory. Turn it on under <em>Settings → Services</em>. Every environment then gets its own
                    private broker, so a preview's workers never pick up production's messages. Only that environment's containers can reach it, and
                    Lifna sets these environment variables in the Drupal container:
                </p>
                <ul>
                    <li><code>RABBITMQ_HOST</code>, <code>RABBITMQ_PORT</code>, <code>RABBITMQ_VHOST</code>: where the environment's broker is.</li>
                    <li><code>RABBITMQ_USER</code> and <code>RABBITMQ_PASSWORD</code>: its login, generated by Lifna and stored encrypted.</li>
                    <li><code>RABBITMQ_URL</code>: the same details as one <code>amqp://</code> URL, for code and libraries that take one.</li>
                </ul>
                <p>
                    Install the <a href="https://www.drupal.org/project/bunny">Bunny module</a> (the successor to the RabbitMQ module):
                </p>
                <pre tabindex="0" role="region" aria-label="Command"><code>composer require 'drupal/bunny:^1.0'
drush en bunny -y</code></pre>
                <p>
                    Lifna fills in the module's <code>default</code> connection from the variables above, for Bunny and for the older RabbitMQ module.
                    Your queues stay on the database until you move them: set <code>$settings['queue_default']</code>, or a
                    <code>queue_service_&lt;name&gt;</code> setting for one queue, in <code>settings.php</code> as the module's README describes. Then
                    run the module's queue worker as an environment worker so messages are processed. To use your own broker instead, such as
                    CloudAMQP, set the <code>RABBITMQ_*</code> variables yourself under environment variables; yours take priority.
                </p>
                <p>
                    Messages are not included in backups or exports, and turning RabbitMQ off deletes any that are still queued.
                </p>

                <h2 id="use-preview-environments">11. Use preview environments</h2>
                <p>
                    Create preview environments for feature branches or pull requests. Each preview gets its own URL, container, volume, deploy history, and
                    activity feed, so changes can be tested away from production.
                </p>
                <p>A site can have up to 5 test and preview environments. Delete old previews when they are no longer needed.</p>

                <h2 id="go-live">12. Go live</h2>
                <p>
                    Add a custom domain from the site page, then follow the DNS instructions shown in Lifna. Once DNS verifies, Lifna updates routing and
                    warms the tenant certificate through Traefik.
                </p>
                <p>
                    Before launch, check the deployment log, backups, usage page, security update page, email settings, and any required environment
                    variables.
                </p>
                <div class="not-prose rounded-xl border border-accent-line bg-accent-soft p-5">
                    <h3 class="text-sm font-bold uppercase tracking-wider text-accent-fg">Launch checklist</h3>
                    <ul class="mt-3 space-y-2 text-sm text-fg-muted">
                        <li class="flex gap-2"><iconify-icon icon="lucide:check-circle-2" class="mt-0.5 text-accent-fg"></iconify-icon><span>Production deploy
                                completed without failed actions.</span></li>
                        <li class="flex gap-2"><iconify-icon icon="lucide:check-circle-2" class="mt-0.5 text-accent-fg"></iconify-icon><span>Required
                                environment variables and SMTP settings are present.</span></li>
                        <li class="flex gap-2"><iconify-icon icon="lucide:check-circle-2" class="mt-0.5 text-accent-fg"></iconify-icon><span>Transactional
                                email has been tested from Drupal.</span></li>
                        <li class="flex gap-2"><iconify-icon icon="lucide:check-circle-2" class="mt-0.5 text-accent-fg"></iconify-icon><span>Backups are
                                visible and a fresh backup has completed.</span></li>
                        <li class="flex gap-2"><iconify-icon icon="lucide:check-circle-2" class="mt-0.5 text-accent-fg"></iconify-icon><span>Security updates
                                page has no urgent unresolved work.</span></li>
                        <li class="flex gap-2"><iconify-icon icon="lucide:check-circle-2" class="mt-0.5 text-accent-fg"></iconify-icon><span>Custom domain
                                DNS
                                verifies and HTTPS opens correctly.</span></li>
                    </ul>
                </div>

                <h2 id="keep-the-site-healthy">13. Keep the site healthy</h2>
                <p>
                    Use the site activity feed to monitor deploys, backups, security update checks, and failed actions. User-triggered deploys run
                    immediately. Automatic deploys respect each environment's deploy mode; production environments default to manual release.
                </p>
            </article>
        </div>
    </section>
</x-docs-shell>
