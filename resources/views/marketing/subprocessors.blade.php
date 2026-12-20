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
                <tr class="hover:bg-subtle">
                    <td class="px-5 py-3 font-medium text-fg">Hetzner Online GmbH</td>
                    <td class="px-5 py-3 text-fg-muted">Cloud hosting, networking, volumes, object storage, and server infrastructure.</td>
                    <td class="px-5 py-3 text-fg-muted">Application data, tenant Drupal data, backups, exports, logs, and infrastructure metadata.</td>
                    <td class="px-5 py-3 text-fg-muted">EU data centres selected for Lifna production. Hetzner DPA and TOMs apply.</td>
                </tr>
                <tr class="hover:bg-subtle">
                    <td class="px-5 py-3 font-medium text-fg">Stripe Payments Europe / Stripe, Inc.</td>
                    <td class="px-5 py-3 text-fg-muted">Payment processing, subscriptions, invoices, and billing webhooks.</td>
                    <td class="px-5 py-3 text-fg-muted">Billing contact, Stripe customer ID, subscription data, invoice/payment status, and payment metadata.
                    </td>
                    <td class="px-5 py-3 text-fg-muted">UK, EEA, and US processing with Stripe transfer safeguards.</td>
                </tr>
                <tr class="hover:bg-subtle">
                    <td class="px-5 py-3 font-medium text-fg">Plus Five Five, Inc. (Resend)</td>
                    <td class="px-5 py-3 text-fg-muted">Transactional email for account, billing, security, platform, and optional tenant-site email relay.
                    </td>
                    <td class="px-5 py-3 text-fg-muted">Recipient email, sender details, message content, delivery logs, and SMTP metadata.</td>
                    <td class="px-5 py-3 text-fg-muted">US processing with Resend DPA and transfer safeguards.</td>
                </tr>
                <tr class="hover:bg-subtle">
                    <td class="px-5 py-3 font-medium text-fg">Git provider configured by customer</td>
                    <td class="px-5 py-3 text-fg-muted">Repository import, deploys, branch workflows, and update branches.</td>
                    <td class="px-5 py-3 text-fg-muted">Repository URL, branch metadata, commit metadata, and customer-provided access token.</td>
                    <td class="px-5 py-3 text-fg-muted">Depends on customer configuration and provider terms.</td>
                </tr>
                <tr class="hover:bg-subtle">
                    <td class="px-5 py-3 font-medium text-fg">Error monitoring provider, if enabled</td>
                    <td class="px-5 py-3 text-fg-muted">Production exception and reliability monitoring.</td>
                    <td class="px-5 py-3 text-fg-muted">Error traces, request metadata, environment metadata, and redacted diagnostic context.</td>
                    <td class="px-5 py-3 text-fg-muted">Optional. Enable only with a signed DPA and configured data scrubbing.</td>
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
