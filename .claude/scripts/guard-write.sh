#!/usr/bin/env bash
# PreToolUse: Edit|Write|NotebookEdit — blocks writes that must never happen.
. "$(dirname "$0")/_lib.sh"
read_payload
load_conf
[ "${VENTURE_GUARD_WRITE:-on}" = "off" ] && exit 0

F="$(jget tool_input.file_path)"
[ -z "$F" ] && exit 0
PD="$(project_dir)"

case "$F" in
  *.example|*.example.*|*.md) : ;;
  */.env|*/.env.local|*/.env.production|*/.env.staging|.env|.env.*)
    deny "BLOKKOLVA: .env fájl szerkesztése tilos. A titkok env/secret store-ban élnek, a repóban soha. Ha új konfig kulcs kell, a .env.example-be vedd fel (placeholderrel), és mondd meg a tulajdonosnak, mit állítson be." ;;
esac

case "$F" in
  *.pem|*.key|*.p12|*.pfx|*.jks|*id_rsa*|*id_ed25519*)
    deny "BLOKKOLVA: kulcsanyag ($F). Privát kulcs, tanúsítvány vagy keystore nem születik és nem módosul agentből." ;;
esac

case "$F" in
  */vendor/*|*/node_modules/*|*/.git/*|*/storage/framework/*|*/public/build/*|*/dist/*|*/.venv/*)
    deny "BLOKKOLVA: generált vagy külső könyvtár ($F). Ezt nem szerkesztjük kézzel — a forrást javítsd." ;;
esac

# Shared packages may only be edited from inside their own repo.
for PKG in venture-design venture-ui venture-sdk venture-crypto-core venture-kms; do
  case "$F" in
    */$PKG/*)
      case "$PD" in
        */$PKG|*/$PKG/*) : ;;
        *) deny "BLOKKOLVA: a(z) $PKG megosztott csomag app-repóból nem szerkeszthető. Ez külön repó, saját review-val. Jelentsd, milyen változás kellene benne (token, komponens, primitív), és a tulajdonos ott nyit rá branchet." ;;
      esac ;;
  esac
done
exit 0
