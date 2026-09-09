#!/usr/bin/env bash
set -euo pipefail

REPO="${1:-}"
if [ -z "$REPO" ]; then
  echo "Használat: ./bootstrap-ventpay.sh <repo-útvonal>"
  echo "Példa:     ./bootstrap-ventpay.sh ~/Developer/venture/ventpay"
  exit 1
fi

REPO="${REPO/#\~/$HOME}"
mkdir -p "$REPO"
cd "$REPO"

TAB=$'\t'

MODULES="Platform Identity Customers Catalog Subscriptions Metering Billing Tax Payments Invoicing Ledger Dunning Fx Entitlements Webhooks Reporting Admin"

echo "==> Könyvtárszerkezet"

for M in $MODULES; do
  mkdir -p "app/Modules/$M/Domain/Contracts"
  mkdir -p "app/Modules/$M/Application"
  mkdir -p "app/Modules/$M/Infrastructure"
  mkdir -p "app/Modules/$M/Http/Controllers"
  mkdir -p "app/Modules/$M/Providers"
done

mkdir -p app/Modules/Platform/Domain/Money
mkdir -p app/Modules/Payments/Infrastructure/Stripe
mkdir -p app/Modules/Payments/Infrastructure/Null
mkdir -p app/Modules/Invoicing/Infrastructure/SzamlazzHu
mkdir -p app/Modules/Invoicing/Infrastructure/Null
mkdir -p app/Modules/Fx/Infrastructure/Mnb
mkdir -p app/Modules/Fx/Infrastructure/Null

mkdir -p bootstrap config database/migrations database/seeders public routes resources/js resources/css storage
mkdir -p docker/caddy docker/php scripts
mkdir -p docs/adr docs/openapi
mkdir -p tests/Feature tests/Unit tests/Contract tests/Golden/fixtures tests/E2E
mkdir -p .claude/rules .claude/work .github/workflows

echo "==> Modul README-k"

for M in $MODULES; do
  cat > "app/Modules/$M/README.md" <<EOF
# $M modul

**Felelősség:** lásd \`docs/ventpay-specifikacio.md\` 5. fejezet.

## Határok

- Kifelé csak \`Domain/Contracts\` interfészen, domain eventen vagy Query objektumon keresztül.
- Más modul \`Application\` vagy \`Infrastructure\` névtere **nem importálható**.
- A \`Domain\` réteg semmit nem importál kifelé.

## Rétegek

\`\`\`
Http → Application → Domain ← Infrastructure
\`\`\`

## Amit ez a modul soha nem tesz

- e-mailt küld (ventMail) · fájlt tárol (ventVault) · identitást kezel (ventSSO)
- floattal számol pénzt
- idempotencia-kulcs nélkül állapotot ír
EOF
done

echo "==> CLAUDE.md"

cat > CLAUDE.md <<'EOF'
# ventPay — CLAUDE.md

Előfizetés- és számlázási motor a teljes Venture családnak. **Nem** fizetési szolgáltató,
**nem** Stripe-klón: orchestrátor, ami gateway-eket és számlázókat rejt egy kontraktus mögé.

Részletes spec: `docs/ventpay-specifikacio.md`. Fázisterv: `docs/ventpay-fejlesztesi-terv.md`.
Hol tartunk: `PHASE.md`. Emberi kapuk: `HUMAN-QUEUE.md`.

## 1. Stack

Laravel 12 / PHP 8.3 modularizált monolit · Vue 3 + TS + Inertia · PostgreSQL 17 (RLS) ·
Redis + Horizon · Reverb · Meilisearch · Caddy · Docker Compose · Wasabi EU · Vultr EU.

## 2. Első körös integrációk

Gateway: **Stripe**. Invoicer: **Számlázz.hu Agent API**. FX: **MNB**.
Minden további szolgáltató = új adapter, soha nem core-változás.

## 3. Modulok

Platform · Identity · Customers · Catalog · Subscriptions · Metering · Billing · Tax ·
Payments · Invoicing · Ledger · Dunning · Fx · Entitlements · Webhooks · Reporting · Admin

Rétegek: `Http → Application → Domain ← Infrastructure`.
Modulhatárt csak `Domain/Contracts`, domain event vagy Query keresztez.

## 4. A tizennégy tiltás (BLOCKING)

1. Float pénzen, bárhol — PHP-ban, JSON-ban, migrációban sem.
2. Kártyaadat bárhol — PAN, CVV, lejárat; logban és hibaüzenetben sem.
3. Állapotváltoztató művelet idempotencia-kulcs nélkül.
4. A webhook payload igazságként kezelése — csak trigger, a PSP-t vissza kell kérdezni.
5. Ledger sor módosítása vagy törlése — javítás csak ellentételező tétellel.
6. Fiskális sorszám generálása vagy közvetlen NAV-hívás.
7. PSP-specifikus mező a publikus API-ban vagy a fogyasztó appban.
8. ventSSO / ventMail / ventVault funkció újraimplementálása.
9. Éles kapcsoló billentése emberi jóváhagyás nélkül.
10. Modulhatár átlépése.
11. Adókulcs kódba égetése.
12. Nyers IP tárolása — csak országkód.
13. Titok a repóban.
14. Aranyminta-fixture módosítása a kódhoz igazítva, külön review nélkül.

## 5. Pénz

`Money` value object: `amount_minor` (int) + `currency`. Nincs float konstruktor.
HUF kitevő **0**, EUR/USD/GBP **2**. Allokáció largest remainder módszerrel; a részek
összege bitre egyenlő az egésszel. Egy összeg életében **egy** kerekítés van.

A Stripe HUF-kezelési sajátossága kizárólag a Stripe adapter felelőssége — a domain nem tud róla.

## 6. Éles kapcsolók

`PAYMENTS_LIVE` · `INVOICING_LIVE` · `FX_LIVE` · `LEDGER_AUTHORITATIVE` · `VENTVAULT_ENABLED` ·
`VENTMAIL_ENABLED` — mind alapértelmezés **false**. Null driverrel a teljes rendszer felépül
és a teljes tesztkészlet lefut **nulla hitelesítő adattal**. Kapcsolót kódból billenteni tilos.

## 7. Külső függőségek, amiket nem építünk újra

| Képesség | Gazda | Amíg nem él |
|---|---|---|
| identitás | ventSSO | nincs kerülőút, ez él |
| e-mail | ventMail | `log + TODO: ventMail` |
| fájl | ventVault | lokális disk + `TODO: ventVault` |
| consent | ventCookie | csak a marketing oldalon releváns |

## 8. Tesztelés

Pest. „Teszt előbb" mindig. Pénzt számoló kódra **property-based** teszt kötelező.
Ledger-leképzésre **aranyminta-fixture** (`tests/Golden/`). Modulhatár és float-tilalom
szerződéses teszttel őrizve (`tests/Contract/`). Külső hívás tesztben tilos
(`Http::preventStrayRequests`).

Fedettség: ≥ 85%, a `Ledger`/`Payments`/`Tax`/`Invoicing`/`Metering` modulokban ≥ 95%.

## 9. Review

`make check` → coderabbit → aikido + nightvision → pénzügyi logikánál pr-review-toolkit
+ **második biztonsági reviewer**. PR-only, **auto-merge soha**.

## 10. Agentek

A `venture-kit` plugin szállítja őket. **Ne generálj agentet, skillt vagy hookot ebbe a repóba.**
Pénzügyi modul érintésekor a `venture-security` kötelező második reviewer.
Publikus API érintésekor a `venture-contract-guard` fut (OpenAPI ↔ `@venture/sdk` szinkron,
PSP-szivárgás, float-keresés).

## 11. Frontend

Kizárólag `@venture/design` tokenek és `@venture/ui` komponensek. Hardcode-olt szín, spacing
vagy font nincs. Hiányzó komponenst **jelenteni** kell, nem lokálisan legyártani.
Pénzt a frontend nem számol — minden összeg a backendtől jön, formázva is.

## 12. Dev környezet

`dev.ventpay.app` — noindex + Basic Auth, Caddyn kikényszerítve. Titok kizárólag env-ből.
EOF

echo "==> PHASE.md"

cat > PHASE.md <<'EOF'
# PHASE.md — ventPay élő fázistracker

**Aktuális fázis:** M0 — Alap
**Aktuális packet:** M0.1 — Repo, konténerek, csontváz
**Track:** nincs (M0 kemény blokkoló, egy szálon fut)

---

## Hol tartunk

| Fázis | Állapot | Tag |
|---|---|---|
| M0 — Alap | 🟡 folyamatban | — |
| M1 — Katalógus + előfizetés (Track A) | ⬜ blokkolva M0-n | — |
| M2 — Stripe (Track B) | ⬜ blokkolva M0-n | — |
| M3 — Adó + FX + Számlázz.hu (Track C) | ⬜ blokkolva M0-n | — |
| M4 — Ledger, dunning, entitlement, token | ⬜ | — |
| M5 — Admin UI, reporting, SDK | ⬜ | — |
| M6 — Család-integráció, v2 előkészítés | ⬜ | — |

## Az aktuális fázis Definition of Done-ja

- [ ] `make init` tiszta gépen, nulla titokkal végigfut
- [ ] `make check` zöld
- [ ] a teljes tesztkészlet zöld **üres `.env`-vel is**
- [ ] RLS bizonyítottan zár nyers SQL-re
- [ ] a Money property-based tesztek zöldek
- [ ] a ledger DB-szinten kényszeríti a kiegyenlítettséget és az append-only-t
- [ ] `HUMAN-QUEUE.md` tartalmazza a 9 emberi kaput
- [ ] CI zöld, titok-szkenner zöld
- [ ] `main` zöld, `m0` tag

## Emlékeztető a session elején

Az M0 lezárása előtt **nincs párhuzamos track**. A `--track` argumentum ilyenkor hibát ad.
EOF

echo "==> BACKLOG.md"

cat > BACKLOG.md <<'EOF'
# BACKLOG.md — ventPay packetek

Állapotjelölés: ⬜ nyitott · 🟡 folyamatban · ✅ kész · 🔒 emberi kapun blokkolva

## M0 — Alap (blokkoló, track nélkül)

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M0.1 | Repo, konténerek, csontváz | `feat/m0-skeleton` | ⬜ |
| M0.2 | Tenancy + RLS + ventSSO identitás | `feat/m0-identity` | ⬜ |
| M0.3 | Money kernel | `feat/m0-money` | ⬜ |
| M0.4 | Idempotencia, audit, outbox | `feat/m0-kernel` | ⬜ |
| M0.5 | Ledger csontváz | `feat/m0-ledger` | ⬜ |
| M0.6 | Null driverek, konfiguráció, CI kapuk | `feat/m0-null-drivers` | ⬜ |

## M1 — Katalógus és előfizetés-motor (Track A)

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M1.1 | Katalógus | `feat/m1-catalog` | ⬜ |
| M1.2 | Ügyfél és előfizetés | `feat/m1-subscriptions` | ⬜ |
| M1.3 | Arányosítás és preview | `feat/m1-proration` | ⬜ |
| M1.4 | Számlázási futás és billing_document | `feat/m1-billing-run` | ⬜ |

## M2 — Stripe (Track B)

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M2.1 | Gateway absztrakció és Stripe adapter | `feat/m2-stripe-adapter` | ⬜ |
| M2.2 | Payment intent, SCA, MIT | `feat/m2-payment-flow` | ⬜ |
| M2.3 | Webhook fogadás | `feat/m2-webhook-ingest` | ⬜ |
| M2.4 | Rekonciliáció | `feat/m2-reconciliation` | ⬜ |

## M3 — Adó, FX, fiskális számlázás (Track C)

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M3.1 | MNB FX | `feat/m3-fx` | ⬜ |
| M3.2 | Adómeghatározás | `feat/m3-tax` | ⬜ |
| M3.3 | Számlázz.hu invoicer | `feat/m3-invoicing` | ⬜ |

## M4 — Összefutás

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M4.1 | Ledger leképzések + aranyminta | `feat/m4-ledger-mapping` | ⬜ |
| M4.2 | Dunning | `feat/m4-dunning` | ⬜ |
| M4.3 | Entitlement | `feat/m4-entitlements` | ⬜ |
| M4.4 | Token | `feat/m4-tokens` | ⬜ |

## M5 — Admin, reporting, SDK

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M5.1 | Admin SPA + money rail | `feat/m5-admin` | ⬜ |
| M5.2 | ventOS reporting API + SDK | `feat/m5-reporting` | ⬜ |

## M6 — Család-integráció és v2 előkészítés

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M6.1 | ventSign token-integráció | `feat/m6-ventsign` | ⬜ |
| M6.2 | ventCookie előfizetés | `feat/m6-ventcookie` | ⬜ |
| M6.3 | ventStudio / ventURL / ventDocs | `feat/m6-family` | ⬜ |
| M6.4 | ventMail élesítés | `feat/m6-ventmail` | ⬜ |
| M6.5 | ventVault archiválás | `feat/m6-ventvault` | ⬜ |
| M6.6 | Második gateway adapter | `feat/m6-second-gateway` | ⬜ |
| M6.7 | Integrációs wizard (nem élesítve) | `feat/m6-wizard` | ⬜ |
| M6.8 | v2 csontváz: KYC, payout | `feat/m6-v2-stubs` | ⬜ |
EOF

echo "==> HUMAN-QUEUE.md"

cat > HUMAN-QUEUE.md <<'EOF'
# HUMAN-QUEUE.md — amit nem gép csinál

A runner ezeket a tételeket **soha nem lépi át és soha nem zárja le**. A rendszer Null driverrel
teljesen működik nélkülük; ezek az élesítés feltételei.

Állapot: ⬜ nyitott · 🟡 folyamatban · ✅ kész

| # | Tétel | Blokkolja | Állapot |
|---|---|---|---|
| 1 | **Számlatükör jóváhagyása könyvelővel** — a spec 14.2 táblája és a leképzések átnézése | `LEDGER_AUTHORITATIVE=true` | ⬜ |
| 2 | **Stripe fiók + éles kulcsok**, a HUF összegkezelési szabály ellenőrzése a hatályos doksiban | `PAYMENTS_LIVE=true` | ⬜ |
| 3 | **Számlázz.hu agent kulcs**, számlaszám-tartomány, teljesítési dátum konvenció, Agent API mezőnév- és hibakód-ellenőrzés | `INVOICING_LIVE=true` | ⬜ |
| 4 | **Adótanácsadói megerősítés:** OSS-regisztráció, MNB árfolyamválasztás bejelentése, fordított adózás számlaszövege, számlaszöveg-követelmények | M3 élesítés | ⬜ |
| 5 | **MNB árfolyam-szolgáltatás** hívási formájának ellenőrzése | `FX_LIVE=true` | ⬜ |
| 6 | **Adatkezelési tájékoztató** frissítése a spec 21.4 táblája alapján | v1 launch | ⬜ |
| 7 | **Dispute képviseleti folyamat** — ki válaszol, milyen bizonyítékkal, milyen határidőn belül | M2 élesítés | ⬜ |
| 8 | **Visszatérítési politika** — mikor sztornó, mikor helyesbítő, ki hagyja jóvá | M3 élesítés | ⬜ |
| 9 | **PCI SAQ-A önértékelés** kitöltése és évenkénti megújítása | v1 launch | ⬜ |

## Hosszú átfutású folyamatok — M0 alatt indítandók

Ezek hetekbe kerülnek, és nem a kód blokkolja őket. **Az M0 első napján indítsd.**

| Folyamat | Miért most |
|---|---|
| Stripe fiók verifikáció | üzleti dokumentumok, banki adatok, átfutás |
| Számlázz.hu előfizetés + Agent kulcs igénylés | adminisztratív átfutás |
| OSS-regisztráció megbeszélése az adótanácsadóval | jogi átfutás, negyedéves bevallási ciklus |
| MNB árfolyamválasztás bejelentése a NAV felé | adótanácsadói egyeztetés után |
| Könyvelői egyeztetés a számlatükörről | a #1 tétel előfeltétele |
EOF

echo "==> .claude/rules"

cat > .claude/rules/money.md <<'EOF'
---
paths: ["app/Modules/**", "database/migrations/**", "resources/js/**"]
---

# Pénzkezelési szabályok

- Pénz kizárólag `Money` value objecttel: `amount_minor` (int) + `currency`. **Float sehol.**
- Migrációban pénzoszlop `BIGINT` + külön `CHAR(3)` currency. `DECIMAL`, `FLOAT`, `REAL` tilos.
- JSON-ban `{ "amount_minor": 12700, "currency": "EUR" }`. Soha nem `"127.00"`.
- HUF kitevője **0**. Aki forintot fillérben tárol, kétszer téved.
- Allokáció largest remainder módszerrel; a részek összege bitre egyenlő az egésszel.
- Egy összeg életében **egy** kerekítés van. Köztes kerekítés tilos.
- Devizakonverzió kizárólag az `Fx` modulból, és mindig eltárolja a felhasznált `fx_rate_id`-t.
- Pénzt számoló kódra **property-based teszt kötelező**.
- A frontend pénzt nem számol. Minden összeg a backendtől jön, formázva is.
EOF

cat > .claude/rules/ledger.md <<'EOF'
---
paths: ["app/Modules/Ledger/**", "tests/Golden/**", "database/migrations/*ledger*"]
---

# Ledger szabályok

- **Append-only.** `journal_lines`-ra nincs UPDATE és DELETE. Javítás csak ellentételező
  tétellel, `reverses_entry_id` hivatkozással.
- A kiegyenlítettséget **adatbázis trigger** kényszeríti, nem alkalmazáslogika.
- Minden nem-HUF tételhez HUF ellenérték is könyvelődik, a felhasznált `fx_rate_id`-vel.
- A leképzés (domain esemény → tétel) **egy helyen** él: `LedgerMapper`. Szétszórni tilos.
- Kézi tétel csak négy szem elvvel: `created_by` ≠ `approved_by`.
- **Aranyminta-fixture** (`tests/Golden/fixtures/`) módosítása külön commit és külön review.
  Soha nem "igazítjuk a kódhoz".
- `LEDGER_AUTHORITATIVE=false` esetén a reporting API `"provisional": true` jelölést ad.
  A kapcsoló billentése emberi kapu (HUMAN-QUEUE #1).
- Ehhez a modulhoz tartozó PR-hoz **kötelező második biztonsági reviewer**.
EOF

cat > .claude/rules/payments.md <<'EOF'
---
paths: ["app/Modules/Payments/**", "app/Modules/Webhooks/**"]
---

# Fizetési szabályok

- **Kártyaadat sehol.** PAN, CVV, lejárat — logban, hibaüzenetben, exportban sem. SAQ-A.
- PSP-specifikus típus vagy mezőnév **kizárólag az adapterben**. A `Domain` nem tud a Stripe-ról.
- Minden kimenő gateway hívás idempotencia-kulcsot visz, ami a **belső művelet** azonosítójából
  származik. Véletlenszám tilos.
- Nem deklarált képesség hívása `UnsupportedCapability` kivétel. A core soha nem feltételez.
- **A webhook payload nem adatforrás.** Aláírás → nyers tárolás → azonnali 200 → aszinkron
  feldolgozás → **visszakérdezés a PSP-hez**. A visszakapott állapot az igaz.
- Fordított sorrendű események: régebbi objektum-verzió nem írhat felül újabbat.
- `authentication_required` MIT esetén **nincs néma retry** — on-session megerősítés kérése.
- `stolen_card` / `fraudulent` esetén **nulla retry**, a fizetési mód azonnal leválasztva.
- **Nyers IP sehol** — csak országkód, a mandátumon és a bizonyítékokon is.
- Refund soha nem haladhatja meg a fizetés összegét.
- `PAYMENTS_LIVE=false` esetén az éles gateway feloldása kivétel.
EOF

cat > .claude/rules/tax.md <<'EOF'
---
paths: ["app/Modules/Tax/**", "app/Modules/Billing/**"]
---

# Adószabályok

- Ez mérnöki keret, **nem adótanács**. A szabálykészlet **adatvezérelt** — a szabály
  módosítása konfiguráció, nem kódváltozás.
- Adókulcsot **kódba égetni tilos**. `tax_rates` tábla, érvényességi ablakkal.
  Kulcsváltozás = új sor, soha nem UPDATE.
- A bizonylat a konkrét `tax_rate_id`-t tárolja, nem a százalékot.
- Az adómeghatározás a `draft → open` átmenetkor fut és **rögzül**. Open dokumentumon
  utólag újraszámolni tilos.
- B2C esetén **két, egymásnak nem ellentmondó bizonyíték** kell. Ellentmondás esetén a
  dokumentum nem véglegesíthető automatikusan — emberi elbírálás. „A legvalószínűbb" nem válasz.
- Bizonyíték között **nyers IP nincs**, csak országkód.
- VIES eredmény bizonyítékként rögzül. Kimaradás esetén a `VIES_CACHE_DAYS`-en belüli utolsó
  sikeres ellenőrzés használható; azon túl B2C-ként vagy emberi elbírálásra.
- Devizás bizonylaton a HUF ÁFA-érték a **teljesítés napi** MNB árfolyammal.
EOF

cat > .claude/rules/invoicing.md <<'EOF'
---
paths: ["app/Modules/Invoicing/**"]
---

# Fiskális számlázási szabályok

- A ventPay **nem oszt fiskális sorszámot** és **nem hív NAV-ot közvetlenül**. Ez az invoicer dolga.
- `billing_document` = belső számlázási dokumentum. `fiscal_document` = az invoicer bizonylata.
  A kettőt összekeverni jogi kockázat.
- **Tenantonként pontosan egy aktív invoicer**, részleges unique indexszel kikényszerítve.
- A fiskális kiállítás **soha nem blokkolja a fizetést**, és fordítva. Külön életciklus,
  külön retry.
- Minden kísérlet `fiscal_document_attempts` sort ír: payload hash, válasz, hibakód, időpont.
- Teljes visszatérítés → **sztornó**. Részleges vagy adatjavítás → **helyesbítő**.
  A döntés egy helyen él, tesztelve.
- A szolgáltató XML-je, mezőnevei és hibakódjai **kizárólag az adapterben**.
- PDF a ventVaultba (`VENTVAULT_ENABLED`), különben lokálisan `TODO: ventVault` jelöléssel.
- `INVOICING_LIVE=false` esetén NullInvoicer, `NULL-INV-` előtagú sorszámmal.
EOF

cat > .claude/rules/database.md <<'EOF'
---
paths: ["database/**", "app/Modules/*/Infrastructure/**"]
---

# Adatbázis-szabályok

- PostgreSQL 17. Multi-tenant izoláció **Row Level Security**-vel, adatbázis szinten.
  Alkalmazásszintű `where tenant_id = ?` önmagában **nem elég**.
- Az alkalmazás DB role-jának **nincs BYPASSRLS** joga.
- Zero-downtime minta: add column nullable → backfill → constraint.
- **Destruktív migráció** (`drop column`, `drop table`) review nélkül nem mehet.
- Minden migrációnak működő `down()`-ja van; `migrate:refresh` zöld.
- Append-only táblák (`journal_lines`, `audit_logs`, `gateway_events`) grant-tel védve,
  nem alkalmazáslogikával.
- Kötelező unique kényszerek: `(gateway_account_id, external_event_id)` ·
  `consumption_key` · `(subscription_id, period_start)` · `(tenant_id, idempotency_key, endpoint)`.
- Minden időbélyeg `TIMESTAMPTZ`, UTC-ben tárolva.
- Pénzoszlop `BIGINT` + `CHAR(3)` currency. `DECIMAL`/`FLOAT`/`REAL` pénzre tilos.
EOF

cat > .claude/rules/api.md <<'EOF'
---
paths: ["app/Modules/*/Http/**", "routes/**", "docs/openapi/**"]
---

# API szabályok

- Verziózás útvonalban (`/v1`). A `/v1`-en belüli breaking change **BLOCKING**.
- Minden állapotváltoztató kérés `Idempotency-Key` fejlécet **követel meg** (400 nélküle).
  Ismétlés bitre azonos válasz + `Idempotent-Replay: true`.
- Ugyanaz a kulcs eltérő body-val → 422, nem néma felülírás.
- Hibaformátum RFC 7807 `application/problem+json`, `trace_id`-vel.
- Lapozás **cursor** alapú, soha nem offset.
- Rate limit minden végponton, tenantonként és IP-nként.
- **PSP-specifikus mező nem szivároghat ki** a publikus API-ba.
- IDOR: idegen tenant azonosítójára **404**, nem 403 — a létezés ténye is információ.
- Az OpenAPI (`docs/openapi/ventpay-v1.yaml`) és a `@venture/sdk` szinkronját szerződéses
  teszt őrzi.
- A `preview` végpont ugyanazt a kalkulátort hívja, mint a valós számlázás. Külön "preview"
  kalkulátort írni tilos.
EOF

cat > .claude/rules/tokens.md <<'EOF'
---
paths: ["app/Modules/Metering/**"]
---

# Token- és használatmérési szabályok

- Fogyasztás **kizárólag `consumption_key`-jel**, ami unique. Ugyanaz a kulcs kétszer nem von
  le kétszer — párhuzamosan sem. Ez a modul legfontosabb szabálya.
- Az egyenleg **származtatott**: a tranzakciókból. Közvetlenül írni tilos.
- Negatív egyenleg alapból tiltott; overdraft csak explicit tenant-engedéllyel, limittel.
- Lejárat FIFO szerint; a ledgerben `2300 Token-kötelezettség` → `4200 Token bevétel`.
- A fel nem használt token **kötelezettség**, nem bevétel.
- `token.balance_low` a küszöb átlépésekor **egyszer**, nem minden fogyasztásnál.
EOF

cat > .claude/rules/frontend.md <<'EOF'
---
paths: ["resources/js/**", "resources/css/**"]
---

# Frontend szabályok

- Vue 3 + TypeScript + Inertia. Kizárólag `@venture/design` tokenek és `@venture/ui` komponensek.
- **Hardcode-olt szín, spacing, font tilos.** Hiányzó komponenst **jelenteni** kell,
  nem lokálisan legyártani.
- Pénzt a frontend **nem számol**. Minden összeg a backendtől jön, formázva is.
- A money rail állapota az előfizetés tényleges állapotából származik, nem külön logikából.
- `prefers-reduced-motion` esetén statikus állapotjelző. Mozgás **soha nem hordoz
  kizárólagos információt**.
- Titok soha nem olvasható vissza az admin felületen, csak cserélhető.
- Lokalizáció Vue I18n-nel, lazy-loaded csomagokkal. A bizonylat nyelve a **vevő** nyelve.
EOF

cat > .claude/rules/testing.md <<'EOF'
---
paths: ["tests/**"]
---

# Tesztelési szabályok

- „Teszt előbb" mindig: piros teszt → implementáció → zöld.
- Pénzt számoló kódra **property-based teszt kötelező** (allokáció, arányosítás, egyenleg).
- Ledger-leképzésre **aranyminta-fixture** (`tests/Golden/fixtures/`), bitre egyező elvárással.
- Külső hálózati hívás tesztben **tilos** — `Http::preventStrayRequests` globálisan.
- A teljes tesztkészletnek **üres `.env`-vel is zöldnek** kell lennie (Null driverek).
- Szerződéses tesztek: modulhatár, float-tilalom, OpenAPI ↔ SDK szinkron, „nincs fiskális
  sorszám-generálás", „nincs `users` tábla".
- Idempotencia-teszt minden állapotot író művelethez, párhuzamos esettel együtt.
- Fedettség: ≥ 85%, a pénzügyi modulokban ≥ 95%.
EOF

cat > .claude/venture.conf <<'EOF'
VENTURE_GATE=strict
VENTURE_TEST_CMD="make check"
VENTURE_GUARD_WRITE=on
VENTURE_FORMAT=on
VENTURE_REQUIRE_TESTS=on
EOF

echo "==> config/ventpay.php"

cat > config/ventpay.php <<'PHPEOF'
<?php

return [

    'live' => [
        'payments' => env('PAYMENTS_LIVE', false),
        'invoicing' => env('INVOICING_LIVE', false),
        'fx' => env('FX_LIVE', false),
        'ledger_authoritative' => env('LEDGER_AUTHORITATIVE', false),
    ],

    'family' => [
        'ventvault_enabled' => env('VENTVAULT_ENABLED', false),
        'ventmail_enabled' => env('VENTMAIL_ENABLED', false),
        'ventsso_issuer' => env('VENTSSO_ISSUER'),
    ],

    'money' => [
        'ledger_currency' => 'HUF',
        'rounding' => 'half_up',
        'exponents' => [
            'HUF' => 0,
            'JPY' => 0,
            'EUR' => 2,
            'USD' => 2,
            'GBP' => 2,
            'CHF' => 2,
        ],
    ],

    'fx' => [
        'provider' => env('FX_PROVIDER', 'null'),
        'max_stale_days' => env('FX_MAX_STALE_DAYS', 3),
        'fallback_enabled_default' => false,
    ],

    'tax' => [
        'vies_cache_days' => env('VIES_CACHE_DAYS', 30),
        'require_two_evidences' => true,
    ],

    'entitlements' => [
        'grace_hours' => env('ENTITLEMENT_GRACE_HOURS', 24),
        'cache_ttl' => 300,
    ],

    'dunning' => [
        'schedule_days' => [1, 3, 5, 7],
        'readonly_after_days' => 14,
        'cancel_after_days' => 30,
        'business_hours_only' => true,
    ],

    'tokens' => [
        'allow_overdraft' => false,
        'low_balance_threshold' => 50,
    ],

    'retention' => [
        'fiscal_years' => 8,
        'gateway_events_months' => 24,
        'webhook_log_days' => 90,
        'entitlement_snapshot_months' => 24,
    ],

    'idempotency' => [
        'ttl_hours' => 24,
    ],

];
PHPEOF

echo "==> Szerződéses tesztek"

cat > tests/Contract/ModuleBoundariesTest.php <<'PHPEOF'
<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

$modules = [
    'Platform', 'Identity', 'Customers', 'Catalog', 'Subscriptions', 'Metering',
    'Billing', 'Tax', 'Payments', 'Invoicing', 'Ledger', 'Dunning', 'Fx',
    'Entitlements', 'Webhooks', 'Reporting', 'Admin',
];

it('nem lép át modulhatárt Application vagy Infrastructure névtéren', function () use ($modules) {
    $violations = [];

    foreach ($modules as $module) {
        $path = base_path("app/Modules/{$module}");

        if (! is_dir($path)) {
            continue;
        }

        $finder = (new Finder())->files()->in($path)->name('*.php');

        foreach ($finder as $file) {
            $contents = $file->getContents();

            foreach ($modules as $other) {
                if ($other === $module) {
                    continue;
                }

                foreach (['Application', 'Infrastructure'] as $layer) {
                    $needle = "App\\Modules\\{$other}\\{$layer}";

                    if (str_contains($contents, $needle)) {
                        $violations[] = "{$module}: {$file->getRelativePathname()} → {$needle}";
                    }
                }
            }
        }
    }

    expect($violations)->toBe([]);
});

it('a Domain réteg nem importál Infrastructure vagy Http névteret', function () use ($modules) {
    $violations = [];

    foreach ($modules as $module) {
        $path = base_path("app/Modules/{$module}/Domain");

        if (! is_dir($path)) {
            continue;
        }

        $finder = (new Finder())->files()->in($path)->name('*.php');

        foreach ($finder as $file) {
            $contents = $file->getContents();

            foreach (['Infrastructure', 'Http'] as $layer) {
                if (str_contains($contents, "\\{$layer}\\")) {
                    $violations[] = "{$module}/Domain: {$file->getRelativePathname()} → {$layer}";
                }
            }
        }
    }

    expect($violations)->toBe([]);
});
PHPEOF

cat > tests/Contract/NoFloatMoneyTest.php <<'PHPEOF'
<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('nem használ lebegőpontos oszloptípust pénzre a migrációkban', function () {
    $violations = [];
    $finder = (new Finder())->files()->in(base_path('database/migrations'))->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        foreach (['->decimal(', '->float(', '->double(', '->unsignedDecimal('] as $needle) {
            if (str_contains($contents, $needle)) {
                $violations[] = "{$file->getRelativePathname()} → {$needle}";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('nem használ float típusjelölést pénzt kezelő osztályokban', function () {
    $violations = [];
    $finder = (new Finder())->files()->in(base_path('app/Modules'))->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        if (! str_contains($contents, 'Money')) {
            continue;
        }

        foreach (['float $', ': float', 'floatval(', '(float)'] as $needle) {
            if (str_contains($contents, $needle)) {
                $violations[] = "{$file->getRelativePathname()} → {$needle}";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('nem tartalmaz saját users táblát vagy jelszó oszlopot', function () {
    $violations = [];
    $finder = (new Finder())->files()->in(base_path('database/migrations'))->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        foreach (["create('users'", "'password'", '->password('] as $needle) {
            if (str_contains($contents, $needle)) {
                $violations[] = "{$file->getRelativePathname()} → {$needle}";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('nem generál fiskális sorszámot', function () {
    $violations = [];
    $finder = (new Finder())->files()->in(base_path('app/Modules'))->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        foreach (['generateInvoiceNumber', 'nextInvoiceNumber', 'fiscal_number_sequence'] as $needle) {
            if (str_contains($contents, $needle)) {
                $violations[] = "{$file->getRelativePathname()} → {$needle}";
            }
        }
    }

    expect($violations)->toBe([]);
});
PHPEOF

cat > tests/Golden/fixtures/README.md <<'EOF'
# Aranyminta (golden ledger) fixture-ök

Minden fájl egy teljes forgatókönyv: bemenő domain események sorozata → az elvárt
`journal_lines` halmaz, **bitre**.

## Szabály

Ezeket a fájlokat **soha nem igazítjuk a kódhoz**. Ha a teszt piros, alapértelmezésben a kód
hibás. Ha valóban a fixture téves, az **külön commit, külön review, indoklással**.

## Kötelező forgatókönyvek (M4.1)

1. `01-subscription-huf.json` — előfizetés indul, fizet, számla kiállítva (HUF)
2. `02-subscription-eur.json` — ugyanez EUR-ban, HUF normalizálással
3. `03-reverse-charge.json` — B2B fordított adózás, 0% ÁFA
4. `04-plan-change-proration.json` — plan-váltás arányosítással
5. `05-partial-refund.json` — részleges refund + helyesbítő
6. `06-full-refund.json` — teljes refund + sztornó
7. `07-dispute-lost.json` — chargeback elveszítve, díjjal
8. `08-token-purchase-consume.json` — token-csomag vásárlás, majd fogyasztás
9. `09-token-expiry.json` — token lejárat
10. `10-uncollectible.json` — dunning kimerül, leírás
EOF

echo "==> Docker, Caddy, Makefile"

cat > docker-compose.yml <<'YAMLEOF'
services:

  app:
    build:
      context: .
      dockerfile: docker/php/Dockerfile
    volumes:
      - .:/var/www/html
    depends_on:
      - postgres
      - redis
    environment:
      - APP_ENV=local

  horizon:
    build:
      context: .
      dockerfile: docker/php/Dockerfile
    command: php artisan horizon
    volumes:
      - .:/var/www/html
    depends_on:
      - app
      - redis

  postgres:
    image: postgres:17-alpine
    environment:
      POSTGRES_DB: ventpay
      POSTGRES_USER: ventpay
      POSTGRES_PASSWORD: ventpay
    volumes:
      - pgdata:/var/lib/postgresql/data
    ports:
      - "5433:5432"

  redis:
    image: redis:7-alpine
    volumes:
      - redisdata:/data

  meilisearch:
    image: getmeili/meilisearch:v1.9
    environment:
      MEILI_ENV: development
    volumes:
      - meilidata:/meili_data

  caddy:
    image: caddy:2-alpine
    ports:
      - "8080:80"
    volumes:
      - ./docker/caddy/Caddyfile:/etc/caddy/Caddyfile
      - .:/var/www/html
    depends_on:
      - app

volumes:
  pgdata:
  redisdata:
  meilidata:
YAMLEOF

cat > docker/caddy/Caddyfile <<'EOF'
:80 {
	root * /var/www/html/public
	php_fastcgi app:9000
	file_server
	encode gzip

	header {
		X-Robots-Tag "noindex, nofollow"
		X-Content-Type-Options "nosniff"
		X-Frame-Options "DENY"
		Referrer-Policy "strict-origin-when-cross-origin"
	}
}
EOF

cat > Makefile <<EOF
.PHONY: help init up down check test lint stan fresh openapi human

help:
${TAB}@echo "init    - első indítás tiszta gépen"
${TAB}@echo "up      - konténerek indítása"
${TAB}@echo "down    - konténerek leállítása"
${TAB}@echo "check   - lint + stan + test (a commit-kapu ezt futtatja)"
${TAB}@echo "test    - Pest tesztek"
${TAB}@echo "fresh   - migrate:fresh --seed"
${TAB}@echo "human   - a nyitott emberi kapuk listája"

init:
${TAB}composer install
${TAB}cp -n .env.example .env || true
${TAB}docker compose up -d
${TAB}php artisan key:generate
${TAB}php artisan migrate --seed
${TAB}npm install

up:
${TAB}docker compose up -d

down:
${TAB}docker compose down

check: lint stan test

lint:
${TAB}./vendor/bin/pint --test

stan:
${TAB}./vendor/bin/phpstan analyse --memory-limit=1G

test:
${TAB}./vendor/bin/pest --parallel

fresh:
${TAB}php artisan migrate:fresh --seed

openapi:
${TAB}npx @redocly/cli lint docs/openapi/ventpay-v1.yaml

human:
${TAB}@grep -n "⬜" HUMAN-QUEUE.md || echo "Nincs nyitott emberi kapu."
EOF

echo "==> CI"

cat > .github/workflows/ci.yml <<'YAMLEOF'
name: CI

on:
  pull_request:
  push:
    branches: [main]

jobs:

  quality:
    runs-on: ubuntu-latest
    services:
      postgres:
        image: postgres:17
        env:
          POSTGRES_DB: ventpay
          POSTGRES_USER: ventpay
          POSTGRES_PASSWORD: ventpay
        options: >-
          --health-cmd pg_isready --health-interval 10s --health-timeout 5s --health-retries 5
        ports:
          - 5432:5432
      redis:
        image: redis:7
        ports:
          - 6379:6379

    steps:
      - uses: actions/checkout@v4

      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.3'
          coverage: xdebug

      - run: composer install --prefer-dist --no-progress

      - name: Pint
        run: ./vendor/bin/pint --test

      - name: Larastan
        run: ./vendor/bin/phpstan analyse --memory-limit=1G

      - name: Pest
        run: ./vendor/bin/pest --parallel --coverage --min=85

  no-secrets-required:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.3'
      - run: composer install --prefer-dist --no-progress
      - name: Teljes tesztkészlet nulla hitelesítő adattal
        run: |
          cp .env.example .env
          php artisan key:generate
          ./vendor/bin/pest --parallel

  secret-scan:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - name: Titok- és kártyaszám-minta keresés
        run: |
          ! grep -rInE '(sk_live_|rk_live_|pk_live_|szamlaagentkulcs=[A-Za-z0-9]{6,})' \
            --include='*.php' --include='*.ts' --include='*.vue' --include='*.yml' . 
          ! grep -rInE '\b(4[0-9]{12}(?:[0-9]{3})?|5[1-5][0-9]{14})\b' \
            --include='*.php' --include='*.ts' --include='*.vue' .
YAMLEOF

echo "==> .env.example, .gitignore, ADR, OpenAPI"

cat > .env.example <<'EOF'
APP_NAME=ventPay
APP_ENV=local
APP_KEY=
APP_DEBUG=true
APP_URL=http://localhost:8080

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5433
DB_DATABASE=ventpay
DB_USERNAME=ventpay
DB_PASSWORD=ventpay

REDIS_HOST=127.0.0.1
QUEUE_CONNECTION=redis
CACHE_STORE=redis

PAYMENTS_LIVE=false
INVOICING_LIVE=false
FX_LIVE=false
LEDGER_AUTHORITATIVE=false
VENTVAULT_ENABLED=false
VENTMAIL_ENABLED=false

VENTSSO_ISSUER=
VENTSSO_CLIENT_ID=
VENTSSO_CLIENT_SECRET=

FX_PROVIDER=null
FX_MAX_STALE_DAYS=3
VIES_CACHE_DAYS=30
ENTITLEMENT_GRACE_HOURS=24

STRIPE_SECRET=
STRIPE_WEBHOOK_SECRET=
SZAMLAZZ_AGENT_KEY=
EOF

cat > .gitignore <<'EOF'
/vendor
/node_modules
/public/build
/public/hot
/storage/*.key
/storage/framework
/storage/logs
.env
.env.backup
.phpunit.result.cache
.DS_Store
/.claude/work
EOF

cat > docs/adr/0001-orchestrator-not-processor.md <<'EOF'
# ADR 0001 — A ventPay orchestrátor, nem fizetési szolgáltató

**Státusz:** elfogadva · **Dátum:** 2026-09-09

## Kontextus

A család minden SaaS-a fizetést és számlázást igényel. Két út volt: minden app saját
integrációt épít, vagy egyetlen szolgáltatás birtokolja a képességet.

## Döntés

Egyetlen szolgáltatás, ami **orchestrátorként** működik: a pénz a merchant saját PSP-fiókjába
folyik, a ventPay nem tart pénzt, kártyaadatot nem lát (SAQ-A), fiskális sorszámot nem oszt.
A ventPay a **jelentést** adja hozzá: előfizetés-életciklus, adómeghatározás, dunning,
entitlement, kettős könyvvitel.

## Következmények

- v1-ben nincs KYC és nincs payout — ezek a facilitator mód (v2) részei.
- A séma, a ledger és a KYC modul **már most** feltételezi a v2-t, hogy az ne migráció legyen.
- A `billing_document` és a `fiscal_document` szigorúan elkülönül.
EOF

cat > docs/adr/0002-fixed-currency-catalogs.md <<'EOF'
# ADR 0002 — Fix per-deviza katalógus, MNB fallbackkel

**Státusz:** elfogadva, felülírható · **Dátum:** 2026-09-09

## Kontextus

Két lehetőség: minden devizára külön, kézzel karbantartott ár, vagy egy alap-ár automatikus
MNB-konverziója.

## Döntés

**A fix per-deviza katalógus az elsődleges.** Az ügyfél kerek, marketingelt árat lát, ami nem
mozog az árfolyammal. Ha egy devizára nincs explicit ár, és a tenanton be van kapcsolva a
`fx_fallback_enabled` (alap: **false**), a rendszer MNB-vel származtat, **eltárolja** az árat,
és nem számol újra kérésenként. Futó előfizetés árát árfolyammozgás soha nem változtatja meg.

## Következmények

- Több katalógus-karbantartás, cserébe kiszámítható ár és kevesebb támogatási teher.
- Az MNB árfolyam továbbra is kell: a HUF ÁFA-átszámításhoz és a ledger normalizálásához.
- Felülírható döntés: ha a devizák száma elszalad, a fallback bekapcsolása egy flag.
EOF

cat > docs/openapi/ventpay-v1.yaml <<'YAMLEOF'
openapi: 3.1.0
info:
  title: ventPay API
  version: 1.0.0
  description: >
    Előfizetés- és számlázási motor. Minden állapotváltoztató kérés Idempotency-Key fejlécet
    követel meg. A hibaformátum RFC 7807. A lapozás cursor alapú.
servers:
  - url: https://ventpay.app/v1
paths:
  /entitlements:
    get:
      summary: Jogosultságok lekérdezése
      operationId: getEntitlements
      responses:
        '200':
          description: OK
components:
  schemas:
    Money:
      type: object
      required: [amount_minor, currency]
      properties:
        amount_minor:
          type: integer
          format: int64
        currency:
          type: string
          minLength: 3
          maxLength: 3
YAMLEOF

echo "==> Éjszakai runner"

cat > scripts/nightly-runner.sh <<'RUNNEREOF'
#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

TRACK=""
ROUND=""
DRY_RUN=0

while [ $# -gt 0 ]; do
  case "$1" in
    --track) TRACK="$2"; shift 2 ;;
    --round) ROUND="$2"; shift 2 ;;
    --dry-run) DRY_RUN=1; shift ;;
    *) echo "Ismeretlen argumentum: $1"; exit 1 ;;
  esac
done

M0_DONE=0
if git tag --list | grep -qx "m0"; then
  M0_DONE=1
fi

if [ -n "$TRACK" ] && [ "$M0_DONE" -eq 0 ]; then
  echo "HIBA: az M0 még nincs lezárva (nincs 'm0' tag). Párhuzamos track nem indítható."
  echo "Futtasd track nélkül; a runner az M0 packeteket veszi sorra."
  exit 1
fi

if [ -z "$TRACK" ]; then
  SCOPE="M0"
else
  case "$TRACK" in
    A) SCOPE="M1" ;;
    B) SCOPE="M2" ;;
    C) SCOPE="M3" ;;
    *) echo "Érvénytelen track: $TRACK (A, B vagy C)"; exit 1 ;;
  esac
fi

NEXT_PACKET="$(grep -E "^\| ${SCOPE}\." BACKLOG.md | grep "⬜" | head -n 1 || true)"

if [ -z "$NEXT_PACKET" ]; then
  echo "Nincs nyitott packet a(z) ${SCOPE} fázisban."
  exit 0
fi

PACKET_ID="$(echo "$NEXT_PACKET" | awk -F'|' '{print $2}' | xargs)"
PACKET_NAME="$(echo "$NEXT_PACKET" | awk -F'|' '{print $3}' | xargs)"
BRANCH="$(echo "$NEXT_PACKET" | awk -F'|' '{print $4}' | tr -d '`' | xargs)"

echo "Packet:  $PACKET_ID — $PACKET_NAME"
echo "Ág:      $BRANCH"
echo "Scope:   $SCOPE"
[ -n "$ROUND" ] && echo "Kör:     $ROUND"

if [ "$DRY_RUN" -eq 1 ]; then
  echo "(dry-run: nem történik változtatás)"
  exit 0
fi

SCOPE_LC="$(echo "$SCOPE" | tr '[:upper:]' '[:lower:]')"
WORKTREE="../ventpay-${SCOPE_LC}-$(echo "$BRANCH" | tr '/' '-')"

if [ ! -d "$WORKTREE" ]; then
  git worktree add -b "$BRANCH" "$WORKTREE" main
fi

cd "$WORKTREE"

PROMPT="Olvasd el a CLAUDE.md-t, a docs/ventpay-fejlesztesi-terv.md ${PACKET_ID} packetjét,
és a hivatkozott spec-fejezeteket. Hajtsd végre a packetet pontosan a leírt promptot követve:
teszt előbb, majd implementáció, majd 'make check'. Ne lépj át emberi kaput, ne billents
éles kapcsolót, ne módosíts aranyminta-fixture-t. Írj PLAN-t először."

claude --dangerously-skip-permissions -p "$PROMPT" || {
  echo "A packet futása hibával zárult. A worktree megmarad átnézésre: $WORKTREE"
  exit 1
}

if ! make check; then
  echo "make check piros. PR nem nyílik."
  exit 1
fi

git add -A
git commit -m "${PACKET_ID}: ${PACKET_NAME}" || echo "Nincs commitolandó változás."
git push -u origin "$BRANCH"
gh pr create --fill --base main --head "$BRANCH" || echo "A PR létrehozása kihagyva."

echo "Kész. Auto-merge NINCS — a PR emberi review-ra vár."
RUNNEREOF

chmod +x scripts/nightly-runner.sh

echo "==> Git"

if [ ! -d .git ]; then
  git init -q
  git add -A
  git commit -q -m "ventPay: repo skeleton, CLAUDE.md, rules, backlog, human queue" \
    || echo "(a commit kimaradt — állítsd be a git user.name / user.email értékét)"
fi

cat <<'EOF'

============================================================
  ventPay repo skeleton kész.
============================================================

Következő lépések:

  1. A venture-kit telepítése EXPLICIT repo-útvonallal:

       ~/Developer/venture/venture-kit/install.sh <ez-a-repo>

  2. A spec és a fejlesztési terv bemásolása:

       cp ventpay-specifikacio.md      <repo>/docs/
       cp ventpay-fejlesztesi-terv.md  <repo>/docs/

  3. Az M0 első packetjének indítása (track NÉLKÜL — M0 blokkoló):

       ./scripts/nightly-runner.sh --dry-run
       ./scripts/nightly-runner.sh

  4. A HUMAN-QUEUE.md hosszú átfutású tételeit MA indítsd el:
     Stripe fiók verifikáció · Számlázz.hu agent kulcs · adótanácsadó ·
     könyvelői egyeztetés a számlatükörről.

Amit a skeleton szándékosan NEM hoz: agent, skill, hook — azok a venture-kitből jönnek.
EOF
