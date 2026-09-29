#!/usr/bin/env bash
#
# Repo secret scan — CLAUDE.md 4.13 (titok a repóban) and 4.2 (kártyaadat bárhol).
#
# It scans the files git tracks, plus the ones git *would* track — anything
# untracked that .gitignore does not exclude. The second half is not thorough-
# ness for its own sake: a file that is about to be committed is not tracked
# yet, so `make check` used to pass on exactly the change that would fail in
# CI, and the scan ran clean on a working tree holding the thing it exists to
# find. An ignored file is still skipped — an untracked .env legitimately holds
# development secrets, and vendor/ is not ours.
#
# Nothing is skipped by name, this script included. The patterns are assembled
# at runtime so the literals never appear in the file — a by-name exclusion is
# how a real secret hides in a file that happens to share the name.
set -uo pipefail

cd "$(dirname "$0")/.." || exit 1

status=0
tracked=$(mktemp)
trap 'rm -f "$tracked" "$tracked".all' EXIT

if ! git ls-files > "$tracked".all; then
  echo "FAIL — cannot list tracked files (is this a git checkout, and is git installed?)"
  exit 1
fi

# --others: untracked. --exclude-standard: minus whatever .gitignore excludes.
if ! git ls-files --others --exclude-standard >> "$tracked".all; then
  echo "FAIL — cannot list untracked files"
  exit 1
fi

# Lock files are machine-generated hash soup, not somewhere a human puts a key.
grep -vE '^(composer\.lock|package-lock\.json)$' "$tracked".all > "$tracked" || true

if [[ ! -s "$tracked" ]]; then
  echo "FAIL — no tracked files to scan; refusing to report a clean repo"
  exit 1
fi

# scan <label> <pattern> [path regex]
scan() {
  local label="$1" pattern="$2" path_filter="${3:-.}"
  local files hits

  files=$(grep -E "$path_filter" "$tracked") || true

  if [[ -z "$files" ]]; then
    echo "FAIL — ${label}: no file matched ${path_filter}, so nothing was scanned"
    status=1
    return
  fi

  hits=$(printf '%s\n' "$files" | tr '\n' '\0' | xargs -0 grep -InE "$pattern" 2>/dev/null) || true

  if [[ -n "$hits" ]]; then
    echo "FAIL — ${label}:"
    echo "$hits"
    status=1
  else
    echo "ok   — ${label}"
  fi
}

# The Luhn check digit every real PAN passes, whatever network issued it
# (HUMAN-QUEUE #96 e). Used only by scan_pan_extended below: the plain
# Visa/Mastercard-1-series/Amex scan above stays shape-only, unchanged, so it
# keeps catching a truncated or malformed number that never reached a real
# card — Luhn would let exactly that kind of near-miss through silently.
luhn_valid() {
  local digits="$1" sum=0 i digit double=0 len=${#1}

  (( len == 0 )) && return 1

  for (( i = len - 1; i >= 0; i-- )); do
    digit=${digits:i:1}

    if (( double == 1 )); then
      digit=$(( digit * 2 ))
      (( digit > 9 )) && digit=$(( digit - 9 ))
    fi

    sum=$(( sum + digit ))
    double=$(( 1 - double ))
  done

  (( sum % 10 == 0 ))
}

# luhn_window_valid <candidate>
#
# The same token-window fallback `LuhnCardNumber::validWindows()` (PHP,
# PR #91 review S1) uses, here for the shell scanner (review S2): the whole
# candidate first — the ordinary case — and only when THAT fails Luhn, every
# contiguous run of its separator-delimited digit tokens whose combined
# length is still 13-19 digits. A PAN glued to a neighbouring digit group
# (an expiry date, a trailing order number) fails the whole-candidate check
# on the extra digits alone, and was invisible before this fallback existed.
# Plain nested loops over an array, not a regex — no catastrophic
# backtracking to worry about here either.
luhn_window_valid() {
  local candidate="$1" digits
  digits=$(printf '%s' "$candidate" | tr -dc '0-9')

  if (( ${#digits} >= 13 && ${#digits} <= 19 )) && luhn_valid "$digits"; then
    return 0
  fi

  local -a tokens
  read -r -a tokens <<< "$(printf '%s' "$candidate" | tr -c '0-9' ' ')"

  local count=${#tokens[@]} i j k length window
  for (( i = 0; i < count; i++ )); do
    length=0
    for (( j = i; j < count; j++ )); do
      length=$(( length + ${#tokens[j]} ))
      (( length > 19 )) && break

      if (( length >= 13 )); then
        window=""
        for (( k = i; k <= j; k++ )); do
          window+="${tokens[k]}"
        done

        luhn_valid "$window" && return 0
      fi
    done
  done

  return 1
}

# scan_pan_extended <label> <prefix-alternation> [path regex]
#
# Mastercard's 2-series (2221-2720), Discover, JCB, UnionPay and Maestro —
# none of them shaped like the Visa/Mastercard-1-series/Amex prefixes the
# plain PAN scan above knows. The prefix alternation stays broad on purpose:
# it is what keeps this fast (nothing is Luhn-checked outside a file that
# already contains a candidate number), not what keeps this precise. Luhn is
# the precision: a 13-19 digit run that merely starts with one of these
# prefixes — an order id, a migration timestamp, a phone number — passes it
# only about one time in ten, so reporting only the Luhn-valid ones is what
# keeps the false-positive rate low without hand-maintaining an exception
# list of every long number the codebase happens to contain.
scan_pan_extended() {
  local label="$1" prefix="$2" path_filter="${3:-.}"
  local files hits="" line rest lineno content candidate found

  files=$(grep -E "$path_filter" "$tracked") || true

  if [[ -z "$files" ]]; then
    echo "FAIL — ${label}: no file matched ${path_filter}, so nothing was scanned"
    status=1
    return
  fi

  local pattern="(^|[^0-9])(${prefix})([ -]?[0-9]{4}){2,3}[ -]?[0-9]{0,4}([^0-9]|\$)"

  # grep -n on many paths at once (as `scan` does above) so every hit already
  # carries a "path:lineno:content" prefix — the same shape the per-candidate
  # Luhn check below then filters down.
  while IFS= read -r line; do
    [[ -z "$line" ]] && continue

    rest=${line#*:}
    lineno=${rest%%:*}
    content=${rest#*:}
    found=0

    # EVERY digit-and-separator run on the line, not only the first (PR #91
    # review S2): an earlier, unrelated long number — an id, a timestamp —
    # that happens to fail Luhn must not hide a real PAN that comes after it
    # on the same line.
    #
    # The MAXIMAL cluster, unbounded — not `{11,18}` (PR #91 review NIT c):
    # a candidate capped at 20 characters total cuts off a PAN sitting at
    # the far end of a longer glued run ("12345 6011000990139424" is 22
    # characters), the exact glued-group problem `luhn_window_valid` exists
    # to solve — capping the candidate BEFORE that function sees it defeats
    # its own windowing. No length limit needed here any more: the window
    # search inside `luhn_window_valid` is itself bounded to 13-19 digits.
    while IFS= read -r candidate; do
      [[ -z "$candidate" ]] && continue

      if luhn_window_valid "$candidate"; then
        found=1
        break
      fi
    done < <(printf '%s\n' "$content" | grep -oE '[0-9][0-9 -]*[0-9]')

    (( found == 1 )) && hits+="${line}"$'\n'
  done < <(printf '%s\n' "$files" | tr '\n' '\0' | xargs -0 grep -nE "$pattern" 2>/dev/null)

  if [[ -n "$hits" ]]; then
    echo "FAIL — ${label}:"
    printf '%s' "$hits"
    status=1
  else
    echo "ok   — ${label}"
  fi
}

LIVE="_$(printf 'live')_"
AGENT="szamlaagent$(printf 'kulcs')"

CODE='\.(php|ts|tsx|vue|js|mjs|json)$'
FIXTURES='\.(md|sql|csv|txt|yml|yaml)$'
CONFIG='\.(yml|yaml)$|(^|/)\.env\.example$'

# A REGISTRY TOKEN IN A TRACKED .npmrc. Not covered by the extension filters
# below — an `.npmrc` has no extension — and the one unfiltered pattern only
# looks for VENTPAY-shaped env names. `npm login --scope=@venture-co-group`
# writes a literal auth-token line into exactly the file this repository
# tracks, and nothing would have said a word. (The pattern is not spelled out
# in this comment, because this file is scanned too — the first version of
# this line matched itself.)
#
# The committed form is `${NPM_TOKEN}`, which this does not match: only a
# value that looks like a credential does.
# Az idézőjel sem kezdet: az `_authToken="${NPM_TOKEN}"` behelyettesítés, nem
# hitelesítő.
scan "npm registry token" '_authToken[[:space:]]*=[[:space:]]*["'"'"']?[^$"'"'"'[:space:]]'

# Live gateway and invoicer credentials, anywhere.
scan "live provider keys" "(sk|rk|pk)${LIVE}[A-Za-z0-9]{6,}"
scan "Számlázz.hu agent key" "${AGENT}[[:space:]]*=[[:space:]]*[A-Za-z0-9]{6,}"

# Card data must not exist in any form.
scan "PAN-like number" \
  '(^|[^0-9])(4[0-9]{3}|5[1-5][0-9]{2}|3[47][0-9]{2})([ -]?[0-9]{4}){2}[ -]?[0-9]{1,4}([^0-9]|$)' \
  "$CODE|$FIXTURES"

# Mastercard 2-series, Discover, JCB, UnionPay, Maestro (HUMAN-QUEUE #96 e).
# Luhn-filtered — see scan_pan_extended's own comment for why.
# The 2-series alternation is spelled exactly as Mastercard's own ranges
# split (PR #91 review S2): `222[1-9]` and `22[3-9][0-9]` are two different
# sub-ranges, not one — `222x` never has a fourth digit of `0` (2220 is
# outside the issued range), but `2230`…`2290` all are, and folding both into
# one `[2-9][1-9]` alternative (the previous shape) excluded every 2-series
# prefix ending in `0` outside `222x`.
scan_pan_extended "PAN-like number (extended networks, Luhn-checked)" \
  '222[1-9]|22[3-9][0-9]|2[3-6][0-9]{2}|27[01][0-9]|2720|6011|65[0-9]{2}|64[4-9][0-9]|622(1[2-9][0-9]|[2-8][0-9]{2}|9[0-2][0-9])|35(2[89]|[3-8][0-9])|62[0-9]{2}|5[0678][0-9]{2}|6304|6390|67[0-9]{2}' \
  "$CODE|$FIXTURES"

# A field NAMED cvv/cvc, not a name that ends in one: `incorrect_cvc` is a
# provider's refusal code, and renaming it to please a scanner would leave the
# scanner right about nothing and the code wrong about Stripe. Two shapes: a
# bare key at a word boundary, and the provider's form-encoded `card[cvc]`.
scan "CVV / PAN field name" \
  '(((^|[^A-Za-z0-9_])["'"'"']?)|\[)(cvv|cvc|card_number|pan_number)(\]?["'"'"']?)[[:space:]]*(=>|:|=)[[:space:]]*[^;,)]' \
  "$CODE|$FIXTURES"

# A provider's client secret completes a payment from the browser — it is a
# credential, not an identifier. Fixtures carry placeholder values; the shape
# Stripe actually issues (`pi_…_secret_…`) must never appear.
scan "provider client secret" '(client_secret|CLIENT_SECRET)["'"'"']?[[:space:]]*(=>|:|=)[[:space:]]*["'"'"'][A-Za-z0-9_]*_secret_'

# Key material.
scan "private key block" 'BEGIN [A-Z ]*PRIVATE KEY'

# A hardcoded password is a secret in the repo even when it is "just for dev".
scan "hardcoded password value" \
  '(POSTGRES_PASSWORD|DB_PASSWORD|REDIS_PASSWORD|MEILI_MASTER_KEY)[[:space:]]*[:=][[:space:]]*[A-Za-z0-9]' \
  "$CONFIG"

# Provider credentials by key name, whatever their shape.
scan "filled provider credential" \
  '(STRIPE|SZAMLAZZ|VENTSSO|VENTVAULT|VENTMAIL|AWS|WASABI|MNB)_[A-Z0-9_]*(SECRET|KEY|TOKEN|PASSWORD|CREDENTIAL)[[:space:]]*[:=][[:space:]]*[A-Za-z0-9]'

# Composer's auth.json and any .env variant carry live credentials.
for path in $(git ls-files | grep -E '(^|/)(\.env($|\.)|auth\.json$)' || true); do
  case "$path" in
    *.env.example) continue ;;
  esac
  echo "FAIL — ${path} is tracked by git and may hold credentials"
  status=1
done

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
