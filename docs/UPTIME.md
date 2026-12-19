# Uptime monitoring and the status page

Two pieces, kept cheap on purpose:

1. **Customer sites are checked by Lifna itself.** `lifna:check-uptime` requests every live production site once a minute. After two failed checks in a row it opens an incident, emails the site owner, and emails them again when the site answers. Radar shows the current state, availability, downtime and recent incidents. This costs nothing extra however many sites there are.
2. **Lifna is watched from outside by UptimeRobot.** UptimeRobot checks the dashboard and marketing site, receives a heartbeat from the scheduler and one from the queue workers, alerts you when any of them stops, and hosts the public status page.

A check from inside Lifna can't tell you when Lifna is down, which is why the platform itself needs the outside service.

## What counts as down

- No answer within 15 seconds, a connection or TLS failure, or an HTTP 5xx after following up to 5 redirects.
- A 4xx (such as a 403 or 404 on the home page) still counts as up, since the site is serving.
- Failures during a running deploy are ignored, because the "updating" page returns 503 on purpose.
- If most sites fail in the same minute, that run is ignored, because the problem is almost certainly Lifna's own network.
- Sites suspended or cancelled for billing aren't checked.

`LIFNA_UPTIME_ENABLED=false` turns the site checks off.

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
