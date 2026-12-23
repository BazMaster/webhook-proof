ARG PHP_VERSION=8.3
FROM composer:2 AS composer

FROM php:${PHP_VERSION}-cli-bookworm
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libpq-dev libzip-dev \
    && docker-php-ext-install bcmath pcntl pdo_mysql pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/* \
    && echo "memory_limit=1G" > /usr/local/etc/php/conf.d/memory.ini
COPY --from=composer /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/composer-cache
RUN git config --global --add safe.directory /app
WORKDIR /app
