# Stop legacy installer polling in existing containers

`lifna:repair-tenant-runtime` now atomically copies the current healer and entrypoint into each active managed site container before repairing its settings. Updating an image alone never changed these existing containers. It then stops only the orphaned `bash /usr/local/bin/lifna-entrypoint apache2-foreground` background process on completed installations, using a Linux process descriptor to avoid PID reuse. Apache PID 1 and unrelated processes are excluded. An already executing healing pass may finish once.

Sites with `.lifna-install-pending` retain their installer loop. The new healer checks that marker before running PHP or Drush, so legacy callers become no-ops after installation completes. Explicit startup and platform repair still use `--force` for a single repair pass. Updated entrypoints also persist across a container restart. No container recreation, database deletion or volume replacement is required.

Normal deployment already runs the repair command. Operators can target one environment with `lifna:repair-tenant-runtime --site=settlerailway --env=main`, then repeat for the translations environment or run without filters for all active sites. Paused environments are excluded; they get the updated image when recreated or can be repaired after activation.

Verify that no legacy entrypoint bash child remains on installed sites, that healing logs stop growing periodically, and that the public sites still respond. Failures copying or installing scripts are returned to the command and prevent reporting success.
