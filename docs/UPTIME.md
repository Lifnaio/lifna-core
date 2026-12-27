# Uptime monitoring and the status page

Two pieces, kept cheap on purpose:

1. **Customer sites are checked by Lifna itself.** `lifna:check-uptime` requests every live production site once a minute. After two failed checks in a row it opens an incident, emails the site owner, and emails them again when the site answers. Radar shows the current state, availability, downtime and recent incidents. This costs nothing extra however many sites there are.
2. **Lifna is watched from outside by UptimeRobot.** UptimeRobot checks the dashboard and marketing site, receives a heartbeat from the scheduler and one from the queue workers, alerts you when any of them stops, and hosts the public status page.

A check from inside Lifna can't tell you when Lifna is down, which is why the platform itself needs the outside service.

## What counts as down

- No answer within 15 seconds, a connection or TLS failure, or an HTTP 5xx after following up to 5 redirects.
- A 4xx (such as a 403 or 404 on the home page) still counts as up, since the site is serving.
- Failures during a running deploy are ignored, because the "updating" page returns 503 on purpose.
- When any site fails, Lifna also requests its reference addresses (`LIFNA_UPTIME_REFERENCE_URLS`, by default gstatic's `generate_204` and Cloudflare's trace page). If none of them answer, Lifna's own network is down: nothing is recorded for any site, no one is emailed, and the time is stored as a monitoring gap. If they answer, every failure is recorded, however many sites fail together; a run where most sites fail is also logged as an error so it gets noticed as a possible platform or Pod outage.
- Sites suspended or cancelled for billing aren't checked.

Lifna tells three situations apart:

| What happened | How it is recorded |
| --- | --- |
| **Site outage.** The site fails two checks in a row, the reference addresses answer, and its Pod is checking in. | Downtime. The incident's cause is `site`, and the owner is emailed. |
| **Server outage.** The same, but the site's Pod has also stopped checking in (status `offline` or `degraded`). | Downtime, since visitors can't reach the site either. The cause is `server`, the reason names the server, and Radar labels it a server outage. |
| **Pod connectivity issue.** The site answers, but its Pod has stopped checking in with Lifna. | Not downtime. Radar shows a note that deploys and backups wait until the server is back. The Pod alert (`lifna:check-pod-alerts`) tells operators. |
| **Monitoring failure.** Sites fail and none of the reference addresses answer. | Nothing is recorded for any site. The time is a monitoring gap and counts as unknown. |

`LIFNA_UPTIME_ENABLED=false` turns the site checks off.

## Unknown is not up

Availability is worked out only over the time a site was actually checked. Time before its first check, monitoring gaps (Lifna offline, or the scheduler not running for more than three minutes) and the time since a check went stale (over five minutes old) count as unknown. Radar shows "Unknown" instead of a percentage when there is no checked time in the range, says how much of the range was unknown when some was, and shows the status as unknown when the last check is stale.

## What Lifna will request

Customers control where their domains point, so every request goes through `App\Services\Uptime\OutboundUrlGuard`:

- only `http` and `https`, ports 80 and 443, no user name or password in the URL;
- the host is resolved first and refused if **any** address is private, loopback, link-local (including cloud metadata at 169.254.169.254), CGNAT, documentation, multicast or reserved, for IPv4 and IPv6, including IPv4-mapped and NAT64 forms;
- the connection is pinned to the checked address with `CURLOPT_RESOLVE`, so a second DNS answer (rebinding) can't send it elsewhere;
- redirects are not followed by the HTTP client. Lifna follows up to 5 by hand and checks and pins every hop the same way.

A site Lifna won't request is not marked down; its status stays unknown and a notice is logged. `LIFNA_UPTIME_ALLOW_PRIVATE_TARGETS=true` lifts the address and port rules for local DDEV, where sites resolve to 127.0.0.1. Never set it in production.

## UptimeRobot setup

The free plan has no heartbeats, so this needs the Solo plan (from about €10/month for 10 monitors).

### 1. Platform monitors

Add HTTP(s) monitors at a 1-minute interval:

| Monitor | URL |
| --- | --- |
| Dashboard | `https://app.lifna.io/up` |
| Marketing site | `https://lifna.io/` |

`/up` returns 500 when Lifna can't reach its database, so it catches more than "the web server answers". Add more for anything customers depend on directly, such as each Pod's public IP (ping monitor). Turn on SSL expiry alerts for both.

### 2. Heartbeats

Add two Heartbeat monitors with a 1-minute interval:

- **Scheduler**: copy its URL into `LIFNA_SCHEDULER_HEARTBEAT_URL`.
- **Queue workers**: copy its URL into `LIFNA_QUEUE_HEARTBEAT_URL`.

The queue ping is sent from a job on the `default` queue, which workers take last, so a backlog on the other queues also delays it. If long builds set it off, give that heartbeat a longer interval.

### 3. Alerts

Add yourself as an alert contact (email, plus the mobile app for push notifications) on all four monitors.

### 4. Status page

Create a status page with the platform monitors and a custom domain such as `status.lifna.io` (add the CNAME it gives you). Put the URL in `LIFNA_STATUS_PAGE_URL`. A **Status** link then appears in the dashboard header, the marketing footer and on Radar.

## Running it by hand

```
ddev artisan lifna:check-uptime      # check every live site once
ddev artisan lifna:send-heartbeats   # ping both heartbeats once
```
