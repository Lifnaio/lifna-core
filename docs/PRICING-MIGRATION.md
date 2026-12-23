# Workspace plans and the move off per-site pricing

Status: **prices not confirmed**. PR 106 ships the plans as configuration and shows them on
Billing without prices. Nothing can be bought on them and no existing subscription changes.

## The model

- A workspace pays Lifna one flat monthly fee by number of production sites:

  | Plan    | Production sites | Draft price (to confirm) | Env var for the price           |
  |---------|------------------|--------------------------|---------------------------------|
  | Starter | 1                | £9                       | `LIFNA_PLAN_STARTER_PRICE_PENCE` |
  | Team    | 5                | £19                      | `LIFNA_PLAN_TEAM_PRICE_PENCE`    |
  | Agency  | 20               | £49                      | `LIFNA_PLAN_AGENCY_PRICE_PENCE`  |

- Test, development and preview environments are not counted.
- Servers are paid separately, at the provider's price (today: Lifna-run Hetzner or DigitalOcean
  servers billed at cost plus the management fee in `lifna.server_billing`).
- No visitor, bandwidth or storage extras are sold. Real capacity protections stay: storage
  warnings and limits on shared servers, server resize and auto resize.

Everything lives in `config('lifna.plans')`. `WorkspacePlans` is the only reader: the public pricing page,
Billing, New site, the help pages and `lifna:billing-plans` all take their figures from it. lifna.io shows no
prices and links to the pricing page. While
`LIFNA_PLAN_PRICES_CONFIRMED=false`, screens say prices are still being confirmed and a plan is never
purchasable. A plan becomes purchasable only when prices are confirmed **and** it has a
`LIFNA_PLAN_*_STRIPE_PRICE_ID`.

## What PR 106 changes

- Billing shows the three plans (no prices), which one fits the owner's live sites, and says the
  current subscription does not change.
- Site Usage no longer sells add-ons. Add-ons a site already has are listed with their price and a
  Remove button, so nobody is left paying for something they cannot see.
- The site overview usage banner no longer has "Add 10 GB" / "Add 10,000 visitors" buttons. It
  links to Usage and, when over the limit, to support.
- The add-on routes and `SiteAddonService` stay, so removal and existing Stripe items keep working.

## What PR 106 does not change

- The Live plan (`LIFNA_LIVE_PLAN_STRIPE_PRICE_ID`, one unit per paid site), agency seats, deals,
  trials and the Bunny CDN overage item keep billing exactly as before.
- Visitor and storage allowances are still enforced for sites on the Live plan. Sites on a server of
  the owner's, or billed by server, have none, so Usage and Billing show no allowance for them.
- No subscription is moved, cancelled or re-priced automatically.

## Switching, once prices are confirmed (follow-up PR)

1. Set the `LIFNA_PLAN_*_PRICE_PENCE` amounts and `LIFNA_PLAN_PRICES_CONFIRMED=true`. Then create the three
   monthly GBP prices, one per plan, with `php artisan lifna:billing-plans --create` (it also creates any other
   price that has no ID set) or in the Stripe dashboard, and set the `LIFNA_PLAN_*_STRIPE_PRICE_ID` env vars.
2. Add a "Choose plan" action on Billing: Cashier `swap()` from the Live price to the plan price on
   the owner's `default` subscription, prorated, keeping the payment method, trial end and any
   `BillingDeal` coupon.
3. Owners choose when to switch. Each owner gets an email first; nobody is switched without
   choosing. Owners who never switch stay on the Live plan.
4. On switching, remove visitor/storage add-on items from the subscription in the same swap and stop
   enforcing visitor allowances for that workspace. Keep storage capacity checks on shared servers.
5. Production sites over the plan's allowance: block taking another site live with a message naming
   the next plan, never take a live site down.
6. Agency client billing and seats: decide separately (not covered by these three plans).

Open questions for Chris: final prices; whether prices include VAT; annual billing; what happens to
active Bunny CDN overage under the new plans; trials on the new plans (length, card required).

## Pooled servers (decision 21 Dec 2026)

New sites always run on a server of their own (created by Lifna at Hetzner or DigitalOcean, or the
customer's own machine connected with the agent). Lifna's pooled servers are not offered for new
sites. The sites already on them are Chris's and stay where they are; the pooled servers move to his
account. After deploying, run on production:

```
php artisan lifna:servers:adopt-pooled <owner-email>          # dry run, lists servers and their sites
php artisan lifna:servers:adopt-pooled <owner-email> --apply  # gives the servers to that account
```

It changes only `servers.user_id`. It skips the control plane host, servers that already have an
owner, and any pooled server that also runs another account's site (reported, exit code 1).
