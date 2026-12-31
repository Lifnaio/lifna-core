# Production backup recovery plan

This plan is deliberately not enabled by the application default. Review it before
setting `LIFNA_BACKUPS_ENABLED=true` in production.

While the flag is off, nightly tenant backups, the offsite mirror and the
`LIFNA_BACKUP_RETENTION_DAYS` cleanup keep running exactly as before. The flag adds
encryption, isolated verification, the control-plane snapshot and tiered retention.

## Read-only investigation

Run these on the production host. They do not alter containers, volumes, databases,
or object storage:

```sh
findmnt -T /var/lifna
lsblk -f
df -hT / /var/lifna
sudo du -xhd1 /var/lifna /var/lib/docker/volumes /var/lib/mysql
docker volume ls --format '{{.Name}}' | grep '^lifna-'
cd /home/lifna/app
sudo -u lifna php artisan schedule:list
supervisorctl status
crontab -u lifna -l
sudo -u lifna php artisan tinker --execute='dump(["offsite_disk"=>config("lifna.backup_offsite.disk"),"bucket"=>config("filesystems.disks.s3.bucket"),"endpoint"=>config("filesystems.disks.s3.endpoint"),"region"=>config("filesystems.disks.s3.region"),"has_key"=>filled(config("filesystems.disks.s3.key")),"has_secret"=>filled(config("filesystems.disks.s3.secret"))]);'
sudo -u lifna php artisan tinker --execute='dump(App\Models\Backup::withTrashed()->selectRaw("status,count(*) c,max(created_at) latest,max(deleted_at_storage) latest_storage_deletion")->groupBy("status")->get());'
sudo -u lifna php artisan tinker --execute='try { dump(Illuminate\Support\Facades\Storage::disk(config("lifna.backup_offsite.disk"))->listContents(config("lifna.backup_offsite.prefix"), false)); } catch (Throwable $e) { dump($e->getMessage()); }'
```

Do not print `.env` or access keys. The final command is a read-only bucket listing.

## Enablement checklist

1. Confirm the 10 GB volume mount. The deployment script creates `/var/lifna`, but
   does not mount a Hetzner volume there; tenant state is in Docker named volumes and
   the control-plane database is `/var/lib/mysql`.
2. Create a dedicated Object Storage access key restricted to the `lifna-backups`
   bucket and set `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`,
   `AWS_BUCKET`, `AWS_ENDPOINT`, and `AWS_USE_PATH_STYLE_ENDPOINT=true` in the
   production secret store. `LIFNA_BACKUP_OFFSITE_DISK=s3` is separately required.
3. Generate `LIFNA_BACKUP_ENCRYPTION_KEY` with `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'` and store it in the production secret manager and an offline recovery location. Losing this key makes encrypted backups unrecoverable.
4. Confirm `mariadb-dump --version` is available to the `lifna` user and that the
   configured `LIFNA_CONTROL_PLANE_DUMP_BINARY` resolves to it. The scheduled
   control-plane snapshot uses a consistent `--single-transaction --quick` logical
   dump with schemas, triggers, routines, events and `CREATE DATABASE` metadata.
   A Core without local Docker doesn't need the tool: Lifna reads the tables over its
   own connection instead, and the backup fails if the database has anything else in it,
   such as views or triggers.
5. Copy `scripts/recover-encrypted-backup.php`, the S3 access-key recovery procedure,
   and the encryption-key reference into an access-controlled, offline recovery kit.
   Keep the actual 32-byte backup key in a separate secret manager and an offline
   escrow location; it must not be stored only on the Lifna server or in the bucket.
6. Set `LIFNA_BACKUPS_ENABLED=true`, deploy, run one manual backup for a non-critical
   tenant, and confirm the dashboard reports `complete`, `verified`, and offsite
   `complete`. Also run `lifna:backup-control-plane` and confirm a `control-plane/`
   object exists. Confirm a non-mutating Object Storage listing contains `.enc`
   objects.
7. Restore that snapshot only into a disposable non-production environment, confirm
   Drupal health, then destroy that environment. Do not restore directly to production
   for the first exercise.
8. Import a control-plane backup into a disposable MariaDB instance, verify the
   expected tables and migrations, and record the exercise in `restore_tested_at`.
   Only then may the separately gated `LIFNA_BACKUP_PRUNING_ENABLED=true` be reviewed.

The application retains recovery-point tiers of 7 daily, 4 weekly, and 3 monthly.
Once the flag is on, backups are not pruned until the recovery exercise is signed
off. A successful restore into a non-production environment records
`restore_tested_at` on that backup automatically; the control-plane exercise must be
recorded by hand.

`verified_at` records an isolated archive test: encrypted data is authenticated,
decrypted as it is read, and the gzip/tar payload is checked without touching a
tenant database or volume or writing a copy to disk. It is not a substitute for the disposable-environment
restore exercise above; record that exercise in `restore_tested_at` only after Drupal
health has passed.

## Sites on Pods

A Pod backs up its own sites. Core sends the Pod a presigned upload URL for each
archive, valid for an hour, and a key derived from `LIFNA_BACKUP_ENCRYPTION_KEY` for
that one backup (`sodium_crypto_kdf_derive_from_key`, context `LifnaBk2`, the backup
id as subkey id). The Pod snapshots the SQLite database with SQLite's online backup,
tars `sites/default/files`, seals both on the server (`LIFNA-BK2` archives) and
uploads them. Core then checks the object sizes, downloads and decrypts each archive
and tests the gzip and tar streams before marking the backup verified. Storage
credentials and the master key never reach a Pod, and archives never pass through Core.

Pod backups need `LIFNA_BACKUPS_ENABLED=true`, `LIFNA_BACKUP_ENCRYPTION_KEY` and
`LIFNA_BACKUP_OFFSITE_DISK` pointing at an S3-compatible disk, and a Pod agent that
advertises `environment.backup@1`. Until then the backups page says what is missing
and the nightly run skips the site. `lifna:backup-sites` runs on instances without
Docker too, so Laravel Cloud backs up its Pod sites at 02:00 UTC.

Offsite is the only copy, so tiered retention deletes the objects when it prunes, and
so does discarding a deleted site's backups. Restores go the other way: the Pod gets
presigned download URLs plus each archive's SHA-256, checks and decrypts everything,
and only then replaces the database and files. `scripts/recover-encrypted-backup.php`
reads `LIFNA-BK2` archives with the master key alone.

### When a site is deleted

Deleting a site has no grace period. Once its containers are gone, Core removes its
Bunny pull zone and DNS records and its Resend sending key and domains, then its
backups, exports, DDEV copies and releases from storage, then the site record. If
storage refuses, the deletion is marked failed and the site stays, so it can be
deleted again. An account is deleted `LIFNA_DELETION_RETENTION_DAYS` (30 by default)
after its owner asks, with all its sites; until then nothing is removed.

If a server is offline or doesn't confirm the removal, the site and its backups stay and
the site is shown as not deleted yet. Core tries again every hour, and does the same when
Bunny or Resend refuses or can't be reached. For a server that is gone for
good, remove it on the Servers page or run `lifna:pod-revoke`: the next try then finishes
without it, and the deletion's log names the server whose copy was not removed.

`php artisan lifna:leftover-archives` lists files in storage that nothing in Lifna
points to any more, such as backups left by sites deleted before this was in place.
It deletes nothing. Add `--files` to see every file.

## Full server-loss recovery

This procedure assumes the original server, `/var/lib/mysql`, Docker volumes, and
Laravel installation are unavailable. It must be rehearsed in an isolated network
before being relied upon.

1. Provision a new server with Docker, MariaDB client/server, PHP with Sodium, and
   the Lifna deployment prerequisites. Retrieve the source at the reviewed release
   separately; do not rely on a backup being a source-code archive.
2. Obtain the Object Storage recovery credentials and the backup encryption key from
   the independent secret stores. Download the latest verified `control-plane/*.enc`
   object to a protected directory. Never expose either secret in shell history.
3. Put the base64 key in a `0600` root-owned file, then decrypt without Laravel:

   ```sh
   install -m 600 /dev/null /root/lifna-backup.key
   # paste the base64 key into the protected file using a secure console
   php scripts/recover-encrypted-backup.php \
     --key-file=/root/lifna-backup.key \
     --input=/root/control-plane.sql.gz.enc \
     --output=/root/control-plane.sql.gz
   gzip -t /root/control-plane.sql.gz
   ```

4. Create the database account according to the replacement server's deployment
   configuration, then import the logical dump. The dump contains `CREATE DATABASE`
   because it was generated with `--databases`:

   ```sh
   gzip -dc /root/control-plane.sql.gz | mariadb --protocol=socket -u root -p
   mariadb --protocol=socket -u root -p -e 'SHOW DATABASES;'
   ```

5. Configure the recovered Laravel deployment with the restored database credentials,
   the same backup key, and restricted S3 credentials. Run migrations only after
   confirming the recovered schema version. Deploy Lifna, then recreate tenant
   containers from their repositories/configuration.
6. For each tenant, download its verified encrypted database/files objects, decrypt
   with the same standalone utility, restore into newly provisioned disposable
   environments first, and run Drupal health checks before promoting any environment.
7. Securely erase `/root/control-plane.sql.gz` and all decrypted tenant archives after
   validation. Rotate recovery credentials used during the incident.
