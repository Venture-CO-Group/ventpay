# ventPay development image — PHP 8.3 FPM.
#
# It carries pcov so the coverage gate can run in the container, and no
# provider SDK: adapters talk HTTP, and nothing here needs a credential.
#
# ext-ffi and, when it can be had, crypto-core's native library (ADR 0014) for
# the connector-secret KMS. The library is a release asset of a private
# repository: with the BuildKit secret `composer_auth` (`{"github-oauth":{"github.com":"<token>"}}`),
#
#   docker compose build --secret ... / docker build --secret id=composer_auth,env=COMPOSER_AUTH ...
#
# it is fetched by its pin (infra/crypto-core); without the secret, or on a CPU the
# release has no asset for, the image builds without it and the Null sealer is used —
# nothing else in the stack needs it.
FROM php:8.3-fpm-alpine

RUN set -eux; \
    apk add --no-cache postgresql-libs icu-libs libzip libffi git; \
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS postgresql-dev icu-dev libzip-dev libffi-dev linux-headers; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql bcmath intl zip opcache sockets pcntl ffi; \
    pecl install redis pcov; \
    docker-php-ext-enable redis pcov; \
    pecl clear-cache; \
    apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY infra/crypto-core /opt/crypto-core
RUN --mount=type=secret,id=composer_auth,required=false \
    if [ -s /run/secrets/composer_auth ] && [ "$(uname -m)" = x86_64 ]; then \
        apk add --no-cache --virtual .crypto-fetch curl ca-certificates \
        && COMPOSER_AUTH="$(cat /run/secrets/composer_auth)" \
           /opt/crypto-core/fetch.sh libventure_crypto_core-linux-x86_64-musl.so /usr/local/lib/libventure_crypto_core.so \
        && apk del .crypto-fetch; \
    else \
        echo "crypto-core: library not installed (no composer_auth secret, or no release asset for $(uname -m)); the Null sealer will be used"; \
    fi
ENV CRYPTO_CORE_LIBRARY=/usr/local/lib/libventure_crypto_core.so
COPY docker/php/ventpay.ini /usr/local/etc/php/conf.d/zz-ventpay.ini
COPY docker/php/entrypoint.sh /usr/local/bin/ventpay-entrypoint

RUN chmod +x /usr/local/bin/ventpay-entrypoint

WORKDIR /var/www/html

EXPOSE 9000

ENTRYPOINT ["ventpay-entrypoint"]
CMD ["php-fpm", "--nodaemonize"]
