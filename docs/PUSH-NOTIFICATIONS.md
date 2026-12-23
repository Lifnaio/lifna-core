# Push notifications and the number on the app icon

Lifna Cloud can be added to a Home Screen, Dock or taskbar. It then shows how many things need you on its icon, and can send a notification when something new does. It uses the Web Push standard, so there is no native app and no Apple Developer account.

The browser code, service worker and settings components are shared with Lifna Pilot and live in lifna-ui (`docs/notifications.md` there has the contract). This page covers Cloud's half.

## Set it up

1. Run `php artisan lifna:push-keys`. It prints a VAPID key pair and saves nothing.
2. Put the values in the environment's secrets, a different pair for each environment:

| Variable | Value |
| --- | --- |
| `VAPID_PUBLIC_KEY` | The public key. Browsers receive it |
| `VAPID_PRIVATE_KEY` | The private key. Treat it like a database password: never in the repository, a log or a ticket |
| `VAPID_SUBJECT` | An `https://` or `mailto:` address push services can use to reach whoever runs the installation. `APP_URL` when blank |

3. Run the migrations and rebuild the assets, as with any release.
4. Check that the scheduler and a worker on the `default` queue are running. Both already are on a standard install.
5. The site has to be on HTTPS, and the server has to reach `fcm.googleapis.com`, `*.push.apple.com`, `*.notify.windows.com` and `*.push.services.mozilla.com` on port 443.

Without the keys push is off, the settings page says so, and the number on an installed app's icon still works whenever the app is open. Changing a pair that is in use cuts off every device until its owner next opens Lifna, which registers it again.

## What counts

`IncidentFinder` works the list out from the current state every time. Nothing is added or taken away, so a fixed problem leaves the count by itself.

| Kind | Counts when | Not counted |
| --- | --- | --- |
| Sites that stop responding | Production fails a health check less than an hour old | Test and preview environments; a site never deployed |
| Failed deployments | The newest production deployment failed, or setting up the site did | Successful deployments, previews |
| Backups | The newest production backup failed, or is over 36 hours old | Backups that finish |
| Security | A critical or high update waits for review | Lower severities; updates Lifna is still working on |
| Servers | A server is offline, or its disk or memory alert is raised | Resizes Lifna started |
| Limits | A site is over its usage or storage limit | Warnings before the limit |
| Certificates | A verified domain's certificate failed | Domains still waiting for DNS |
| Billing | A payment is overdue or a site needs billing | Trials |

Related problems are one incident. An offline server stands for the sites on it, a failed deployment stands for the site it took down, and a site that is down stands for its certificate check.

**Who.** Only people who can change a site are told about it, using the same rules as `SitePolicy::update`. Viewers and agency clients without that right are not. Administrators hear about Lifna's servers, not about each customer's sites.

## How it is sent

`lifna:notify-incidents` runs every minute and compares each person's incidents with what they have been told. Deployments, backups and health checks know nothing about it, so it can't slow or break them.

- One push per incident per device. A site has to stay down for six minutes and a security update has to wait five before anyone is interrupted; the count doesn't wait.
- An incident that comes back within 30 minutes is the same one and is not announced again.
- Several new incidents in one run arrive as a single notification.
- `SendPushNotificationJob` writes the message when it is sent, so a retry has the newest count and drops anything fixed, or no longer visible to that person. It tries five times over about 20 minutes.
- The count is worked out under a lock on the person's row and carries a version. Browsers ignore an older version, so pushes can arrive in any order.
- A push goes out only when there is news. Safari withdraws permission from sites that push without showing anything, so other devices catch up when they are opened or next get a push.

Notifications say which team a site is in, not its name, unless the person turns names on. They never contain logs, addresses or advisory details.

## Devices

Endpoints and keys are encrypted in `push_devices`. Signing out pauses the device and signing in as the same person resumes it. A new password removes the person's other devices. Blocking or deleting an account removes them all. A device its push service reports as gone is marked at once and deleted after 30 days.

## Testing on a demo preview

Demo mode runs no schedule, so nothing is sent by itself. With VAPID keys set, **Send a test** works from **Account › Notifications**. To push a demo incident, turn notifications on, make a production deployment fail (use a build command of `false`), then run `php artisan lifna:notify-incidents` from the Commands tab. Demo mode sends queued work after the next page request, so open any page.

## Checks to do on real devices

Do these on an HTTPS install with VAPID keys. They can't be automated, because they depend on the device's own notification system.

**iPhone or iPad, iOS 16.4 or later, Safari**

- [ ] In Safari, Account › Notifications shows how to add the app to the Home Screen, and asks for nothing.
- [ ] Share › Add to Home Screen gives the Lifna Cloud icon and name. It opens without Safari's bars.
- [ ] In the installed app, Turn on asks for permission. Allow, then Send a test: it arrives with the app closed and the phone locked.
- [ ] The icon shows the number listed under Needs you now. Fix one and reopen the app: the number drops, and goes at zero.
- [ ] Tapping a notification opens that deployment, site or backup. When signed out, it opens after signing in.
- [ ] Focus holds notifications back. Turning them off in iOS Settings shows Blocked on the page.
- [ ] Signing out clears the number and stops notifications.

**Android, Chrome**

- [ ] Install app gives the icon, uncropped. Turn on, Send a test: the small status bar icon is the Lifna mark, not a white square.
- [ ] A dot shows on the icon while a notification waits. Android has no number for web apps.
- [ ] Tapping opens the right page in the installed app.

**Desktop: Chrome or Edge on Windows and macOS, Safari on macOS**

- [ ] Installed, the number shows on the taskbar or Dock.
- [ ] A test arrives with the window closed (Chrome and Edge have to be allowed to run in the background).
- [ ] In Firefox notifications arrive, and nothing breaks for want of an icon number.

**Two devices at once**

- [ ] An incident reaches both, once each.
- [ ] Removing the phone from the list on the computer stops the phone.
- [ ] A new password leaves only the device it was changed on.

## Known limits

- iPhone and iPad need the app on the Home Screen, and permission, before the icon can show a number.
- Android and Firefox show no number.
- With the app closed, the number changes only when a push arrives, so a fixed problem can stay on a closed app's icon until it is opened.
- Cloud and Pilot are separate apps with separate numbers.
