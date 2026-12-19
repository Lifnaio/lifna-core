@php
    $legal = config('lifna.legal');
@endphp

<x-marketing-shell title="Subprocessors" :lastUpdated="$legal['dpa_version']">
    <p>
        Lifna uses the subprocessors below to provide hosting, payments, email, and operational support. This list is part of the
        <a href="{{ route('dpa') }}">Data Processing Agreement</a>.
    </p>

    <div class="not-prose overflow-x-auto rounded-xl border border-slate-200 mt-6">
        <table class="min-w-full divide-y divide-slate-100 text-sm">
            <thead class="bg-slate-50">
                <tr>
                    <th class="px-5 py-3 text-left font-semibold text-slate-700">Subprocessor</th>
                    <th class="px-5 py-3 text-left font-semibold text-slate-700">Purpose</th>
                    <th class="px-5 py-3 text-left font-semibold text-slate-700">Data</th>
                    <th class="px-5 py-3 text-left font-semibold text-slate-700">Location and safeguards</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <tr class="hover:bg-slate-50">
                    <td class="px-5 py-3 font-medium text-slate-900">Hetzner Online GmbH</td>
                    <td class="px-5 py-3 text-slate-600">Cloud hosting, networking, volumes, object storage, and server infrastructure.</td>
                    <td class="px-5 py-3 text-slate-600">Application data, tenant Drupal data, backups, exports, logs, and infrastructure metadata.</td>
                    <td class="px-5 py-3 text-slate-600">EU data centres selected for Lifna production. Hetzner DPA and TOMs apply.</td>
                </tr>
                <tr class="hover:bg-slate-50">
                    <td class="px-5 py-3 font-medium text-slate-900">Stripe Payments Europe / Stripe, Inc.</td>
                    <td class="px-5 py-3 text-slate-600">Payment processing, subscriptions, invoices, and billing webhooks.</td>
                    <td class="px-5 py-3 text-slate-600">Billing contact, Stripe customer ID, subscription data, invoice/payment status, and payment metadata.
                    </td>
                    <td class="px-5 py-3 text-slate-600">UK, EEA, and US processing with Stripe transfer safeguards.</td>
                </tr>
                <tr class="hover:bg-slate-50">
                    <td class="px-5 py-3 font-medium text-slate-900">Plus Five Five, Inc. (Resend)</td>
                    <td class="px-5 py-3 text-slate-600">Transactional email for account, billing, security, platform, and optional tenant-site email relay.
                    </td>
                    <td class="px-5 py-3 text-slate-600">Recipient email, sender details, message content, delivery logs, and SMTP metadata.</td>
                    <td class="px-5 py-3 text-slate-600">US processing with Resend DPA and transfer safeguards.</td>
                </tr>
                <tr class="hover:bg-slate-50">
                    <td class="px-5 py-3 font-medium text-slate-900">Better Stack, Inc.</td>
                    <td class="px-5 py-3 text-slate-600">Uptime checks for live sites and the platform, and the public status page.</td>
                    <td class="px-5 py-3 text-slate-600">Site URLs and names, check results, and the email addresses of Lifna staff who receive alerts.</td>
                    <td class="px-5 py-3 text-slate-600">Better Stack DPA and transfer safeguards apply.</td>
                </tr>
                <tr class="hover:bg-slate-50">
                    <td class="px-5 py-3 font-medium text-slate-900">Git provider configured by customer</td>
                    <td class="px-5 py-3 text-slate-600">Repository import, deploys, branch workflows, and update branches.</td>
                    <td class="px-5 py-3 text-slate-600">Repository URL, branch metadata, commit metadata, and customer-provided access token.</td>
                    <td class="px-5 py-3 text-slate-600">Depends on customer configuration and provider terms.</td>
                </tr>
                <tr class="hover:bg-slate-50">
                    <td class="px-5 py-3 font-medium text-slate-900">Error monitoring provider, if enabled</td>
                    <td class="px-5 py-3 text-slate-600">Production exception and reliability monitoring.</td>
                    <td class="px-5 py-3 text-slate-600">Error traces, request metadata, environment metadata, and redacted diagnostic context.</td>
                    <td class="px-5 py-3 text-slate-600">Optional. Enable only with a signed DPA and configured data scrubbing.</td>
                </tr>
            </tbody>
        </table>
    </div>

    <h2>Changes</h2>
    <p>
        We will update this page before adding or replacing a material subprocessor. Customers with active accounts may object where required by applicable
        data protection law by contacting <a href="mailto:{{ $legal['privacy_email'] }}">{{ $legal['privacy_email'] }}</a>.
    </p>
</x-marketing-shell>
