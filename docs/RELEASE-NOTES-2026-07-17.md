# Release notes — 2026-07-17

## Launch readiness

- Added `lifna:sync-backups-offsite` to mirror completed tenant backup archives to the configured offsite filesystem disk.
- Scheduled the offsite mirror daily at 03:30, after the 02:00 tenant backup run.
- Added Laravel filesystem configuration for local and S3-compatible disks.
- Production defaults now set `LIFNA_BACKUP_OFFSITE_DISK=s3` and `LIFNA_BACKUP_OFFSITE_PREFIX=lifna-backups`.
- Added tests for successful offsite mirroring and missing local archive failures.

## Before live traffic

On production, confirm `.env` has Hetzner Object Storage credentials:

```dotenv
LIFNA_BACKUP_OFFSITE_DISK=s3
LIFNA_BACKUP_OFFSITE_PREFIX=lifna-backups
AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=fsn1
AWS_BUCKET=lifna-backups
AWS_ENDPOINT=
AWS_USE_PATH_STYLE_ENDPOINT=true
```

Then verify with a real tenant backup:

```bash
cd /home/lifna/app
php artisan lifna:backup-sites --site=<test-site>
php artisan queue:work redis --queue=backups --stop-when-empty
php artisan lifna:sync-backups-offsite --backup=<backup-id>
```

Confirm the DB and files archives exist in Object Storage, then restore the backup into a non-production environment.

## Known follow-up

`composer audit` currently reports advisories against Laravel 11 and related Symfony/Guzzle packages. Composer blocks updating within the Laravel 11 line because the advisory database marks all Laravel 11 releases as affected. Plan a separate Laravel 12/security-dependency upgrade before broad public launch.
