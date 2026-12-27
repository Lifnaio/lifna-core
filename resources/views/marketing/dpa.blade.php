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
        service from urgent security or abuse risk. The Customer is responsible for ensuring its instructions are lawful. Lifna will tell the Customer if it
        believes an instruction breaks data protection law, or if a law requires processing the Customer did not ask for, unless that law forbids it.
    </p>

    <h2>Confidentiality and access</h2>
    <p>
        Everyone Lifna authorises to process Customer personal data must keep it confidential. <a href="{{ route('access') }}">What Lifna can access</a>
        describes which data Lifna’s software and administrators can reach.
    </p>

    <h2>Security measures</h2>
    <ul>
        <li>HTTPS for the dashboard and hosted sites.</li>
        <li>Environment variables and other secrets encrypted in Lifna’s database.</li>
        <li>Site backups encrypted on the server before upload, each with its own key.</li>
        <li>Two-factor sign-in, and role checks on sites, exports, deploys, consoles and secrets.</li>
        <li>A separate network and separate containers for each site.</li>
        <li>Signed jobs from a fixed list between Lifna and each server.</li>
        <li>SSH by key only, protection against repeated sign-in attempts, and daily operating system security updates on servers.</li>
        <li>A record of deploys, backups, downloads, console sessions, database queries and environment variable changes, with the name of the person who made
            them.</li>
        <li>Removal of common personal data when production is copied to a test environment or pulled to a developer’s machine. This covers Drupal accounts,
            sessions, logs, Webform submissions and contact messages. It does not find personal data in other fields, and it does not apply to databases
            downloaded from the Export page.</li>
    </ul>

    <h2>Subprocessors</h2>
    <p>
        The Customer gives general authorisation for Lifna to use subprocessors needed to provide the service. Current subprocessors are listed at
        <a href="{{ route('subprocessors') }}">Subprocessors</a>. Lifna will update the list before adding or replacing material subprocessors, giving
        Customers a reasonable opportunity to object where required by applicable data protection law. Lifna will hold each subprocessor to data protection
        terms equivalent to these, and stays responsible to the Customer for what its subprocessors do.
    </p>

    <h2>International transfers</h2>
    <p>
        The Customer chooses the Hetzner region its sites run in, which can be in Germany, Finland, the United States or Singapore. Choosing a region is an
        instruction to process site data there. Backups, email and other services may be processed elsewhere, as listed on the Subprocessors page. Where
        required, Lifna relies on safeguards such as adequacy regulations, the UK International Data Transfer Addendum, or EU Standard Contractual Clauses.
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
        Customers can export site databases and public files from Lifna, and their code stays in their own repository. When the service ends, Lifna will
        return or delete Customer personal data, as the Customer chooses, unless the law requires Lifna to keep it. Deleting a site
        removes it from its servers and then deletes its backups, exports and other stored copies. The deletion is complete only once every server confirms. If
        a
        server can’t be reached, the site and its backups stay and Lifna tries again every hour.
    </p>
    <p>
        Some data needs a separate step. A server that is disconnected from Lifna before a deletion finishes can keep data. Deleting a single environment keeps
        its backups until the site is deleted. Backups of sites deleted before this version of the DPA may remain in storage, and Lifna will delete them when
        the
        Customer asks.
    </p>

    <h2>Audit</h2>
    <p>
        Lifna will make available the information needed to demonstrate compliance with this DPA, and will allow and contribute to audits by the Customer or
        an auditor it appoints. Audits must be scoped, scheduled in advance, and conducted
        without compromising the security or confidentiality of other customers.
    </p>

    <h2>Conflict</h2>
    <p>
        If this DPA conflicts with the Terms, this DPA controls for the processing of Customer personal data.
    </p>
</x-marketing-shell>
