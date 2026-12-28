FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader --prefer-dist --ignore-platform-req=ext-pdo_pgsql
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts

# The command line PHP is enough: the web server is part of the application. See docs/adr/0003.
FROM php:8.3-cli
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY --from=vendor /app .
RUN php artisan package:discover --ansi \
    && mkdir -p storage/uploads \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data

EXPOSE 8306
CMD ["php", "-d", "zend.assertions=-1", "artisan", "uploads:serve", "--host=0.0.0.0"]
