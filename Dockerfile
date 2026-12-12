FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    unzip \
    git \
    libzip-dev \
    libonig-dev \
    libcurl4-openssl-dev \
    && docker-php-ext-install curl mbstring zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader

COPY . .
RUN mkdir -p /var/data/docs \
    && chown -R www-data:www-data /var/www/html /var/data

# Render mounts persistent disks at runtime; fix ownership after the mount is attached.
CMD ["bash", "-lc", "mkdir -p \\\"${APP_STORAGE_DIR:-/var/data}/docs\\\" && chown -R www-data:www-data \\\"${APP_STORAGE_DIR:-/var/data}\\\" && exec apache2-foreground"]

EXPOSE 80
