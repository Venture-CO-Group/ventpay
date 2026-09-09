# ventPay development image — PHP 8.3 FPM.
#
# It carries pcov so the coverage gate can run in the container, and no
# provider SDK: adapters talk HTTP, and nothing here needs a credential.
FROM php:8.3-fpm-alpine

RUN set -eux; \
    apk add --no-cache postgresql-libs icu-libs libzip git; \
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS postgresql-dev icu-dev libzip-dev linux-headers; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql bcmath intl zip opcache sockets pcntl; \
    pecl install redis pcov; \
    docker-php-ext-enable redis pcov; \
    pecl clear-cache; \
    apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/ventpay.ini /usr/local/etc/php/conf.d/zz-ventpay.ini
COPY docker/php/entrypoint.sh /usr/local/bin/ventpay-entrypoint

RUN chmod +x /usr/local/bin/ventpay-entrypoint

WORKDIR /var/www/html

EXPOSE 9000

ENTRYPOINT ["ventpay-entrypoint"]
CMD ["php-fpm", "--nodaemonize"]
