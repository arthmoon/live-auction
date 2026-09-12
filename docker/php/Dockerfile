# Production image, and the escape hatch for anyone who does not want PHP 8.4
# and its extensions on the host. See `make up-app`.
#
# Pin both tags before this reaches production.
FROM ghcr.io/roadrunner-server/roadrunner:latest AS roadrunner

FROM php:8.4-cli-alpine

RUN apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS postgresql-dev rabbitmq-c-dev linux-headers \
    && apk add --no-cache postgresql-libs rabbitmq-c icu-libs \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql sockets opcache bcmath \
    && pecl install redis amqp \
    && docker-php-ext-enable redis amqp \
    && apk del .build-deps

COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Long-running workers make opcache unambiguously worth it, and JIT is off on
# purpose: it helps number crunching, not request handling, and it complicates
# profiling for no gain here.
RUN { \
        echo 'opcache.enable=1'; \
        echo 'opcache.enable_cli=1'; \
        echo 'opcache.memory_consumption=256'; \
        echo 'opcache.max_accelerated_files=20000'; \
        echo 'opcache.validate_timestamps=0'; \
        echo 'opcache.jit=disable'; \
    } > /usr/local/etc/php/conf.d/opcache.ini

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

COPY . .
RUN composer dump-autoload --optimize --no-dev --classmap-authoritative

EXPOSE 8080 2112 2114

CMD ["rr", "serve", "-c", ".rr.yaml"]
