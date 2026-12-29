# Workspace plans, billing and the move off per-site pricing

One subscription per personal or team workspace, sized by its number of servers. Websites, environments and people are not charged for. Servers are paid separately.

Everything here ships switched off. Prices stay off public pages and nobody can subscribe until the switches below are set.

## Switches

| Variable | Default | Effect |
| --- | --- | --- |
| `LIFNA_PLAN_PRICES_CONFIRMED` | `false` | Shows prices, the calculator and the examples on public pages, and in `/plans.json` |
| `LIFNA_WORKSPACE_BILLING_ENABLED` | `false` | Workspaces subscribe, and server allowances apply |
| `LIFNA_PLAN_TAX_MODE` | empty | `vat_rate` (adds `LIFNA_VAT_PERCENT`), `stripe_tax`, or `none` while Lifna isn't VAT registered. Server invoices and the wording on every page follow it too. Checkout stays closed while empty |
| `LIFNA_PLAN_MOVES_ENABLED` | `false` | Lets an admin open the move of one customer from the per-site plan |
| `LIFNA_PLAN_TRIAL_DAYS` | `14` | `0` turns trials off |
| `LIFNA_PLAN_TRIAL_CARD_REQUIRED` | `true` | The trial starts at Stripe's checkout and covers the plan only. Servers are charged to the same card from the day they are created. With `false` no card is taken, so a server Lifna creates during a trial has nothing to be charged to |
| `LIFNA_PLAN_LAUNCH_MONTHS` | `3` | Monthly payments a new customer makes at the launch price. `0` turns it off |
| `LIFNA_PLAN_GRACE_DAYS` | `14` | Days between a plan ending or a payment failing and changes pausing |
| `LIFNA_PLAN_MANAGEMENT_FEE` | `false` | Also charge the server management fee to workspaces on these plans |
| `LIFNA_SERVER_AUTO_CREATE_LIMIT_PENCE` | `0` | Create an ordered server without an admin while the servers of a workspace with a plan, or a trial with a card, cost no more than this a month. `0` means an admin confirms every order. A trial without a card always waits for an admin |
| `LIFNA_CLIENT_ACCESS_ENABLED` | `false` | The older agency client accounts. Off keeps records readable and stops anything new |

## The catalogue

Approved by the owner on 24 December 2026 and again on 29 December: £15, £35 and £75 a month, by number of servers and never by person. `php artisan lifna:billing-plans --plans --check` compares these with the prices Stripe would charge. It only reads.

`config('lifna.plans.tiers')`, read only by `App\Services\Billing\PlanCatalogue`.

| Plan | Servers | A month | Launch price | A year | Variables |
| --- | --- | --- | --- | --- | --- |
| Starter | 1 | £15 | £10 | £150 | `LIFNA_PLAN_STARTER_*` |
| Professional | 5 | £35 | £25 | £350 | `LIFNA_PLAN_PROFESSIONAL_*` |
| Agency | 15 | £75 | £50 | £750 | `LIFNA_PLAN_AGENCY_*` |

Each has `SERVERS`, `PRICE_PENCE`, `LAUNCH_PRICE_PENCE`, `YEARLY_PRICE_PENCE`, `STRIPE_PRODUCT_ID`, `STRIPE_PRICE_ID`, `STRIPE_YEARLY_PRICE_ID` and `PREVIOUS_STRIPE_PRICE_IDS`.

To change a price, monthly or yearly: create a new Stripe price, move the old ID to `PREVIOUS_STRIPE_PRICE_IDS`, and set the new ID and pence. A subscription keeps the price and allowance it was sold with, so nobody already subscribed is affected. Other sites read `/plans.json`, which holds no price until prices are published.

An agreed price or allowance for one workspace is set under **Admin › Billing › Workspaces**, with a reason.

## How it fits together

- `Workspace`: one row per person or team, with its own Stripe customer. The per-site plan keeps using the user's customer, so the two never mix.
- `WorkspaceSubscription`: a copy of what Stripe says, plus the price and allowance that were sold.
- `WorkspaceSubscriptions`: every change. It checks who is asking. Owners and admins manage the plan; only an owner cancels.
- `WorkspaceBilling`: what a workspace may do now.
- Webhooks are signed, and each one makes Lifna read the subscription again from Stripe. A repeated or late event ends in the same state.

## Server allowance

Every server that isn't removed holds a place: being created, online, offline or paused. The place is taken inside a database lock when the server is saved, so the web, the API, the CLI and jobs follow one rule and two requests can't share the last place. Removing a server, or an order that fails, frees it. A full allowance never blocks a deploy, or a new site or environment on a server already there.

## Moving a server to another owner

**Servers › the server's menu › Move to a new owner**, or `/servers/{id}/transfer`. `App\Services\ServerTransferService` holds the rules.

- To another workspace the same person manages, it moves at once. To anyone else, they get an email and it moves when they accept, within seven days. The person who holds a personal server, or an owner of the team, can give it away. A team admin can't.
- Every site on the server goes with it, environments, variables, domains and backups included. Nothing changes on the machine.
- The new workspace's plan needs a free place, taken under the same lock as a new server.
- The billing period is closed and a new one opened, so each owner is invoiced for their own days.
- It is refused while the server is an order or resizing, while a site is moving to another server, or when a site is in a third workspace or also runs on another of the customer's servers. Going to another person, it is also refused for a site on the per-site plan or linked to an agency account.
- When the person changes, the site's older GitHub token is removed, because it is the previous owner's own. The GitHub App keeps working.
- When someone else accepts it, bigger sizes planned for later are cancelled, because the new owner never agreed to the extra cost. One already under way stays, so the server still comes back down.

Each move and offer is kept in `server_transfers`, and each site's activity shows the change of owner.

## When a plan is unpaid or over

| | During the grace period | After it |
| --- | --- | --- |
| Live sites, workers, cron | Carry on | Carry on |
| Backups, security checks, certificates, exports | Carry on | Carry on |
| Manual deploys | Yes | Yes |
| Deploys on push | Yes | Paused |
| New servers, sites and previews | Yes | Paused |
| Servers billed through Lifna | Billed until removed | Billed until removed |

Paying brings everything back at once. Nothing is ever deleted. `lifna:workspace-billing` sends the reminders and runs daily.

## Stripe set-up

Use test mode first.

1. `php artisan lifna:billing-plans --plans` shows what is missing. With `--create` it creates the monthly and yearly GBP prices and prints the lines to set. Don't run `--create` with live keys until the prices are approved.
2. Set the price IDs and `LIFNA_PLAN_TAX_MODE`.
3. The webhook at `/stripe/webhook` needs `customer.subscription.created`, `customer.subscription.updated`, `customer.subscription.deleted`, `customer.subscription.trial_will_end`, `invoice.paid`, `invoice.payment_failed` and `customer.updated` (a card changed in the portal).
4. Set `STRIPE_KEY` to the publishable key (`pk_…`) from the same account and mode as `STRIPE_SECRET`. The billing page needs it to show Stripe's card form.
5. In the customer portal, allow card and billing detail changes and turn plan changes and cancelling off. Lifna handles those, because it checks servers first.

## Card and billing details

Owners and admins change the card, and the name, email, address and tax number on invoices, under **Invoices and payment**. Stripe keeps all of it, and the page reads it from there. The card number is typed into Stripe's own frame, so it never reaches Lifna. A new card becomes the default for both the plan's subscription and the customer, because servers are invoiced on their own.

If `STRIPE_KEY` is missing, or is a test key beside a live secret, **Change card** opens Stripe's customer portal instead. Paying an unpaid invoice always happens on Stripe's page.

## Paying yearly

A year costs ten months. It covers the Lifna plan only: servers stay on their monthly invoice, because their price follows Hetzner's. Nothing about it shows on any page until `STRIPE_YEARLY_PRICE_ID` is set for a plan, so a deploy changes nothing by itself.

| Change | When | What is paid |
| --- | --- | --- |
| Monthly to yearly, same or bigger plan | Today | The year, less what is left of the month. The year starts today |
| Yearly to monthly | When the year ends | Nothing until then |
| Bigger plan, staying yearly | Today | The difference for the rest of the year |
| Smaller plan, monthly or yearly | At renewal | Nothing until then |
| Yearly to a bigger plan paid monthly | Refused | Move up on yearly first, then switch to monthly |
| Either way during a trial, same or bigger plan | Today | Nothing until the trial ends |

- Cancelling keeps the plan to the end of the year. Nothing is refunded by Lifna.
- Stripe charges at once when a price with another interval replaces the current one, so a change of interval that has to wait goes in a Stripe subscription schedule. Cancelling, or keeping the current plan, releases the schedule.
- The launch price is for monthly payments. Yearly prices need a Stripe product of their own, which `lifna:billing-plans --create` gives them: the launch coupon is tied to the monthly product, and would otherwise come off a whole year.
- A discount with an end date, or an agreed price, keeps a workspace on monthly, because one yearly payment would stretch it over twelve months. A discount given while a workspace is already on yearly applies at its next yearly payment, if it is still running then. A fixed amount off a month comes off a year twelve times.
- Billing contacts get an email 30 days before a yearly plan renews.

## Launch price

New customers pay `LAUNCH_PRICE_PENCE` for their first `LIFNA_PLAN_LAUNCH_MONTHS` monthly payments, counted from the first payment after the trial, then the plan's price. Anyone who has had a paid plan in a workspace they own, moves from the per-site plan, or has an agreed price doesn't get it.

It is a Stripe coupon for a number of months, tied to one plan's product, which `lifna:billing-plans` doesn't need to create. Checkout applies the chosen plan's, and the others are added as the subscription starts, so a change of plan during those months gets that plan's launch price. Stripe counts the months from the start of the subscription, so keep the trial under a month or the last discounted payment falls outside them.

An account discount replaces it, and it doesn't come back when that discount ends. Servers are never discounted.

## Discounts and free plans

A deal belongs to a customer or a team, never to one site. Give one under Admin, Billing, Billing deals. On a workspace plan it goes onto the Stripe subscription as a coupon, from checkout or as soon as the deal is given, and it comes off when the deal ends. Servers are not discounted.

Deals given to a single site before this keep working, and still come before the account's own. **Move to its customer** (or team) on the same page gives the account the same deal with the same end date, then ends the matching deals on its sites. The deal then covers all of the account's sites.

## Customers on the per-site plan

They stay on it, at the same price, until each one agrees to move. Nothing is moved in bulk.

1. **Preview.** **Admin › Billing › Older per-site plans**, or `php artisan lifna:move-older-plan [email]`. It compares today's bill with the new one and lists what must be true first. It changes nothing.
2. **Agree.** Record how and when the customer agreed.
3. **Open the move**, from the same page or with `--apply --by=<admin email>`. Needs `LIFNA_PLAN_MOVES_ENABLED`. Their servers join the workspace and they can choose a plan. The per-site plan carries on.
4. **The customer starts the plan** and enters their own card. The first charge waits until the days already paid for run out. Their sites stop counting as per-site, and the older subscription ends when its paid period does.

Each step can be repeated safely and is kept in the workspace's history. If the older subscription also holds add-ons, Lifna leaves it running, logs it as critical and marks the workspace, because a person has to decide.

A site on Lifna's pooled servers needs a server of its owner's first. For sites on the oldest pooled servers that is `lifna:servers:adopt-pooled <email>`, which only previews without `--apply`. A server handed over this way starts to be billed, so preview the move before applying it. One that Lifna created for its own pool has no cost recorded, so it shows as not invoiced: `lifna:servers:record-costs` previews the provider's price for its current size, and `--apply` records it and bills from that day.

## Client accounts

`php artisan lifna:client-accounts` lists the older agency client accounts, who can reach what, and changes nothing. Existing access is unchanged.

## Migrations and rollback

Additive migrations: `2026_12_23_180000` to `180700`, then `2026_12_24_000100`, `180000` and `220000`. They create workspaces for existing server owners and link their servers. No subscription or invoice is changed.

To go back: set `LIFNA_WORKSPACE_BILLING_ENABLED=false`. Allowances and pausing stop at once, and running subscriptions keep being recorded. To remove the code as well, check `php artisan migrate:status` for how many migrations to undo, back to `2026_12_23_180000_create_workspaces_table`, and run `php artisan migrate:rollback --step=<that many>` before deploying the older version. Once anyone has subscribed that would delete Lifna's copy of their subscription, so cancel or export those first. Stripe keeps its own.
