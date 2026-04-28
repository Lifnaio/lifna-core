#!/usr/bin/env bash
# Bootstrap a Hetzner Cloud server (Ubuntu 24.04) to host Lifna.
# Run as root once on a fresh server. Idempotent — safe to re-run.
set -euo pipefail

LIFNA_USER="${LIFNA_USER:-lifna}"
LIFNA_DIR="/home/${LIFNA_USER}/app"
DOMAIN="${DOMAIN:-app.lifna.io}"
ACME_EMAIL="${ACME_EMAIL:-ops@lifna.io}"

echo "==> Installing system packages"
apt-get update
apt-get install -y \
    nginx \
    php8.3-cli php8.3-fpm php8.3-mysql php8.3-redis php8.3-curl php8.3-gd \
    php8.3-mbstring php8.3-xml php8.3-zip php8.3-intl php8.3-bcmath \
    mariadb-server redis-server git unzip supervisor certbot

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

echo "==> Cloning / pulling app to ${LIFNA_DIR}"
if [ ! -d "${LIFNA_DIR}/.git" ]; then
    sudo -u ${LIFNA_USER} git clone https://github.com/YOUR_GITHUB/lifna.git "${LIFNA_DIR}"
else
    sudo -u ${LIFNA_USER} git -C "${LIFNA_DIR}" pull
fi

echo "==> composer install (no dev)"
sudo -u ${LIFNA_USER} bash -c "cd ${LIFNA_DIR} && composer install --no-dev --optimize-autoloader"

echo "==> Configuring nginx"
cat >/etc/nginx/sites-available/lifna <<NGINX
server {
    listen 80;
    server_name ${DOMAIN};
    root ${LIFNA_DIR}/public;
    index index.php;
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
}
NGINX
ln -sf /etc/nginx/sites-available/lifna /etc/nginx/sites-enabled/lifna
rm -f /etc/nginx/sites-enabled/default
nginx -t && systemctl reload nginx

echo "==> Issuing SSL cert for ${DOMAIN}"
certbot --nginx -d ${DOMAIN} --non-interactive --agree-tos -m ${ACME_EMAIL} --redirect || true

echo "==> Supervisor: queue worker"
cat >/etc/supervisor/conf.d/lifna-queue.conf <<SUPER
[program:lifna-queue]
process_name=%(program_name)s_%(process_num)02d
command=/usr/bin/php ${LIFNA_DIR}/artisan queue:work redis --queue=provisioning,deployments,security-updates,backups,usage,deletions,default --sleep=3 --tries=3 --max-time=3600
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
sudo -u ${LIFNA_USER} -E docker compose \
    -f ${LIFNA_DIR}/docker/traefik/docker-compose.production.yml \
    --project-directory ${LIFNA_DIR}/docker/traefik up -d --build

cat <<DONE

==============================================================
Server bootstrapped.

Next steps:
  1. cp ${LIFNA_DIR}/.env.production.example ${LIFNA_DIR}/.env
  2. Edit .env:
       - DB password
       - Stripe live keys + price IDs (storage + Solr addons)
       - Postmark token (Laravel app email)
       - LIFNA_SMTP_* (platform email relay for tenant Drupal sites)
       - LIFNA_SHELL_TOKEN_SECRET + LIFNA_SHELL_WEBHOOK_SECRET
         (generate: openssl rand -hex 48)
  3. cd ${LIFNA_DIR} && php artisan key:generate
  4. cd ${LIFNA_DIR} && php artisan migrate --force
  5. cd ${LIFNA_DIR} && php artisan db:seed --class=DatabaseSeeder
  6. Point DNS: ${DOMAIN} A → this server's IP
                *.lifna.io A → this server's IP (wildcard)
  7. Re-run this script (or just the Traefik step) so shell-broker picks up
     LIFNA_SHELL_* secrets from .env.
  8. supervisorctl restart lifna-queue:*
==============================================================
DONE
