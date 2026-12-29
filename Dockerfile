FROM node:26.14.0-bookworm-slim AS node
FROM composer:2 AS composer
FROM php:8.5-apache-bookworm AS runtime
RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev libzip-dev curl unzip && docker-php-ext-install -j4 pdo_mysql pcntl zip && pecl install redis && docker-php-ext-enable redis && a2enmod rewrite && sed -i 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf && rm -rf /var/lib/apt/lists/*
WORKDIR /var/www/html
FROM runtime AS build
COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
COPY . .
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN --mount=type=cache,target=/root/.cache/composer --mount=type=cache,target=/root/.npm mkdir -p storage/framework/cache/data storage/framework/views storage/framework/sessions storage/logs && composer install --no-interaction --no-dev --prefer-dist --optimize-autoloader && npm ci && npm run build && rm -rf node_modules
FROM runtime
COPY --from=build /var/www/html /var/www/html
RUN chown -R www-data:www-data storage bootstrap/cache
CMD ["apache2-foreground"]
