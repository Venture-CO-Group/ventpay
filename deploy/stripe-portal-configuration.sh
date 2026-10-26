#!/usr/bin/env bash
# Create the card-replacement page's configuration in a Stripe account and
# record its id in .env (HUMAN-QUEUE #119). Run on the server, once per world,
# after that world's key is set; then redeploy.
#
#   stripe-portal-configuration.sh [--live]
#
# A configuration belongs to one Stripe mode, and both worlds run side by side
# (ADR 0004 §9), so each has its own key in .env:
#   (default)  the TEST world: STRIPE_SECRET (sk_test_/rk_test_) → STRIPE_PORTAL_CONFIGURATION
#   --live     the LIVE world: STRIPE_LIVE_SECRET (sk_live_/rk_live_) → STRIPE_LIVE_PORTAL_CONFIGURATION,
#              only with PAYMENTS_LIVE=true (the switch is a human's, set first)
#
# The page allows exactly one thing: replacing the card. Cancelling or changing
# a subscription there would act on the provider's subscriptions — ventPay is
# the subscription engine and keeps none at the provider — and its invoice
# history is not ours. The API key travels to curl through a config on stdin,
# never argv. Idempotent: an id already recorded for the world is left alone.
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "$0")" && pwd)}"
STRIPE_API="${STRIPE_API:-https://api.stripe.com}"

die() { echo "stripe-portal-configuration: $*" >&2; exit 1; }

world="test"
for arg in "$@"; do
    case "$arg" in
        --live) world=live ;;
        *) echo "stripe-portal-configuration: unknown argument $arg (usage: [--live])" >&2; exit 2 ;;
    esac
done
if [ "$world" = live ]; then
    key_slot=STRIPE_LIVE_SECRET
    id_slot=STRIPE_LIVE_PORTAL_CONFIGURATION
else
    key_slot=STRIPE_SECRET
    id_slot=STRIPE_PORTAL_CONFIGURATION
fi

cd "$APP_DIR"
[ -f .env ] || die ".env missing (init-env.sh)"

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

stored="$(sed -n "s/^$id_slot=//p" .env | tail -1)"
if [[ "$stored" == bpc_* ]]; then
    echo "a $world configuration is already recorded in $id_slot ($stored); nothing to do" >&2
    exit 0
fi

id="$(printf 'user = "%s:"\n' "$secret" | curl -sS --fail-with-body --config - -X POST "$STRIPE_API/v1/billing_portal/configurations" \
    --data-urlencode "features[payment_method_update][enabled]=true" \
    --data-urlencode "features[customer_update][enabled]=false" \
    --data-urlencode "features[invoice_history][enabled]=false" \
    --data-urlencode "features[subscription_cancel][enabled]=false" \
    --data-urlencode "business_profile[headline]=ventPay" | jq -r '.id // empty')" ||
    die "creating the configuration failed"
[[ "$id" =~ ^bpc_[A-Za-z0-9]+$ ]] || die "Stripe returned no configuration id"

tmp="$(mktemp .env.XXXXXX)"
trap 'rm -f "$tmp"' EXIT
grep -v "^$id_slot=" .env >"$tmp" || true
printf '%s=%s\n' "$id_slot" "$id" >>"$tmp"
chmod --reference=.env "$tmp" 2>/dev/null || chmod 600 "$tmp"
mv "$tmp" .env
trap - EXIT
echo "$world portal configuration $id recorded in $id_slot; redeploy for it to take effect" >&2
