# Uptime monitoring and the status page

Better Stack watches Lifna from outside. It covers three things:

1. **The platform.** Monitors on the dashboard and marketing site, shown on a public status page.
2. **The scheduler and queue workers.** Lifna pings two Better Stack heartbeats every minute. If the pings stop, Better Stack alerts you.
3. **Customer sites.** With an API token, Lifna creates one monitor per live production environment, emails the site owner when it goes down and when it comes back, and shows uptime on Radar.

Better Stack's own alerts (email, SMS, phone, Slack) go to whoever is on call in your Better Stack team, so you hear about platform problems and customer outages. Site owners only get Lifna's emails.

## Setup

### 1. Platform monitors

In Better Stack, under Uptime → Monitors, add:

| Monitor | URL | Type |
| --- | --- | --- |
| Dashboard | `https://app.lifna.io/up` | Becomes unavailable |
| Marketing site | `https://lifna.io/` | Becomes unavailable |

`/up` returns 500 when Lifna can't reach its database, so it catches more than "the web server answers".

Add more for anything customers depend on directly, such as each Pod's public IP (ping monitor) or the Console broker.

### 2. Heartbeats

Under Uptime → Heartbeats, create two heartbeats, each expecting a ping every 1 minute with a grace period of about 5 minutes:

- **Scheduler**: copy its URL into `LIFNA_SCHEDULER_HEARTBEAT_URL`.
- **Queue workers**: copy its URL into `LIFNA_QUEUE_HEARTBEAT_URL`.

The queue ping is sent from a job on the `default` queue, which workers take last, so a backlog on the other queues also delays it. Lengthen the grace period if long builds trip it.

### 3. Customer site monitors

1. Under Uptime → Monitors, create a monitor group named "Customer sites" and note its ID from the URL. Put it in `LIFNA_BETTERSTACK_MONITOR_GROUP_ID` (optional, keeps them apart from platform monitors).
2. Under Settings → API tokens, create an Uptime API token and put it in `LIFNA_BETTERSTACK_TOKEN`.

Within a minute, `lifna:check-uptime` creates a monitor for each active production environment. It checks every 3 minutes, waits 60 seconds to confirm a failure, and warns 14 days before the TLS certificate expires. Monitors are repointed when a site's live domain changes and removed when a site is suspended for billing, deleted, or its environment stops.

Each monitor counts towards your Better Stack plan, so check the plan's monitor limit against the number of live sites.

### 4. Status page

Under Status pages, create one with the platform monitors (not the customer site group) and a custom domain such as `status.lifna.io` (add the CNAME it gives you). Put the URL in `LIFNA_STATUS_PAGE_URL`. A **Status** link then appears in the dashboard header, the marketing footer and Radar.

## Running it by hand

```
ddev artisan lifna:check-uptime      # sync monitors and send any alerts
ddev artisan lifna:send-heartbeats   # ping both heartbeats once
```
