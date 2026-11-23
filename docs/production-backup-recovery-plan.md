# Production backup recovery plan

This plan is deliberately not enabled by the application default. Review it before
setting `LIFNA_BACKUPS_ENABLED=true` in production.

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
4. Back up the Laravel control-plane MariaDB separately before enabling tenant
   backups. This feature backs up tenant databases and Drupal persistent files; it
   does not yet dump `/var/lib/mysql`.
5. Set `LIFNA_BACKUPS_ENABLED=true`, deploy, run one manual backup for a non-critical
   tenant, and confirm the dashboard reports `complete`, `verified`, and offsite
   `complete`. Confirm a non-mutating Object Storage listing contains two `.enc`
   objects.
6. Restore that snapshot only into a disposable non-production environment, confirm
   Drupal health, then destroy that environment. Do not restore directly to production
   for the first exercise.

The application retains recovery-point tiers of 7 daily, 4 weekly, and 3 monthly.
Historical backups are intentionally not pruned by this rollout until the recovery
exercise is signed off.

`verified_at` records an isolated archive test: encrypted data is authenticated,
decrypted to a temporary file, and the gzip/tar payload is read without touching a
tenant database or volume. It is not a substitute for the disposable-environment
restore exercise above; record that exercise in `restore_tested_at` only after Drupal
health has passed.
