<p>What you pay has two parts: the server your sites run on, and a Lifna plan. Sites that started on the earlier per-site plan keep it.</p>

<h2>Servers</h2>
<p>Every new site runs on a server of your own. A server Lifna creates at Hetzner or DigitalOcean is billed through Lifna at the provider's price plus a
    management fee, shown before you create it. A server you connect yourself is billed to you by its provider; Lifna doesn't charge for the server.
    Several sites can share one server.</p>

<h2>Workspace plans</h2>
<p>Lifna is moving to one plan per workspace, sized by how many servers Lifna manages, however many sites run on them. Servers are paid separately. The plans are shown on the Billing
    page. @if (app(\App\Services\Billing\PlanCatalogue::class)->pricesConfirmed())
        You can't buy one there yet, and nothing changes on your current subscription until you choose a new plan.
    @else
        Prices are still being confirmed, so none of them can be bought yet, and nothing changes on your current subscription until you choose a new plan.
    @endif
</p>

<h2>The earlier per-site plan</h2>
<p>Older sites are paid for one by one: a free trial, then the Live plan for that site. They keep it and are billed as before. Lifna emails you 7 days and 1 day
    before such a trial ends, and you can <a href="{{ route('support.create', ['type' => 'extend_free_period']) }}">ask for more time</a>. Lifna no longer sells
    extra visitors, bandwidth or storage. Add-ons you already have stay
    on your invoice until you remove them on the site's <strong>Usage</strong> page.</p>
<p>Open <strong>Usage</strong> in the site sidebar to see visitors, bandwidth, storage and deployments over the last 7 to 90 days, and how full the server
    is.</p>

<h2>Payment method and invoices</h2>
@if (Route::has('workspace.billing'))
    <p>Open <a href="{{ route('workspace.billing') }}">Billing</a> in the workspace section of the sidebar. It shows:</p>
@else
    <p>Open <strong>Billing</strong> in the workspace section of the sidebar. It shows:</p>
@endif
<ul>
    <li><strong>Plan</strong>: your current plan, how many of your sites are live, and the workspace plans that are coming.</li>
    <li><strong>Payment method</strong>: the card your sites are charged to. Choose <strong>Add payment method</strong> or <strong>Manage payment
            method</strong> to open Stripe's secure billing page, then come back to Lifna when you're done.</li>
    <li><strong>Invoices</strong>: your last 12 invoices, each with a link to view or download it.</li>
</ul>
<p>Sites are billed to the person who created them, whichever team they're in, so the Billing page lists every site billed to you.</p>

<h2>If a payment fails</h2>
<p>Lifna lets you know and keeps the site running while you update your card on the Billing page. After 7 days, deploys and domain changes are paused. After 14
    days, the site is suspended. If anything on an invoice looks wrong, <a href="{{ route('support.create', ['type' => 'billing_issue']) }}">open a billing
        ticket</a>.</p>
