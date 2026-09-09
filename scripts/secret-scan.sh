#!/usr/bin/env bash
#
# Repo secret scan — CLAUDE.md 4.13 (titok a repóban) and 4.2 (kártyaadat bárhol).
#
# Two files legitimately contain a live-key prefix as part of a search pattern:
# this script and bootstrap-ventpay.sh, the repo generator. They are excluded by
# name; nothing else is.
set -uo pipefail

status=0

EXCLUDES=(
  --exclude-dir=.git
  --exclude-dir=vendor
  --exclude-dir=node_modules
  --exclude-dir=storage
  --exclude-dir=build
  --exclude=secret-scan.sh
  --exclude=bootstrap-ventpay.sh
  --exclude=composer.lock
  --exclude=package-lock.json
)

scan() {
  local label="$1" pattern="$2"
  shift 2

  local hits
  hits=$(grep -rInE "$pattern" "${EXCLUDES[@]}" "$@" . 2>/dev/null) || true

  if [[ -n "$hits" ]]; then
    echo "FAIL — ${label}:"
    echo "$hits"
    status=1
  else
    echo "ok   — ${label}"
  fi
}

# Live gateway and invoicer credentials.
scan "live provider keys" '(sk|rk|pk)_live_[A-Za-z0-9]{6,}'
scan "Számlázz.hu agent key" 'szamlaagentkulcs[[:space:]]*=[[:space:]]*[A-Za-z0-9]{6,}'

# Card data must not exist anywhere, in any form.
scan "PAN-like number" '\b(4[0-9]{12}([0-9]{3})?|5[1-5][0-9]{14}|3[47][0-9]{13})\b' \
  --include='*.php' --include='*.ts' --include='*.vue' --include='*.js' --include='*.json'
scan "CVV / PAN field name" '["'"'"']?(cvv|cvc|card_number|pan_number)["'"'"']?[[:space:]]*(=>|:|=)[[:space:]]*[^;,)]' \
  --include='*.php' --include='*.ts' --include='*.vue'

# Key material.
scan "private key block" 'BEGIN [A-Z ]*PRIVATE KEY'

# A hardcoded password is a secret in the repo even when it is "just for dev".
scan "hardcoded password value" '(POSTGRES_PASSWORD|DB_PASSWORD|REDIS_PASSWORD|MEILI_MASTER_KEY)[[:space:]]*[:=][[:space:]]*[^$?'"'"'"{[:space:]]' \
  --include='*.yml' --include='*.yaml' --include='.env.example'

# A committed .env is the classic leak.
if git ls-files --error-unmatch .env >/dev/null 2>&1; then
  echo "FAIL — .env is tracked by git"
  status=1
else
  echo "ok   — .env is not tracked"
fi

# Live switches ship false. Flipping one is a human gate (CLAUDE.md 6.).
for switch in PAYMENTS_LIVE INVOICING_LIVE FX_LIVE LEDGER_AUTHORITATIVE VENTVAULT_ENABLED VENTMAIL_ENABLED; do
  if ! grep -qE "^${switch}=false$" .env.example; then
    echo "FAIL — ${switch} is not false in .env.example"
    status=1
  fi
done

if [[ $status -eq 0 ]]; then
  echo
  echo "Secret scan clean."
fi

exit $status
