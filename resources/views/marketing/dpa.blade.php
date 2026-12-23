@php
    $legal = config('lifna.legal');
@endphp

<x-marketing-shell title="Data Processing Agreement" :lastUpdated="$legal['dpa_version']">
    <p>
        This Data Processing Agreement ("DPA") forms part of the Terms of Service between the customer ("Customer") and
        {{ $legal['company_name'] }} trading as {{ $legal['trading_name'] }} ("Lifna"). It applies where Lifna processes personal data on behalf of the
        Customer in hosted Drupal sites, backups, exports, logs, and support workflows.
    </p>

    <h2>Roles</h2>
    <p>
        For hosted Drupal site data, the Customer is the controller and Lifna is the processor. For Lifna account, billing, security, and platform
        administration data, Lifna may act as an independent controller as described in the Privacy Policy.
    </p>

    <h2>Processing details</h2>
    <div class="not-prose overflow-x-auto rounded-xl border border-line" tabindex="0" role="region" aria-label="Scrollable table">
        <table class="min-w-full divide-y divide-line text-sm">
            <tbody class="divide-y divide-line">
                <tr>
                    <th class="w-48 bg-subtle px-4 py-3 text-left font-semibold text-fg-muted">Subject matter</th>
                    <td class="px-4 py-3 text-fg-muted">Managed Drupal hosting, deploys, backups, restores, security updates, monitoring, and support.</td>
                </tr>
                <tr>
                    <th class="bg-subtle px-4 py-3 text-left font-semibold text-fg-muted">Duration</th>
                    <td class="px-4 py-3 text-fg-muted">For the term of the Customer's use of Lifna and any deletion or retention period that follows.</td>
                </tr>
                <tr>
                    <th class="bg-subtle px-4 py-3 text-left font-semibold text-fg-muted">Nature</th>
                    <td class="px-4 py-3 text-fg-muted">Storage, hosting, transmission, backup, restoration, deployment, troubleshooting, and deletion.</td>
                </tr>
                <tr>
                    <th class="bg-subtle px-4 py-3 text-left font-semibold text-fg-muted">Purpose</th>
                    <td class="px-4 py-3 text-fg-muted">To provide Lifna hosting and operational services to the Customer.</td>
                </tr>
                <tr>
                    <th class="bg-subtle px-4 py-3 text-left font-semibold text-fg-muted">Data subjects</th>
                    <td class="px-4 py-3 text-fg-muted">Customer staff, agency users, Drupal site admins, site visitors, client contacts, and other people
                        whose data is placed in hosted sites.</td>
                </tr>
                <tr>
                    <th class="bg-subtle px-4 py-3 text-left font-semibold text-fg-muted">Data types</th>
                    <td class="px-4 py-3 text-fg-muted">Drupal account data, content, form submissions, logs, files, database records, configuration, secrets,
                        and metadata.</td>
                </tr>
            </tbody>
        </table>
    </div>

    <h2>Customer instructions</h2>
    <p>
        Lifna will process Customer personal data only to provide the service, follow documented Customer instructions, comply with law, or protect the
        service from urgent security or abuse risk. The Customer is responsible for ensuring its instructions are lawful.
    </p>

    <h2>Security measures</h2>
    <ul>
        <li>HTTPS for app and tenant traffic.</li>
        <li>Encrypted Laravel secrets and tenant environment variables at rest.</li>
        <li>Role-based access controls and policy checks around sites, exports, deploys, shells, and secrets.</li>
        <li>Tenant isolation through Docker containers and dedicated environment routing.</li>
        <li>Host firewall, fail2ban, queue supervision, and restricted deploy sudoers rules.</li>
        <li>Audit logs for sensitive actions such as downloads, deploys, backups, and environment operations.</li>
        <li>Backup retention, export expiry, and scheduled cleanup jobs to reduce stale sensitive data.</li>
    </ul>

    <h2>Subprocessors</h2>
    <p>
        The Customer gives general authorisation for Lifna to use subprocessors needed to provide the service. Current subprocessors are listed at
        <a href="{{ route('subprocessors') }}">Subprocessors</a>. Lifna will update the list before adding or replacing material subprocessors, giving
        Customers a reasonable opportunity to object where required by applicable data protection law.
    </p>

    <h2>International transfers</h2>
    <p>
        Lifna is designed to host customer site data in EU Hetzner infrastructure. Some subprocessors, such as payment or email providers, may process limited
        operational data outside the UK or EEA. Where required, Lifna relies on appropriate transfer safeguards such as adequacy regulations, the UK
        International Data Transfer Addendum, or EU Standard Contractual Clauses.
    </p>

    <h2>Assistance</h2>
    <p>
        Lifna will provide reasonable assistance for data subject requests, security incidents, DPIAs, and regulator enquiries where they relate to Customer
        personal data processed by Lifna. The Customer remains responsible for responding to its own data subjects unless otherwise agreed.
    </p>

    <h2>Personal data breach</h2>
    <p>
        Lifna will notify affected Customers without undue delay after becoming aware of a confirmed personal data breach affecting Customer personal data,
        and will provide information reasonably available to support Customer notification duties.
    </p>

    <h2>Return and deletion</h2>
    <p>
        Customers can export site databases, files, and code from Lifna. On deletion, Lifna will delete or anonymise Customer personal data unless retention is
        required for legal, billing, security, or dispute purposes. Backups and exports are deleted according to configured retention periods.
    </p>

    <h2>Audit</h2>
    <p>
        Lifna will make reasonable information available to demonstrate compliance with this DPA. Audits must be scoped, scheduled in advance, and conducted
        without compromising the security or confidentiality of other customers.
    </p>

    <h2>Conflict</h2>
    <p>
        If this DPA conflicts with the Terms, this DPA controls for the processing of Customer personal data.
    </p>
</x-marketing-shell>
