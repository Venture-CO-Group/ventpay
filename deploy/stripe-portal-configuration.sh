#!/usr/bin/env bash
# Create the card-replacement page's configuration in the Stripe account behind
# STRIPE_SECRET and record its id in .env as STRIPE_PORTAL_CONFIGURATION
# (HUMAN-QUEUE #119). Run on the server, once per account and mode; then
# redeploy.
#
#   stripe-portal-configuration.sh
#
# The page allows exactly one thing: replacing the card. Cancelling or changing
# a subscription there would act on the provider's subscriptions — ventPay is
# the subscription engine and keeps none at the provider — and its invoice
# history is not ours. The API key travels to curl through a config on stdin,
# never argv. Idempotent: an id already recorded for the key's mode is left alone.
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "$0")" && pwd)}"
STRIPE_API="${STRIPE_API:-https://api.stripe.com}"

die() { echo "stripe-portal-configuration: $*" >&2; exit 1; }

cd "$APP_DIR"
[ -f .env ] || die ".env missing (init-env.sh)"

secret="$(sed -n 's/^STRIPE_SECRET=//p' .env | tail -1)"
live="$(sed -n 's/^PAYMENTS_LIVE=//p' .env | tail -1)"
[ -n "$secret" ] || die "STRIPE_SECRET is empty: set-secret.sh STRIPE_SECRET first"
if [[ "$secret" =~ ^(sk|rk)_live_ ]]; then
    [ "$live" = true ] || die "a live key while PAYMENTS_LIVE=false: refused"
    mode="live"
elif [[ "$secret" =~ ^(sk|rk)_test_ ]]; then
    mode="test"
else
    die "STRIPE_SECRET is not a Stripe secret key"
fi

# A configuration belongs to one mode: the test-mode id does not exist for the
# live key, so after the switch to live this runs again and makes a new one.
stored="$(sed -n 's/^STRIPE_PORTAL_CONFIGURATION=//p' .env | tail -1)"
stored_mode="$(sed -n 's/^STRIPE_PORTAL_CONFIGURATION_MODE=//p' .env | tail -1)"
if [[ "$stored" == bpc_* && "$stored_mode" == "$mode" ]]; then
    echo "a $mode-mode configuration is already recorded ($stored); nothing to do" >&2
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
grep -v '^STRIPE_PORTAL_CONFIGURATION\(_MODE\)\?=' .env >"$tmp" || true
printf 'STRIPE_PORTAL_CONFIGURATION=%s\nSTRIPE_PORTAL_CONFIGURATION_MODE=%s\n' "$id" "$mode" >>"$tmp"
chmod --reference=.env "$tmp" 2>/dev/null || chmod 600 "$tmp"
mv "$tmp" .env
trap - EXIT
echo "$mode-mode portal configuration $id recorded; redeploy for it to take effect" >&2
