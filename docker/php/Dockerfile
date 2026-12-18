# One image, two targets. `dev` is what you develop in; `prod` is what ships.
# They share the same PHP build and the same extensions, so "works on my
# machine" and "works in production" stop being two different machines.
#
# Pin both external tags before this reaches production.
FROM ghcr.io/roadrunner-server/roadrunner:latest AS roadrunner

# ---------------------------------------------------------------- base -------
FROM php:8.4-cli-alpine AS base

# pcntl is not optional decoration. Without it a long-running console process
# cannot be asked to stop: SIGTERM kills it wherever it happens to be, which
# for the outbox relay is the middle of a pass and for a consumer the middle
# of a message. Symfony refuses to run a command that subscribes to signals
# when the extension is missing, so its absence showed up as a relay that
# crashed on start — in the container only, because the test ran the command
# without the application that registers the signals.

RUN apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS postgresql-dev rabbitmq-c-dev linux-headers icu-dev \
    && apk add --no-cache postgresql-libs rabbitmq-c icu-libs git unzip \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql sockets opcache bcmath intl pcntl \
    && pecl install redis amqp \
    && docker-php-ext-enable redis amqp \
    && apk del .build-deps

COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app

# ----------------------------------------------------------------- dev -------
FROM base AS dev

# Xdebug is installed but dormant: XDEBUG_MODE=off by default, so it costs
# nothing until you ask for it. `XDEBUG_MODE=debug make serve` turns it on.
RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers \
    && pecl install xdebug \
    && docker-php-ext-enable xdebug \
    && apk del .build-deps

COPY docker/php/dev.ini /usr/local/etc/php/conf.d/zz-dev.ini
COPY docker/php/dev-entrypoint.sh /usr/local/bin/dev-entrypoint

ENV XDEBUG_MODE=off \
    COMPOSER_MEMORY_LIMIT=-1

# Source is bind-mounted at runtime — nothing is baked in, so an edit on the
# host is visible to the worker on the next request. Which also means vendor/
# has to exist on the host; the entrypoint checks before RoadRunner tries.
ENTRYPOINT ["dev-entrypoint"]
CMD ["rr", "serve", "-c", ".rr.dev.yaml"]

# ---------------------------------------------------------------- prod -------
FROM base AS prod

COPY docker/php/prod.ini /usr/local/etc/php/conf.d/zz-prod.ini

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

COPY . .
RUN composer dump-autoload --optimize --no-dev --classmap-authoritative \
    && rm -rf var/cache/* \
    && addgroup -g 1000 app && adduser -u 1000 -G app -D app \
    && chown -R app:app /app/var

USER app

EXPOSE 8080 2112 2114

CMD ["rr", "serve", "-c", ".rr.yaml"]
