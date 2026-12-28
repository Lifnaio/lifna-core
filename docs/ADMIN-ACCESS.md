# What Lifna administrators can reach

An administrator can't open a customer's site in Lifna unless that customer allows it. The customer does this per site, on the site's **Support access** page (Settings, Access), for 1 hour, 24 hours, 3 days or 7 days, and can end it at any time.

`SitePolicy` decides, through `App\Services\SupportAccess`. The website, the API, the CLI, DDEV and queued exports all ask that policy, so there is one rule. Never add an `isAdmin()` shortcut to a page that shows a site's content.

## Without permission

| Can see | Can do |
| --- | --- |
| Account names, emails, companies, sign-in status | Block, unblock or delete an account; email a password reset link; reset two-factor |
| Site names, addresses, owners, status, health and storage and traffic totals | Delete a site; move an environment to another server |
| Short failure messages from deployments, backups and health checks | Stop queued jobs |
| Servers, plans, prices, discounts and invoice status | Manage servers and agreed terms |
| Support conversations | Reply |
| Feature requests and who sent them | Review them |

Moves and other jobs appear in the site's Activity. An administrator can't set or see a customer's password, and can't let themselves into a site.

Failure messages come from the job that failed, so they can contain a line of its output.

## With permission

An administrator can see and change what the customer's own developers can, including the database, files, logs, variables, backups, exports and console. They can't delete the site, move it to another team or extend their access.

Every page opened and action taken is written to the customer's log before it is shown. If the log can't be written, the request fails. Opening the same page again within ten minutes adds to a count. Anyone who can view the site can read the log.

An administrator's own sites, and sites of teams they belong to, work as they do for any customer and are not logged here.

## What this does not control

- Anyone with root SSH, the hosting provider accounts, the Lifna database, the application key or the backup encryption key can reach customer data outside Lifna's pages. None of that appears in the customer's log.
- Someone who can write to the Lifna database could change the log or add a permission.
- Ending access can't recall a file already downloaded. It doesn't sign anyone out of the customer's own Drupal site after an admin sign-in link was used, close a console that is already open, or undo credentials or accounts created while access was allowed.
