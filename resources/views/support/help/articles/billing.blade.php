@php
    $plans = app(\App\Services\Billing\PlanCatalogue::class);
    $selling = $plans->billingEnabled();
    $trialDays = $plans->trialDays();
    $graceDays = $plans->graceDays();
@endphp
<p>What you pay has two parts: the servers your sites run on, and one Lifna plan for the workspace. Sites that started on the earlier per-site plan keep it.</p>

<h2>Workspace plans</h2>
<p>A plan belongs to your personal space or to a team, and everyone in the team shares it. It is sized by how many servers you have. Lifna creates each server
    and sets it up for Drupal, then deploys and backs up the sites on it:</p>
<ul>
    @foreach ($plans->onSale() as $plan)
        <li><strong>{{ $plan->label }}</strong>:
            {{ lcfirst($plan->serversLabel()) }}{{ $plan->price() ? ', ' . $plan->price() . ' a month' : '' }}{{ $plan->soldYearly() ? ' or ' . \App\Services\Billing\Money::short($plan->yearlyPence) . ' a year' : '' }}.
        </li>
    @endforeach
</ul>
@if ($plans->pricesConfirmed() && $plans->launchMonths() > 0)
    <p>New customers pay a lower launch price for their first {{ $plans->launchMonths() }} monthly payments. Your billing page shows the date the full price
        starts,
        and we email you a week before. An account with a discount of its own gets that instead.</p>
@endif
@if ($plans->soldYearly())
    <p>You can pay for the plan monthly or yearly{{ $plans->yearlySaving() ? ' (' . $plans->yearlySaving() . ')' : '' }}. Servers are always charged monthly.
        The
        launch price is for monthly payments only. We email you 30 days before a yearly plan renews.</p>
@endif
<p>Websites, environments and people are not charged for. {{ $plans->pricesConfirmed() ? $plans->taxNote() : 'Prices are still being confirmed.' }}
    @unless ($selling)
        Plans can't be bought yet, and nothing changes on your current subscription until you choose one.
    @endunless
</p>
<p>A server counts from the moment you add it, including while it is being created or is offline. Removing it frees its place. When every place is taken you can
    still
    deploy, and add sites and environments to the servers you have.</p>

<h2>Servers</h2>
<p>Several sites can share one server. Lifna creates them at Hetzner and bills you for them, on a separate monthly invoice, at what the provider charges Lifna
    for the server, its IP address and daily backups, tax included. You see its price before you create it. A server you connected
    yourself earlier is still billed to you by its provider.</p>
<p>Extra backup storage, email in volume, domains and other outside services are paid to whoever provides them.</p>

@if ($selling)
    <h2>The trial</h2>
    @if ($trialDays > 0)
        <p>A new workspace can try {{ $plans->trialNeedsCard() ? 'any plan' : 'the smallest plan' }} free for {{ $trialDays }} days. One trial for each
            person
            and workspace.
            {{ $plans->trialNeedsCard() ? 'You add a card when you start. The plan is charged to it when the trial ends, unless you cancel first.' : 'It needs no card and ends by itself: nothing is charged unless you choose a plan.' }}
        </p>
        <p>The trial covers the Lifna plan, not servers. A server Lifna creates for you is charged from the day it is created, on a monthly invoice, during the
            trial too. It keeps being charged after a trial is cancelled, until you delete it.</p>
    @endif

    <h2>Changing plan</h2>
    <p>Owners and admins can change the plan under <a href="{{ route('workspace.subscription') }}">Usage and billing</a>. Moving up happens straight away, and
        you see what is due today before you
        confirm. Moving down happens at your next renewal, and only once your servers fit the smaller plan. Lifna never removes a server for you.</p>
    @if ($plans->soldYearly())
        <p>Switching from monthly to yearly starts your year that day, and what is left of the month comes off the price. Switching back to monthly waits until
            the
            year you have paid for ends. If you need a bigger plan during the year, you pay the difference for the rest of it.</p>
    @endif

    <h2>If a payment fails, or you cancel</h2>
    <p>Only an owner can cancel. The plan then runs to the end of the time you have paid for. After a cancellation, a trial that ends or a failed payment,
        everything carries on for
        {{ $graceDays }} more days. Lifna emails you before anything changes.</p>
    <p>After that you can't add servers, sites or preview environments, and pushes stop deploying by themselves. Your websites, workers, cron, backups, security
        checks, certificates,
        exports and manual deploys carry on. Paying brings everything back at once. Lifna never deletes a website, a backup or a server because a plan ended.
    </p>
    <p>A server billed through Lifna is separate from the plan. It is charged until you remove it.</p>
@endif

<h2>The earlier per-site plan</h2>
<p>Older sites are paid for one by one: a free trial, then the Live plan for that site. They keep it and are billed as before. Lifna emails you 7 days and 1 day
    before such a trial ends, and you can <a href="{{ route('support.create', ['type' => 'extend_free_period']) }}">ask for more time</a>. Lifna no longer sells
    extra visitors, bandwidth or storage. Add-ons you already have stay on your invoice until you remove them on the site's <strong>Usage</strong> page. These
    sites are billed to the
    person who created them, whichever team they're in.</p>
<p>If a payment for the per-site plan fails, the site keeps running while you update your card. After 7 days, deploys and domain changes are paused. After 14
    days, the site is
    suspended.</p>

<h2>Card and invoices</h2>
<p>Open <a href="{{ route('workspace.billing') }}">Usage and billing</a> in the sidebar for your card, your bill so far and your invoices, each with a link to
    view or download it.
    Choose <strong>Add a card</strong> or <strong>Change card</strong>, type the new one and choose <strong>Save card</strong>. The card number goes straight to
    Stripe and Lifna never sees it.</p>
<p>Under billing details, enter the company or name, address, invoice email and VAT or tax number to show on invoices, then choose <strong>Save billing
        details</strong>. If anything on an invoice looks wrong, <a href="{{ route('support.create', ['type' => 'billing_issue']) }}">open
        a billing ticket</a>.</p>
