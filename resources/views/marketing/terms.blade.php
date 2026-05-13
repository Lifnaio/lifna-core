@php
    $legal = config('lifna.legal');
@endphp

<x-marketing-shell title="Terms of Service" :lastUpdated="$legal['terms_version']">
    <p>
        These Terms govern access to Lifna, a managed Drupal hosting platform provided by {{ $legal['company_name'] }} trading as {{ $legal['trading_name'] }}.
        By using Lifna, you agree to these Terms, the <a href="{{ route('privacy') }}">Privacy Policy</a>, and, where Lifna processes hosted site data for you,
        the <a href="{{ route('dpa') }}">Data Processing Agreement</a>.
    </p>

    <h2>Service</h2>
    <p>
        Lifna provides tools to create, host, back up, deploy, and update Drupal sites. The service includes live and non-production environments, platform
        URLs, deploy logs, security update workflows, backups, and account support. Some features are early-access or MVP features and may change as the
        platform matures.
    </p>

    <h2>Accounts</h2>
    <ul>
        <li>You must provide accurate account and billing information.</li>
        <li>You are responsible for access to your account, including who you invite or authorise.</li>
        <li>You must keep credentials, API keys, SSH keys, and environment secrets secure.</li>
        <li>Lifna may block or suspend accounts that create security, billing, legal, or abuse risk.</li>
    </ul>

    <h2>Customer content and hosted sites</h2>
    <p>
        You remain responsible for the content, configuration, lawful basis, privacy notices, cookie notices, and user data in your Drupal sites. Lifna does
        not decide what personal data you collect from your site visitors or customers. You must not host content or services that are illegal, abusive,
        malware-related, infringing, or designed to attack or disrupt third-party systems.
    </p>

    <h2>Billing</h2>
    <ul>
        <li>Development use may be free during the published free development period.</li>
        <li>The base live-site price is GBP {{ number_format(config('lifna.base_price_pence') / 100, 2) }} per month per live site, unless agreed otherwise.
        </li>
        <li>Billing starts when a live site uses a custom domain or when another paid feature is activated.</li>
        <li>Add-ons such as storage or Solr may be billed separately at the prices shown in the app.</li>
        <li>Stripe processes payment details. Lifna does not store full card numbers.</li>
    </ul>

    <h2>Backups, restores, and updates</h2>
    <p>
        Lifna provides backups and update workflows to reduce operational risk, but you should still check critical sites after deploys and maintain your own
        export or backup where your business requires it. Security updates may be prepared in a test environment for review before production approval.
    </p>

    <h2>Availability and maintenance</h2>
    <p>
        We aim to keep Lifna reliable and secure. We may perform maintenance, apply urgent security fixes, restrict abusive traffic, or temporarily suspend
        affected services where needed to protect the platform or hosted sites.
    </p>

    <h2>Security responsibilities</h2>
    <ul>
        <li>Lifna secures the platform infrastructure, app, tenant routing, and hosting controls.</li>
        <li>You are responsible for lawful site content, admin users, custom code, third-party Drupal modules, and secrets you add.</li>
        <li>You must report suspected security issues to <a href="mailto:{{ $legal['security_email'] }}">{{ $legal['security_email'] }}</a>.</li>
    </ul>

    <h2>Data protection</h2>
    <p>
        For account and billing operations, Lifna is normally a controller. For personal data inside customer Drupal sites, Lifna is normally a processor
        acting on customer instructions. The DPA describes the processing terms for hosted site data.
    </p>

    <h2>Termination</h2>
    <p>
        You may request account or site deletion from the app. Lifna may suspend or terminate access for non-payment, serious misuse, security risk, or breach
        of these Terms. Deletion and retention are described in the Privacy Policy and DPA.
    </p>

    <h2>Liability</h2>
    <p>
        Lifna is provided with reasonable care and skill. To the fullest extent permitted by law, Lifna is not responsible for indirect loss, loss of profit,
        loss caused by customer code or configuration, or loss caused by third-party services outside our reasonable control. Nothing in these Terms limits
        liability that cannot lawfully be limited.
    </p>

    <h2>Governing law</h2>
    <p>
        These Terms are governed by the laws of {{ $legal['jurisdiction'] }}, unless a mandatory local law gives you additional rights.
    </p>

    <h2>Contact</h2>
    <p>
        Questions about these Terms can be sent to <a href="mailto:{{ $legal['support_email'] }}">{{ $legal['support_email'] }}</a>.
    </p>
</x-marketing-shell>
