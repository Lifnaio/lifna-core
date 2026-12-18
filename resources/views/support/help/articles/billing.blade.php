<p>Building a site on Lifna is free while you develop it. You pay when the site goes live on your own domain.</p>

<h2>Free trial</h2>
<p>New sites include a 60-day free trial with a preview address, deploys, backups and security updates. No card is needed. Lifna emails you 7 days and 1 day
    before a trial ends. If you need more time, <a href="{{ route('support.create', ['type' => 'extend_free_period']) }}">ask for an extension</a>.</p>

<h2>The Live plan</h2>
<p>The Live plan is £25 a month per site. It adds a MariaDB database, custom domains with SSL, 20,000 visitors a month and 5 GB of storage. Choose
    <strong>Activate Live plan</strong> on the site page and add a payment method. Adding a custom domain also starts billing.
</p>

<h2>Usage and add-ons</h2>
<p>Open <strong>Usage</strong> in the site sidebar to see storage, visitors and bandwidth over the last 7 to 90 days, and your plan limits.</p>
<ul>
    <li><strong>Storage</strong>: 5 GB included, then £5 for each extra 10 GB. Lifna warns you at 80%, and pauses deploys at 110% until you add storage or free
        some up.</li>
    <li><strong>Visitors</strong>: 20,000 unique visitors a month, reset on the 1st, then £5 for each extra 10,000.</li>
    <li><strong>Add-ons</strong>: Redis is free, and Meilisearch and RabbitMQ are £10 a month each. See <a
            href="{{ route('support.help.show', 'site-services') }}">PHP, Redis,
            search and access</a>.</li>
</ul>
<p>Changes to add-ons are prorated on your next invoice.</p>

<h2>Payment method and invoices</h2>
@if (Route::has('workspace.billing'))
    <p>Open <a href="{{ route('workspace.billing') }}">Billing</a> in the workspace section of the sidebar. It shows:</p>
@else
    <p>Open <strong>Billing</strong> in the workspace section of the sidebar. It shows:</p>
@endif
<ul>
    <li><strong>Plan</strong>: how many of your sites are live and what you're likely to pay this month, including add-ons and overage. <strong>Usage and
            spend</strong> in the sidebar breaks it down by site.</li>
    <li><strong>Payment method</strong>: the card your sites are charged to. Choose <strong>Add payment method</strong> or <strong>Manage payment
            method</strong> to open Stripe's secure billing page, then come back to Lifna when you're done.</li>
    <li><strong>Invoices</strong>: your last 12 invoices, each with a link to view or download it.</li>
</ul>
<p>Sites are billed to the person who created them, whichever team they're in, so the Billing page lists every site billed to you.</p>

<h2>If a payment fails</h2>
<p>Lifna lets you know and keeps the site running while you update your card on the Billing page. After 7 days, deploys and domain changes are paused. After 14
    days, the site is suspended. If anything on an invoice looks wrong, <a href="{{ route('support.create', ['type' => 'billing_issue']) }}">open a billing
        ticket</a>.</p>
