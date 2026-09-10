# PHASE.md — ventPay élő fázistracker

**Aktuális fázis:** M0 — Alap
**Aktuális packet:** M0.2 — Tenancy + RLS + ventSSO identitás (`feat/m0-identity`, PR)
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

## M0.1 — kész

Mergelve: `d3face7`. 141 teszt, öt zöld CI job.

## Az M0.2 packet állapota

Ág: `feat/m0-identity`

- [x] tenants, workspace_members, service_clients — uuid, timestamptz, jsonb
- [x] RLS minden tenant-scoped táblán, **FORCE**-szal, `using` és `with check` policyvel
- [x] külön `ventpay_app` DB role: nincs BYPASSRLS, nem superuser, `ventpay:provision-db` hozza
- [x] bizonyítva: idegen tenant sora nyers SQL-lel sem látszik, nem módosítható, nem törölhető,
      és idegen `tenant_id`-vel beszúrni sem lehet
- [x] tenant kötés nélkül a lekérdezés **kivétel**, nem üres halmaz
- [x] idegen tenant erőforrása 404, nem 403
- [x] `tenant.scope` middleware: service token vagy session, kérés után elengedve
- [x] szerepkör-leképzés a `resource_access.<client>.roles` claimből, allowlisttel
- [x] workspace member felvétel idempotens `(tenant, sso_sub)` páron
- [x] service kliens scope-jai: a tokenben kért halmaz sosem több, mint amit a kliens kapott
- [x] PKCE (RFC 7636) authorizációs kérés: a verifier soha nem kerül URL-be
- [x] CI zöld a PR #2-n mind a hat checkkel (GitGuardian is)
- [x] fedettség 92,7% (kapu 85%)
- [ ] ventSSO valódi bekötése (OIDC token-csere, JWKS) — `TODO ventSSO`, a tulajdonos később adja

Tesztek: 223.

### Régi M0.1 állapot

- [x] tizenhét `ModuleServiceProvider`, mind bekötve és bootol
- [x] `/up` 200-at ad Caddy mögül, noindex fejlécekkel
- [x] `docker compose up -d --wait`: app, horizon, postgres 17, redis, meilisearch, caddy — mind healthy
- [x] `php artisan migrate` és `migrate:refresh` zöld Postgres 17-en
- [x] `php artisan ventpay:install` generálja a fejlesztői titkokat, szolgáltatói kulcsot soha
- [x] Pint + Larastan level 6 zöld
- [x] `make init` tiszta checkouton, nulla hitelesítő adattal végigfutott
- [x] szerződéses tesztek: modulhatár, float-tilalom, nincs `users` tábla, infrastruktúra
- [x] titok- és kártyaadat-szkenner (`make secrets`), planted leakkel ellenőrizve
- [x] a teljes tesztkészlet zöld **`.env` nélkül is** (a CI quality job így fut)
- [x] `venture-reviewer`, `venture-contract-guard`, `venture-security` lefutott,
      a blokkoló találatok javítva
- [x] CI zöld a PR-on: quality (pint + larastan 6 + pest + fedettség),
      migrációk Postgres 17-en, teljes készlet nulla hitelesítő adattal,
      titok-szkenner, image build — mind zöld
- [ ] GitGuardian: a **fa tiszta**, a check a PR 12 commitjának *történetére* jelez

Fedettség: 95,6% (kapu 85%). Tesztek: 139.

### Tulajdonosi döntések — 2026-09-10

| Tétel | Döntés |
|---|---|
| `composer.json` platform-pin 8.3-ra, hat Symfony komponens 8.1 → 7.4 LTS | ✅ **jóváhagyva** |
| `aikido` + `nightvision` | ✅ **nem kell** — a CLAUDE.md 9. kapuból kivezetve |
| Auto-merge | ✅ **engedélyezve** 2026-09-10 — zöld CI mellett squash-merge, közvetlen push az alapágra továbbra is tilos |
| `coderabbit` | ✅ telepítve (CLI 0.7.6, Homebrew cask), `.coderabbit.yaml` a repóban, `make review`. Egyszeri `coderabbit auth login` böngészős belépés kell hozzá. |

### Ami még nyitott

| Tétel | Miért |
|---|---|
| `pestphp/pest-plugin-phpstan` felvétele | nélküle a `tests/` nem elemezhető Larastannal (a Pest `$this` kötése futásidejű), így a `phpstan.neon` szándékosan kihagyja |
| `laravel/sail` maradjon-e a require-dev-ben | saját `docker-compose.yml` van; a Sail a magáét publikálja, ütközési felület |
| GitGuardian történeti találatok lezárása | a dev Postgres-jelszó (`ventpay`) benne van a `4c556d1` commitban, ami **már az alapágon van** — ág-átírás nem oldja meg. Vagy dashboardon lezárni (eldobható konténer jelszava, éles soha nem volt), vagy az alapág történetét tisztítani. |

## Az M0 fázis Definition of Done-ja

- [x] `make init` tiszta gépen, nulla titokkal végigfut
- [x] `make check` zöld
- [x] a teljes tesztkészlet zöld **üres `.env`-vel is**
- [ ] RLS bizonyítottan zár nyers SQL-re
- [ ] a Money property-based tesztek zöldek
- [ ] a ledger DB-szinten kényszeríti a kiegyenlítettséget és az append-only-t
- [x] `HUMAN-QUEUE.md` tartalmazza a 9 emberi kaput
- [ ] CI zöld, titok-szkenner zöld — a szkenner zöld, a CI a PR-on fut
- [ ] alapág zöld, `m0` tag

## Emlékeztető a session elején

Az M0 lezárása előtt **nincs párhuzamos track**. A `--track` argumentum ilyenkor hibát ad.
