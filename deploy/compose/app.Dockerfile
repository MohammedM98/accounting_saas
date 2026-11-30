# syntax=docker/dockerfile:1
# One image for `app` (PHP-FPM) and `worker` (the queue): the backend with production settings.
# Built from backend/ by deploy/compose/docker-compose.yml; what the build leaves out is in
# app.Dockerfile.dockerignore.

FROM php:8.3-fpm-alpine AS base
COPY --from=mlocati/php-extension-installer:2.9 /usr/bin/install-php-extensions /usr/local/bin/
# A logo of up to 5 MB (SB-09) must reach Laravel, which refuses it with its own code past 5 MB.
RUN install-php-extensions bcmath intl opcache pcntl pdo_mysql redis zip \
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
COPY --from=vendor --chown=root:root /var/www/html /var/www/html
# The code stays root's and read-only; the PHP user writes only storage and the caches.
RUN chown -R www-data:www-data storage bootstrap/cache
USER www-data
EXPOSE 9000
CMD ["php-fpm"]
