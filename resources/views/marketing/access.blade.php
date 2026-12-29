@php
    $legal = config('lifna.legal');
    $reach = [
        [
            'Your site’s database and public files',
            'To run, back up, copy, export and move the site. Backups are encrypted on your server before they are uploaded.',
        ],
        [
            'Your site’s code',
            'To deploy it, check its packages for security problems and prepare updates. Lifna reads the repositories you connect, and pushes branches to them.',
        ],
        ['Environment variables and secrets', 'To pass them to your site. They are stored encrypted, and Lifna can decrypt them.'],
        ['Site logs', 'To show them to you when you open the Logs page.'],
        ['Visitor counts', 'To show daily totals. Lifna works them out from traffic logs and saves the totals.'],
        [
            'Your servers',
            'To set them up, resize them and install updates. Lifna’s software sends signed jobs from a fixed list, and none of them opens a shell on the server itself.',
        ],
        ['Your account and support messages', 'To sign you in, bill you and answer you.'],
    ];
@endphp

<x-marketing-shell title="What Lifna can access" :lastUpdated="$legal['privacy_version']">
    <p>
        Lifna hosts your sites, so its software has to be able to reach your site’s data. This page says what it can reach, why, and which people at Lifna can
        see
        it. The formal terms are in the <a href="{{ route('privacy') }}">Privacy Policy</a> and <a href="{{ route('dpa') }}">Data Processing Agreement</a>.
    </p>

    <h2>What Lifna’s software can reach</h2>
    <div class="not-prose overflow-x-auto rounded-xl border border-line" tabindex="0" role="region" aria-label="Scrollable table">
        <table class="min-w-full divide-y divide-line text-sm">
            <thead class="bg-subtle">
                <tr>
                    <th class="px-4 py-3 text-left font-semibold text-fg-muted">What</th>
                    <th class="px-4 py-3 text-left font-semibold text-fg-muted">Why</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($reach as [$what, $why])
                    <tr>
                        <td class="px-4 py-3 font-medium text-fg">{{ $what }}</td>
                        <td class="px-4 py-3 text-fg-muted">{{ $why }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <h2>What Lifna never sees</h2>
    <ul>
        <li>Your full card number. You type it into Stripe’s form, and it goes straight to Stripe.</li>
        <li>Your Lifna password in readable form. Only a one-way scrambled version is stored.</li>
    </ul>

    <h2 id="administrators">What Lifna administrators can open</h2>
    <p>
        Lifna administrators can’t open your site’s settings, variables, logs, console, database or files in the dashboard until you give them access. You do
        that from the site’s <strong>Settings</strong>, under <strong>Access and security</strong>. It covers one site, lasts between 1 hour and 7 days, and you can end it
        early.
    </p>
    <p>
        Ending access stops anything new. It doesn’t recall a file already downloaded, close a console or Drupal session already open, or undo changes made
        while access was on, such as a Drupal account that was created.
    </p>
    <p>Without your access, administrators can still:</p>
    <ul>
        <li>see account names and email addresses, site names, server and billing status, support messages, and feature requests</li>
        <li>see each site’s health, storage and traffic totals</li>
        <li>
            read short failure messages from deployments, backups and health checks, which can include a line of the output from your site
        </li>
        <li>block or delete an account, delete a site, and move a site between servers</li>
        <li>email you a password reset link and reset two-factor sign-in. They can’t see or choose your password.</li>
    </ul>

    <h2 id="outside-the-dashboard">Access outside the dashboard</h2>
    <p>
        The people who run Lifna’s infrastructure hold the server SSH keys, the hosting provider accounts and the backup encryption key. With those they could
        technically reach site data without using the dashboard, and that access would not appear in your site’s activity. No dashboard setting can prevent
        this, for Lifna or for any other hosting company that runs servers for you.
    </p>

    <h2>What you can check</h2>
    <p>
        Each site’s <strong>Support access</strong> page lists when access was given and ended, and what Lifna administrators opened or changed while they had
        it, with their name and the time.
    </p>
    <p>
        The <strong>Activity</strong> page lists deploys, backups, restores, downloads, console sessions, database queries, Drupal admin sign-ins and variable
        changes on an environment, with the name of whoever did them. When someone in your own team opens a page, reads a log, reveals a variable or changes a
        site-wide variable, that is not listed.
    </p>

    <h2>Access you give to others</h2>
    <p>
        Team members, command-line sign-ins, AI assistants and connected services reach your sites because you let them in. Remove people from your team’s
        settings, and disconnect GitHub, computers and AI assistants from <strong>Account settings</strong>.
    </p>

    <h2>Copies of your site</h2>
    <p>
        When production is copied to a test environment, pulled to a computer with DDEV or exported as a Local dev kit, Lifna removes Drupal account emails and
        passwords, sessions, logs,
        Webform submissions and
        contact messages. Personal data in other fields stays. The <strong>Database</strong> and <strong>Complete site</strong> exports are full
        copies and still contain personal data.
    </p>

    <h2>Questions</h2>
    <p>
        Ask what we hold about you, or anything else about this page, at <a href="mailto:{{ $legal['privacy_email'] }}">{{ $legal['privacy_email'] }}</a>.
    </p>
</x-marketing-shell>
