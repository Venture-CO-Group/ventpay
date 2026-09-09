#!/usr/bin/env bash
# SessionStart: inject the current phase, branch and the blocking rules.
. "$(dirname "$0")/_lib.sh"
read_payload
PD="$(project_dir)"
cd "$PD" 2>/dev/null || exit 0

BR="$(git rev-parse --abbrev-ref HEAD 2>/dev/null || echo '-')"
APP="$(basename "$PD")"

echo "=== venture-kit ==="
echo "Repó: $APP · branch: $BR"

if [ "$BR" = "main" ] || [ "$BR" = "master" ]; then
  echo "FIGYELEM: a main ágon állsz. Munka előtt: git checkout -b feat/phaseN-<név>"
fi

if [ -f PHASE.md ]; then
  echo "--- PHASE.md ---"
  sed -n '1,40p' PHASE.md
else
  echo "Nincs PHASE.md. Új fázis előtt futtasd a /fazis-terv skillt."
fi

cat <<'RULES'
--- Blokkoló szabályok (venture-kit) ---
- Egy képesség — egy gazda. Identitás=ventSSO, e-mail=ventMail, fájl=ventVault, fizetés=ventPay,
  consent=ventCookie, aláírás=ventSign, ticket=ventSupport. Ha a gazda még nem él: log + TODO ventX,
  soha nem saját implementáció.
- Teszt előbb. Piros teszt → kis lépés → zöld → review más kontextusban.
- Titok soha a repóban. .env nem szerkeszthető agentből.
- Review-t soha ne az az ágens csinálja, amelyik a kódot írta.
- Kripto / pénz / auth / PII → venture-security kötelező második reviewer, kriptónál KAT vektorokkal.
- PR igen, auto-merge soha.
RULES
exit 0
