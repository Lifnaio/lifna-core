ARG PHP_VERSION=8.4
# ECR Public mirrors Docker's official images; Docker Hub refuses CI pulls from shared runner IPs.
FROM public.ecr.aws/docker/library/php:${PHP_VERSION}-apache

ENV DEBIAN_FRONTEND=noninteractive \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MEMORY_LIMIT=-1 \
    COMPOSER_HOME=/var/www/.composer \
    PATH="/var/www/html/vendor/bin:${PATH}"

# PHP 8.5 compiles OPcache into the binary, and docker-php-ext-install opcache
# fails there because there is no shared module to build.
RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        curl \
        sudo \
        unzip \
        zip \
        nodejs \
        npm \
        sqlite3 \
        libsqlite3-dev \
        libzip-dev \
        libpng-dev \
        libjpeg-dev \
        libwebp-dev \
        libavif-dev \
        libfreetype6-dev \
        libonig-dev \
        libicu-dev \
        libxml2-dev \
        $PHPIZE_DEPS \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp --with-avif \
    && opcache_ext="$(php -r 'echo PHP_VERSION_ID < 80500 ? "opcache" : "";')" \
    && docker-php-ext-install \
        pdo_sqlite \
        pdo_mysql \
        mysqli \
        zip \
        bcmath \
        gd \
        intl \
        mbstring \
        ${opcache_ext} \
        xml \
    && php -r 'exit(extension_loaded("Zend OPcache") ? 0 : 1);' \
    && a2enmod rewrite headers remoteip deflate expires \
    && rm -rf /var/lib/apt/lists/*

# Pin and verify the upstream source so PECL channel outages cannot break builds.
RUN curl -fsSL --retry 5 --retry-all-errors --connect-timeout 15 --max-time 120 \
        https://codeload.github.com/phpredis/phpredis/tar.gz/refs/tags/6.3.0 \
        -o /tmp/phpredis.tar.gz \
    && echo 'cb8f81df1a275599e4f8ddcfec7e1f65ed1953e6f5673649149fd680ebff4cad  /tmp/phpredis.tar.gz' | sha256sum -c - \
    && mkdir -p /usr/src/phpredis \
    && tar -xzf /tmp/phpredis.tar.gz -C /usr/src/phpredis --strip-components=1 \
    && docker-php-ext-install /usr/src/phpredis \
    && php -r 'exit(extension_loaded("redis") && class_exists("Redis") ? 0 : 1);' \
    && rm -rf /tmp/phpredis.tar.gz /usr/src/phpredis

# Drupal keeps small, hot caches (config, plugin discovery, parsed files) in APCu.
RUN curl -fsSL --retry 5 --retry-all-errors --connect-timeout 15 --max-time 120 \
        https://codeload.github.com/krakjoe/apcu/tar.gz/refs/tags/v5.1.28 \
        -o /tmp/apcu.tar.gz \
    && echo '0e60ba9d0fa4021c57a70c071f3d8f71de236275d084e560d5959fec4edd8c32  /tmp/apcu.tar.gz' | sha256sum -c - \
    && mkdir -p /usr/src/apcu \
    && tar -xzf /tmp/apcu.tar.gz -C /usr/src/apcu --strip-components=1 \
    && docker-php-ext-install /usr/src/apcu \
    && echo "apc.shm_size = 64M" > /usr/local/etc/php/conf.d/lifna-apcu.ini \
    && php -r 'exit(extension_loaded("apcu") && ini_get("apc.shm_size") === "64M" ? 0 : 1);' \
    && rm -rf /tmp/apcu.tar.gz /usr/src/apcu

# sqlite3-to-mysql — proper SQLite → MySQL/MariaDB converter used by the
# Lifna SQLite→MariaDB promotion flow. Handles type mapping, AUTO_INCREMENT,
# collation, oversized indexes, BLOB encoding etc. that a sed/perl pipeline
# can't do reliably. mysql-client gives us mariadb-admin/mariadb for healthchecks.
RUN apt-get update && apt-get install -y --no-install-recommends \
        python3-pip \
        default-mysql-client \
    && pip3 install --break-system-packages sqlite3-to-mysql \
    && rm -rf /var/lib/apt/lists/*

# Drupal registers NOCASE_UTF8 as a custom SQLite collation at runtime; tools
# reading the .sqlite file directly don't know about it. lifna-sqlite3mysql is
# a thin Python wrapper that pre-registers the collation before delegating to
# the sqlite3mysql CLI.
COPY lifna-sqlite3mysql /usr/local/bin/lifna-sqlite3mysql
RUN chmod +x /usr/local/bin/lifna-sqlite3mysql

# Composer
COPY --from=public.ecr.aws/docker/library/composer:2 /usr/bin/composer /usr/local/bin/composer

# Per-site drush is installed by composer at site provision time at
# /var/www/html/vendor/bin/drush. Prepend that to PATH for every interactive
# shell (login + non-login) so users can just type `drush` from the web shell.
# We deliberately do NOT install the drush-launcher binary — it gets confused
# in some Drupal CMS layouts and prints "could not find a local Drush" even
# when vendor/bin/drush exists, which is misleading for users.
RUN echo 'export PATH="/var/www/html/vendor/bin:$PATH"' > /etc/profile.d/lifna-path.sh \
    && printf '\n# lifna: per-site drush on PATH\nexport PATH="/var/www/html/vendor/bin:$PATH"\n' >> /etc/bash.bashrc

# Apache vhost — Drupal lives at /var/www/html/web (drupal/recommended-project layout).
# AllowOverride All is required so Drupal's .htaccess (clean URLs, security headers) takes effect.
# Timeout 600 matches the PHP max_execution_time so Apache doesn't kill long Drupal
# CMS install batch steps before PHP finishes.
RUN sed -ri -e 's!/var/www/html!/var/www/html/web!g' /etc/apache2/sites-available/000-default.conf /etc/apache2/apache2.conf \
    && sed -ri -e 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf \
    && echo "Timeout 600" > /etc/apache2/conf-available/lifna-timeout.conf \
    && { \
        echo '<IfModule mod_deflate.c>'; \
        echo '  AddOutputFilterByType DEFLATE text/html text/plain text/css text/javascript application/javascript application/json application/xml image/svg+xml'; \
        echo '</IfModule>'; \
        echo '<IfModule mod_expires.c>'; \
        echo '  ExpiresActive On'; \
        echo '  ExpiresByType text/css "access plus 1 month"'; \
        echo '  ExpiresByType application/javascript "access plus 1 month"'; \
        echo '  ExpiresByType text/javascript "access plus 1 month"'; \
        echo '  ExpiresByType image/svg+xml "access plus 1 month"'; \
        echo '  ExpiresByType image/webp "access plus 1 month"'; \
        echo '  ExpiresByType image/avif "access plus 1 month"'; \
        echo '  ExpiresByType image/png "access plus 1 month"'; \
        echo '  ExpiresByType image/jpeg "access plus 1 month"'; \
        echo '  ExpiresByType font/woff2 "access plus 1 month"'; \
        echo '</IfModule>'; \
    } > /etc/apache2/conf-available/lifna-performance.conf \
    && a2enconf lifna-timeout lifna-performance

# Drupal CMS recommends 512M minimum; first install can exceed that when
# composer-stager scans the full codebase, so Lifna gives tenant PHP 1G.
# max_execution_time=600 (10 min): Drupal CMS 2.x recipe-driven installer applies
# 15+ recipes sequentially and can take 3-5 minutes on slower hosts. The default
# 120s used to kill the installer mid-recipe, leaving sites with a tiny set of
# enabled modules and broken config — see Lifna heal docs for the wreckage.
RUN echo "memory_limit = 1024M" > /usr/local/etc/php/conf.d/lifna-memory.ini \
    && echo "max_execution_time = 600" >> /usr/local/etc/php/conf.d/lifna-memory.ini \
    && echo "max_input_time = 600" >> /usr/local/etc/php/conf.d/lifna-memory.ini \
    && echo "upload_max_filesize = 64M" >> /usr/local/etc/php/conf.d/lifna-memory.ini \
    && echo "post_max_size = 64M" >> /usr/local/etc/php/conf.d/lifna-memory.ini

# Drupal's status report asks for output buffering under mod_php. The size is the smallest
# PHP accepts as one (1 means unlimited): a buffer of PHP's usual 4096 holds back BigPipe's
# small chunks, because BigPipe only calls flush(), which leaves PHP's own buffer alone.
RUN echo "output_buffering = 2" > /usr/local/etc/php/conf.d/lifna-output.ini

# Production-safe default: assertions compiled out. zend.assertions cannot be
# raised from -1 at runtime, so the entrypoint re-enables them per container
# for non-production environments instead.
RUN echo "zend.assertions = -1" > /usr/local/etc/php/conf.d/lifna-assertions.ini

# New Relic PHP agent, off until a site connects New Relic: its license and
# enabled flag can only be set from INI files, so the entrypoint writes them
# from LIFNA_NEW_RELIC_* at container start. A PHP version the agent doesn't
# support yet builds without it rather than failing the image.
RUN set -e; \
    version="$(curl -fsSL --retry 5 --connect-timeout 15 https://download.newrelic.com/php_agent/release/ \
        | grep -o 'newrelic-php5-[0-9.]*-linux\.tar\.gz' | head -n1 | sed -E 's/newrelic-php5-(.*)-linux\.tar\.gz/\1/')"; \
    if [ -n "$version" ] && curl -fsSL --retry 5 --connect-timeout 15 \
            "https://download.newrelic.com/php_agent/release/newrelic-php5-${version}-linux.tar.gz" -o /tmp/newrelic.tar.gz; then \
        tar -xzf /tmp/newrelic.tar.gz -C /tmp \
        && NR_INSTALL_USE_CP_NOT_LN=1 NR_INSTALL_SILENT=1 /tmp/newrelic-php5-*/newrelic-install install \
        && ini="$(php --ini | sed -n 's/^Scan for additional .ini files in: //p')/newrelic.ini" \
        && if [ -f "$ini" ]; then \
            sed -i -E 's/^;?\s*newrelic.enabled\s*=.*/newrelic.enabled = false/' "$ini"; \
            grep -q '^newrelic.enabled' "$ini" || echo 'newrelic.enabled = false' >> "$ini"; \
        fi \
        || echo "New Relic agent ${version} not installed for PHP ${PHP_VERSION}"; \
    fi; \
    rm -rf /tmp/newrelic.tar.gz /tmp/newrelic-php5-*

# Healthcheck endpoint (cheap: HTTP 200 from Apache). First boot blocks in
# composer create-project before Apache starts, so the start period must cover
# a slow Drupal CMS scaffold on a small VPS. Check a Lifna-owned static file
# instead of Drupal's front controller so pending browser installs, redirects,
# or a half-finished Drupal bootstrap do not mark the container unhealthy.
HEALTHCHECK --interval=10s --timeout=3s --start-period=15m --retries=10 \
    CMD curl -fsS http://localhost/lifna-healthz > /dev/null || exit 1

# Bootstrap: install Drupal on first run if /var/www/html is empty, then start Apache
COPY entrypoint.sh /usr/local/bin/lifna-entrypoint
COPY lifna-heal.sh /usr/local/bin/lifna-heal
# Loaded by lifna.settings.php only when error tracking is on for the environment.
COPY error-reporter/ /usr/local/share/lifna/error-reporter/
# Loaded by lifna.settings.php when the site ships logs or performance tracking is on.
COPY log-shipper/ /usr/local/share/lifna/log-shipper/
COPY performance/ /usr/local/share/lifna/performance/
# Core reads visits and bandwidth from this log when the site has no CDN in front of it.
COPY traffic/ /usr/local/share/lifna/traffic/
RUN test -x /usr/bin/rotatelogs \
 && mkdir -p /var/log/lifna && chown www-data:www-data /var/log/lifna \
 && cp /usr/local/share/lifna/traffic/lifna-traffic.conf /etc/apache2/conf-available/lifna-traffic.conf \
 && sed -ri -e 's!</VirtualHost>!\tInclude conf-available/lifna-traffic.conf\n</VirtualHost>!' /etc/apache2/sites-available/000-default.conf \
 && grep -q lifna-traffic /etc/apache2/sites-available/000-default.conf
COPY logs/lifna-logs.conf /etc/apache2/conf-available/lifna-logs.conf
RUN mkdir -p /var/log/lifna/web \
 && sed -ri \
      -e 's!^\s*ErrorLog \$\{APACHE_LOG_DIR\}/error\.log!\tInclude conf-available/lifna-logs.conf!' \
      -e '/^\s*CustomLog \$\{APACHE_LOG_DIR\}\/access\.log combined/d' \
      /etc/apache2/sites-available/000-default.conf \
 && grep -q lifna-logs /etc/apache2/sites-available/000-default.conf \
 && ! grep -q 'APACHE_LOG_DIR}/access.log' /etc/apache2/sites-available/000-default.conf
RUN chmod +x /usr/local/bin/lifna-entrypoint /usr/local/bin/lifna-heal \
 && touch /var/log/lifna-heal.log && chown www-data:www-data /var/log/lifna-heal.log

WORKDIR /var/www/html
EXPOSE 80
ENTRYPOINT ["/usr/local/bin/lifna-entrypoint"]
CMD ["apache2-foreground"]
