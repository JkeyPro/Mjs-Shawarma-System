
FROM php:8.4-fpm

# Install system dependencies and PHP extensions
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libicu-dev \
        libonig-dev \
        libpq-dev \
        libzip-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install \
        bcmath \
        gd \
        intl \
        mbstring \
        pdo_pgsql \
        zip \
    && rm -rf /var/lib/apt/lists/*

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Install dependencies into the image. Compose mounts vendor into a named
# Docker volume so Windows bind-mount file scanning does not affect every PHP
# request, while the application source remains live-mounted for development.
COPY backend/composer.json backend/composer.lock /tmp/composer/
RUN cd /tmp/composer \
    && composer install --no-interaction --no-progress --prefer-dist --no-scripts \
    && mkdir -p /var/www/html \
    && cp -a vendor /var/www/html/vendor \
    && rm -rf /tmp/composer

# Laravel accepts product images up to 5 MB. Keep PHP's multipart limits above
# that value so PHP does not discard the upload before Laravel can validate it.
COPY docker/php/uploads.ini /usr/local/etc/php/conf.d/uploads.ini
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini

# Set Laravel working directory
WORKDIR /var/www/html
