#!/bin/sh
set -eu

# The storage tree is gitignored, so a fresh clone starts without it.
for dir in \
    storage/app/private \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/phpstan \
    storage/framework/sessions \
    storage/framework/testing \
    storage/framework/views \
    storage/logs \
    bootstrap/cache
do
    mkdir -p "/var/www/html/${dir}"
done

chmod -R ug+rwX /var/www/html/storage /var/www/html/bootstrap/cache || true

exec "$@"
