#!/usr/bin/env bash
# Put one secret into /srv/apps/ventpay/.env without it ever touching argv, the
# shell history, a log or the chat. The value is read from the terminal with
# echo off (or from stdin when piped), validated by shape, and written atomically.
#
#   set-secret.sh <KEY>        e.g. set-secret.sh STRIPE_SECRET
#   set-secret.sh --generate <kid>
#                              makes a new root key of the connector-secret KMS ON THIS BOX, from
#                              /dev/urandom, and appends it to VENTPAY_KMS_KEYS (see below)
#
# Allowed keys and their shapes (test mode refuses live Stripe keys here too):
#   STRIPE_SECRET              sk_test_… / rk_test_…  — the TEST world's key, always a test key
#   STRIPE_WEBHOOK_SECRET      whsec_…                — the test endpoint's signing secret
#   STRIPE_LIVE_SECRET         sk_live_… / rk_live_…  — the LIVE world's key, only when PAYMENTS_LIVE=true
#   STRIPE_LIVE_WEBHOOK_SECRET whsec_…                — the live endpoint's signing secret
#   STRIPE_CONNECT_WEBHOOK_SECRET / STRIPE_LIVE_CONNECT_WEBHOOK_SECRET
#                              whsec_…                — the Connect endpoint's (ADR 0012 11.), per world
#   STRIPE_PUBLISHABLE_KEY / STRIPE_LIVE_PUBLISHABLE_KEY
#                              pk_test_… / pk_live_…  — public, for the embedded onboarding (Connect V3a)
#   SZAMLAZZ_TEST_AGENT_KEY    the Számlázz.hu TEST account's agent key (test-mode invoicing)
#   VENTSSO_CLIENT_ID        the client identifier ventSSO issued
#   VENTSSO_CLIENT_SECRET    the client secret ventSSO issued
#   VENTSSO_MEMBERS_CLIENT_ID / VENTSSO_MEMBERS_CLIENT_SECRET
#                            the M2M client ventSSO issued for the operator team (`members:read` + `members:write`,
#                            HUMAN-QUEUE #173) — NOT the sign-in client above
#   VENTSSO_MEMBERS_ORGANIZATION_ID
#                            the ventSSO organization id of the operator team (digits; not a secret, set here because
#                            this is the sanctioned writer of .env)
#   SZAMLAZZ_AGENT_KEY       the Számlázz.hu agent key
#   REVERB_APP_ID / REVERB_APP_KEY / REVERB_APP_SECRET
#                            the optional realtime server's app triplet (M7.2). The SECRET signs the channel authorisation:
#                            at least 32 letters/digits — openssl rand -hex 32 | ./set-secret.sh REVERB_APP_SECRET.
#                            Enabling realtime is the owner's decision (D8)
#   MEILISEARCH_MASTER_KEY   the Meilisearch MASTER key (M7.1; at least 32 characters). Goes to meili.env, NOT .env: only
#                            the meilisearch and ops containers read it, never an app container. Generate it in the pipe:
#                            openssl rand -hex 32 | ./set-secret.sh MEILISEARCH_MASTER_KEY
#   MEILISEARCH_KEY          the application's RESTRICTED Meilisearch key (customer indexes only; cannot create keys).
#                            Created with the master key, in the ops container, and piped in — it is never typed:
#                            VENTPAY_TAG=$(cat .deployed-tag) VENTPAY_COLOR=ops docker compose -p ventpay-ops -f compose.prod.yml \
#                              --profile ops run --rm --no-deps -T ops artisan ventpay:create-search-key | ./set-secret.sh MEILISEARCH_KEY
#                            The search stays on Postgres until SEARCH_DRIVER=meilisearch is set by hand.
#   VENTMAIL_API_KEY         ventMail's API key (`messages:send`, transactional channel; HUMAN-QUEUE #99 (a))
#   ELAVON_MERCHANT_ALIAS          the Elavon SANDBOX "Merchant Alias" (NovoPayment's name; Basic auth user)
#   ELAVON_SECRET_KEY              the Elavon SANDBOX "Private Key" (NovoPayment's name), sk_…
#   ELAVON_WEBHOOK_SIGNER_ID       the sandbox push signer id (header signature-<id>)
#   ELAVON_WEBHOOK_SECRET          the sandbox push shared secret, base64
#   ELAVON_LIVE_MERCHANT_ALIAS     the Elavon PRODUCTION "Merchant Alias" — only when PAYMENTS_LIVE=true
#   ELAVON_LIVE_SECRET_KEY         the Elavon PRODUCTION "Private Key", sk_… — only when PAYMENTS_LIVE=true
#   ELAVON_LIVE_WEBHOOK_SIGNER_ID  the production push signer id
#   ELAVON_LIVE_WEBHOOK_SECRET     the production push shared secret, base64
#   VENTPAY_MERCHANT_SECRETS_KEY   base64:<32 bytes> — the merchants' invoicer keys are sealed under it
#                                  (HUMAN-QUEUE #155 (a)). Never overwritten while the old value is not
#                                  in VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS: that would lose every key.
#                                  Generate it in the pipe, never in argv:
#                                  echo "base64:$(openssl rand -base64 32)" | ./set-secret.sh VENTPAY_MERCHANT_SECRETS_KEY
#   VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS  base64:<32 bytes>[,…] — during a rotation only
#                                  (then: ventpay:rotate-merchant-secrets in the ops container).
#                                  APPEND-ONLY: the new value must keep every entry already there.
#   set-secret.sh --clear VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS
#                                  empties the list — only when ventpay:merchant-secrets-status (run in
#                                  the ops container of the deployed release) reports previous_rows=0;
#                                  otherwise the keys still sealed under them would be lost.
#   VENTPAY_KMS_KEYS         the ROOT key ring of the connector-secret KMS (ADR 0014): `kid:base64[,kid:base64…]`, each key
#                            32 bytes. NEVER typed or pasted for a new key: `set-secret.sh --generate k1` makes it here, from
#                            /dev/urandom, appends it, and prints nothing secret (the first key also becomes the active kid;
#                            a later one waits for VENTPAY_KMS_ACTIVE_KID). Append-only: a value that drops a kid, or changes
#                            the key behind one, is refused — every secret sealed under it would be unreadable. The ring has
#                            to be copied OFFLINE (a password manager) before anything is sealed under it: a lost ring
#                            cannot be rebuilt. Rotation: --generate k2, VENTPAY_KMS_ACTIVE_KID=k2, redeploy, then
#                            `ventpay:secrets:rewrap` and `ventpay:secrets:kek-status` in the ops container; removing the old
#                            kid is a person's step, after status reports 0 rows for it.
#   VENTPAY_KMS_ACTIVE_KID   the kid new secrets are sealed with — must be in VENTPAY_KMS_KEYS
# The Public Key and the Processor Id NovoPayment also issues are not used (no
# hosted fields; the API authenticates with alias + private key only).
# Elavon keys carry no mode in their shape: the SLOT says the world, and the
# adapter calls the sandbox host with the first set, production with the second.
# A running release reads .env at container start: redeploy (deploy.sh <tag>)
# for the new value to take effect.
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "$0")" && pwd)}"
clear=false
generate=false
if [ "${1:-}" = --clear ]; then
    clear=true
    shift
elif [ "${1:-}" = --generate ]; then
    generate=true
    shift
fi
if [ "$generate" = true ]; then
    # `--generate <kid>`: exactly the kid. The key is the box's own, never an argument.
    kid="${1:-}"
    [ "$#" -eq 1 ] && [[ "$kid" =~ ^[a-z0-9]{1,16}$ ]] || { echo "usage: set-secret.sh --generate <kid>   (kid: 1-16 characters of a-z0-9)" >&2; exit 2; }
    key=VENTPAY_KMS_KEYS
else
    key="${1:-}"
fi
cd "$APP_DIR"
[ -f .env ] || { echo ".env missing (init-env.sh)" >&2; exit 1; }
# compose.prod.yml's ops container reads meili.env; it has to exist for any one-off run below.
[ -f meili.env ] || (umask 077 && : >meili.env)

# The one value that may be emptied, and only when nothing needs it any more.
if [ "$clear" = true ]; then
    [ "$key" = VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS ] || { echo "--clear is only for VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS" >&2; exit 2; }
    tag="$(cat .deployed-tag 2>/dev/null || true)"
    [ -n "$tag" ] || { echo "no deployed release (.deployed-tag) to ask; nothing changed" >&2; exit 1; }
    # The deployed release's ops container, with this .env: counts per key id, never a key.
    status="$(VENTPAY_TAG="$tag" VENTPAY_COLOR=ops docker compose -p ventpay-ops -f compose.prod.yml --profile ops run --rm --no-deps -T ops artisan ventpay:merchant-secrets-status 2>/dev/null | tail -1 | tr -d '\r')" || status=""
    if ! [[ "$status" =~ ^current_rows=[0-9]+\ previous_rows=0\ unknown_rows=[0-9]+$ ]]; then
        echo "merchant keys may still be sealed under a previous key (${status:-no status}); run ventpay:rotate-merchant-secrets first; nothing changed" >&2
        exit 1
    fi
    umask 077
    tmp="$(mktemp .env.XXXXXX)"
    trap 'rm -f "$tmp"' EXIT
    K="$key" awk 'BEGIN { k = ENVIRON["K"] } index($0, k "=") == 1 { print k "="; next } { print }' .env >"$tmp"
    chmod 600 "$tmp"
    mv "$tmp" .env
    trap - EXIT
    echo "$key cleared ($status). Redeploy for it to take effect." >&2
    exit 0
fi

case "$key" in
    STRIPE_CONNECT_WEBHOOK_SECRET | STRIPE_LIVE_CONNECT_WEBHOOK_SECRET | STRIPE_PUBLISHABLE_KEY | STRIPE_LIVE_PUBLISHABLE_KEY) ;;
    STRIPE_SECRET | STRIPE_WEBHOOK_SECRET | STRIPE_LIVE_SECRET | STRIPE_LIVE_WEBHOOK_SECRET | VENTSSO_CLIENT_ID | VENTSSO_CLIENT_SECRET | VENTSSO_MEMBERS_CLIENT_ID | VENTSSO_MEMBERS_CLIENT_SECRET | VENTSSO_MEMBERS_ORGANIZATION_ID | SZAMLAZZ_AGENT_KEY | SZAMLAZZ_TEST_AGENT_KEY | VENTMAIL_API_KEY | MEILISEARCH_KEY | MEILISEARCH_MASTER_KEY) ;;
    ELAVON_MERCHANT_ALIAS | ELAVON_SECRET_KEY | ELAVON_WEBHOOK_SIGNER_ID | ELAVON_WEBHOOK_SECRET) ;;
    ELAVON_LIVE_MERCHANT_ALIAS | ELAVON_LIVE_SECRET_KEY | ELAVON_LIVE_WEBHOOK_SIGNER_ID | ELAVON_LIVE_WEBHOOK_SECRET) ;;
    VENTPAY_MERCHANT_SECRETS_KEY | VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS) ;;
    REVERB_APP_ID | REVERB_APP_KEY | REVERB_APP_SECRET) ;;
    VENTPAY_KMS_KEYS | VENTPAY_KMS_ACTIVE_KID) ;;
    *) echo "usage: set-secret.sh <STRIPE_SECRET|STRIPE_WEBHOOK_SECRET|STRIPE_LIVE_SECRET|STRIPE_LIVE_WEBHOOK_SECRET|STRIPE_[LIVE_]CONNECT_WEBHOOK_SECRET|STRIPE_[LIVE_]PUBLISHABLE_KEY|VENTSSO_CLIENT_ID|VENTSSO_CLIENT_SECRET|VENTSSO_MEMBERS_CLIENT_ID|VENTSSO_MEMBERS_CLIENT_SECRET|VENTSSO_MEMBERS_ORGANIZATION_ID|SZAMLAZZ_AGENT_KEY|SZAMLAZZ_TEST_AGENT_KEY|VENTMAIL_API_KEY|MEILISEARCH_KEY|MEILISEARCH_MASTER_KEY|ELAVON_[LIVE_]MERCHANT_ALIAS|ELAVON_[LIVE_]SECRET_KEY|ELAVON_[LIVE_]WEBHOOK_SIGNER_ID|ELAVON_[LIVE_]WEBHOOK_SECRET|VENTPAY_MERCHANT_SECRETS_KEY|VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS|REVERB_APP_ID|REVERB_APP_KEY|REVERB_APP_SECRET|VENTPAY_KMS_KEYS|VENTPAY_KMS_ACTIVE_KID | --generate <kid>>" >&2; exit 2 ;;
esac

# The ring already in .env, checked before anything is built upon it: the append-only comparison and --generate both
# trust it, so a damaged one (hand-edited, truncated) must stop them rather than be extended or "preserved".
existing_ring_is_sound() { # <ring>: empty, or kid:base64(32 bytes) pairs with unique kids and keys
    local ring="$1" pair pair_kid pair_key seen_kids="," seen_keys=","
    [ -z "$ring" ] && return 0
    [[ "$ring" =~ ^[a-z0-9]{1,16}:[A-Za-z0-9+/]{43}=(,[a-z0-9]{1,16}:[A-Za-z0-9+/]{43}=)*$ ]] || return 1
    IFS=',' read -ra pairs <<<"$ring"
    for pair in "${pairs[@]}"; do
        pair_kid="${pair%%:*}"
        pair_key="${pair#*:}"
        [[ "$seen_kids" != *",$pair_kid,"* && "$seen_keys" != *",$pair_key,"* ]] || return 1
        seen_kids="$seen_kids$pair_kid,"
        seen_keys="$seen_keys$pair_key,"
    done
}

if [ "$generate" = true ]; then
    # A root key is made here and never travels: 32 bytes of the kernel's CSPRNG, base64 (44 characters, one '=').
    # Neither stdin nor the terminal is read, and nothing is printed. It joins the ring already in .env.
    new_kid="$kid"
    ring_now="$(sed -n 's/^VENTPAY_KMS_KEYS=//p' .env | tail -1)"
    existing_ring_is_sound "$ring_now" || { echo "the VENTPAY_KMS_KEYS already in .env is not a well-formed ring; fix it by hand first. nothing changed" >&2; exit 1; }
    IFS=',' read -ra have <<<"$ring_now"
    for entry in ${have[@]+"${have[@]}"}; do
        [ -z "$entry" ] && continue
        [ "${entry%%:*}" != "$new_kid" ] || { echo "kid $new_kid is already in VENTPAY_KMS_KEYS; nothing changed" >&2; exit 1; }
    done
    fresh="$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
    [[ "$fresh" =~ ^[A-Za-z0-9+/]{43}=$ ]] || { echo "could not generate a key; nothing changed" >&2; exit 1; }
    value="${ring_now:+$ring_now,}$new_kid:$fresh"
    unset fresh have entry
elif [ -t 0 ]; then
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
case "$key" in
    # A base64 shared secret: + / = are its alphabet, nothing else is.
    ELAVON_WEBHOOK_SECRET | ELAVON_LIVE_WEBHOOK_SECRET)
        [[ "$value" =~ ^[A-Za-z0-9+/]+=*$ ]] || { echo "not a base64 shared secret; nothing changed" >&2; exit 1; } ;;
    # Meilisearch refuses a master key shorter than 16 bytes at start-up; refuse it here, where it can be fixed.
    MEILISEARCH_KEY | MEILISEARCH_MASTER_KEY)
        [[ "${#value}" -ge 32 ]] || { echo "a Meilisearch key is at least 32 characters; nothing changed" >&2; exit 1; }
        [[ "$value" =~ ^[A-Za-z0-9_.-]+$ ]] || { echo "the value has characters a $key cannot have; nothing changed" >&2; exit 1; } ;;
    # base64: + exactly 32 bytes (44 base64 characters, one '=').
    VENTPAY_MERCHANT_SECRETS_KEY)
        [[ "$value" =~ ^base64:[A-Za-z0-9+/]{43}=$ ]] || { echo "not base64: followed by 32 bytes; nothing changed" >&2; exit 1; } ;;
    # The members M2M client goes to ventSSO as client_secret_basic, RAW (its oauth2-server does not urldecode): only
    # characters that are the same raw and url-encoded, and no ':' (the id ends at the first one).
    VENTSSO_MEMBERS_CLIENT_ID | VENTSSO_MEMBERS_CLIENT_SECRET)
        [[ "$value" =~ ^[A-Za-z0-9._~-]+$ ]] || { echo "the value has characters a $key cannot have (allowed: A-Z a-z 0-9 . _ ~ -); nothing changed" >&2; exit 1; } ;;
    # ventSSO's numeric organization id: it is built into a URL path, so digits only.
    VENTSSO_MEMBERS_ORGANIZATION_ID)
        [[ "$value" =~ ^[1-9][0-9]{0,17}$ ]] || { echo "not a ventSSO organization id (digits only); nothing changed" >&2; exit 1; } ;;
    # The signing secret of the realtime channels: long, and no punctuation.
    REVERB_APP_SECRET)
        [[ "$value" =~ ^[A-Za-z0-9]{32,}$ ]] || { echo "not at least 32 letters and digits (openssl rand -hex 32); nothing changed" >&2; exit 1; } ;;
    VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS)
        [[ "$value" =~ ^base64:[A-Za-z0-9+/]{43}=(,base64:[A-Za-z0-9+/]{43}=)*$ ]] || { echo "not a comma list of base64: 32-byte keys; nothing changed" >&2; exit 1; } ;;
    # The KMS root ring: kid:base64 pairs, each key exactly 32 bytes (44 characters, one '=').
    VENTPAY_KMS_KEYS)
        [[ "$value" =~ ^[a-z0-9]{1,16}:[A-Za-z0-9+/]{43}=(,[a-z0-9]{1,16}:[A-Za-z0-9+/]{43}=)*$ ]] || { echo "not a comma list of kid:base64 pairs (kid a-z0-9, 1-16 characters; key 32 bytes); nothing changed" >&2; exit 1; } ;;
    VENTPAY_KMS_ACTIVE_KID)
        [[ "$value" =~ ^[a-z0-9]{1,16}$ ]] || { echo "not a kid (1-16 characters of a-z0-9); nothing changed" >&2; exit 1; } ;;
    *)
        [[ "$value" =~ ^[A-Za-z0-9_.:-]+$ ]] || { echo "the value has characters a $key cannot have; nothing changed" >&2; exit 1; } ;;
esac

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
    STRIPE_WEBHOOK_SECRET | STRIPE_LIVE_WEBHOOK_SECRET | STRIPE_CONNECT_WEBHOOK_SECRET | STRIPE_LIVE_CONNECT_WEBHOOK_SECRET)
        [[ "$value" =~ ^whsec_ ]] || { echo "not a Stripe webhook signing secret (whsec_…); nothing changed" >&2; exit 1; }
        ;;
    STRIPE_PUBLISHABLE_KEY)
        [[ "$value" =~ ^pk_test_ ]] || { echo "not a Stripe test publishable key (pk_test_…); nothing changed" >&2; exit 1; }
        ;;
    STRIPE_LIVE_PUBLISHABLE_KEY)
        [ "$live" = true ] || { echo "a live Stripe key while PAYMENTS_LIVE=false: refused (switching to live is a human decision first)" >&2; exit 1; }
        [[ "$value" =~ ^pk_live_ ]] || { echo "not a live Stripe publishable key (pk_live_…); nothing changed" >&2; exit 1; }
        ;;
    ELAVON_SECRET_KEY | ELAVON_LIVE_SECRET_KEY)
        # The secret key, never the public one: pk_… is for the browser only.
        [[ "$value" =~ ^sk_ ]] || { echo "not an Elavon secret key (sk_…); nothing changed" >&2; exit 1; }
        ;;
esac
if [ "$key" = VENTPAY_MERCHANT_SECRETS_KEY ]; then
    current="$(sed -n 's/^VENTPAY_MERCHANT_SECRETS_KEY=//p' .env | tail -1)"
    previous="$(sed -n 's/^VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS=//p' .env | tail -1)"
    app_key="$(sed -n 's/^APP_KEY=//p' .env | tail -1)"
    [ "$value" != "$app_key" ] || { echo "the APP_KEY cannot be the merchant secrets key; nothing changed" >&2; exit 1; }
    # Replacing the key every merchant secret is sealed under loses them all —
    # unless the old one is kept where it can still open them.
    if [ -n "$current" ] && [ "$current" != "$value" ] && ! [[ ",$previous," == *",$current,"* ]]; then
        echo "VENTPAY_MERCHANT_SECRETS_KEY is already set: put it in VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS first (rotation), or every merchant key is lost; nothing changed" >&2
        exit 1
    fi
    unset current previous app_key
fi
if [ "$key" = VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS ]; then
    # Append-only: dropping an entry would lose every key still sealed under it
    # (the guarded way to empty the list is --clear).
    existing="$(sed -n 's/^VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS=//p' .env | tail -1)"
    IFS=',' read -ra kept <<<"$existing"
    for entry in ${kept[@]+"${kept[@]}"}; do
        [ -z "$entry" ] && continue
        [[ ",$value," == *",$entry,"* ]] || { echo "the new list drops a key already there (append-only; use --clear after a full rotation); nothing changed" >&2; exit 1; }
    done
    unset existing kept entry
fi
if [ "$key" = VENTPAY_KMS_KEYS ]; then
    # The ring is the one thing every sealed connector secret depends on (ADR 0014). A kid appears once, a key
    # appears once (the same key under two kids is a rotation in name only: the "old" kid could be removed while
    # its key still opens everything), a key is not all zeros, and an existing entry is never dropped or changed.
    existing="$(sed -n 's/^VENTPAY_KMS_KEYS=//p' .env | tail -1)"
    existing_ring_is_sound "$existing" || { echo "the VENTPAY_KMS_KEYS already in .env is not a well-formed ring; fix it by hand first. nothing changed" >&2; exit 1; }
    seen_kids=","
    seen_keys=","
    IFS=',' read -ra pairs <<<"$value"
    for pair in "${pairs[@]}"; do
        pair_kid="${pair%%:*}"
        pair_key="${pair#*:}"
        [[ "$seen_kids" != *",$pair_kid,"* ]] || { echo "kid $pair_kid appears twice in the ring; nothing changed" >&2; exit 1; }
        [[ "$seen_keys" != *",$pair_key,"* ]] || { echo "one key sits under two kids (a rotation in name only); nothing changed" >&2; exit 1; }
        [ "$pair_key" != "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=" ] || { echo "an all-zero key is not a key; nothing changed" >&2; exit 1; }
        seen_kids="$seen_kids$pair_kid,"
        seen_keys="$seen_keys$pair_key,"
    done
    IFS=',' read -ra kept <<<"$existing"
    for entry in ${kept[@]+"${kept[@]}"}; do
        [ -z "$entry" ] && continue
        [[ ",$value," == *",$entry,"* ]] || { echo "the new ring drops or changes a key already there (append-only: every secret sealed under it would be lost); nothing changed" >&2; exit 1; }
    done
    unset existing seen_kids seen_keys pairs pair pair_kid pair_key kept entry
fi
if [ "$key" = VENTPAY_KMS_ACTIVE_KID ]; then
    # Nothing can be sealed under a kid the ring does not have.
    ring_now="$(sed -n 's/^VENTPAY_KMS_KEYS=//p' .env | tail -1)"
    [[ ",$ring_now" == *",$value:"* || "$ring_now" == "$value:"* ]] || { echo "kid $value is not in VENTPAY_KMS_KEYS (generate it first: set-secret.sh --generate $value); nothing changed" >&2; exit 1; }
fi
case "$key" in
    ELAVON_LIVE_*)
        # The production slots move real money: the switch first, a person's decision.
        [ "$live" = true ] || { echo "an Elavon production credential while PAYMENTS_LIVE=false: refused (switching to live is a human decision first)" >&2; exit 1; }
        ;;
esac

umask 077
# The master key has a file of its own (see above); everything else is .env.
target=.env
if [ "$key" = MEILISEARCH_MASTER_KEY ]; then
    target=meili.env
    [ -f meili.env ] || : >meili.env
fi
tmp="$(mktemp .env.XXXXXX)"
trap 'rm -f "$tmp" "$tmp.2"' EXIT
# The value travels in the environment of awk, never in its argv (ps).
upsert() { # upsert <key> <value-env-name> <in> <out>
    K="$1" V="${!2}" awk 'BEGIN { k = ENVIRON["K"]; v = ENVIRON["V"]; done = 0 }
        index($0, k "=") == 1 { print k "=" v; done = 1; next } { print }
        END { if (!done) print k "=" v }' "$3" >"$4"
}
upsert "$key" value "$target" "$tmp"
# The very first root key is the active one: with a ring of one there is no other choice, and a ring
# without an active kid seals nothing. Any later key waits for an explicit VENTPAY_KMS_ACTIVE_KID.
if [ "$generate" = true ] && [ -z "${ring_now:-}" ]; then
    # shellcheck disable=SC2034 # read through ${!2} in upsert
    first_kid="$new_kid"
    upsert VENTPAY_KMS_ACTIVE_KID first_kid "$tmp" "$tmp.2"
    mv "$tmp.2" "$tmp"
fi
# The Meilisearch container reads the master key under its own name.
if [ "$key" = MEILISEARCH_MASTER_KEY ]; then
    upsert MEILI_MASTER_KEY value "$tmp" "$tmp.2"
    mv "$tmp.2" "$tmp"
    echo "Changing the master key invalidates the restricted key: run ventpay:create-search-key --replace and set MEILISEARCH_KEY again." >&2
fi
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
mv "$tmp" "$target"
trap - EXIT
unset value
if [ "$generate" = true ]; then
    if [ -z "${ring_now:-}" ]; then
        echo "kid $new_kid generated here and set in VENTPAY_KMS_KEYS (value not shown); it is the active kid, being the only key." >&2
    else
        echo "kid $new_kid generated here and appended to VENTPAY_KMS_KEYS (value not shown); the active kid is unchanged." >&2
    fi
    echo "Copy the ring OFFLINE before any secret is sealed under it: a lost ring cannot be rebuilt. Redeploy for it to take effect." >&2
    exit 0
fi
echo "$key set in $target (value not shown). Redeploy for it to take effect." >&2
