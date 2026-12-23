#!/usr/bin/env bash
# Bootstrap a Hetzner Cloud server (Ubuntu 24.04) to host Lifna.
# Run as root once on a fresh server. Idempotent — safe to re-run.
set -euo pipefail

LIFNA_USER="${LIFNA_USER:-lifna}"
LIFNA_DIR="/home/${LIFNA_USER}/app"
DOMAIN="${DOMAIN:-app.lifna.io}"
MARKETING_DOMAIN="${MARKETING_DOMAIN:-lifna.io}"
ACME_EMAIL="${ACME_EMAIL:-ops@lifna.io}"
SSH_PORT="${SSH_PORT:-22}"
PHP_FPM_USER="${PHP_FPM_USER:-www-data}"

# Set LIFNA_REPO_URL before running:
#   export LIFNA_REPO_URL=https://github.com/your-org/lifna.git
LIFNA_REPO_URL="${LIFNA_REPO_URL:?LIFNA_REPO_URL must be set to the Git clone URL of the Lifna repo}"

echo "==> Installing system packages"
apt-get update
apt-get install -y \
    fail2ban ufw \
    nginx \
    php8.3-cli php8.3-fpm php8.3-mysql php8.3-redis php8.3-curl php8.3-gd \
    php8.3-mbstring php8.3-xml php8.3-zip php8.3-intl php8.3-bcmath \
    mariadb-server redis-server git unzip supervisor

echo "==> Host firewall and SSH brute-force protection"
cat >/etc/fail2ban/jail.d/lifna-sshd.conf <<FAIL2BAN
[sshd]
backend = auto
enabled = true
port = ssh,${SSH_PORT}
mode = aggressive
banaction = iptables-multiport
FAIL2BAN
systemctl enable --now fail2ban

ufw default deny incoming
ufw default allow outgoing
ufw allow "${SSH_PORT}/tcp"
ufw allow 80/tcp
ufw allow 443/tcp
ufw --force enable

# Composer
if ! command -v composer >/dev/null; then
    curl -sS https://getcomposer.org/installer | php
    mv composer.phar /usr/local/bin/composer
fi

# Docker (used to run Drupal containers per site)
if ! command -v docker >/dev/null; then
    curl -fsSL https://get.docker.com | sh
fi

echo "==> Creating ${LIFNA_USER} user"
id -u ${LIFNA_USER} >/dev/null 2>&1 || useradd -m -s /bin/bash ${LIFNA_USER}
usermod -aG docker ${LIFNA_USER}
usermod -aG docker ${PHP_FPM_USER}

echo "==> Deploy sudoers"
cat >/etc/sudoers.d/lifna-deploy <<SUDOERS
${LIFNA_USER} ALL=(root) NOPASSWD: /usr/bin/supervisorctl restart lifna-queue\:*
${LIFNA_USER} ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.3-fpm
SUDOERS
chmod 0440 /etc/sudoers.d/lifna-deploy
visudo -c -f /etc/sudoers.d/lifna-deploy >/dev/null

echo "==> Cloning / pulling app to ${LIFNA_DIR}"
if [ ! -d "${LIFNA_DIR}/.git" ]; then
    sudo -u ${LIFNA_USER} git clone "${LIFNA_REPO_URL}" "${LIFNA_DIR}"
else
    sudo -u ${LIFNA_USER} git -C "${LIFNA_DIR}" pull
fi

echo "==> composer install (no dev)"
sudo -u ${LIFNA_USER} bash -c "cd ${LIFNA_DIR} && composer install --no-dev --optimize-autoloader"

# There is no Node on this host. CSS is built in CI and installed into
# public/build by the deploy workflow; Laravel errors on a missing Vite manifest until the
# first "CI and deploy production" run completes.

echo "==> Laravel writable directories"
mkdir -p "${LIFNA_DIR}/storage/framework"/{cache,sessions,views} "${LIFNA_DIR}/storage/logs" "${LIFNA_DIR}/bootstrap/cache"
chown -R ${LIFNA_USER}:${PHP_FPM_USER} "${LIFNA_DIR}/storage" "${LIFNA_DIR}/bootstrap/cache"
chmod -R ug+rwX "${LIFNA_DIR}/storage" "${LIFNA_DIR}/bootstrap/cache"

echo "==> Configuring nginx"
# nginx listens on host port 8080 only — Traefik owns :80/:443 and proxies
# inbound HTTPS traffic to nginx via host.docker.internal:8080.
cat >/etc/nginx/sites-available/lifna <<NGINX
server {
    listen 8080;
    server_name ${DOMAIN} ${MARKETING_DOMAIN};
    root ${LIFNA_DIR}/public;
    index index.php;
    client_max_body_size 1024M;
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
}
NGINX

cat >/etc/php/8.3/fpm/conf.d/99-lifna-uploads.ini <<PHP_UPLOADS
upload_max_filesize = 1024M
post_max_size = 1024M
PHP_UPLOADS

ln -sf /etc/nginx/sites-available/lifna /etc/nginx/sites-enabled/lifna
rm -f /etc/nginx/sites-enabled/default
rm -f /etc/nginx/sites-enabled/lifna-root
nginx -t && systemctl reload nginx

# PHP-FPM serves synchronous control-plane actions, including add-on toggles
# that recreate tenant containers. Restart so the docker group membership above
# is present in new worker processes.
systemctl restart php8.3-fpm

echo "==> Supervisor: queue worker"
cat >/etc/supervisor/conf.d/lifna-queue.conf <<SUPER
[program:lifna-queue]
process_name=%(program_name)s_%(process_num)02d
command=/usr/bin/php ${LIFNA_DIR}/artisan queue:work redis --queue=provisioning,deployments,builds,security-updates,backups,usage,deletions,default --sleep=3 --tries=3 --timeout=1800 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=${LIFNA_USER}
numprocs=2
redirect_stderr=true
stdout_logfile=${LIFNA_DIR}/storage/logs/queue.log
stopwaitsecs=3600
SUPER
supervisorctl reread && supervisorctl update

echo "==> Cron for Laravel scheduler"
( crontab -u ${LIFNA_USER} -l 2>/dev/null | grep -v 'artisan schedule:run' ; \
  echo "* * * * * cd ${LIFNA_DIR} && php artisan schedule:run >> /dev/null 2>&1" ) | crontab -u ${LIFNA_USER} -

echo "==> Lifna runtime dirs"
mkdir -p /var/lifna/{sites,backups,exports,repos}
chown -R ${LIFNA_USER}:${LIFNA_USER} /var/lifna

echo "==> Building Drupal runner image"
sudo -u ${LIFNA_USER} bash -c "cd ${LIFNA_DIR}/docker/drupal-runner && ./build.sh"

echo "==> Starting Traefik + shell-broker (HTTPS via Let's Encrypt)"
sudo -u ${LIFNA_USER} docker network inspect lifna-net >/dev/null 2>&1 || \
    sudo -u ${LIFNA_USER} docker network create lifna-net

# Write static Traefik file-provider entry so Traefik can reach nginx on the
# host. host.docker.internal resolves to the host gateway via the extra_hosts
# entry in docker-compose.production.yml.
TRAEFIK_DYNAMIC_DIR="${LIFNA_DIR}/docker/traefik/dynamic"
mkdir -p "${TRAEFIK_DYNAMIC_DIR}"
cat >"${TRAEFIK_DYNAMIC_DIR}/nginx.yml" <<NGINX_ROUTE
http:
  routers:
    lifna-app:
      rule: Host(\`${DOMAIN}\`) || Host(\`${MARKETING_DOMAIN}\`)
      service: lifna-app
      entryPoints:
        - websecure
      tls:
        certResolver: letsencrypt
    lifna-shell:
      rule: Host(\`${DOMAIN}\`) && PathPrefix(\`/shell\`)
      service: lifna-shell
      entryPoints:
        - websecure
      tls:
        certResolver: letsencrypt
      middlewares:
        - lifna-shell-strip
  middlewares:
    lifna-shell-strip:
      stripPrefix:
        prefixes:
          - /shell
  services:
    lifna-app:
      loadBalancer:
        servers:
          - url: http://host.docker.internal:8080
    lifna-shell:
      loadBalancer:
        servers:
          - url: http://lifna-shell-broker:9223
NGINX_ROUTE

# Read shell-broker secrets from app .env (must exist before this step in real deploys).
# Falls back to empty so first-time bootstrap doesn't fail before .env is populated —
# the user re-runs this step after editing .env.
SHELL_TOKEN_SECRET=""
SHELL_WEBHOOK_SECRET=""
if [ -f "${LIFNA_DIR}/.env" ]; then
    SHELL_TOKEN_SECRET=$(grep -E "^LIFNA_SHELL_TOKEN_SECRET=" "${LIFNA_DIR}/.env" | cut -d'=' -f2-)
    SHELL_WEBHOOK_SECRET=$(grep -E "^LIFNA_SHELL_WEBHOOK_SECRET=" "${LIFNA_DIR}/.env" | cut -d'=' -f2-)
fi

ACME_EMAIL=${ACME_EMAIL} \
APP_HOST=${DOMAIN} \
LIFNA_SHELL_TOKEN_SECRET=${SHELL_TOKEN_SECRET} \
LIFNA_SHELL_WEBHOOK_SECRET=${SHELL_WEBHOOK_SECRET} \
sudo -u ${LIFNA_USER} -E bash "${LIFNA_DIR}/scripts/start-production-stack.sh"

cat <<DONE

==============================================================
Server bootstrapped.

Next steps:
  1. cp ${LIFNA_DIR}/.env.production.example ${LIFNA_DIR}/.env
  2. Edit .env:
       - DB password
       - Stripe live keys + price IDs (storage add-ons)
       - Resend SMTP values (MAIL_*)
       - LIFNA_SMTP_* Resend relay values for tenant Drupal sites
       - LIFNA_SHELL_TOKEN_SECRET + LIFNA_SHELL_WEBHOOK_SECRET
         (generate: openssl rand -hex 48)
  3. cd ${LIFNA_DIR} && php artisan key:generate
  4. cd ${LIFNA_DIR} && php artisan migrate --force
  5. cd ${LIFNA_DIR} && ADMIN_PASSWORD=... php artisan db:seed --class=DatabaseSeeder
     (roles + admin only; demo accounts are skipped in production)
  6. Point DNS: ${DOMAIN} A → this server's IP
                ${MARKETING_DOMAIN} A → this server's IP
                *.lifna.io A → this server's IP (wildcard)
                *.*.lifna.io A → this server's IP (env wildcard)
                *.lifna.site A → this server's IP (test-site wildcard)
                *.*.lifna.site A → this server's IP (test-site wildcard)
  7. Re-run this script (or just the Traefik step) so shell-broker picks up
     LIFNA_SHELL_* secrets from .env.
  8. supervisorctl restart lifna-queue:*
==============================================================
DONE
