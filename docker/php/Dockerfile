FROM php:8.4-fpm-bookworm@sha256:6bfef8e416977aa41f48e3e42a40c1e08050d24e4a938c6edb421400bff24601 AS development
RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip libpq-dev libicu-dev libzip-dev libonig-dev libxml2-dev libfcgi-bin \
    && docker-php-ext-install -j2 pdo_pgsql intl zip opcache mbstring pcntl bcmath sockets \
    && pecl install redis-6.3.0 && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2.10.2@sha256:5946476338742b200bb9ff88f8be56275ddae4b3949c72305cb0dbf10cfcb760 /usr/bin/composer /usr/bin/composer
ARG APP_UID=1000
ARG APP_GID=1000
RUN groupadd -g ${APP_GID} audit && useradd -m -u ${APP_UID} -g audit audit \
    && sed -i 's/^user = .*/user = audit/; s/^group = .*/group = audit/' /usr/local/etc/php-fpm.d/www.conf
COPY docker/php/zz-app.conf /usr/local/etc/php-fpm.d/zz-app.conf
COPY docker/php/app.ini /usr/local/etc/php/conf.d/app.ini
WORKDIR /var/www/html
USER audit
CMD ["php-fpm"]

FROM node:22-bookworm-slim@sha256:c3de60bf2f9dd0ac6370e6117950ff62d6e339527e7472301c9c78a017978392 AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.js ./
COPY resources ./resources
COPY app ./app
RUN npm run build

FROM development AS production
COPY docker/php/production.ini /usr/local/etc/php/conf.d/zz-production.ini
COPY docker/php/zz-production.conf /usr/local/etc/php-fpm.d/zz-production.conf
ENV APP_ENV=production APP_DEBUG=false
COPY --chown=audit:audit artisan composer.json composer.lock ./
COPY --chown=audit:audit app ./app
COPY --chown=audit:audit bootstrap ./bootstrap
COPY --chown=audit:audit config ./config
COPY --chown=audit:audit database/migrations ./database/migrations
COPY --chown=audit:audit lang ./lang
COPY --chown=audit:audit public ./public
COPY --chown=audit:audit resources ./resources
COPY --chown=audit:audit routes ./routes
COPY --from=assets --chown=audit:audit /app/public/build ./public/build
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app/private bootstrap/cache \
    && composer install --no-dev --no-scripts --no-interaction --prefer-dist --optimize-autoloader \
    && php artisan package:discover --ansi

FROM nginxinc/nginx-unprivileged:1.28-alpine@sha256:7377697a821c131a924a7105fafbe7414db4e9fcc77a6f08f776f33f141ec3f8 AS web-production
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=production /var/www/html/public /var/www/html/public
