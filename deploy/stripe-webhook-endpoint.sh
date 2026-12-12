#!/usr/bin/env bash
# Create ventPay's webhook endpoint in a Stripe account and put its signing
# secret straight into .env. Run on the server, once per world, after the key
# for that world is set (set-secret.sh); then redeploy.
#
#   stripe-webhook-endpoint.sh [--live] [--connect] [url]
#                              default https://pay.ventureco.app/webhooks/stripe (…/stripe-connect with --connect)
#
# Two worlds, two slots (ADR 0004 §9) — the same URL in both: Stripe keeps a
# test and a live endpoint apart, and ventPay tells the event's world by the
# secret that verifies it.
#   (default)  the TEST world: STRIPE_SECRET (sk_test_/rk_test_) → STRIPE_WEBHOOK_SECRET
#   --live     the LIVE world: STRIPE_LIVE_SECRET (sk_live_/rk_live_) → STRIPE_LIVE_WEBHOOK_SECRET,
#              only with PAYMENTS_LIVE=true (the switch is a human's, set first)
#
# The API key travels to curl through a config on stdin, never argv; the
# signing secret goes from Stripe's response to set-secret.sh through a pipe,
# never to the terminal or a log. Idempotent: an endpoint already registered for
# the URL is not created twice — its event list is brought up to EVENTS instead,
# so a release that routes a new type reruns this script and nothing else
# (Stripe returns the secret only at creation, so an existing endpoint without a
# stored secret is a manual step: roll its secret in the Stripe dashboard and
# run set-secret.sh with the world's webhook-secret key).
#
# The events are exactly the Stripe types ventPay routes
# (RoutingEventProcessor::HANDLED; tests/Contract/StripeWebhookEventsTest.php).
#
# --connect (ADR 0012 11.): the CONNECTED ACCOUNTS endpoint (`connect=true`), its
# own URL and signing secret (STRIPE_[LIVE_]CONNECT_WEBHOOK_SECRET), subscribed
# to the account events (V3b), the merchant checkout events (V4a), the
# merchant money events (V4b) and the dispute events (V4c) that processing
# acts on (CONNECT_EVENTS) and nothing more: data minimisation — the
# application-fee events of CONNECT_EVENTS_V4 (the ADR 0012 11. target list)
# wait until a non-zero platform fee is processed (HUMAN-QUEUE #153).
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "$0")" && pwd)}"
STRIPE_API="${STRIPE_API:-https://api.stripe.com}"
world="test"
connect=false
url=""
for arg in "$@"; do
    case "$arg" in
        --live) world=live ;;
        --connect) connect=true ;;
        -*) echo "stripe-webhook-endpoint: unknown option $arg (usage: [--live] [--connect] [url])" >&2; exit 2 ;;
        *) url="$arg" ;;
    esac
done
if [ "$connect" = true ]; then
    path=/webhooks/stripe-connect
    slot_infix=CONNECT_
else
    path=/webhooks/stripe
    slot_infix=""
fi
[ -n "$url" ] || url="https://pay.ventureco.app$path"
if [ "$world" = live ]; then
    key_slot=STRIPE_LIVE_SECRET
    secret_slot="STRIPE_LIVE_${slot_infix}WEBHOOK_SECRET"
else
    key_slot=STRIPE_SECRET
    secret_slot="STRIPE_${slot_infix}WEBHOOK_SECRET"
fi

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

# What the Connect endpoint is subscribed to NOW: exactly the events
# processing acts on (RoutingEventProcessor::connectEvents()): the account
# events (V3b), the merchant checkout events (V4a), and the off-session charge
# and refund events (V4b).
CONNECT_EVENTS=(
    account.updated
    account.application.deauthorized
    capability.updated
    checkout.session.completed
    checkout.session.expired
    checkout.session.async_payment_succeeded
    checkout.session.async_payment_failed
    payment_intent.succeeded
    payment_intent.payment_failed
    payment_intent.requires_action
    payment_intent.processing
    charge.refunded
    charge.refund.updated
    refund.created
    refund.updated
    refund.failed
    charge.dispute.created
    charge.dispute.updated
    charge.dispute.closed
    charge.dispute.funds_withdrawn
    charge.dispute.funds_reinstated
)

# ADR 0012 11. — the whole list, V4's target; not subscribed until V4 processes
# it (tests/Contract/StripeWebhookEventsTest.php holds both to their sources).
# shellcheck disable=SC2034
CONNECT_EVENTS_V4=(
    account.updated
    account.application.deauthorized
    capability.updated
    checkout.session.completed
    checkout.session.async_payment_succeeded
    checkout.session.async_payment_failed
    checkout.session.expired
    payment_intent.succeeded
    payment_intent.payment_failed
    payment_intent.requires_action
    payment_intent.processing
    charge.refunded
    charge.refund.updated
    refund.created
    refund.updated
    refund.failed
    charge.dispute.created
    charge.dispute.updated
    charge.dispute.closed
    charge.dispute.funds_withdrawn
    charge.dispute.funds_reinstated
    application_fee.created
    application_fee.refunded
)
if [ "$connect" = true ]; then
    EVENTS=("${CONNECT_EVENTS[@]}")
fi

die() { echo "stripe-webhook-endpoint: $*" >&2; exit 1; }

cd "$APP_DIR"
[ -f .env ] || die ".env missing (init-env.sh)"
[[ "$url" =~ ^https://[a-z0-9.-]+${path}$ ]] || die "the URL must be https://<host>$path"

secret="$(sed -n "s/^$key_slot=//p" .env | tail -1)"
live="$(sed -n 's/^PAYMENTS_LIVE=//p' .env | tail -1)"
[ -n "$secret" ] || die "$key_slot is empty: set-secret.sh $key_slot first"
if [ "$world" = live ]; then
    [ "$live" = true ] || die "--live while PAYMENTS_LIVE=false: refused (switching to live is a human decision first)"
    [[ "$secret" =~ ^(sk|rk)_live_ ]] || die "$key_slot does not hold a live Stripe secret key"
elif [[ "$secret" =~ ^(sk|rk)_live_ ]]; then
    die "a live key in the test slot: refused (live keys go in STRIPE_LIVE_SECRET; use --live)"
elif ! [[ "$secret" =~ ^(sk|rk)_test_ ]]; then
    die "$key_slot is not a Stripe secret key"
fi

stripe() { # stripe <curl args...>: the key goes in through stdin, never argv
    printf 'user = "%s:"\n' "$secret" | curl -sS --fail-with-body --config - "$@"
}

existing="$(stripe "$STRIPE_API/v1/webhook_endpoints?limit=100" | jq -r --arg url "$url" '[.data[] | select(.url == $url) | .id] | first // empty')" ||
    die "could not list the account's webhook endpoints"

if [ -n "$existing" ]; then
    stored="$(sed -n "s/^$secret_slot=//p" .env | tail -1)"
    [[ "$stored" == whsec_* ]] ||
        die "an endpoint for $url exists in the $world account but .env has no $secret_slot: roll it in the Stripe dashboard, then set-secret.sh $secret_slot"
    [[ "$existing" =~ ^we_[A-Za-z0-9]+$ ]] || die "unexpected endpoint id from Stripe"
    args=(-X POST "$STRIPE_API/v1/webhook_endpoints/$existing")
    for event in "${EVENTS[@]}"; do
        args+=(--data-urlencode "enabled_events[]=$event")
    done
    stripe "${args[@]}" >/dev/null || die "updating the endpoint's events failed"
    echo "the $world endpoint for $url exists; its events are now the ${#EVENTS[@]} ventPay routes" >&2
    exit 0
fi

args=(-X POST "$STRIPE_API/v1/webhook_endpoints" --data-urlencode "url=$url"
    --data-urlencode "description=ventPay (pay.ventureco.app)")
if [ "$connect" = true ]; then
    # Events from the connected accounts, not from the platform's own (set
    # at creation only; Stripe does not change it on an existing endpoint).
    args+=(--data-urlencode "connect=true")
fi
for event in "${EVENTS[@]}"; do
    args+=(--data-urlencode "enabled_events[]=$event")
done

stripe "${args[@]}" | jq -r '.secret // empty' | "$APP_DIR/set-secret.sh" "$secret_slot" ||
    die "creating the endpoint or storing its secret failed; check the Stripe dashboard before retrying"
echo "$world webhook endpoint created for $url (${#EVENTS[@]} events), secret in $secret_slot; redeploy for it to take effect" >&2
