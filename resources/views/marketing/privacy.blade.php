@php
    $legal = config('lifna.legal');
@endphp

<x-marketing-shell title="Privacy Policy" :lastUpdated="$legal['privacy_version']">
    <p>
        This Privacy Policy explains how {{ $legal['company_name'] }} trading as {{ $legal['trading_name'] }} ("Lifna", "we", "us") handles personal data
        when you use lifna.io, app.lifna.io, and the Lifna Drupal hosting platform.
    </p>

    <h2>Who we are</h2>
    <p>
        Lifna provides managed Drupal hosting. For account, billing, support, and product operations data, Lifna is usually the data controller. For personal
        data that customers place inside hosted Drupal sites, Lifna is usually the processor and the customer is the controller.
    </p>
    <ul>
        <li>Legal entity: {{ $legal['company_name'] }}</li>
        <li>Registered address: {{ $legal['registered_address'] }}</li>
        <li>Privacy contact: <a href="mailto:{{ $legal['privacy_email'] }}">{{ $legal['privacy_email'] }}</a></li>
        <li>ICO registration: {{ $legal['ico_registration'] }}</li>
    </ul>

    <h2>Personal data we collect</h2>
    <ul>
        <li>Account data: name, email address, company, account type, role, and authentication metadata.</li>
        <li>Billing data: Stripe customer IDs, subscription state, invoices, payment status, and billing events. We do not store full card details.</li>
        <li>Hosted site data: Drupal files, databases, logs, backups, environment variables, domains, and deployment metadata for customer sites.</li>
        <li>Support data: messages, replies, operational notes, and troubleshooting context that you provide.</li>
        <li>Security and usage data: IP addresses, request metadata, login attempts, audit events, action logs, container health, storage usage, and error logs.
        </li>
        <li>Interest registrations: name, email, company, account type, message, and submission timestamp.</li>
    </ul>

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

    <h2>Hosting and subprocessors</h2>
    <p>
        Lifna hosts production infrastructure with Hetzner in the EU. Tenant Drupal containers, databases, backups, exports, and repository data are intended
        to stay in EU-hosted infrastructure unless you configure a third-party integration or ask us to transfer data elsewhere. We use subprocessors for
        infrastructure, payments, email, and support operations. The current list is published at <a href="{{ route('subprocessors') }}">Subprocessors</a>.
    </p>

    <h2>Cookies</h2>
    <p>
        Lifna currently uses only essential cookies for login sessions, CSRF protection, and optional "remember me" login. We do not currently use advertising
        cookies or cross-site marketing trackers. See the <a href="{{ route('cookies') }}">Cookie Policy</a> for details.
    </p>

    <h2>Retention</h2>
    <ul>
        <li>Account records are kept while the account is active and then deleted or anonymised after the configured deletion process completes.</li>
        <li>Deletion requests are scheduled with a {{ config('lifna.deletion_retention_days') }}-day safety period unless immediate removal is required.</li>
        <li>Backups are retained for up to {{ config('lifna.backup_retention_days') }} days unless you delete the site or a shorter period applies.</li>
        <li>Data exports expire after {{ config('lifna.export_expiry_hours') }} hours and are purged by the scheduled cleanup job.</li>
        <li>Security, audit, billing, and abuse-prevention logs may be retained where necessary to protect the platform and meet legal obligations.</li>
    </ul>

    <h2>Your rights</h2>
    <p>
        Depending on where you are located, you may have rights to access, correct, erase, restrict, object to, or export your personal data. You may also
        have the right to withdraw consent where processing is based on consent. Account holders can request data exports and account deletion from the
        account area, or by contacting <a href="mailto:{{ $legal['privacy_email'] }}">{{ $legal['privacy_email'] }}</a>.
    </p>

    <h2>Security</h2>
    <p>
        Lifna uses HTTPS, encrypted session cookies, role-based access controls, encrypted storage for secrets, rate limits on sensitive routes, audit logs,
        host firewalls, fail2ban, and isolated Docker environments for hosted Drupal sites. No internet service is risk-free, but we design Lifna to reduce
        access, retention, and blast radius wherever practical.
    </p>

    <h2>Complaints</h2>
    <p>
        Please contact us first so we can help. You may also complain to the UK Information Commissioner's Office or your local data protection authority.
    </p>

    <h2>Changes</h2>
    <p>
        We will update this page when our processing changes. If a material change affects active customers, we will give appropriate notice through the app
        or by email.
    </p>
</x-marketing-shell>
