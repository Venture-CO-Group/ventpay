#!/bin/sh
# Role dispatcher for the ventPay image. Migrations never run here: they run as
# a one-off step in deploy.sh (as the schema owner), so app/worker/scheduler
# cannot race each other — and the serving roles never hold the owner password.
set -eu

role="${1:-app}"
printf '%s\n' "$role" > /tmp/ventpay-role

warm_caches() {
    # Bake config/routes/views/events for this container with the real env.
    # A failure stops the container: a half-configured billing engine that keeps
    # serving is worse than one that is visibly down (deploy.sh rolls back).
    # A live Stripe key with PAYMENTS_LIVE=false fails right here.
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan event:cache
}

case "$role" in
    app)
        warm_caches
        exec php-fpm
        ;;
    worker)
        warm_caches
        exec php artisan horizon
        ;;
    scheduler)
        warm_caches
        exec php artisan schedule:work
        ;;
    reverb)
        # Optional (M7.2, compose profile `realtime`). Plain HTTP/WebSocket on
        # 8080 inside the stack; the web tier proxies /app to it. No cache warming:
        # it gets no application environment, and the Reverb server needs none.
        exec php artisan reverb:start --host=0.0.0.0 --port=8080
        ;;
    web)
        # An empty list would make the web tier trust nobody: client IPs and
        # https from the edge would be silently lost. Refuse to start instead.
        : "${TRUSTED_PROXIES:?TRUSTED_PROXIES must name the edge proxy}"
        exec caddy run --config /etc/caddy/Caddyfile --adapter caddyfile
        ;;
    *)
        exec "$@"
        ;;
esac
