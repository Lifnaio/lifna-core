@php
    $legal = config('lifna.legal');
@endphp

<x-marketing-shell title="Privacy Policy" :lastUpdated="$legal['privacy_version']">
    <p>
        This Privacy Policy explains how {{ $legal['company_name'] }} trading as {{ $legal['trading_name'] }} ("Lifna", "we", "us") handles personal data
        when you use lifna.io, Lifna Cloud (cloud.lifna.io) and the Drupal sites we host for customers.
    </p>

    <h2>Who we are</h2>
    <p>
        Lifna provides managed Drupal hosting. For account, billing, support, and product operations data, Lifna is usually the data controller. For personal
        data that customers place inside hosted Drupal sites, Lifna is usually the processor and the customer is the controller.
    </p>
    <ul>
        <li>Legal entity: {{ $legal['company_name'] }}</li>
        @if (filled($legal['company_number']))
            <li>Company number: {{ $legal['company_number'] }}, registered in {{ $legal['jurisdiction'] }}</li>
        @endif
        <li>Registered address: {{ $legal['registered_address'] }}</li>
        <li>Privacy contact: <a href="mailto:{{ $legal['privacy_email'] }}">{{ $legal['privacy_email'] }}</a></li>
        <li>ICO registration: {{ $legal['ico_registration'] }}</li>
    </ul>

    <h2>Personal data we collect</h2>
    <ul>
        <li>Account data: name, email address, company, account type, role, team membership, and sign-in security settings. If you
            sign up with GitHub, we get your name, username and verified email address from GitHub.</li>
        <li>Agreement records: which version of our terms, privacy policy and data processing agreement you agreed to, when, and the IP address and browser you
            used. We also record when we email you about new terms.</li>
        <li>Billing data: Stripe customer IDs, plan and server charges, invoices, and payment status. Stripe holds your card details. We never see or store the
            full card number.</li>
        <li>Hosted site data: the Drupal files, databases, logs, backups, environment variables, domains and deploy history of customer sites.</li>
        <li>Support data: the messages you send us and our replies.</li>
        <li>Security and usage data: sign-in sessions, a record of actions taken on each site and who took them, server health, storage use, and error logs. IP
            addresses are used to limit repeated requests, and are recorded for some command-line data transfers.</li>
        <li>Interest registrations: name, email, company, account type, message, and submission time.</li>
    </ul>
    <p>
        <a href="{{ route('access') }}">What Lifna can access</a> explains in plain words what we can reach in your account and your sites.
    </p>

    <h2>Why we use personal data</h2>
    <div class="not-prose overflow-x-auto rounded-xl border border-line" tabindex="0" role="region" aria-label="Scrollable table">
        <table class="min-w-full divide-y divide-line text-sm">
            <thead class="bg-subtle">
                <tr>
                    <th class="px-4 py-3 text-left font-semibold text-fg-muted">Purpose</th>
                    <th class="px-4 py-3 text-left font-semibold text-fg-muted">Lawful basis</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                <tr>
                    <td class="px-4 py-3 text-fg-muted">Create accounts, provide hosting, deploy sites, run backups, and provide support.</td>
                    <td class="px-4 py-3 text-fg-muted">Contract and legitimate interests.</td>
                </tr>
                <tr>
                    <td class="px-4 py-3 text-fg-muted">Bill customers, process payments, manage failed payments, and keep accounting records.</td>
                    <td class="px-4 py-3 text-fg-muted">Contract, legitimate interests, and legal obligation.</td>
                </tr>
                <tr>
                    <td class="px-4 py-3 text-fg-muted">Secure the platform, investigate abuse, keep audit logs, and prevent unauthorised access.</td>
                    <td class="px-4 py-3 text-fg-muted">Legitimate interests and legal obligation.</td>
                </tr>
                <tr>
                    <td class="px-4 py-3 text-fg-muted">Respond to early-access interest and product enquiries.</td>
                    <td class="px-4 py-3 text-fg-muted">Legitimate interests or consent where required.</td>
                </tr>
                <tr>
                    <td class="px-4 py-3 text-fg-muted">Send essential service emails about accounts, security, billing, support, and hosted sites.</td>
                    <td class="px-4 py-3 text-fg-muted">Contract and legitimate interests.</td>
                </tr>
            </tbody>
        </table>
    </div>

    <h2>Where data is kept</h2>
    <ul>
        <li>Your sites, with their databases and files, run on Hetzner servers in the region chosen when the server was created. Hetzner has regions in Germany,
            Finland, the United States and Singapore. Hetzner also keeps daily copies of the whole server.</li>
        <li>Lifna’s own dashboard and database, site backups and exports are kept with our application hosting and storage providers. Site backups are encrypted
            on your server before they are uploaded.</li>
        <li>Email that Lifna sends, and email your site sends through the Lifna relay, is processed in the United States by Resend.</li>
    </ul>
    <p>
        Some of these companies process data outside the UK. Where the law requires a safeguard for that, we rely on adequacy regulations, the UK
        International Data Transfer Addendum or Standard Contractual Clauses. The <a href="{{ route('subprocessors') }}">Subprocessors</a> page lists each
        company, what it receives and where.
    </p>

    <h2>Cookies</h2>
    <p>
        Lifna uses only essential cookies: to keep you signed in, to protect forms, and to block abusive traffic. We do not use advertising cookies or
        cross-site trackers. See the <a href="{{ route('cookies') }}">Cookie Policy</a> for details.
    </p>

    <h2>How long we keep it</h2>
    <div class="not-prose overflow-x-auto rounded-xl border border-line" tabindex="0" role="region" aria-label="Scrollable table">
        <table class="min-w-full divide-y divide-line text-sm">
            <thead class="bg-subtle">
                <tr>
                    <th class="px-4 py-3 text-left font-semibold text-fg-muted">Data</th>
                    <th class="px-4 py-3 text-left font-semibold text-fg-muted">Kept for</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ([
        ['Your account', 'Until you ask us to delete it, then ' . config('lifna.deletion_retention_days') . ' more days in case you change your mind. Your sites are removed first, so it can take longer if one of their servers can’t be reached.'],
        ['A site you delete', 'Removal from the server starts straight away. There is no waiting period. The site counts as deleted only once its servers confirm that it is gone. If one can’t be reached, the site and its backups stay and we try again every hour. If a server is disconnected from Lifna before that, data can stay on it.'],
        ['Site backups', 'Lifna aims to keep ' . config('lifna.backup.retention.daily') . ' daily, ' . config('lifna.backup.retention.weekly') . ' weekly and ' . config('lifna.backup.retention.monthly') . ' monthly copies. Older copies can stay longer than that. Deleting a site deletes all its backups, exports and other stored copies. Deleting a single environment keeps its backups. If you deleted a site before this version of the policy, ask us to check for leftover backups and delete them.'],
        ['Exports you create', config('lifna.export_expiry_hours') . ' hours, then deleted.'],
        ['Site activity records', 'As long as the site exists.'],
        ['Support messages', 'As long as the account of the person who opened the ticket exists.'],
        ['Server use figures', config('lifna.autoscale.usage_retention_days') . ' days.'],
        ['Uptime incidents', \App\Models\UptimeIncident::RETENTION_DAYS . ' days after they end.'],
        ['Agreement records', 'As long as your account exists.'],
        ['Invoices and payment records', 'As long as tax and accounting law requires.'],
    ] as [$what, $howLong])
                    <tr>
                        <td class="px-4 py-3 text-fg-muted">{{ $what }}</td>
                        <td class="px-4 py-3 text-fg-muted">{{ $howLong }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <h2>Your rights</h2>
    <p>
        You can ask us for a copy of your personal data, or ask us to correct, delete, restrict or move it. You can object to how we use it, and withdraw
        consent where we rely on it. We answer within one month. Request a copy or delete your account from
        <strong>Account settings</strong>, or write to <a href="mailto:{{ $legal['privacy_email'] }}">{{ $legal['privacy_email'] }}</a>.
    </p>
    <p>
        If your data is in a website that one of our customers runs, ask that website first. They decide how it is used, and we help them answer you.
    </p>
    <p>
        We do not make decisions about you by automated means that have legal or similarly significant effects.
    </p>

    <h2>Security</h2>
    <p>
        Lifna uses HTTPS, encrypted storage for secrets, encrypted backups, two-factor sign-in, role-based access, and separate networks and containers for each
        hosted site. Servers block password sign-in over SSH and install security updates daily. No internet service is free of risk.
    </p>

    <h2>Complaints</h2>
    <p>
        To complain about how we handle personal data, email <a href="mailto:{{ $legal['privacy_email'] }}">{{ $legal['privacy_email'] }}</a>. We acknowledge
        complaints within 30 days, look into them, and tell you the outcome. You can also complain to the
        <a href="https://ico.org.uk/make-a-complaint/">Information Commissioner’s Office</a> or your local data protection authority.
    </p>

    <h2>Changes</h2>
    <p>
        We will update this page when our processing changes. If a material change affects active customers, we will give appropriate notice through the app
        or by email.
    </p>
</x-marketing-shell>
