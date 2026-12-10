# DMARCConsole — single-container image: web panel + scheduled backend jobs.
#
# Build:  docker build -t dmarcconsole .
# Run:    docker compose up -d   (see docker-compose.yml and DOCKER.md)
#
# The image is configured entirely through environment variables
# (DMARC_DB_*, DMARC_ADMIN_*, and any DMARC_<SETTING> override) — see
# docker/entrypoint.sh and docker/install.php.

# --- Stage 1: composer dependencies -------------------------------------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --ignore-platform-reqs

# --- Stage 2: the application -------------------------------------------
FROM php:8.3-apache-bookworm

ENV TZ=UTC \
    APACHE_DOCUMENT_ROOT=/var/www/html/admin

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        cron supervisor curl \
        libc-client2007e-dev libkrb5-dev libzip-dev libonig-dev libxml2-dev libcurl4-openssl-dev \
    && docker-php-ext-configure imap --with-kerberos --with-imap-ssl \
    && docker-php-ext-install -j"$(nproc)" imap mbstring mysqli pdo_mysql zip curl \
    && a2enmod rewrite \
    && sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
        /etc/apache2/sites-available/*.conf \
        /etc/apache2/apache2.conf \
        /etc/apache2/conf-available/*.conf \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY . /var/www/html
COPY --from=vendor /app/vendor /var/www/html/vendor

COPY docker/cron.d /etc/cron.d/dmarcconsole
COPY docker/supervisord.conf /etc/supervisor/dmarcconsole.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod 644 /etc/cron.d/dmarcconsole \
    && chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p logs \
    && chown -R www-data:www-data logs \
    && rm -f config/conf.php admin/inc/config.php config/.installed

EXPOSE 80
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
