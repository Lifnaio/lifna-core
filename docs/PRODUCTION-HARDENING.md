# Production hardening checklist

Use this before hosting live customer Drupal sites.

## Application edge

- `APP_ENV=production`
- `APP_DEBUG=false`
- `APP_URL=https://app.lifna.io`
- `SESSION_ENCRYPT=true`
- `SESSION_SECURE_COOKIE=true`
- `SESSION_SAME_SITE=lax`
- Traefik terminates HTTPS and forwards requests to nginx on `:8080`
- Security headers are emitted by `SecureResponseHeaders`

## Access control

- Public signup remains disabled
- Admin accounts are created manually
- Agency members can view assigned sites, but only owners/admins can manage secrets, exports, deploys, shells, or environment operations
- Login, interest registration, and password-change routes are rate-limited

## Host firewall and SSH

- `scripts/deploy-hetzner.sh` enables fail2ban for SSH and UFW on the production host
- Inbound UFW rules are limited to SSH (`SSH_PORT`, default `22`), HTTP `80`, and HTTPS `443`
- Do not disable root SSH or move SSH to a custom port until a non-root deploy/login user has been verified and GitHub Actions `PRODUCTION_SSH_USER` / `PRODUCTION_SSH_PORT` secrets have been updated
- If SSH is moved off `22`, set `SSH_PORT` before re-running `scripts/deploy-hetzner.sh`

## Secrets

- Production `.env` is never committed
- GitHub Actions uses a dedicated deploy SSH key
- `LIFNA_SHELL_TOKEN_SECRET` and `LIFNA_SHELL_WEBHOOK_SECRET` are generated with `openssl rand -hex 48`
- Tenant env vars, Git tokens, database passwords, and SMTP passwords are encrypted at rest

## Data and backups

- MariaDB backup is taken before production migrations in GitHub Actions
- Lifna tenant backups should use Hetzner Object Storage/S3 before customer launch
- Test backup restore on at least one real tenant environment

## Runtime

- Queue workers run under Supervisor on the expected queues:
  `provisioning,deployments,security-updates,backups,usage,deletions,default`
- Deploy reloads PHP-FPM and restarts queue workers
- Docker tenant containers run on `lifna-net`
- Traefik routes are regenerated when tenant/custom-domain state changes

## Launch verification

Run these after a production deploy:

```bash
curl -I https://app.lifna.io/login
curl -I https://lifna.io
sudo -u lifna sudo -n /usr/bin/supervisorctl restart 'lifna-queue:*'
cd /home/lifna/app && php artisan queue:failed
docker ps --format 'table {{.Names}}\t{{.Status}}'
```

Expected:

- `Strict-Transport-Security`, `X-Frame-Options`, and `X-Content-Type-Options` headers are present
- no failed queue jobs
- `lifna-traefik` and tenant containers are healthy
- provisioning a test site reaches the Drupal installer/homepage cleanly
