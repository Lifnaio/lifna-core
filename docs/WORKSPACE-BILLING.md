# Workspace plans, billing and the move off per-site pricing

One subscription per personal or team workspace, sized by how many servers Lifna manages. Websites, environments and people are not charged for. Servers are paid separately.

Everything here ships switched off. Prices stay off public pages and nobody can subscribe until the switches below are set.

## Switches

| Variable | Default | Effect |
| --- | --- | --- |
| `LIFNA_PLAN_PRICES_CONFIRMED` | `false` | Shows prices, the calculator and the examples on public pages, and in `/plans.json` |
| `LIFNA_WORKSPACE_BILLING_ENABLED` | `false` | Workspaces subscribe, and server allowances apply |
| `LIFNA_PLAN_TAX_MODE` | empty | `vat_rate` (adds `LIFNA_VAT_PERCENT`), `stripe_tax` or `none`. Checkout stays closed while empty |
| `LIFNA_PLAN_MOVES_ENABLED` | `false` | Lets an admin open the move of one customer from the per-site plan |
| `LIFNA_PLAN_TRIAL_DAYS` | `14` | `0` turns trials off |
| `LIFNA_PLAN_TRIAL_CARD_REQUIRED` | `false` | |
| `LIFNA_PLAN_GRACE_DAYS` | `14` | Days between a plan ending or a payment failing and changes pausing |
| `LIFNA_PLAN_MANAGEMENT_FEE` | `false` | Also charge the server management fee to workspaces on these plans |
| `LIFNA_CLIENT_ACCESS_ENABLED` | `false` | The older agency client accounts. Off keeps records readable and stops anything new |

## The catalogue

`config('lifna.plans.tiers')`, read only by `App\Services\Billing\PlanCatalogue`.

| Plan | Servers | A month | Variables |
| --- | --- | --- | --- |
| Starter | 1 | £10 | `LIFNA_PLAN_STARTER_*` |
| Professional | 5 | £25 | `LIFNA_PLAN_PROFESSIONAL_*` |
| Agency | 15 | £50 | `LIFNA_PLAN_AGENCY_*` |

Each has `SERVERS`, `PRICE_PENCE`, `STRIPE_PRODUCT_ID`, `STRIPE_PRICE_ID` and `PREVIOUS_STRIPE_PRICE_IDS`.

To change a price: create a new Stripe price, move the old ID to `PREVIOUS_STRIPE_PRICE_IDS`, and set the new ID and pence. A subscription keeps the price and allowance it was sold with, so nobody already subscribed is affected. Other sites read `/plans.json`, which holds no price until prices are published.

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

1. `php artisan lifna:billing-plans --plans` shows what is missing. With `--create` it creates the monthly GBP prices and prints the lines to set. Don't run `--create` with live keys until the prices are approved.
2. Set the price IDs and `LIFNA_PLAN_TAX_MODE`.
3. The webhook at `/stripe/webhook` needs `customer.subscription.created`, `customer.subscription.updated`, `customer.subscription.deleted`, `customer.subscription.trial_will_end`, `invoice.paid` and `invoice.payment_failed`.
4. In the customer portal, allow card and billing detail changes and turn plan changes and cancelling off. Lifna handles those, because it checks servers first.

## Customers on the per-site plan

They stay on it, at the same price, until each one agrees to move. Nothing is moved in bulk.

1. **Preview.** **Admin › Billing › Older per-site plans**, or `php artisan lifna:move-older-plan [email]`. It compares today's bill with the new one and lists what must be true first. It changes nothing.
2. **Agree.** Record how and when the customer agreed.
3. **Open the move**, from the same page or with `--apply --by=<admin email>`. Needs `LIFNA_PLAN_MOVES_ENABLED`. Their servers join the workspace and they can choose a plan. The per-site plan carries on.
4. **The customer starts the plan** and enters their own card. The first charge waits until the days already paid for run out. Their sites stop counting as per-site, and the older subscription ends when its paid period does.

Each step can be repeated safely and is kept in the workspace's history. If the older subscription also holds add-ons, Lifna leaves it running, logs it as critical and marks the workspace, because a person has to decide.

A site on Lifna's pooled servers needs a server of its owner's first. For sites on the oldest pooled servers that is `lifna:servers:adopt-pooled <email>`, which only previews without `--apply`. A server handed over this way starts to be billed, so preview the move before applying it.

## Client accounts

`php artisan lifna:client-accounts` lists the older agency client accounts, who can reach what, and changes nothing. Existing access is unchanged.

## Migrations and rollback

Eight additive migrations, `2026_12_23_180000` to `180700`. They create workspaces for existing server owners and link their servers. No subscription or invoice is changed.

To go back: set `LIFNA_WORKSPACE_BILLING_ENABLED=false`. Allowances and pausing stop at once, and running subscriptions keep being recorded. To remove the code as well, roll back `2026_12_24_000100_create_server_transfers_table` first if it is there, then run `php artisan migrate:rollback --step=8` before deploying the older version. Once anyone has subscribed that would delete Lifna's copy of their subscription, so cancel or export those first. Stripe keeps its own.
