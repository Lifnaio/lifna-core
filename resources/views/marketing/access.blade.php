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

    {{-- Describes the code as it is. When customer-approved support access ships, change this section in the same pull request. --}}
    <h2 id="administrators">What Lifna administrators can open</h2>
    <p>
        Lifna administrators can open any site in the dashboard, including its settings, variables, logs, console and database, to give support and keep the
        service running. This does not need your approval first.
    </p>
    <p>
        Administrators can also see account names and email addresses, server and billing status, and support messages. They can block or delete an account,
        delete a site, reset a password or two-factor sign-in, and move a site between servers.
    </p>

    <h2 id="outside-the-dashboard">Access outside the dashboard</h2>
    <p>
        The people who run Lifna’s infrastructure hold the server SSH keys, the hosting provider accounts and the backup encryption key. With those they could
        technically reach site data without using the dashboard, and that access would not appear in your site’s activity. No dashboard setting can prevent
        this, for Lifna or for any other hosting company that runs servers for you.
    </p>

    <h2>What you can check</h2>
    <p>
        Each site’s <strong>Activity</strong> page lists deploys, backups, restores, downloads, console sessions, database queries, Drupal admin sign-ins and
        variable changes on an environment, with the name of whoever did them. That includes Lifna administrators. Opening a page, reading a log, revealing a
        variable and changing a site-wide variable are not listed.
    </p>

    <h2>Access you give to others</h2>
    <p>
        Team members, command-line sign-ins, AI assistants and connected services reach your sites because you let them in. Remove people from your team’s
        settings, and disconnect GitHub, computers and AI assistants from <strong>Account settings</strong>.
    </p>

    <h2>Copies of your site</h2>
    <p>
        When production is copied to a test environment, or pulled to a computer with DDEV, Lifna removes Drupal account emails and passwords, sessions, logs,
        Webform submissions and
        contact messages. Personal data in other fields stays. A database downloaded from the <strong>Export</strong> page is a full copy and still contains
        personal data.
    </p>

    <h2>Questions</h2>
    <p>
        Ask what we hold about you, or anything else about this page, at <a href="mailto:{{ $legal['privacy_email'] }}">{{ $legal['privacy_email'] }}</a>.
    </p>
</x-marketing-shell>
