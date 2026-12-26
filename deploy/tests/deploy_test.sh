#!/usr/bin/env bash
# Tests for deploy/deploy.sh, init-env.sh and set-secret.sh against a stub
# `docker` that records every call.
# shellcheck disable=SC2016,SC2034 # expectations are strings eval'd after each run
#   deploy/tests/deploy_test.sh
# A call fails when its recorded line matches the regex in $FAKE_FAIL.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
DEPLOY="$HERE/../deploy.sh"
PASS=0
FAIL=0

setup() {
    WORK="$(mktemp -d)"
    mkdir -p "$WORK/bin" "$WORK/app" "$WORK/backups"
    cat >"$WORK/bin/docker" <<'STUB'
#!/usr/bin/env bash
line="VENTPAY_TAG=${VENTPAY_TAG:-} VENTPAY_COLOR=${VENTPAY_COLOR:-} $*"
echo "$line" >>"$CALLS"
[ -n "${APP_URL:-}" ] && echo "APP_URL=$APP_URL leaked into compose" >>"$CALLS"
[ -n "${TRUSTED_PROXIES:-}" ] && echo "TRUSTED_PROXIES=$TRUSTED_PROXIES leaked into compose" >>"$CALLS"
if [ -n "${FAKE_FAIL:-}" ] && [[ "$line" =~ $FAKE_FAIL ]]; then exit 1; fi
if [ -n "${FAKE_RUNNING:-}" ] && [[ "$*" == ps* ]] && [[ "$*" == *"project=$FAKE_RUNNING"* ]]; then echo deadbeef; fi
case "$*" in *key:generate*) echo "base64:${FAKE_APP_KEY:-x}" ;; esac
case "$*" in *merchant-secrets-status*) printf 'previous abcdef0123456789 3\n%s\n' "${FAKE_SECRETS_STATUS:-}" ;; esac
exit 0
STUB
    chmod +x "$WORK/bin/docker"
    cp "$HERE/../compose.prod.yml" "$HERE/../compose.data.yml" "$WORK/app/"
    printf 'DB_DATABASE=ventpay\n' >"$WORK/app/.env"
    printf 'DB_OWNER_USERNAME=ventpay\n' >"$WORK/app/owner.env"
    export PATH="$WORK/bin:$PATH" CALLS="$WORK/calls" APP_DIR="$WORK/app" BACKUP_DIR="$WORK/backups"
    export WAIT_TIMEOUT=5 DRAIN_SECONDS=0
    unset FAKE_FAIL FAKE_RUNNING
    : >"$CALLS"
}
teardown() { rm -rf "$WORK"; unset FAKE_EXISTING; }

ok() { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
no() {
    FAIL=$((FAIL + 1))
    printf '  FAIL  %s\n' "$1"
    sed 's/^/          /' "$CALLS" 2>/dev/null || true
}
expect() { if eval "$2"; then ok "$1"; else no "$1"; fi; }
deployed() { cat "$APP_DIR/.deployed-tag" 2>/dev/null || echo "<none>"; }
color() { cat "$APP_DIR/.active-color" 2>/dev/null || echo "<none>"; }
called() { grep -Eq -- "$1" "$CALLS"; }
order() { # order <regex>... : the calls appear in this order
    local last=0 n
    for pattern in "$@"; do
        n="$(grep -En -- "$pattern" "$CALLS" | head -1 | cut -d: -f1)"
        [ -n "$n" ] && [ "$n" -gt "$last" ] || return 1
        last="$n"
    done
}
hex64() { # hex64 <key> <file>: the generated secret has the right shape (never compared as a literal)
    awk -F= -v k="$1" '$1 == k && $2 ~ /^[0-9a-f]+$/ && length($2) == 64 { found = 1 } END { exit !found }' "$2"
}

echo "deploy.sh"

setup
rc=0; "$DEPLOY" latest >/dev/null 2>&1 || rc=$?
expect "rejects :latest" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
rc=0; "$DEPLOY" 'v1.0.0;rm' >/dev/null 2>&1 || rc=$?
expect "rejects a malformed tag before touching docker" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
rc=0; "$DEPLOY" >/dev/null 2>&1 || rc=$?
expect "requires a tag" '[ "$rc" -ne 0 ]'
teardown

setup
rm "$APP_DIR/owner.env"
rc=0; "$DEPLOY" v1.0.0 >/dev/null 2>&1 || rc=$?
expect "refuses without owner.env (migrations need the schema owner)" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
teardown

setup
"$DEPLOY" v1.0.0 >/dev/null 2>&1
expect "first deploy records the tag and starts blue" '[ "$(deployed)" = v1.0.0 ] && [ "$(color)" = blue ]'
expect "pull -> data stack -> archive volume -> caches -> backup -> migrate (owner) -> verify -> colour up, in that order" \
    'order "pull ghcr.io/venture-co-group/ventpay:v1.0.0" "-p ventpay-data .*up -d --wait" "volume create ventpay-archive" "ops artisan config:cache" "ops artisan route:cache" "ops artisan view:cache" "ops artisan event:cache" "pg_dump" "ops artisan migrate --force --isolated --no-interaction --database=pgsql_owner" "ops artisan ventpay:verify-deployment" "^VENTPAY_TAG=v1.0.0 VENTPAY_COLOR=blue .*-p ventpay-blue .*up -d --remove-orphans --wait"'
expect "the pre-migration dump lands in the backup dir" 'ls "$BACKUP_DIR"/ventpay/ventpay-predeploy-v1.0.0-*.dump >/dev/null 2>&1'
APP_URL=https://shell.example TRUSTED_PROXIES=0.0.0.0/0 "$DEPLOY" v1.1.0 >/dev/null 2>&1
expect "the next release starts on the other colour" 'called "^VENTPAY_TAG=v1.1.0 VENTPAY_COLOR=green .*-p ventpay-green .*up -d --remove-orphans --wait" && [ "$(color)" = green ] && [ "$(deployed)" = v1.1.0 ]'
expect "... and the old colour is retired only after the new one is healthy" \
    'order "-p ventpay-green .*up -d --remove-orphans --wait" "-p ventpay-blue .*down"'
expect "never lets the caller's shell override .env values in compose interpolation" '! grep -q "leaked into compose" "$CALLS"'
expect "never removes volumes" '! called "down .*(-v|--volumes)" && ! called "volume (rm|prune)"'
expect "drains the old colour at the edge before stopping it" \
    'order "-p ventpay-blue .*exec -T web touch /tmp/ventpay-draining" "-p ventpay-blue .*down"'
expect "never touches a live switch" '! called "PAYMENTS_LIVE|INVOICING_LIVE|LEDGER_AUTHORITATIVE"'
teardown

# M7.2 review: the realtime profile follows BROADCAST_CONNECTION=reverb, nothing else.
setup
"$DEPLOY" v1.0.0 >/dev/null 2>&1
expect "realtime off (the default): no realtime profile on any colour call" '! called "--profile realtime"'
teardown

setup
printf 'BROADCAST_CONNECTION=reverb\n' >>"$APP_DIR/.env"
"$DEPLOY" v1.0.0 >/dev/null 2>&1
expect "BROADCAST_CONNECTION=reverb starts the colour with the realtime profile" 'called "-p ventpay-blue .*--profile realtime .*up -d --remove-orphans --wait"'
"$DEPLOY" v1.1.0 >/dev/null 2>&1
expect "the retired colour is brought down with every profile, so a turned-off Reverb is not left running" 'called "-p ventpay-blue .*--profile \* down --remove-orphans"'
teardown

setup
echo v1.0.0 >"$APP_DIR/.deployed-tag"
echo blue >"$APP_DIR/.active-color"
export FAKE_FAIL='pull .*:v9\.9\.9'
rc=0; "$DEPLOY" v9.9.9 >/dev/null 2>&1 || rc=$?
expect "a tag that cannot be pulled fails and changes nothing" '[ "$rc" -ne 0 ] && ! called "up -d" && ! called migrate && ! called down && [ "$(deployed)" = v1.0.0 ] && [ "$(color)" = blue ]'
teardown

setup
export FAKE_FAIL='ops artisan config:cache'
rc=0; "$DEPLOY" v1.0.0 >/dev/null 2>&1 || rc=$?
expect "a release that does not boot (e.g. live Stripe key in test mode) stops before the dump and the migration" '[ "$rc" -ne 0 ] && ! called pg_dump && ! called migrate'
teardown

setup
echo v1.0.0 >"$APP_DIR/.deployed-tag"
echo blue >"$APP_DIR/.active-color"
export FAKE_FAIL='migrate'
rc=0; "$DEPLOY" v1.1.0 >/dev/null 2>&1 || rc=$?
expect "a failed migration stops before any colour changes" '[ "$rc" -ne 0 ] && ! called "-p ventpay-(blue|green) .*up" && ! called down && [ "$(deployed)" = v1.0.0 ]'
teardown

setup
echo v1.0.0 >"$APP_DIR/.deployed-tag"
echo blue >"$APP_DIR/.active-color"
export FAKE_FAIL='ventpay:verify-deployment'
rc=0; "$DEPLOY" v1.1.0 >/dev/null 2>&1 || rc=$?
expect "a failed deployment verification stops before any colour changes" '[ "$rc" -ne 0 ] && ! called "-p ventpay-(blue|green) .*up" && [ "$(color)" = blue ]'
teardown

setup
echo v1.0.0 >"$APP_DIR/.deployed-tag"
echo blue >"$APP_DIR/.active-color"
export FAKE_FAIL='-p ventpay-green .*up -d --remove-orphans'
rc=0; "$DEPLOY" v1.1.0 >/dev/null 2>&1 || rc=$?
expect "an unhealthy release fails, is discarded, and never touches the serving colour" \
    '[ "$rc" -ne 0 ] && called "-p ventpay-green .*down" && ! called "-p ventpay-blue .*(down|stop|up)" && [ "$(deployed)" = v1.0.0 ] && [ "$(color)" = blue ]'
teardown

setup
printf 'APP_ENV=production\n' >"$APP_DIR/.env"
rc=0; "$DEPLOY" v1.0.0 >/dev/null 2>&1 || rc=$?
expect "refuses to migrate without knowing which database to dump" '[ "$rc" -ne 0 ] && ! called migrate'
teardown

setup
export FAKE_FAIL='pg_dump'
rc=0; "$DEPLOY" v1.0.0 >/dev/null 2>&1 || rc=$?
expect "a failed dump stops before the migration and leaves no partial dump" '[ "$rc" -ne 0 ] && ! called migrate && ! ls "$BACKUP_DIR"/ventpay/*.dump >/dev/null 2>&1'
teardown

setup
export FAKE_RUNNING=ventpay-green
rc=0; "$DEPLOY" v1.0.0 >/dev/null 2>&1 || rc=$?
expect "refuses to guess when .active-color is lost but a colour is running" '[ "$rc" -ne 0 ] && ! called migrate'
teardown

setup
mkdir "$APP_DIR/.deploy.lock"
rc=0; "$DEPLOY" v1.0.0 >/dev/null 2>&1 || rc=$?
expect "refuses to run while another deploy holds the lock" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
teardown

echo "init-env.sh"
INIT="$HERE/../init-env.sh"

setup
rm -f "$APP_DIR/.env" "$APP_DIR/owner.env"
FAKE_APP_KEY="$(openssl rand -base64 32)"
OWNER_PW="$(openssl rand -hex 16)"
APP_PW="$(openssl rand -hex 16)"
export FAKE_APP_KEY
printf 'DB_CONNECTION=pgsql\nDB_HOST=trust-postgres\nDB_PORT=5432\nDB_DATABASE=ventpay\nDB_USERNAME=ventpay\nDB_PASSWORD=%s\n' "$OWNER_PW" >"$APP_DIR/db.env"
rc=0; "$INIT" v1.0.0 >/dev/null 2>&1 || rc=$?
expect "refuses without the runtime role's credentials" '[ "$rc" -ne 0 ] && [ ! -f "$APP_DIR/.env" ]'
printf 'DB_USERNAME=ventpay_app\nDB_PASSWORD=%s\n' "$APP_PW" >"$APP_DIR/db-ventpay_app.env"
out="$("$INIT" v1.0.0 2>&1)"
expect "writes .env and owner.env with mode 600" '[ "$(stat -c %a "$APP_DIR/.env" 2>/dev/null || stat -f %Lp "$APP_DIR/.env")" = 600 ] && [ "$(stat -c %a "$APP_DIR/owner.env" 2>/dev/null || stat -f %Lp "$APP_DIR/owner.env")" = 600 ]'
expect "never prints a secret" '! grep -qF "$FAKE_APP_KEY" <<<"$out" && ! grep -qF "$OWNER_PW" <<<"$out" && ! grep -qF "$APP_PW" <<<"$out"'
expect "the serving .env holds the RUNTIME role, never the owner" 'grep -qx "DB_USERNAME=ventpay_app" "$APP_DIR/.env" && grep -qx "DB_PASSWORD=$APP_PW" "$APP_DIR/.env" && ! grep -qF "$OWNER_PW" "$APP_DIR/.env"'
expect "owner.env holds the owner for migrations" 'grep -qx "DB_OWNER_USERNAME=ventpay" "$APP_DIR/owner.env" && grep -qx "DB_OWNER_PASSWORD=$OWNER_PW" "$APP_DIR/owner.env"'
expect "test mode: every live switch false, Null drivers" 'for s in PAYMENTS_LIVE INVOICING_LIVE FX_LIVE LEDGER_AUTHORITATIVE FACILITATOR_LIVE CONNECT_LIVE INVOICING_MERCHANT_LIVE VENTVAULT_ENABLED VENTMAIL_ENABLED WIZARD_ENABLED; do grep -qx "$s=false" "$APP_DIR/.env" || exit 1; done; grep -qx "PAYMENTS_DRIVER=null" "$APP_DIR/.env" && grep -qx "INVOICING_DRIVER=null" "$APP_DIR/.env"'
expect "the production example exists and names the onboarding origin" '[ -f "$HERE/../production.env.example" ] && grep -qx "VENTPAY_HOSTED_ONBOARDING_URL=" "$HERE/../production.env.example"'
expect "sets every key the production example lists" \
    'missing=0; n=0; for k in $(sed -n "s/^\([A-Z][A-Z0-9_]*\)=$/\1/p" "$HERE/../production.env.example"); do n=$((n+1)); grep -q "^$k=" "$APP_DIR/.env" || { echo "missing $k"; missing=1; }; done; [ "$n" -gt 10 ] && [ "$missing" = 0 ]'
expect "production values" 'grep -qx "APP_ENV=production" "$APP_DIR/.env" && grep -qx "APP_DEBUG=false" "$APP_DIR/.env" && grep -qx "VENTPAY_DEV_TOKENS=false" "$APP_DIR/.env" && grep -qx "VENTSSO_ISSUER=https://sso.ventureco.app" "$APP_DIR/.env" && grep -qx "APP_URL=https://pay.ventureco.app" "$APP_DIR/.env"'
expect "the hosted onboarding on its own origin (owner decision 2026-12-12)" 'grep -qx "VENTPAY_HOSTED_ONBOARDING_URL=https://onboard.ventureco.app" "$APP_DIR/.env"'
expect "provider keys start empty (set-secret.sh)" 'grep -qx "STRIPE_SECRET=" "$APP_DIR/.env" && grep -qx "VENTSSO_CLIENT_SECRET=" "$APP_DIR/.env"'
expect "generates the webhook, usage and Redis secrets" 'hex64 VENTPAY_WEBHOOK_SIGNING_SECRET "$APP_DIR/.env" && hex64 VENTPAY_USAGE_REFERENCE_SECRET "$APP_DIR/.env" && hex64 REDIS_PASSWORD "$APP_DIR/.env"'
expect "generates the merchant secrets key: base64: + 32 bytes, not the APP_KEY (V7a)" 'grep -Eqx "VENTPAY_MERCHANT_SECRETS_KEY=base64:[A-Za-z0-9+/]{43}=" "$APP_DIR/.env" && [ "$(sed -n "s/^VENTPAY_MERCHANT_SECRETS_KEY=//p" "$APP_DIR/.env")" != "$(sed -n "s/^APP_KEY=//p" "$APP_DIR/.env")" ]'
expect "the merchant invoicing switch starts false, its driver null (V7a)" 'grep -qx "INVOICING_MERCHANT_LIVE=false" "$APP_DIR/.env" && grep -qx "INVOICING_MERCHANT_DRIVER=null" "$APP_DIR/.env"'
expect "realtime is off by default, its triplet empty for set-secret.sh (M7.2)" 'grep -qx "BROADCAST_CONNECTION=null" "$APP_DIR/.env" && grep -qx "REVERB_APP_SECRET=" "$APP_DIR/.env" && grep -qx "REVERB_HOST=reverb" "$APP_DIR/.env" && ! grep -q "^COMPOSE_PROFILES" "$APP_DIR/.env" && grep -qx "REVERB_APP_MAX_CONNECTIONS=200" "$APP_DIR/.env" && grep -qx "REVERB_APP_RATE_LIMITING_ENABLED=true" "$APP_DIR/.env"'
expect "trusts only the edge proxy address" 'grep -qx "TRUSTED_PROXIES=172.30.0.2/32" "$APP_DIR/.env"'
before="$(cat "$APP_DIR/.env")"
"$INIT" v1.0.0 >/dev/null 2>&1
expect "is idempotent: an existing .env is never overwritten" '[ "$(cat "$APP_DIR/.env")" = "$before" ]'
teardown

echo "set-secret.sh"
SET="$HERE/../set-secret.sh"

setup
printf 'PAYMENTS_LIVE=false\nPAYMENTS_DRIVER=null\nSTRIPE_SECRET=\nOTHER=keep\n' >"$APP_DIR/.env"
TEST_KEY="sk_test_$(openssl rand -hex 12)"
LIVE_KEY="sk_""live_$(openssl rand -hex 12)"
out="$(printf '%s\n' "$TEST_KEY" | "$SET" STRIPE_SECRET 2>&1)"
expect "stores a test key and switches the driver to stripe" 'grep -qx "STRIPE_SECRET=$TEST_KEY" "$APP_DIR/.env" && grep -qx "PAYMENTS_DRIVER=stripe" "$APP_DIR/.env" && grep -qx "OTHER=keep" "$APP_DIR/.env"'
expect "never echoes the value" '! grep -qF "$TEST_KEY" <<<"$out"'
expect "keeps .env private" '[ "$(stat -c %a "$APP_DIR/.env" 2>/dev/null || stat -f %Lp "$APP_DIR/.env")" = 600 ]'
rc=0; printf '%s\n' "$LIVE_KEY" | "$SET" STRIPE_SECRET >/dev/null 2>&1 || rc=$?
expect "refuses a live Stripe key in the test slot, changing nothing" '[ "$rc" -ne 0 ] && grep -qx "STRIPE_SECRET=$TEST_KEY" "$APP_DIR/.env"'
rc=0; printf '%s\n' "$LIVE_KEY" | "$SET" STRIPE_LIVE_SECRET >/dev/null 2>&1 || rc=$?
expect "refuses the live slot while PAYMENTS_LIVE=false" '[ "$rc" -ne 0 ] && ! grep -q "^STRIPE_LIVE_SECRET=" "$APP_DIR/.env"'
rc=0; printf '%s\n' "$TEST_KEY" | "$SET" STRIPE_LIVE_SECRET >/dev/null 2>&1 || rc=$?
expect "refuses a test key in the live slot" '[ "$rc" -ne 0 ]'
AGENT_VALUE="probe$(openssl rand -hex 8)"
printf ' %s \r\n' "$AGENT_VALUE" | "$SET" SZAMLAZZ_AGENT_KEY >/dev/null 2>&1
expect "trims the space and carriage return a paste brings along" 'grep -qx "SZAMLAZZ_AGENT_KEY=$AGENT_VALUE" "$APP_DIR/.env"'
rc=0; printf 'two words\n' | "$SET" SZAMLAZZ_AGENT_KEY >/dev/null 2>&1 || rc=$?
expect "still refuses whitespace inside a value" '[ "$rc" -ne 0 ]'
printf '%s\n' "$AGENT_VALUE" | "$SET" SZAMLAZZ_TEST_AGENT_KEY >/dev/null 2>&1
expect "stores the Számlázz.hu test account key" 'grep -qx "SZAMLAZZ_TEST_AGENT_KEY=$AGENT_VALUE" "$APP_DIR/.env"'
rc=0; printf 'pk_test_abc\n' | "$SET" STRIPE_SECRET >/dev/null 2>&1 || rc=$?
expect "refuses a publishable key as the secret" '[ "$rc" -ne 0 ]'
rc=0; printf 'tooshort\n' | "$SET" REVERB_APP_SECRET >/dev/null 2>&1 || rc=$?
expect "refuses a Reverb app secret under 32 characters (M7.2 review)" '[ "$rc" -ne 0 ] && ! grep -q "^REVERB_APP_SECRET=tooshort" "$APP_DIR/.env"'
REVERB_VALUE="$(openssl rand -hex 32)"
printf '%s\n' "$REVERB_VALUE" | "$SET" REVERB_APP_SECRET >/dev/null 2>&1
expect "stores the optional realtime server's app secret (M7.2)" 'grep -qx "REVERB_APP_SECRET=$REVERB_VALUE" "$APP_DIR/.env"'
rc=0; printf 'on\n' | "$SET" BROADCAST_CONNECTION >/dev/null 2>&1 || rc=$?
expect "cannot set the broadcast connection or the compose profile: that is the owner's edit" '[ "$rc" -ne 0 ] && ! grep -q "^BROADCAST_CONNECTION=on" "$APP_DIR/.env"'
rc=0; printf 'whsec_abc\n' | "$SET" PAYMENTS_LIVE >/dev/null 2>&1 || rc=$?
expect "cannot set a live switch" '[ "$rc" -ne 0 ] && grep -qx "PAYMENTS_LIVE=false" "$APP_DIR/.env"'
rc=0; printf 'a b;c\n' | "$SET" VENTSSO_CLIENT_SECRET >/dev/null 2>&1 || rc=$?
expect "refuses a value with characters a secret cannot have" '[ "$rc" -ne 0 ]'
MEMBERS_ORG="$((RANDOM + 1))"
printf '%s\n' "$MEMBERS_ORG" | "$SET" VENTSSO_MEMBERS_ORGANIZATION_ID >/dev/null 2>&1
expect "stores the operator team's ventSSO organization id" 'grep -qx "VENTSSO_MEMBERS_ORGANIZATION_ID=$MEMBERS_ORG" "$APP_DIR/.env"'
rc=0; printf '7/../1\n' | "$SET" VENTSSO_MEMBERS_ORGANIZATION_ID >/dev/null 2>&1 || rc=$?
expect "refuses an organization id that is not digits (it goes into a URL path)" '[ "$rc" -ne 0 ] && grep -qx "VENTSSO_MEMBERS_ORGANIZATION_ID=$MEMBERS_ORG" "$APP_DIR/.env"'
rc=0; printf 'a:b\n' | "$SET" VENTSSO_MEMBERS_CLIENT_ID >/dev/null 2>&1 || rc=$?
expect "refuses a members client id with a colon (client_secret_basic is sent raw; ventSSO does not urldecode)" '[ "$rc" -ne 0 ] && ! grep -q "^VENTSSO_MEMBERS_CLIENT_ID=a:b" "$APP_DIR/.env"'
rc=0; printf 'a+b%%c\n' | "$SET" VENTSSO_MEMBERS_CLIENT_SECRET >/dev/null 2>&1 || rc=$?
expect "refuses a members client secret with characters that need url-encoding" '[ "$rc" -ne 0 ]'
printf 'cli.ent_1-~\n' | "$SET" VENTSSO_MEMBERS_CLIENT_ID >/dev/null 2>&1
expect "accepts the unreserved characters in a members client id" 'grep -qx "VENTSSO_MEMBERS_CLIENT_ID=cli.ent_1-~" "$APP_DIR/.env"'
MEMBERS_SECRET="probe$(openssl rand -hex 8)"
out="$(printf '%s\n' "$MEMBERS_SECRET" | "$SET" VENTSSO_MEMBERS_CLIENT_SECRET 2>&1)" || true
expect "stores the operator team's M2M client secret, never echoing it" 'grep -qx "VENTSSO_MEMBERS_CLIENT_SECRET=$MEMBERS_SECRET" "$APP_DIR/.env" && ! grep -qF "$MEMBERS_SECRET" <<<"$out"'
WHSEC="whsec_$(openssl rand -hex 8)"
printf '%s\n' "$WHSEC" | "$SET" STRIPE_WEBHOOK_SECRET >/dev/null 2>&1
expect "adds a key that was not there yet" 'grep -qx "STRIPE_WEBHOOK_SECRET=$WHSEC" "$APP_DIR/.env"'
MAIL_KEY="vm_$(openssl rand -hex 12)"
out="$(printf '%s\n' "$MAIL_KEY" | "$SET" VENTMAIL_API_KEY 2>&1)" || true
expect "stores the ventMail API key, never echoing it" 'grep -qx "VENTMAIL_API_KEY=$MAIL_KEY" "$APP_DIR/.env" && ! grep -qF "$MAIL_KEY" <<<"$out"'
expect "a ventMail key leaves the live switches alone" 'grep -qx "PAYMENTS_LIVE=false" "$APP_DIR/.env" && ! grep -q "^VENTMAIL_ENABLED=" "$APP_DIR/.env"'
EL_KEY="sk_$(openssl rand -hex 12)"
printf '%s\n' "$EL_KEY" | "$SET" ELAVON_SECRET_KEY >/dev/null 2>&1
expect "stores the Elavon sandbox secret key, leaving the driver alone" 'grep -qx "ELAVON_SECRET_KEY=$EL_KEY" "$APP_DIR/.env" && grep -qx "PAYMENTS_DRIVER=stripe" "$APP_DIR/.env"'
rc=0; printf 'pk_abc\n' | "$SET" ELAVON_SECRET_KEY >/dev/null 2>&1 || rc=$?
expect "refuses an Elavon public key as the secret" '[ "$rc" -ne 0 ]'
EL_SHARED="$(openssl rand -base64 48 | tr -d '\n')"
printf '%s\n' "$EL_SHARED" | "$SET" ELAVON_WEBHOOK_SECRET >/dev/null 2>&1
expect "stores a base64 Elavon push secret" 'grep -qxF "ELAVON_WEBHOOK_SECRET=$EL_SHARED" "$APP_DIR/.env"'
rc=0; printf '%s\n' "$EL_KEY" | "$SET" ELAVON_LIVE_SECRET_KEY >/dev/null 2>&1 || rc=$?
expect "refuses the Elavon production slot while PAYMENTS_LIVE=false" '[ "$rc" -ne 0 ] && ! grep -q "^ELAVON_LIVE_SECRET_KEY=" "$APP_DIR/.env"'
MS_KEY="base64:$(openssl rand -base64 32)"
out="$(printf '%s\n' "$MS_KEY" | "$SET" VENTPAY_MERCHANT_SECRETS_KEY 2>&1)" || true
expect "stores the merchant secrets key from the pipe, never echoing it (V7a)" 'grep -qxF "VENTPAY_MERCHANT_SECRETS_KEY=$MS_KEY" "$APP_DIR/.env" && ! grep -qF "$MS_KEY" <<<"$out"'
MS_NEW="base64:$(openssl rand -base64 32)"
rc=0; printf '%s\n' "$MS_NEW" | "$SET" VENTPAY_MERCHANT_SECRETS_KEY >/dev/null 2>&1 || rc=$?
expect "refuses to replace the merchant secrets key while the old one is not kept (every key would be lost)" '[ "$rc" -ne 0 ] && grep -qxF "VENTPAY_MERCHANT_SECRETS_KEY=$MS_KEY" "$APP_DIR/.env"'
printf '%s\n' "$MS_KEY" | "$SET" VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS >/dev/null 2>&1
printf '%s\n' "$MS_NEW" | "$SET" VENTPAY_MERCHANT_SECRETS_KEY >/dev/null 2>&1
expect "rotation: with the old key among the previous ones, the new key is taken" 'grep -qxF "VENTPAY_MERCHANT_SECRETS_KEY=$MS_NEW" "$APP_DIR/.env" && grep -qxF "VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS=$MS_KEY" "$APP_DIR/.env"'
rc=0; printf 'base64:rovid\n' | "$SET" VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS >/dev/null 2>&1 || rc=$?
expect "refuses a merchant secrets key that is not 32 bytes" '[ "$rc" -ne 0 ]'
MS_OTHER="base64:$(openssl rand -base64 32)"
rc=0; printf '%s\n' "$MS_OTHER" | "$SET" VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS >/dev/null 2>&1 || rc=$?
expect "the previous-key list is append-only: a value dropping an entry is refused" '[ "$rc" -ne 0 ] && grep -qxF "VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS=$MS_KEY" "$APP_DIR/.env"'
printf '%s\n' "$MS_KEY,$MS_OTHER" | "$SET" VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS >/dev/null 2>&1
expect "... and appending keeps every entry" 'grep -qxF "VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS=$MS_KEY,$MS_OTHER" "$APP_DIR/.env"'
rc=0; "$SET" --clear VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS </dev/null >/dev/null 2>&1 || rc=$?
expect "--clear refuses without a deployed release to ask" '[ "$rc" -ne 0 ] && grep -qxF "VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS=$MS_KEY,$MS_OTHER" "$APP_DIR/.env"'
echo v1.30.0 >"$APP_DIR/.deployed-tag"
export FAKE_SECRETS_STATUS="current_rows=2 previous_rows=3 unknown_rows=0"
rc=0; "$SET" --clear VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS </dev/null >/dev/null 2>&1 || rc=$?
expect "--clear refuses while rows are still sealed under a previous key" '[ "$rc" -ne 0 ] && grep -qxF "VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS=$MS_KEY,$MS_OTHER" "$APP_DIR/.env"'
export FAKE_SECRETS_STATUS="garbage"
rc=0; "$SET" --clear VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS </dev/null >/dev/null 2>&1 || rc=$?
expect "--clear refuses an unreadable status (fail closed)" '[ "$rc" -ne 0 ] && grep -qxF "VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS=$MS_KEY,$MS_OTHER" "$APP_DIR/.env"'
export FAKE_SECRETS_STATUS="current_rows=5 previous_rows=0 unknown_rows=0"
out="$("$SET" --clear VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS </dev/null 2>&1)" || true
expect "--clear empties the list when the deployed release reports previous_rows=0, asking its ops container" 'grep -qx "VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS=" "$APP_DIR/.env" && grep -qxF "VENTPAY_MERCHANT_SECRETS_KEY=$MS_NEW" "$APP_DIR/.env" && called "VENTPAY_TAG=v1.30.0 VENTPAY_COLOR=ops compose -p ventpay-ops .*--profile ops run --rm --no-deps -T ops artisan ventpay:merchant-secrets-status" && ! grep -qF "$MS_KEY" <<<"$out"'
rc=0; "$SET" --clear VENTPAY_MERCHANT_SECRETS_KEY </dev/null >/dev/null 2>&1 || rc=$?
expect "--clear is refused for any other key" '[ "$rc" -ne 0 ] && grep -qxF "VENTPAY_MERCHANT_SECRETS_KEY=$MS_NEW" "$APP_DIR/.env"'
unset FAKE_SECRETS_STATUS
teardown

setup
printf 'PAYMENTS_LIVE=true\nPAYMENTS_DRIVER=stripe\nSTRIPE_SECRET=\n' >"$APP_DIR/.env"
LIVE_KEY="sk_""live_$(openssl rand -hex 12)"
printf '%s\n' "$LIVE_KEY" | "$SET" STRIPE_LIVE_SECRET >/dev/null 2>&1
expect "with PAYMENTS_LIVE=true the live key goes in the live slot, the test slot untouched" 'grep -qx "STRIPE_LIVE_SECRET=$LIVE_KEY" "$APP_DIR/.env" && grep -qx "STRIPE_SECRET=" "$APP_DIR/.env"'
teardown

echo "stripe-webhook-endpoint.sh"
HOOK="$HERE/../stripe-webhook-endpoint.sh"

curl_stub() {
    cat >"$WORK/bin/curl" <<'STUB'
#!/usr/bin/env bash
# Records argv (never the config on stdin) and the config separately.
echo "curl $*" >>"$CALLS"
cat >>"$CALLS.stdin"
case "$*" in
    *"-X POST"*) printf '{"id":"we_1","secret":"%s"}\n' "$FAKE_WHSEC" ;;
    *) if [ -n "${FAKE_EXISTING:-}" ]; then printf '{"data":[{"id":"we_1","url":"https://pay.ventureco.app/webhooks/stripe"}]}\n'; else printf '{"data":[]}\n'; fi ;;
esac
STUB
    chmod +x "$WORK/bin/curl"
}

setup
curl_stub
cp "$HERE/../set-secret.sh" "$APP_DIR/"
TEST_KEY="sk_test_$(openssl rand -hex 12)"
FAKE_WHSEC="whsec_$(openssl rand -hex 12)"
export FAKE_WHSEC
printf 'PAYMENTS_LIVE=false\nSTRIPE_SECRET=%s\nSTRIPE_WEBHOOK_SECRET=\n' "$TEST_KEY" >"$APP_DIR/.env"
out="$("$HOOK" 2>&1)"
expect "creates the endpoint and stores its signing secret in .env" 'grep -qx "STRIPE_WEBHOOK_SECRET=$FAKE_WHSEC" "$APP_DIR/.env"'
expect "the API key never reaches curl's argv" '! grep -qF "$TEST_KEY" "$CALLS" && grep -qF "$TEST_KEY" "$CALLS.stdin"'
expect "neither the key nor the secret is printed" '! grep -qF "$TEST_KEY" <<<"$out" && ! grep -qF "$FAKE_WHSEC" <<<"$out"'
expect "subscribes the routed events, the URL and nothing else" 'called "enabled_events\[\]=payment_intent.succeeded" && called "enabled_events\[\]=charge.dispute.closed" && called "url=https://pay.ventureco.app/webhooks/stripe"'
: >"$CALLS"
FAKE_EXISTING=1 "$HOOK" >/dev/null 2>&1
expect "idempotent: an existing endpoint is not created again, its events are brought up to date" 'called "webhook_endpoints/we_1" && called "enabled_events\[\]=checkout.session.completed" && ! called "description=" && grep -qx "STRIPE_WEBHOOK_SECRET=$FAKE_WHSEC" "$APP_DIR/.env"'
teardown

setup
curl_stub
cp "$HERE/../set-secret.sh" "$APP_DIR/"
printf 'PAYMENTS_LIVE=false\n%s=sk_%s\n' STRIPE_SECRET "live_$(openssl rand -hex 12)" >"$APP_DIR/.env"
rc=0; "$HOOK" >/dev/null 2>&1 || rc=$?
expect "refuses a live key in test mode, before calling Stripe" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
printf 'PAYMENTS_LIVE=false\nSTRIPE_SECRET=\n' >"$APP_DIR/.env"
rc=0; "$HOOK" >/dev/null 2>&1 || rc=$?
expect "refuses without a key" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
printf 'PAYMENTS_LIVE=false\n%s=%s\n' STRIPE_SECRET "sk_test_$(openssl rand -hex 6)" >"$APP_DIR/.env"
rc=0; FAKE_EXISTING=1 "$HOOK" >/dev/null 2>&1 || rc=$?
expect "an existing endpoint without a stored secret is a manual step, not a second endpoint" '[ "$rc" -ne 0 ] && ! called "-X POST"'
rc=0; "$HOOK" --bogus >/dev/null 2>&1 || rc=$?
expect "refuses an unknown option" '[ "$rc" -ne 0 ]'
teardown

# Connect (ADR 0012 11.): its own endpoint, URL and signing-secret slot.
setup
curl_stub
cp "$HERE/../set-secret.sh" "$APP_DIR/"
TEST_KEY="sk_test_$(openssl rand -hex 12)"
FAKE_WHSEC="whsec_$(openssl rand -hex 12)"
PLATFORM_WHSEC="whsec_$(openssl rand -hex 12)"
export FAKE_WHSEC
printf 'PAYMENTS_LIVE=false\nSTRIPE_SECRET=%s\nSTRIPE_WEBHOOK_SECRET=%s\nSTRIPE_CONNECT_WEBHOOK_SECRET=\n' "$TEST_KEY" "$PLATFORM_WHSEC" >"$APP_DIR/.env"
out="$("$HOOK" --connect 2>&1)" || true
expect "--connect creates a connected-accounts endpoint and stores STRIPE_CONNECT_WEBHOOK_SECRET" 'grep -qx "STRIPE_CONNECT_WEBHOOK_SECRET=$FAKE_WHSEC" "$APP_DIR/.env" && called "connect=true" && called "url=https://pay.ventureco.app/webhooks/stripe-connect"'
expect "--connect leaves the platform endpoint's secret alone" 'grep -qx "STRIPE_WEBHOOK_SECRET=$PLATFORM_WHSEC" "$APP_DIR/.env"'
expect "--connect subscribes the account events" 'called "enabled_events\[\]=account.updated" && called "enabled_events\[\]=account.application.deauthorized"'
expect "--connect subscribes the V4b money events it processes" 'called "enabled_events\[\]=payment_intent.succeeded" && called "enabled_events\[\]=refund.updated"'
expect "--connect subscribes the V4c dispute events it processes" 'called "enabled_events\[\]=charge.dispute.created" && called "enabled_events\[\]=charge.dispute.funds_reinstated"'
expect "--connect subscribes nothing not yet processed (data minimisation)" '! called "enabled_events\[\]=application_fee.created" && ! called "enabled_events\[\]=application_fee.refunded"'
expect "--connect prints neither key nor secret" '! grep -qF "$TEST_KEY" <<<"$out" && ! grep -qF "$FAKE_WHSEC" <<<"$out"'
rc=0; "$HOOK" --connect https://pay.ventureco.app/webhooks/stripe >/dev/null 2>&1 || rc=$?
expect "--connect refuses the platform endpoint's URL" '[ "$rc" -ne 0 ]'
teardown

setup
printf 'PAYMENTS_LIVE=false\n' >"$APP_DIR/.env"
CONNECT_WHSEC="whsec_$(openssl rand -hex 8)"
printf '%s\n' "$CONNECT_WHSEC" | "$SET" STRIPE_CONNECT_WEBHOOK_SECRET >/dev/null 2>&1
expect "stores the Connect endpoint's signing secret" 'grep -qx "STRIPE_CONNECT_WEBHOOK_SECRET=$CONNECT_WHSEC" "$APP_DIR/.env"'
rc=0; printf 'not-a-secret\n' | "$SET" STRIPE_CONNECT_WEBHOOK_SECRET >/dev/null 2>&1 || rc=$?
expect "refuses a Connect secret that is not whsec_" '[ "$rc" -ne 0 ]'
PK="pk_test_$(openssl rand -hex 8)"
printf '%s\n' "$PK" | "$SET" STRIPE_PUBLISHABLE_KEY >/dev/null 2>&1
expect "stores the test publishable key" 'grep -qx "STRIPE_PUBLISHABLE_KEY=$PK" "$APP_DIR/.env"'
rc=0; printf 'pk_%s\n' "live_$(openssl rand -hex 8)" | "$SET" STRIPE_PUBLISHABLE_KEY >/dev/null 2>&1 || rc=$?
expect "refuses a live publishable key in the test slot" '[ "$rc" -ne 0 ] && grep -qx "STRIPE_PUBLISHABLE_KEY=$PK" "$APP_DIR/.env"'
rc=0; printf 'pk_%s\n' "live_$(openssl rand -hex 8)" | "$SET" STRIPE_LIVE_PUBLISHABLE_KEY >/dev/null 2>&1 || rc=$?
expect "refuses the live publishable slot while PAYMENTS_LIVE=false" '[ "$rc" -ne 0 ] && ! grep -q "^STRIPE_LIVE_PUBLISHABLE_KEY=" "$APP_DIR/.env"'
teardown

# The LIVE world (owner decision 2026-10-26): its own key slot, its own signing secret.
setup
curl_stub
cp "$HERE/../set-secret.sh" "$APP_DIR/"
TEST_KEY="sk_test_$(openssl rand -hex 12)"
LIVE_KEY="sk_""live_$(openssl rand -hex 12)"
FAKE_WHSEC="whsec_$(openssl rand -hex 12)"
TEST_WHSEC="whsec_$(openssl rand -hex 12)"
export FAKE_WHSEC
printf 'PAYMENTS_LIVE=true\nSTRIPE_SECRET=%s\nSTRIPE_WEBHOOK_SECRET=%s\nSTRIPE_LIVE_SECRET=%s\nSTRIPE_LIVE_WEBHOOK_SECRET=\n' "$TEST_KEY" "$TEST_WHSEC" "$LIVE_KEY" >"$APP_DIR/.env"
out="$("$HOOK" --live 2>&1)" || true
expect "--live creates the endpoint with the LIVE key and stores STRIPE_LIVE_WEBHOOK_SECRET" 'grep -qx "STRIPE_LIVE_WEBHOOK_SECRET=$FAKE_WHSEC" "$APP_DIR/.env" && grep -qF "$LIVE_KEY" "$CALLS.stdin" && ! grep -qF "$TEST_KEY" "$CALLS.stdin"'
expect "--live leaves the test world's signing secret alone" 'grep -qx "STRIPE_WEBHOOK_SECRET=$TEST_WHSEC" "$APP_DIR/.env"'
expect "--live: the key reaches neither argv nor the terminal" '! grep -qF "$LIVE_KEY" "$CALLS" && ! grep -qF "$LIVE_KEY" <<<"$out" && ! grep -qF "$FAKE_WHSEC" <<<"$out"'
: >"$CALLS"; : >"$CALLS.stdin"
FAKE_EXISTING=1 "$HOOK" --live >/dev/null 2>&1
expect "--live is idempotent: an existing live endpoint gets its events, no second endpoint" 'called "webhook_endpoints/we_1" && ! called "description=" && grep -qx "STRIPE_LIVE_WEBHOOK_SECRET=$FAKE_WHSEC" "$APP_DIR/.env"'
: >"$CALLS"; : >"$CALLS.stdin"
FAKE_EXISTING=1 "$HOOK" >/dev/null 2>&1
expect "without --live the TEST world is configured, even with PAYMENTS_LIVE=true" 'grep -qF "$TEST_KEY" "$CALLS.stdin" && ! grep -qF "$LIVE_KEY" "$CALLS.stdin"'
teardown

setup
curl_stub
cp "$HERE/../set-secret.sh" "$APP_DIR/"
printf 'PAYMENTS_LIVE=false\n%s=sk_%s\n' STRIPE_LIVE_SECRET "live_$(openssl rand -hex 12)" >"$APP_DIR/.env"
rc=0; "$HOOK" --live >/dev/null 2>&1 || rc=$?
expect "--live refuses while PAYMENTS_LIVE=false, before calling Stripe" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
printf 'PAYMENTS_LIVE=true\n%s=sk_test_%s\n' STRIPE_LIVE_SECRET "$(openssl rand -hex 12)" >"$APP_DIR/.env"
rc=0; "$HOOK" --live >/dev/null 2>&1 || rc=$?
expect "--live refuses a test key in the live slot" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
printf 'PAYMENTS_LIVE=true\nSTRIPE_LIVE_SECRET=\n' >"$APP_DIR/.env"
rc=0; "$HOOK" --live >/dev/null 2>&1 || rc=$?
expect "--live refuses without a live key" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
printf 'PAYMENTS_LIVE=true\n%s=sk_%s\nSTRIPE_LIVE_WEBHOOK_SECRET=\n' STRIPE_LIVE_SECRET "live_$(openssl rand -hex 12)" >"$APP_DIR/.env"
rc=0; FAKE_EXISTING=1 "$HOOK" --live >/dev/null 2>&1 || rc=$?
expect "--live: an existing endpoint without a stored live secret is a manual step" '[ "$rc" -ne 0 ] && ! called "-X POST"'
teardown

echo "stripe-portal-configuration.sh"
PORTAL="$HERE/../stripe-portal-configuration.sh"

portal_stub() {
    cat >"$WORK/bin/curl" <<'STUB'
#!/usr/bin/env bash
echo "curl $*" >>"$CALLS"
cat >>"$CALLS.stdin"
printf '{"id":"bpc_Pr0be1"}\n'
STUB
    chmod +x "$WORK/bin/curl"
}

setup
portal_stub
TEST_KEY="sk_test_$(openssl rand -hex 12)"
printf 'PAYMENTS_LIVE=false\nSTRIPE_SECRET=%s\nSTRIPE_PORTAL_CONFIGURATION=\n' "$TEST_KEY" >"$APP_DIR/.env"
chmod 600 "$APP_DIR/.env"
"$PORTAL" >/dev/null 2>&1
expect "creates a card-only configuration and records its id" 'grep -qx "STRIPE_PORTAL_CONFIGURATION=bpc_Pr0be1" "$APP_DIR/.env" && called "features\[payment_method_update\]\[enabled\]=true" && called "features\[subscription_cancel\]\[enabled\]=false"'
expect "the API key never reaches curl's argv, and .env keeps its mode" '! grep -qF "$TEST_KEY" "$CALLS" && [ "$(stat -c %a "$APP_DIR/.env" 2>/dev/null || stat -f %Lp "$APP_DIR/.env")" = 600 ]'
: >"$CALLS"
"$PORTAL" >/dev/null 2>&1
expect "idempotent: a recorded configuration is left alone" '[ ! -s "$CALLS" ] && grep -qx "STRIPE_PORTAL_CONFIGURATION=bpc_Pr0be1" "$APP_DIR/.env"'
: >"$CALLS"; : >"$CALLS.stdin"
LIVE_KEY="sk_""live_$(openssl rand -hex 12)"
printf 'PAYMENTS_LIVE=true\nSTRIPE_SECRET=%s\nSTRIPE_LIVE_SECRET=%s\nSTRIPE_PORTAL_CONFIGURATION=bpc_TestW0rld\nSTRIPE_PORTAL_CONFIGURATION_MODE=test\n' "$TEST_KEY" "$LIVE_KEY" >"$APP_DIR/.env"
chmod 600 "$APP_DIR/.env"
"$PORTAL" --live >/dev/null 2>&1
expect "--live records the live configuration in its own key, with the live key" 'grep -qx "STRIPE_LIVE_PORTAL_CONFIGURATION=bpc_Pr0be1" "$APP_DIR/.env" && grep -qF "$LIVE_KEY" "$CALLS.stdin" && ! grep -qF "$TEST_KEY" "$CALLS.stdin"'
expect "--live keeps the test world's configuration (both worlds run side by side)" 'grep -qx "STRIPE_PORTAL_CONFIGURATION=bpc_TestW0rld" "$APP_DIR/.env" && [ "$(grep -c "^STRIPE_LIVE_PORTAL_CONFIGURATION=" "$APP_DIR/.env")" = 1 ]'
: >"$CALLS"
"$PORTAL" --live >/dev/null 2>&1
expect "--live is idempotent" '[ ! -s "$CALLS" ]'
"$PORTAL" >/dev/null 2>&1
expect "without --live, a recorded test configuration is left alone even with PAYMENTS_LIVE=true" '[ ! -s "$CALLS" ]'
printf 'PAYMENTS_LIVE=false\n%s=sk_%s\n' STRIPE_LIVE_SECRET "live_$(openssl rand -hex 12)" >"$APP_DIR/.env"
rc=0; "$PORTAL" --live >/dev/null 2>&1 || rc=$?
expect "--live refuses while PAYMENTS_LIVE=false, before calling Stripe" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
printf 'PAYMENTS_LIVE=true\n%s=rk_test_%s\n' STRIPE_LIVE_SECRET "$(openssl rand -hex 12)" >"$APP_DIR/.env"
rc=0; "$PORTAL" --live >/dev/null 2>&1 || rc=$?
expect "--live refuses a test key in the live slot" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
: >"$CALLS"
printf 'PAYMENTS_LIVE=false\n%s=sk_%s\n' STRIPE_SECRET "live_$(openssl rand -hex 12)" >"$APP_DIR/.env"
rc=0; "$PORTAL" >/dev/null 2>&1 || rc=$?
expect "refuses a live key in test mode, before calling Stripe" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
teardown

echo "owner-maintenance.sh"
OWNER_MAINT="$HERE/../owner-maintenance.sh"

setup
rc=0; "$OWNER_MAINT" >/dev/null 2>&1 || rc=$?
expect "owner-maintenance: refuses without a deployed release, and runs nothing" '[ "$rc" -ne 0 ] && ! called "ventpay:run-owner-maintenance"'
echo v1.39.0 >"$APP_DIR/.deployed-tag"
rc=0; "$OWNER_MAINT" >/dev/null 2>&1 || rc=$?
expect "owner-maintenance: runs the command in the DEPLOYED release's ops container, the documented way" '[ "$rc" -eq 0 ] && called "VENTPAY_TAG=v1.39.0 VENTPAY_COLOR=ops compose -p ventpay-ops -f compose.prod.yml --profile ops run --rm --no-deps -T ops artisan ventpay:run-owner-maintenance"'
expect "owner-maintenance: leaves no lock behind" '[ ! -d "$APP_DIR/.owner-maintenance.lock" ]'
: >"$CALLS"
rc=0; "$OWNER_MAINT" --dry-run >/dev/null 2>&1 || rc=$?
expect "owner-maintenance: passes its arguments on (--dry-run)" '[ "$rc" -eq 0 ] && called "ventpay:run-owner-maintenance --dry-run"'
: >"$CALLS"
export FAKE_FAIL="run-owner-maintenance"
rc=0; "$OWNER_MAINT" >/dev/null 2>&1 || rc=$?
expect "owner-maintenance: a failed step makes the script fail (cron mails it), and the lock is released" '[ "$rc" -ne 0 ] && [ ! -d "$APP_DIR/.owner-maintenance.lock" ]'
unset FAKE_FAIL
mkdir "$APP_DIR/.owner-maintenance.lock"
: >"$CALLS"
rc=0; "$OWNER_MAINT" >/dev/null 2>&1 || rc=$?
expect "owner-maintenance: a run already in progress is not started twice" '[ "$rc" -ne 0 ] && ! called "ventpay:run-owner-maintenance"'
teardown

echo "update-scripts.sh"
UPDATE="$HERE/../update-scripts.sh"

gh_stub() {
    cat >"$WORK/bin/gh" <<'STUB'
#!/usr/bin/env bash
echo "gh $*" >>"$CALLS"
if [ -n "${FAKE_FAIL:-}" ] && [[ "$*" =~ $FAKE_FAIL ]]; then exit 1; fi
case "$2" in
    */git/ref/tags/*) echo "tag 1111111111111111111111111111111111111111"; exit 0 ;;
    */git/tags/*) echo "abcdefabcdefabcdefabcdefabcdefabcdefabcd"; exit 0 ;;
esac
path="${2#repos/Venture-CO-Group/ventpay/contents/deploy/}"
file="${path%%\?*}"
case "$file" in
    *.sh) printf '#!/usr/bin/env bash\n# %s from the release\necho %s\n' "$file" "$file" ;;
    *) printf '# %s from the release\n' "$file" ;;
esac
STUB
    chmod +x "$WORK/bin/gh"
}

setup
gh_stub
printf 'PAYMENTS_LIVE=false\nSECRET_STAYS=1\n' >"$APP_DIR/.env"
printf '#!/usr/bin/env bash\necho old\n' >"$APP_DIR/set-secret.sh"
rc=0; "$UPDATE" latest >/dev/null 2>&1 || rc=$?
expect "refuses anything but a version tag or a full SHA" '[ "$rc" -ne 0 ] && [ ! -s "$CALLS" ]'
"$UPDATE" v1.19.0 >/dev/null 2>&1
expect "pins the tag to its commit (annotated tag dereferenced)" 'called "git/ref/tags/v1.19.0" && called "git/tags/1111111111111111111111111111111111111111" && [ "$(cat "$APP_DIR/.scripts-sha")" = abcdefabcdefabcdefabcdefabcdefabcdefabcd ]'
expect "fetches every deploy file at that one commit" 'for f in deploy.sh init-env.sh set-secret.sh stripe-webhook-endpoint.sh stripe-portal-configuration.sh update-scripts.sh owner-maintenance.sh compose.prod.yml compose.data.yml pay.caddy onboard.caddy; do called "contents/deploy/$f\\?ref=abcdefabcdefabcdefabcdefabcdefabcdefabcd" || exit 1; done'
expect "replaces the scripts and keeps them executable" 'grep -q "set-secret.sh from the release" "$APP_DIR/set-secret.sh" && [ -x "$APP_DIR/stripe-portal-configuration.sh" ] && [ -x "$APP_DIR/deploy.sh" ]'
expect "records which release the scripts are from, and leaves .env alone" '[ "$(cat "$APP_DIR/.scripts-tag")" = v1.19.0 ] && grep -qx "SECRET_STAYS=1" "$APP_DIR/.env"'
teardown

setup
gh_stub
printf '#!/usr/bin/env bash\necho old\n' >"$APP_DIR/set-secret.sh"
export FAKE_FAIL='stripe-portal-configuration'
rc=0; "$UPDATE" v1.19.0 >/dev/null 2>&1 || rc=$?
expect "one failed download changes nothing" '[ "$rc" -ne 0 ] && grep -qx "echo old" "$APP_DIR/set-secret.sh" && [ ! -f "$APP_DIR/.scripts-tag" ] && [ -z "$(ls "$APP_DIR" | grep -E "^\.update\.")" ]'
teardown

setup
"$DEPLOY" v1.19.0 >"$WORK/out" 2>&1
expect "deploy.sh says when the scripts on the box are not from the release it deploys" 'grep -q "update-scripts.sh v1.19.0" "$WORK/out" && [ "$(deployed)" = v1.19.0 ]'
echo v1.19.0 >"$APP_DIR/.scripts-tag"
"$DEPLOY" v1.19.0 >"$WORK/out" 2>&1
expect "... and is quiet when they are" '! grep -q "update-scripts.sh" "$WORK/out"'
teardown

# The token-path redaction (ADR 0007; HUMAN-QUEUE #162): the regexps of the
# web tier and of the onboarding edge site, applied in order as Caddy's
# multi_regexp does (every match replaced), to the URIs a log line can carry.
CADDY_WEB="$HERE/../../docker/prod/caddy/Caddyfile.web"
CADDY_ONBOARD="$HERE/../onboard.caddy"
redact_uri() {
    perl -ne 'BEGIN { $u = shift @ARGV } if (/^\s*regexp "([^"]+)" "([^"]+)"/) { my ($p, $r) = ($1, $2); $u =~ s/$p/$r/g } END { print $u }' "$2" "$1"
}
redacts() { # <file> <expected> <uri>...
    local file="$1" want="$2" uri got; shift 2
    for uri in "$@"; do
        got="$(redact_uri "$file" "$uri")"
        if [ "$got" != "$want" ]; then echo "    $uri -> $got (want $want)"; return 1; fi
        case "$got" in *TOK*) echo "    $uri leaks: $got"; return 1 ;; esac
    done
}
keeps() { # <file> <uri>...
    local file="$1" uri got; shift
    for uri in "$@"; do
        got="$(redact_uri "$file" "$uri")"
        if [ "$got" != "$uri" ]; then echo "    $uri -> $got (want unchanged)"; return 1; fi
    done
}
expect "web tier: /m/pay/{token} redacted in every spelling (encoded, repeated slash, dot segments, anywhere in the path)" \
    'redacts "$CADDY_WEB" "/m/pay/[redacted]" /m/pay/TOK //m/pay/TOK /m//pay/TOK /./m/pay/TOK /../m/pay/TOK /x/../m/pay/TOK /%2e/m/pay/TOK /%2E%2E/m/pay/TOK /index.php/m/pay/TOK /M/PAY/TOK /m%2fpay%2fTOK /%6d/%70ay/TOK /%6D%2F%70%61%79%2FTOK'
expect "web tier: the query string stays, the token goes" \
    'redacts "$CADDY_WEB" "/m/pay/[redacted]?x=1" "/m/pay/TOK?x=1" "/../m/pay/TOK?x=1"'
expect "web tier: the return pages lose the provider's client-secret query (V6b)" \
    'redacts "$CADDY_WEB" "/m/pay/[redacted]" "/m/pay/done?payment_intent=pi_1&payment_intent_client_secret=pi_1_secret_x&redirect_status=succeeded" "/m/pay/canceled?payment_intent_client_secret=s" "/M/PAY/DONE?payment_intent_client_secret=s" "/index.php/m/pay/done?payment_intent_client_secret=s" "/m%2fpay%2fdone?payment_intent_client_secret=s" "/%6d/%70ay/done?payment_intent_client_secret=s"'
expect "web tier: /r/{token} redacted in every spelling" \
    'redacts "$CADDY_WEB" "/r/[redacted]" /r/TOK //r//TOK /./r/TOK /x/../r/TOK /%2e%2e/r/TOK /R%2FTOK /%72/TOK'
expect "web tier: /m/onboarding/{token} redacted in every spelling" \
    'redacts "$CADDY_WEB" "/m/onboarding/[redacted]" /m/onboarding/TOK /../m/onboarding/TOK /m//onboarding//TOK /%6d/%6fnboarding/TOK /M%2FONBOARDING%2FTOK'
expect "web tier: /p/cancel/{token} redacted in every spelling (M7.5)" \
    'redacts "$CADDY_WEB" "/p/cancel/[redacted]" /p/cancel/TOK //p//cancel/TOK /../p/cancel/TOK /x/../p/cancel/TOK /%2e/p/cancel/TOK /P%2FCANCEL%2FTOK /%70/%63%61%6e%63%65%6c/TOK /index.php/p/cancel/TOK'
expect "web tier: /p/cancel keeps the query, loses the token" \
    'redacts "$CADDY_WEB" "/p/cancel/[redacted]?x=1" "/p/cancel/TOK?x=1"'
expect "web tier: /p/card/{token} redacted in every spelling (M7.6)" \
    'redacts "$CADDY_WEB" "/p/card/[redacted]" /p/card/TOK //p//card/TOK /../p/card/TOK /x/../p/card/TOK /%2e/p/card/TOK /P%2FCARD%2FTOK /%70/%63%61%72%64/TOK /index.php/p/card/TOK /p/card/done /p/card/canceled'
expect "web tier: /p/card keeps the query, loses the token" \
    'redacts "$CADDY_WEB" "/p/card/[redacted]?x=1" "/p/card/TOK?x=1"'
expect "web tier: /p/invoice/{token} and its PDF redacted in every spelling (M7.7)" \
    'redacts "$CADDY_WEB" "/p/invoice/[redacted]" /p/invoice/TOK /p/invoice/TOK/pdf //p//invoice/TOK /../p/invoice/TOK /x/../p/invoice/TOK /%2e/p/invoice/TOK /P%2FINVOICE%2FTOK /%70/%69%6e%76%6f%69%63%65/TOK /%70/%69%6e%76%6f%69%63%65/TOK/pdf /index.php/p/invoice/TOK'
expect "web tier: /p/invoice keeps the query, loses the token" \
    'redacts "$CADDY_WEB" "/p/invoice/[redacted]?x=1" "/p/invoice/TOK?x=1"'
expect "web tier: other paths untouched (a token segment needs a separator after it)" \
    'keeps "$CADDY_WEB" /rx/a /m/payments /m/paypal/x /m/pay /p/cancel /p/cancellations/x /p/card /p/cards/x /p/invoices/x /p/invoice /robots.txt /admin /up /build/assets/app.js "/v1/merchant-payments?limit=5" /v1/subscriptions/x/card-update-links /v1/invoices/x/pdf /v1/invoices/x/document-links'
expect "onboarding edge site: /m/onboarding/{token} redacted in every spelling" \
    'redacts "$CADDY_ONBOARD" "/m/onboarding/[redacted]" /m/onboarding/TOK //m/onboarding/TOK /../m/onboarding/TOK /x/../m/onboarding/TOK /%2e/m/onboarding/TOK /%6d/%6f%6e%62%6f%61%72%64%69%6e%67/TOK'
expect "onboarding edge site: other paths untouched" \
    'keeps "$CADDY_ONBOARD" /m/onboardings /admin /up /robots.txt'

# The family KMS root key ring (M7.8a, ADR 0014): written here and nowhere else.
echo "set-secret.sh --generate and the KMS ring (M7.8a)"
mode_of() { stat -c %a "$1" 2>/dev/null || stat -f %Lp "$1"; }
setup
printf 'PAYMENTS_LIVE=false\nVENTPAY_KMS_KEYS=\nVENTPAY_KMS_ACTIVE_KID=\nOTHER=keep\n' >"$APP_DIR/.env"
out="$("$SET" --generate k1 </dev/null 2>&1)" || true
RING1="$(sed -n 's/^VENTPAY_KMS_KEYS=//p' "$APP_DIR/.env")"
KEY1="${RING1#k1:}"
expect "--generate writes the first key — 32 random bytes in base64 — and makes it the active kid" '[[ "$RING1" =~ ^k1:[A-Za-z0-9+/]{43}=$ ]] && [ "$(printf %s "$KEY1" | base64 -d | wc -c | tr -d " ")" = 32 ] && grep -qx "VENTPAY_KMS_ACTIVE_KID=k1" "$APP_DIR/.env"'
expect "--generate prints nothing secret: not the key, not any base64 of key length" '! grep -qF "$KEY1" <<<"$out" && ! grep -Eq "[A-Za-z0-9+/]{40,}" <<<"$out" && grep -q "k1" <<<"$out"'
expect "--generate leaves the other lines alone and the file private" 'grep -qx "OTHER=keep" "$APP_DIR/.env" && grep -qx "PAYMENTS_LIVE=false" "$APP_DIR/.env" && [ "$(mode_of "$APP_DIR/.env")" = 600 ]'
expect "--generate leaves no temporary file behind" '[ -z "$(ls -A "$APP_DIR" | grep -E "^\.env\.")" ]'
"$SET" --generate k2 </dev/null >/dev/null 2>&1 || true
RING2="$(sed -n 's/^VENTPAY_KMS_KEYS=//p' "$APP_DIR/.env")"
KEY2="${RING2##*,k2:}"
expect "a second --generate appends: the first entry stays byte for byte, the new key differs" '[[ "$RING2" == "$RING1,k2:"* ]] && [ "$KEY2" != "$KEY1" ] && [[ "$KEY2" =~ ^[A-Za-z0-9+/]{43}=$ ]]'
expect "a second --generate does NOT move the active kid (activation is a separate, deliberate step)" 'grep -qx "VENTPAY_KMS_ACTIVE_KID=k1" "$APP_DIR/.env"'
rc=0; "$SET" --generate k2 </dev/null >/dev/null 2>&1 || rc=$?
expect "--generate refuses a kid that is already in the ring, changing nothing" '[ "$rc" -ne 0 ] && [ "$(sed -n "s/^VENTPAY_KMS_KEYS=//p" "$APP_DIR/.env")" = "$RING2" ]'
for bad in K1 k-1 "a b" "k;1" abcdefghijklmnopq; do
    rc=0; "$SET" --generate "$bad" </dev/null >/dev/null 2>&1 || rc=$?
    expect "--generate refuses the kid '$bad'" '[ "$rc" -ne 0 ] && [ "$(sed -n "s/^VENTPAY_KMS_KEYS=//p" "$APP_DIR/.env")" = "$RING2" ]'
done
rc=0; "$SET" --generate </dev/null >/dev/null 2>&1 || rc=$?
expect "--generate needs a kid" '[ "$rc" -ne 0 ]'
rc=0; "$SET" --generate --clear k3 </dev/null >/dev/null 2>&1 || rc=$?
expect "--generate cannot be combined with --clear" '[ "$rc" -ne 0 ]'
rc=0; "$SET" --generate k3 extra </dev/null >/dev/null 2>&1 || rc=$?
expect "--generate takes exactly the kid" '[ "$rc" -ne 0 ] && ! grep -q "k3:" "$APP_DIR/.env"'
rc=0; printf '%s\n' "should-not-be-read" | "$SET" --generate k4 >/dev/null 2>&1 || rc=$?
expect "--generate never reads the key from stdin: the key is generated here, from /dev/urandom" '[ "$rc" -eq 0 ] && ! grep -q "should-not-be-read" "$APP_DIR/.env"'
teardown

setup
printf 'VENTPAY_KMS_KEYS=\nVENTPAY_KMS_ACTIVE_KID=\n' >"$APP_DIR/.env"
KA="$(head -c 32 /dev/urandom | base64)"; KB="$(head -c 32 /dev/urandom | base64)"
printf 'k1:%s\n' "$KA" | "$SET" VENTPAY_KMS_KEYS >/dev/null 2>&1
expect "VENTPAY_KMS_KEYS accepts a ring of kid:base64 pairs" 'grep -qx "VENTPAY_KMS_KEYS=k1:$KA" "$APP_DIR/.env"'
printf 'k1:%s,k2:%s\n' "$KA" "$KB" | "$SET" VENTPAY_KMS_KEYS >/dev/null 2>&1
expect "and a longer ring that keeps every entry already there" 'grep -qx "VENTPAY_KMS_KEYS=k1:$KA,k2:$KB" "$APP_DIR/.env"'
rc=0; printf 'k2:%s\n' "$KB" | "$SET" VENTPAY_KMS_KEYS >/dev/null 2>&1 || rc=$?
expect "refuses a ring that drops an entry: every secret sealed under it would be lost" '[ "$rc" -ne 0 ] && grep -qx "VENTPAY_KMS_KEYS=k1:$KA,k2:$KB" "$APP_DIR/.env"'
rc=0; printf 'k1:%s,k2:%s\n' "$KB" "$KA" | "$SET" VENTPAY_KMS_KEYS >/dev/null 2>&1 || rc=$?
expect "refuses to change the key behind an existing kid" '[ "$rc" -ne 0 ] && grep -qx "VENTPAY_KMS_KEYS=k1:$KA,k2:$KB" "$APP_DIR/.env"'
KC="$(head -c 32 /dev/urandom | base64)"
rc=0; printf 'k1:%s,k2:%s,k3:%s,k1:%s\n' "$KA" "$KB" "$KC" "$KC" | "$SET" VENTPAY_KMS_KEYS >/dev/null 2>&1 || rc=$?
expect "refuses a kid that appears twice" '[ "$rc" -ne 0 ] && ! grep -q "k3:" "$APP_DIR/.env"'
rc=0; printf 'k1:%s,k2:%s,k3:%s\n' "$KA" "$KB" "$KA" | "$SET" VENTPAY_KMS_KEYS >/dev/null 2>&1 || rc=$?
expect "refuses the same key under two kids: a rotation in name only" '[ "$rc" -ne 0 ] && ! grep -q "k3:" "$APP_DIR/.env"'
for bad in "k1:short" "k1:$(printf 'x%.0s' $(seq 1 44))" "K1:$KA" "k1 $KA" "$KA" "k1:$(head -c 24 /dev/urandom | base64)"; do
    rc=0; printf '%s\n' "$bad" | "$SET" VENTPAY_KMS_KEYS >/dev/null 2>&1 || rc=$?
    expect "refuses a ring entry of the wrong shape ($(printf %.12s "$bad")…)" '[ "$rc" -ne 0 ] && grep -qx "VENTPAY_KMS_KEYS=k1:$KA,k2:$KB" "$APP_DIR/.env"'
done
ZERO="$(head -c 32 /dev/zero | base64)"
printf 'VENTPAY_KMS_KEYS=\n' >"$APP_DIR/.env"
rc=0; printf 'k1:%s\n' "$ZERO" | "$SET" VENTPAY_KMS_KEYS >/dev/null 2>&1 || rc=$?
expect "refuses an all-zero key" '[ "$rc" -ne 0 ] && grep -qx "VENTPAY_KMS_KEYS=" "$APP_DIR/.env"'
teardown

setup
printf 'VENTPAY_KMS_KEYS=k1:%s,k2:%s\nVENTPAY_KMS_ACTIVE_KID=k1\n' "$(head -c 32 /dev/urandom | base64)" "$(head -c 32 /dev/urandom | base64)" >"$APP_DIR/.env"
printf 'k2\n' | "$SET" VENTPAY_KMS_ACTIVE_KID >/dev/null 2>&1
expect "VENTPAY_KMS_ACTIVE_KID activates a kid that is in the ring" 'grep -qx "VENTPAY_KMS_ACTIVE_KID=k2" "$APP_DIR/.env"'
rc=0; printf 'k9\n' | "$SET" VENTPAY_KMS_ACTIVE_KID >/dev/null 2>&1 || rc=$?
expect "refuses an active kid that is not in the ring (nothing could be sealed)" '[ "$rc" -ne 0 ] && grep -qx "VENTPAY_KMS_ACTIVE_KID=k2" "$APP_DIR/.env"'
rc=0; printf 'K2\n' | "$SET" VENTPAY_KMS_ACTIVE_KID >/dev/null 2>&1 || rc=$?
expect "refuses an active kid of the wrong shape" '[ "$rc" -ne 0 ] && grep -qx "VENTPAY_KMS_ACTIVE_KID=k2" "$APP_DIR/.env"'
printf 'VENTPAY_KMS_KEYS=\nVENTPAY_KMS_ACTIVE_KID=\n' >"$APP_DIR/.env"
rc=0; printf 'k1\n' | "$SET" VENTPAY_KMS_ACTIVE_KID >/dev/null 2>&1 || rc=$?
expect "refuses an active kid while the ring is empty" '[ "$rc" -ne 0 ]'
teardown

# The ring already in .env is validated before it is compared or appended to: a damaged file is never built upon.
setup
KZ="$(head -c 32 /dev/urandom | base64)"
for damaged in "k1:short" "k1:$KZ,k1:$KZ" "k1 $KZ" "K1:$KZ"; do
    printf 'VENTPAY_KMS_KEYS=%s\nVENTPAY_KMS_ACTIVE_KID=\n' "$damaged" >"$APP_DIR/.env"
    rc=0; "$SET" --generate k2 </dev/null >/dev/null 2>&1 || rc=$?
    expect "--generate refuses to append to a damaged ring already in .env ($(printf '%.8s' "$damaged")…)" '[ "$rc" -ne 0 ] && grep -qx "VENTPAY_KMS_KEYS=$damaged" "$APP_DIR/.env"'
done
printf 'VENTPAY_KMS_KEYS=k1:short\nVENTPAY_KMS_ACTIVE_KID=\n' >"$APP_DIR/.env"
rc=0; printf 'k1:short,k2:%s\n' "$KZ" | "$SET" VENTPAY_KMS_KEYS >/dev/null 2>&1 || rc=$?
expect "and says the existing ring is the problem, changing nothing, when a full ring is set over it" '[ "$rc" -ne 0 ] && grep -qx "VENTPAY_KMS_KEYS=k1:short" "$APP_DIR/.env"'
printf 'VENTPAY_KMS_KEYS=k1:short\nVENTPAY_KMS_ACTIVE_KID=\n' >"$APP_DIR/.env"
msg="$(printf 'k1:%s\n' "$KZ" | "$SET" VENTPAY_KMS_KEYS 2>&1 >/dev/null || true)"
expect "the refusal names the existing ring in .env" 'printf %s "$msg" | grep -q "already in .env"'
teardown

echo
echo "passed: $PASS  failed: $FAIL"
[ "$FAIL" -eq 0 ]
