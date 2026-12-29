# syntax=docker/dockerfile:1
# One image for `app` (PHP-FPM) and `worker` (the queue): the backend with production settings.
# Built from backend/ by deploy/compose/docker-compose.yml; what the build leaves out is in
# app.Dockerfile.dockerignore.

FROM php:8.3-fpm-alpine AS base
COPY --from=mlocati/php-extension-installer:2.9 /usr/bin/install-php-extensions /usr/local/bin/
# The upload limits let a logo of up to 5 MB (SB-09) reach Laravel, which refuses it past 5 MB.
# redis is pinned: 6.4.0 asks a build question that installer 2.9 answers wrongly (installer 2.13 knows it).
RUN install-php-extensions bcmath intl opcache pcntl pdo_mysql redis-6.3.0 zip \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'expose_php=Off\nopcache.validate_timestamps=0\nupload_max_filesize=6M\npost_max_size=8M\n' > "$PHP_INI_DIR/conf.d/zz-production.ini"
WORKDIR /var/www/html

FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-scripts \
    && php artisan package:discover

FROM base
# Headless Chromium prints the PDF exports (decision 80); the Arabic font backs up the fonts each page
# carries. The stack drops every capability, so Chromium runs without its sandbox here (decision 84);
# a server that keeps the PHP user's sandbox leaves CHROMIUM_NO_SANDBOX unset (PK-12-P3-02).
RUN apk add --no-cache chromium font-noto-arabic
ENV CHROMIUM_PATH=/usr/bin/chromium-browser CHROMIUM_NO_SANDBOX=true
RUN "$CHROMIUM_PATH" --version
COPY --from=vendor --chown=root:root /var/www/html /var/www/html
# The code stays root's and read-only; the PHP user writes only storage and the caches.
RUN chown -R www-data:www-data storage bootstrap/cache
USER www-data
EXPOSE 9000
CMD ["php-fpm"]
