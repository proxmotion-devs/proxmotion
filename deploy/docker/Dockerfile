# Development image for the Proxmotion panel (PHP-FPM + Composer + Node).
# The production images are built from production/Dockerfile (docs/adr/0054).
FROM php:8.6-fpm-bookworm

ARG UID=1000
ARG GID=1000

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git unzip curl python3 libseccomp2 libicu-dev libzip-dev libpng-dev libonig-dev libsmbclient-dev \
    && docker-php-ext-install -j"$(nproc)" intl zip bcmath pcntl pdo_mysql mbstring gd \
    && pecl install redis smbclient \
    && docker-php-ext-enable redis smbclient \
    && curl -fsSL --proto '=https' -o /tmp/nodesource-setup-22.x \
        https://raw.githubusercontent.com/nodesource/distributions/c6e581b0d24e5d043476ddb947d70e6fe10e83c9/scripts/deb/setup_22.x \
    && echo '575583bbac2fccc0b5edd0dbc03e222d9f9dc8d724da996d22754d6411104fd1  /tmp/nodesource-setup-22.x' | sha256sum -c - \
    && bash /tmp/nodesource-setup-22.x \
    && rm /tmp/nodesource-setup-22.x \
    && apt-get install -y --no-install-recommends nodejs \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN groupmod -o -g "${GID}" www-data && usermod -o -u "${UID}" www-data

# vendor/ and node_modules/ are volumes (compose.yml): created here so new volumes
# belong to www-data, and npm gets a cache it can write. OPcache also for the CLI
# (artisan, queue:work, the scheduler) with a file cache shared between processes,
# and a larger realpath cache, so that fewer files are read through the shared
# panel/ folder. Timestamps are still checked, so edits show up at once.
RUN mkdir -p /var/www/panel/vendor /var/www/panel/node_modules /tmp/opcache /var/www/.npm \
    && chown -R www-data:www-data /var/www/panel /tmp/opcache /var/www/.npm \
    && printf '%s\n' \
        'opcache.enable_cli=1' \
        'opcache.file_cache=/tmp/opcache' \
        'opcache.memory_consumption=256' \
        'opcache.max_accelerated_files=30000' \
        'realpath_cache_size=4096K' \
        'realpath_cache_ttl=600' \
        > /usr/local/etc/php/conf.d/zz-development.ini

WORKDIR /var/www/panel
USER www-data
