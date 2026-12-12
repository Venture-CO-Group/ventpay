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
Payments · Invoicing · Ledger · Dunning · Fx · Entitlements · Webhooks · Reporting · Admin ·
Integrations

*(Az `Integrations` modul a tulajdonos 2026-10-01-i döntése: az önkiszolgáló integrációs wizard,
ADR 0003.)*

Rétegek: `Http → Application → Domain ← Infrastructure`.
Modulhatárt csak a másik modul **`Domain`** rétege keresztezi — szerződés, value object,
domain event, kivétel vagy Query. `Application`, `Infrastructure` és `Http` soha.
*(Tulajdonosi döntés, 2026-09-18, HUMAN-QUEUE #29: a korábbi `Domain/Contracts` szigorúbb
volt, mint amit bármi betartat, és a szigorítása négyszáznál több meglévő importot tett
volna szabálysértéssé — köztük a `Platform\Domain\Money`-t, amit minden modulnak néven
kell neveznie. A `ModuleBoundariesTest` ezt a mondatot méri.)*
*(Tulajdonosi döntés, 2026-12-11, HUMAN-QUEUE #158: a modulok közös HTTP-darabja, az RFC 7807
`Problem` és `ProblemRenderer`, a modulokon kívül él: `App\Http\Problem`. Így egyetlen modul sem
importálja másik modul `Http` rétegét, és a `ModuleBoundariesTest` a `Http` réteget is méri.)*

## 4. A tizennégy tiltás (BLOCKING)

1. Float pénzen, bárhol — PHP-ban, JSON-ban, migrációban sem.
2. Kártyaadat bárhol — PAN, CVV; logban és hibaüzenetben sem. *(Tulajdonosi döntés, 2026-10-14,
   UI v2 D1: a PSP visszakérdezett válaszából kapott **lejárati hó/év** a márka és az utolsó négy
   számjegy mellett tárolható és megjeleníthető — PAN nélkül nem kártyaadat, SAQ-A változatlan.
   Csak a PSP *visszakérdezett* objektumából, soha a bejövő webhook-payloadból (abból
   redaktáljuk); logba, hibaüzenetbe, auditba és a ventPay saját kimenő eseményeibe nem kerül.)*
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
`VENTMAIL_ENABLED` · `FACILITATOR_LIVE` · `WIZARD_ENABLED` · `CONNECT_LIVE` · `INVOICING_MERCHANT_LIVE` — mind alapértelmezés **false**. Null driverrel a teljes rendszer felépül
és a teljes tesztkészlet lefut **nulla hitelesítő adattal**. Kapcsolót kódból billenteni tilos.
*(A `CONNECT_LIVE` az ADR 0012 10. szerint, 2026-12-11: kikapcsolva az éles világ futásidőben 409-cel utasít el;
boot-hiba csak `PAYMENTS_LIVE=false` melletti bekapcsolásra.)*
*(Az `INVOICING_MERCHANT_LIVE` az ADR 0012 8. szerint, 2026-12-12, V7a: a merchantok saját számlázója az éles világban;
kikapcsolva futásidőben 409, és csak a `CONNECT_LIVE` mellett — a `verify-deployment` nevezi meg az ellentmondást.)*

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

`make check` → venture-reviewer → pénzügyi logikánál pr-review-toolkit + **második biztonsági
reviewer**. (A coderabbit a tulajdonos döntése szerint kimarad, helyette a venture-reviewer fut —
2026-10-12, HUMAN-QUEUE #122.) PR-only. **Auto-merge engedélyezve** (tulajdonosi döntés, 2026-09-10):
zöld CI mellett a packet PR-ja squash-mergelhető. Közvetlen push az alapágra továbbra
is tilos. Az `aikido` és a `nightvision` kivezetve (2026-09-10).

## 10. Agentek

A `venture-kit` plugin szállítja őket. **Ne generálj agentet, skillt vagy hookot ebbe a repóba.**
Pénzügyi modul érintésekor a `venture-security` kötelező második reviewer.
Publikus API érintésekor a `venture-contract-guard` fut (OpenAPI ↔ `@venture-co-group/sdk` szinkron,
PSP-szivárgás, float-keresés).

## 11. Frontend

A scope `@venture-co-group`, nem `@venture` — és ez nem elírás. A csomagok a GitHub
Packagesből jönnek, ami megköveteli, hogy a scope a tulajdonos szervezet neve legyen;
a `venture` nevű GitHub szervezet 2015 óta máshoz tartozik. (Tulajdonosi döntés,
2026-09-21, HUMAN-QUEUE #56. Az ár kimondva: a név hosszabb, és minden import sorában
látszik.)

Kizárólag `@venture-co-group/design` tokenek és `@venture-co-group/ui` komponensek. Hardcode-olt szín, spacing
vagy font nincs. Hiányzó komponenst **jelenteni** kell, nem lokálisan legyártani.
Pénzt a frontend nem számol — minden összeg a backendtől jön, formázva is.
*(Tulajdonosi döntés, 2026-12-12, HUMAN-QUEUE #163: a tokenes oldalak (Blade, JavaScript nélkül — például
`/m/pay/{token}`) gombja, kártyája, sávja és jelölőnégyzete CSS-ből épülhet, `@venture-co-group/design` tokenekkel.
Két literál megengedett, mert nincs rájuk token: a `32rem` tartalomszélesség és az `1px` keretvastagság. A JS-mentesség
a ventPay saját döntése (az ADR 0007 csak a harmadik féltől származó szkriptet tiltja). A CSS-only
`@venture-co-group/ui` változatok kérése a BACKLOG-ban.)*

## 12. Dev környezet

`dev.ventpay.app` — noindex + Basic Auth, Caddyn kikényszerítve. Titok kizárólag env-ből.

## 13. Éles környezet — teszt mód (2026-10-12, `v1.0.0`)

`https://pay.ventureco.app` a trust boxon (`ssh trust`, `/srv/apps/ventpay`), a ventSSO mintáján:
`Dockerfile` + `deploy/` (blue/green `deploy.sh`, `init-env.sh`, `set-secret.sh`,
`stripe-webhook-endpoint.sh`, `stripe-portal-configuration.sh` — mindkettő `--live`-val az élő világra —, és
`update-scripts.sh <tag>`: a szerveren lévő deploy-fájlok a kiadásból, mert a `deploy.sh` csak az image-et cseréli), image csak a CI-ből (`release.yml` → `ghcr.io/venture-co-group/ventpay`).
Működtetés: `venture-infra` `docs/RUNBOOK-trust.md`, ventPay-fejezet. Terv és döntések:
`docs/plans/deploy-test-mode.md`.

- **Teszt mód:** minden kapcsoló `false`. A Stripe adapter `PAYMENTS_LIVE=false` mellett CSAK test
  kulccsal épül fel; élő kulccsal a boot megáll (`TestModeCapable`, `StripeKeyGuard`). Ezt lazítani tilos.
- **Két DB-szerep:** a kiszolgáló konténerek az RLS-kötött `ventpay_app`-ként csatlakoznak; a
  séma-tulajdonos jelszava (`owner.env`) csak az `ops` konténerbe kerül, migrációhoz.
- **Belépés:** ventSSO OIDC (`VentSsoOidc`); az admin identitást egyedül a `SignInController` írja.
- **Titok** a szerverre csak `set-secret.sh`-val (terminálból olvas, argv-ben és logban nincs).
