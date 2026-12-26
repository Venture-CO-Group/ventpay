#!/bin/sh
# Container healthcheck; the role was recorded by the entrypoint.
set -eu

case "$(cat /tmp/ventpay-role 2>/dev/null || echo unknown)" in
    app)
        SCRIPT_NAME=/fpm-ping SCRIPT_FILENAME=/fpm-ping REQUEST_METHOD=GET \
            cgi-fcgi -bind -connect /run/php/fpm.sock | grep -q pong
        ;;
    web)
        # Full path through Caddy -> php-fpm -> Laravel, with the public Host.
        host="$(printf '%s' "${APP_URL:-}" | sed -E 's#^https?://##; s#[/:].*$##')"
        wget -q -O /dev/null --header "Host: ${host:-localhost}" http://127.0.0.1:8080/up
        ;;
    worker)
        php artisan horizon:status | grep -qi running
        ;;
    scheduler)
        pgrep -f 'schedule:work' >/dev/null
        ;;
    reverb)
        wget -q -O /dev/null http://127.0.0.1:8080/up
        ;;
    *)
        exit 0
        ;;
esac
