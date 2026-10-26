#!/usr/bin/env bash
# Put one secret into /srv/apps/ventpay/.env without it ever touching argv, the
# shell history, a log or the chat. The value is read from the terminal with
# echo off (or from stdin when piped), validated by shape, and written atomically.
#
#   set-secret.sh <KEY>        e.g. set-secret.sh STRIPE_SECRET
#
# Allowed keys and their shapes (test mode refuses live Stripe keys here too):
#   STRIPE_SECRET              sk_test_… / rk_test_…  — the TEST world's key, always a test key
#   STRIPE_WEBHOOK_SECRET      whsec_…                — the test endpoint's signing secret
#   STRIPE_LIVE_SECRET         sk_live_… / rk_live_…  — the LIVE world's key, only when PAYMENTS_LIVE=true
#   STRIPE_LIVE_WEBHOOK_SECRET whsec_…                — the live endpoint's signing secret
#   SZAMLAZZ_TEST_AGENT_KEY    the Számlázz.hu TEST account's agent key (test-mode invoicing)
#   VENTSSO_CLIENT_ID        the client identifier ventSSO issued
#   VENTSSO_CLIENT_SECRET    the client secret ventSSO issued
#   SZAMLAZZ_AGENT_KEY       the Számlázz.hu agent key
#   VENTMAIL_API_KEY         ventMail's API key (`messages:send`, transactional channel; HUMAN-QUEUE #99 (a))
# A running release reads .env at container start: redeploy (deploy.sh <tag>)
# for the new value to take effect.
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "$0")" && pwd)}"
key="${1:-}"
cd "$APP_DIR"
[ -f .env ] || { echo ".env missing (init-env.sh)" >&2; exit 1; }

case "$key" in
    STRIPE_SECRET | STRIPE_WEBHOOK_SECRET | STRIPE_LIVE_SECRET | STRIPE_LIVE_WEBHOOK_SECRET | VENTSSO_CLIENT_ID | VENTSSO_CLIENT_SECRET | SZAMLAZZ_AGENT_KEY | SZAMLAZZ_TEST_AGENT_KEY | VENTMAIL_API_KEY) ;;
    *) echo "usage: set-secret.sh <STRIPE_SECRET|STRIPE_WEBHOOK_SECRET|STRIPE_LIVE_SECRET|STRIPE_LIVE_WEBHOOK_SECRET|VENTSSO_CLIENT_ID|VENTSSO_CLIENT_SECRET|SZAMLAZZ_AGENT_KEY|SZAMLAZZ_TEST_AGENT_KEY|VENTMAIL_API_KEY>" >&2; exit 2 ;;
esac

if [ -t 0 ]; then
    printf '%s: ' "$key" >&2
    IFS= read -rs value
    printf '\n' >&2
else
    IFS= read -r value || true
fi
# A pasted value often brings a trailing space or a carriage return with it
# (a terminal, a password manager): invisible, and no key contains one. Trimmed
# here rather than refused as "characters a key cannot have", which the owner
# could not see. Whitespace INSIDE the value (a CR too) is still refused below.
value="${value%$'\r'}"
value="${value#"${value%%[![:space:]]*}"}"
value="${value%"${value##*[![:space:]]}"}"
[ -n "$value" ] || { echo "empty value; nothing changed" >&2; exit 1; }
[[ "$value" =~ ^[A-Za-z0-9_.:-]+$ ]] || { echo "the value has characters a $key cannot have; nothing changed" >&2; exit 1; }

live="$(sed -n 's/^PAYMENTS_LIVE=//p' .env | tail -1)"
case "$key" in
    STRIPE_SECRET)
        # The test world's slot (ADR 0004 §9): a live key never goes here,
        # whatever the switch says — it has a slot of its own.
        if [[ "$value" =~ ^(sk|rk)_live_ ]]; then
            echo "a live Stripe key in the test slot: refused (live keys go in STRIPE_LIVE_SECRET, with PAYMENTS_LIVE=true)" >&2
            exit 1
        elif ! [[ "$value" =~ ^(sk|rk)_test_ ]]; then
            echo "not a Stripe secret key (sk_test_… / rk_test_…); nothing changed" >&2
            exit 1
        fi
        ;;
    STRIPE_LIVE_SECRET)
        [ "$live" = true ] || { echo "a live Stripe key while PAYMENTS_LIVE=false: refused (switching to live is a human decision first)" >&2; exit 1; }
        [[ "$value" =~ ^(sk|rk)_live_ ]] || { echo "not a live Stripe secret key (sk_live_… / rk_live_…); nothing changed" >&2; exit 1; }
        ;;
    STRIPE_WEBHOOK_SECRET | STRIPE_LIVE_WEBHOOK_SECRET)
        [[ "$value" =~ ^whsec_ ]] || { echo "not a Stripe webhook signing secret (whsec_…); nothing changed" >&2; exit 1; }
        ;;
esac

umask 077
tmp="$(mktemp .env.XXXXXX)"
trap 'rm -f "$tmp" "$tmp.2"' EXIT
# The value travels in the environment of awk, never in its argv (ps).
upsert() { # upsert <key> <value-env-name> <in> <out>
    K="$1" V="${!2}" awk 'BEGIN { k = ENVIRON["K"]; v = ENVIRON["V"]; done = 0 }
        index($0, k "=") == 1 { print k "=" v; done = 1; next } { print }
        END { if (!done) print k "=" v }' "$3" >"$4"
}
upsert "$key" value .env "$tmp"
# A Stripe test key is what switches the gateway from the Null driver to Stripe
# in test mode; the live switch itself is never touched here.
if [ "$key" = STRIPE_SECRET ]; then
    # shellcheck disable=SC2034 # read through ${!2} in upsert
    driver=stripe
    upsert PAYMENTS_DRIVER driver "$tmp" "$tmp.2"
    mv "$tmp.2" "$tmp"
    echo "PAYMENTS_DRIVER=stripe" >&2
fi
chmod 600 "$tmp"
mv "$tmp" .env
trap - EXIT
unset value
echo "$key set in .env (value not shown). Redeploy for it to take effect." >&2
