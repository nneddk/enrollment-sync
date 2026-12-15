FROM php:8.4-cli

# C libraries the extensions compile against, plus unzip so Composer can unpack packages.
# pdo_pgsql: PDO's PostgreSQL driver. intl: Unicode normalisation of names.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libicu-dev unzip \
    && docker-php-ext-install pdo_pgsql intl \
    && rm -rf /var/lib/apt/lists/*

# Composer, copied from its official image.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Memory and upload limits.
COPY app.ini /usr/local/etc/php/conf.d/app.ini
