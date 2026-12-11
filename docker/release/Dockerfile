FROM php:8.4-fpm-bookworm@sha256:6bfef8e416977aa41f48e3e42a40c1e08050d24e4a938c6edb421400bff24601 AS runtime
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev libicu-dev libzip-dev libonig-dev libfcgi-bin \
    && docker-php-ext-install -j2 pdo_pgsql intl zip opcache mbstring pcntl bcmath sockets \
    && pecl install redis-6.3.0 && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/* \
    && groupadd -g 1000 audit && useradd -m -u 1000 -g audit audit
COPY docker/php/zz-app.conf /usr/local/etc/php-fpm.d/zz-app.conf
COPY docker/php/app.ini /usr/local/etc/php/conf.d/app.ini
COPY docker/php/production.ini /usr/local/etc/php/conf.d/zz-production.ini
COPY docker/php/zz-production.conf /usr/local/etc/php-fpm.d/zz-production.conf
WORKDIR /var/www/html
COPY --chown=audit:audit artisan composer.json composer.lock ./
COPY --chown=audit:audit app ./app
COPY --chown=audit:audit bootstrap ./bootstrap
COPY --chown=audit:audit config ./config
COPY --chown=audit:audit database/migrations ./database/migrations
COPY --chown=audit:audit lang ./lang
COPY --chown=audit:audit public ./public
COPY --chown=audit:audit resources ./resources
COPY --chown=audit:audit routes ./routes
COPY --chown=audit:audit vendor ./vendor
RUN mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R audit:audit storage bootstrap/cache && chmod -R 770 storage bootstrap/cache
ENV APP_ENV=production APP_DEBUG=false
USER audit
CMD ["php-fpm"]

FROM nginxinc/nginx-unprivileged:1.28-alpine@sha256:7377697a821c131a924a7105fafbe7414db4e9fcc77a6f08f776f33f141ec3f8 AS web
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY public /var/www/html/public
