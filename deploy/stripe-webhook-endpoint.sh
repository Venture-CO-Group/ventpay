#!/usr/bin/env bash
# Create ventPay's webhook endpoint in the Stripe account behind STRIPE_SECRET
# and put its signing secret straight into .env. Run on the server, once, after
# set-secret.sh STRIPE_SECRET; then redeploy.
#
#   stripe-webhook-endpoint.sh [url]     default https://pay.ventureco.app/webhooks/stripe
#
# The API key travels to curl through a config on stdin, never argv; the
# signing secret goes from Stripe's response to set-secret.sh through a pipe,
# never to the terminal or a log. Test mode (PAYMENTS_LIVE=false) refuses
# anything but a test key. Idempotent: an endpoint already registered for the
# URL is not created twice — its event list is brought up to EVENTS instead, so
# a release that routes a new type reruns this script and nothing else (Stripe
# returns the secret only at creation, so an existing endpoint without a stored
# secret is a manual step: roll its secret in the Stripe dashboard and run
# set-secret.sh STRIPE_WEBHOOK_SECRET).
#
# The events are exactly the Stripe types ventPay routes
# (RoutingEventProcessor::HANDLED; tests/Contract/StripeWebhookEventsTest.php).
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "$0")" && pwd)}"
STRIPE_API="${STRIPE_API:-https://api.stripe.com}"
url="${1:-https://pay.ventureco.app/webhooks/stripe}"

EVENTS=(
    payment_intent.succeeded
    payment_intent.payment_failed
    payment_intent.requires_action
    payment_intent.processing
    payment_intent.canceled
    payment_intent.partially_funded
    charge.refund.updated
    refund.updated
    refund.failed
    charge.dispute.created
    charge.dispute.updated
    charge.dispute.closed
    charge.dispute.funds_withdrawn
    charge.dispute.funds_reinstated
    checkout.session.completed
    checkout.session.expired
    setup_intent.succeeded
)

die() { echo "stripe-webhook-endpoint: $*" >&2; exit 1; }

cd "$APP_DIR"
[ -f .env ] || die ".env missing (init-env.sh)"
[[ "$url" =~ ^https://[a-z0-9.-]+/webhooks/stripe$ ]] || die "the URL must be https://<host>/webhooks/stripe"

secret="$(sed -n 's/^STRIPE_SECRET=//p' .env | tail -1)"
live="$(sed -n 's/^PAYMENTS_LIVE=//p' .env | tail -1)"
[ -n "$secret" ] || die "STRIPE_SECRET is empty: set-secret.sh STRIPE_SECRET first"
if [[ "$secret" =~ ^(sk|rk)_live_ ]]; then
    [ "$live" = true ] || die "a live key while PAYMENTS_LIVE=false: refused"
elif ! [[ "$secret" =~ ^(sk|rk)_test_ ]]; then
    die "STRIPE_SECRET is not a Stripe secret key"
fi

stripe() { # stripe <curl args...>: the key goes in through stdin, never argv
    printf 'user = "%s:"\n' "$secret" | curl -sS --fail-with-body --config - "$@"
}

existing="$(stripe "$STRIPE_API/v1/webhook_endpoints?limit=100" | jq -r --arg url "$url" '[.data[] | select(.url == $url) | .id] | first // empty')" ||
    die "could not list the account's webhook endpoints"

if [ -n "$existing" ]; then
    stored="$(sed -n 's/^STRIPE_WEBHOOK_SECRET=//p' .env | tail -1)"
    [[ "$stored" == whsec_* ]] ||
        die "an endpoint for $url exists but .env has no signing secret: roll it in the Stripe dashboard, then set-secret.sh STRIPE_WEBHOOK_SECRET"
    [[ "$existing" =~ ^we_[A-Za-z0-9]+$ ]] || die "unexpected endpoint id from Stripe"
    args=(-X POST "$STRIPE_API/v1/webhook_endpoints/$existing")
    for event in "${EVENTS[@]}"; do
        args+=(--data-urlencode "enabled_events[]=$event")
    done
    stripe "${args[@]}" >/dev/null || die "updating the endpoint's events failed"
    echo "the endpoint for $url exists; its events are now the ${#EVENTS[@]} ventPay routes" >&2
    exit 0
fi

args=(-X POST "$STRIPE_API/v1/webhook_endpoints" --data-urlencode "url=$url"
    --data-urlencode "description=ventPay (pay.ventureco.app)")
for event in "${EVENTS[@]}"; do
    args+=(--data-urlencode "enabled_events[]=$event")
done

stripe "${args[@]}" | jq -r '.secret // empty' | "$APP_DIR/set-secret.sh" STRIPE_WEBHOOK_SECRET ||
    die "creating the endpoint or storing its secret failed; check the Stripe dashboard before retrying"
echo "webhook endpoint created for $url (${#EVENTS[@]} events); redeploy for the secret to take effect" >&2
