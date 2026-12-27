@php
    $legal = config('lifna.legal');
@endphp

<x-marketing-shell title="Subprocessors" :lastUpdated="$legal['dpa_version']">
    <p>
        Lifna uses the subprocessors below to provide hosting, payments, email, and operational support. This list is part of the
        <a href="{{ route('dpa') }}">Data Processing Agreement</a>.
    </p>

    <div class="not-prose overflow-x-auto rounded-xl border border-line mt-6" tabindex="0" role="region" aria-label="Scrollable table">
        <table class="min-w-full divide-y divide-line text-sm">
            <thead class="bg-subtle">
                <tr>
                    <th class="px-5 py-3 text-left font-semibold text-fg-muted">Subprocessor</th>
                    <th class="px-5 py-3 text-left font-semibold text-fg-muted">Purpose</th>
                    <th class="px-5 py-3 text-left font-semibold text-fg-muted">Data</th>
                    <th class="px-5 py-3 text-left font-semibold text-fg-muted">Location and safeguards</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ([
        ['Hetzner Online GmbH', 'Servers that run customer sites, and daily copies of each server.', 'Site databases, files, logs and settings.', 'The region chosen for the server: Germany, Finland, the United States or Singapore.'],
        ['Laravel Cloud', 'Runs the Lifna dashboard and its database, queues and scheduled jobs.', 'Account, team, billing and support data, site settings, encrypted secrets, and activity records.', 'Contact us for the current region.'],
        ['Cloudflare, Inc.', 'Object storage and web traffic protection, supplied through Laravel Cloud.', 'Encrypted site backups, temporary site exports, and visitor IP addresses for Lifna’s own pages.', 'Contact us for the current storage region. Web traffic is handled at Cloudflare’s nearest location.'],
        ['Stripe', 'Payments, subscriptions and invoices.', 'Billing contact, card details entered in Stripe’s form, invoices and payment status.', 'UK, EEA and US, with Stripe’s transfer safeguards.'],
        ['Plus Five Five, Inc. (Resend)', 'Email from Lifna, and email from sites that use the Lifna relay.', 'Recipient address, sender, message content and delivery logs.', 'United States, under Standard Contractual Clauses and the UK Addendum.'],
        ['bunny.net', 'DNS for sites, and the CDN for sites that switch it on.', 'Visitor requests to those sites, cached pages and files, and access logs with shortened IP addresses.', 'Worldwide edge network.'],
        ...config('lifna.features.client_access') && filled(config('lifna.ai.openai_api_key')) ? [['OpenAI', 'Suggests client tasks when an agency asks for them.', 'Client site names, addresses, status and billing status.', 'United States.']] : [],
    ] as [$company, $purpose, $data, $location])
                    <tr class="hover:bg-subtle">
                        <td class="px-5 py-3 font-medium text-fg">{{ $company }}</td>
                        <td class="px-5 py-3 text-fg-muted">{{ $purpose }}</td>
                        <td class="px-5 py-3 text-fg-muted">{{ $data }}</td>
                        <td class="px-5 py-3 text-fg-muted">{{ $location }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <h2>Services you connect yourself</h2>
    <p>
        These work under your own agreement with them, and only receive data once you connect them: GitHub, AI assistants, your own email provider, and log or
        performance services such as Logz.io and New Relic.
    </p>

    <h2>Services that get no customer site data</h2>
    <ul>
        <li>UptimeRobot checks that Lifna itself is running.</li>
        <li>Have I Been Pwned checks for leaked passwords. It receives the first five characters of a scrambled form of the password, never the password or your
            email address.</li>
        <li>The npm registry receives the names and versions of packages your site uses, to look for security advisories.</li>
    </ul>

    <h2>Changes</h2>
    <p>
        We will update this page before adding or replacing a material subprocessor. Customers with active accounts may object where required by applicable
        data protection law by contacting <a href="mailto:{{ $legal['privacy_email'] }}">{{ $legal['privacy_email'] }}</a>.
    </p>
</x-marketing-shell>
