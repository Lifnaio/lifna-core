FROM php:8.3-apache

ENV DEBIAN_FRONTEND=noninteractive \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/var/www/.composer \
    PATH="/var/www/html/vendor/bin:${PATH}"

RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        curl \
        sudo \
        unzip \
        zip \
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
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp --with-avif \
    && docker-php-ext-install \
        pdo_sqlite \
        zip \
        gd \
        intl \
        mbstring \
        opcache \
        xml \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Drush launcher (the per-site drush is installed by composer at site provision time)
RUN curl -sSL https://github.com/drush-ops/drush-launcher/releases/latest/download/drush.phar -o /usr/local/bin/drush \
    && chmod +x /usr/local/bin/drush

# Apache vhost — Drupal lives at /var/www/html/web (drupal/recommended-project layout).
# AllowOverride All is required so Drupal's .htaccess (clean URLs, security headers) takes effect.
RUN sed -ri -e 's!/var/www/html!/var/www/html/web!g' /etc/apache2/sites-available/000-default.conf /etc/apache2/apache2.conf \
    && sed -ri -e 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf

# Drupal CMS recommends 512M minimum (128M default is not enough for the install/admin pages)
RUN echo "memory_limit = 512M" > /usr/local/etc/php/conf.d/lifna-memory.ini \
    && echo "max_execution_time = 120" >> /usr/local/etc/php/conf.d/lifna-memory.ini \
    && echo "upload_max_filesize = 64M" >> /usr/local/etc/php/conf.d/lifna-memory.ini \
    && echo "post_max_size = 64M" >> /usr/local/etc/php/conf.d/lifna-memory.ini

# Healthcheck endpoint (cheap: HTTP 200 from Apache)
HEALTHCHECK --interval=10s --timeout=3s --start-period=20s --retries=10 \
    CMD curl -fsS http://localhost/ > /dev/null || exit 1

# Bootstrap: install Drupal on first run if /var/www/html is empty, then start Apache
COPY entrypoint.sh /usr/local/bin/lifna-entrypoint
RUN chmod +x /usr/local/bin/lifna-entrypoint

WORKDIR /var/www/html
EXPOSE 80
ENTRYPOINT ["/usr/local/bin/lifna-entrypoint"]
CMD ["apache2-foreground"]
