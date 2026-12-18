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

## Legal and GDPR

- Set `LIFNA_LEGAL_COMPANY_NAME`, `LIFNA_LEGAL_REGISTERED_ADDRESS`, `LIFNA_PRIVACY_EMAIL`, `LIFNA_SECURITY_EMAIL`, and `LIFNA_ICO_REGISTRATION` in production `.env`
- Have a solicitor/data protection specialist review `/privacy`, `/terms`, `/dpa`, `/cookies`, and `/subprocessors` before public launch
- Conclude the Hetzner DPA in the Hetzner customer portal and keep the TOMs/audit report with company records
- Use EU Hetzner locations for production servers, volumes, and object storage unless a customer explicitly requires another region
- Use a verified Resend sending domain and keep `MAIL_HOST` / `LIFNA_SMTP_HOST` on `smtp.resend.com` with STARTTLS (port `587` for `MAIL_PORT`, `2587` for `LIFNA_SMTP_PORT` so Pods on DigitalOcean can send)
- Keep tenant Drupal sites on the Lifna relay by default, and confirm Webform/contact-form mail sends through Symfony Mailer rather than PHP sendmail
- Do not enable analytics, advertising pixels, session replay, or third-party support widgets until cookie consent and the subprocessor list are updated
- Self-host fonts/icons/assets where practical before broad launch, or document any CDN providers in `/cookies` and `/subprocessors`
- Keep a lightweight Record of Processing Activities for Lifna account data, hosted Drupal site data, backups, exports, logs, billing, and support
- Test data export, account deletion, site deletion, and expired export cleanup before onboarding live customers

## Data and backups

- MariaDB backup is taken before production migrations in GitHub Actions
- Lifna tenant backups are mirrored off-host by `lifna:sync-backups-offsite`; set `LIFNA_BACKUP_OFFSITE_DISK=s3` and verify the Object Storage bucket before customer launch
- Test backup restore on at least one real tenant environment
- Data exports expire after `LIFNA_EXPORT_EXPIRY_HOURS` / `config('lifna.export_expiry_hours')` and are purged by `lifna:expire-exports`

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
