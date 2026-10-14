# ventPay — Teljes fejlesztési terv

**Verzió:** 1.0 · **Dátum:** 2026-09-09 · **Owner:** Tamás
**Kapcsolódó:** `ventpay-specifikacio.md` (mit építünk) · `CLAUDE.md` (hogyan dolgozunk) ·
`PHASE.md` (hol tartunk) · `BACKLOG.md` (packetek) · `HUMAN-QUEUE.md` (amit nem gép csinál)

> Ez a végrehajtás. Minden fázis: cél, packetek, **paste-ready Claude Code promptok**,
> Definition of Done, review gate-ek. A promptok szándékosan hosszúak — a rövid prompt ára
> a felesleges kör.
>
> **M0 kemény blokkoló.** Amíg az M0 nem zöld, nincs párhuzamos track. Utána három sáv fut.

---

## 0. A munkamódszer

### 0.1 A loop

```
git switch -c feat/mN-<nev>
  → prompt Claude Code-nak, mindig "teszt előbb"
  → Claude PLAN-t ír → átolvasod → jóváhagyod vagy korrigálsz
  → kis lépésekben implementálás
  → make check
  → ha zöld: venture-reviewer (a coderabbit a tulajdonos döntése szerint kimarad (2026-10-12, HUMAN-QUEUE #122))
  → pénzügyi logika esetén: pr-review-toolkit + 2. biztonsági reviewer
  → ha tiszta: commit descriptive message + push, PR nyitás
```

Metodológia: **Superpowers**, kizárólag. PR-only. Auto-merge engedélyezve
(tulajdonosi döntés, 2026-09-10): zöld CI mellett a packet PR-ja squash-mergelhető.

### 0.2 Amit a venture-kit ad, és amit nem

A `venture-kit` plugin már megvan és telepítve van. **Ne generálj újra agenteket, skilleket vagy
hookokat a ventpay repóba.** Amit a kit hoz:

| Rétegek a kitből | Mi ez |
|---|---|
| `venture-architect`, `venture-backend`, `venture-frontend`, `venture-test`, `venture-reviewer`, `venture-security` | a 6 mag agent |
| `venture-contract-guard`, `venture-mockup`, `venture-docs`, `venture-db`, `venture-devops` | specialisták |
| `/fazis-terv`, `/teszt-elobb`, `/mockup-verify`, `/pr-kapu`, `/uj-modul`, `/spec-sync` | skillek |
| hookok | pint/phpstan, secret-blokk, commit-kapu, push-védelem, subagent teszt-ellenőrzés |

Amit a **repo** hoz: `CLAUDE.md` (< 200 sor), `.claude/rules/*.md` (útvonalra szűkítve),
`PHASE.md`, `BACKLOG.md`, `HUMAN-QUEUE.md`, `.claude/venture.conf`.

Telepítés a repóba, explicit útvonal-argumentummal:

```
~/Developer/venture/venture-kit/install.sh ~/Developer/venture/ventpay
```

### 0.3 A ventPay-specifikus agent-használat

| Mikor | Kit hívj |
|---|---|
| Új modul határa, adatmodell-vázlat | `venture-architect` → ADR |
| Bármi, ami `Ledger`, `Payments`, `Tax`, `Invoicing` alatt van | `venture-security` **kötelező** második reviewerként |
| Bármely PR, ami publikus API-t érint | `venture-contract-guard` (OpenAPI ↔ `@venture/sdk` szinkron) |
| Migráció | `venture-db` |
| Admin képernyők | `venture-frontend` + `venture-mockup` a screenshot-hurokkal |

A `venture-contract-guard` a ventPay esetében plusz feladatot kap: keresi a **PSP-szivárgást**
(publikus API-ban vagy fogyasztó appban Stripe-specifikus mező) és a **float-ot pénzen**.
Ez a `.claude/rules/money.md`-ben van rögzítve.

### 0.4 A prompt szerkezete

Négy blokk, mindig:

1. **Kontextus** — mit olvasson el előbb
2. **Teszt előbb** — pontosan milyen tesztek, implementáció előtt
3. **Implementáció** — mit, hová, milyen határokkal
4. **Tilos** — amit ebben a feladatban nem szabad

### 0.5 Review gate-ek

| Gate | Mikor |
|---|---|
| **venture-reviewer** (a coderabbit helyett, a tulajdonos döntése: 2026-10-12, HUMAN-QUEUE #122) | minden PR |
| **pr-review-toolkit + 2. biztonsági reviewer** | `Ledger`, `Payments`, `Tax`, `Invoicing`, `Tokens` |
| **Playwright** | checkout flow, admin flow, dunning flow |
| **aranyminta (golden ledger) fixture** | minden ledger-leképzés változás |

### 0.6 Fázistérkép

| Fázis | Cél | Track |
|---|---|---|
| **M0** | Alap: tenancy+RLS, ventSSO, Money kernel, idempotencia, audit, outbox, Null driverek, CI | **blokkoló, egy szálon** |
| **M1** | Katalógus + előfizetés-motor + számlázási futás, valódi pénz nélkül | A |
| **M2** | Stripe végponttól végpontig: intent, SCA, MIT, webhook, refund, dispute, rekonciliáció | B |
| **M3** | Adó + FX + Számlázz.hu fiskális bizonylat | C |
| **M4** | Ledger élesítés, dunning, entitlement, token | A+B+C összefut |
| **M5** | Admin UI + money rail + ventOS reporting API + `@venture/sdk` |  |
| **M6** | Család-integráció, második gateway adapter, v2 előkészítés |  |
| **UI v2** | M5/M6-bővítés: livemode, új shell, listák, képernyők (U1–U10, U12) |  |
| **M7** | UI v2 folytatás: a BACKLOG-ba tett packetek (kereső-index, valós idő, árazás, ügyféloldalak, riportok) |  |

**Track-ek M0 után:** `A` = Catalog/Subscriptions/Billing · `B` = Payments/Stripe/Webhooks ·
`C` = Tax/Fx/Invoicing. Külön worktree-ben, külön runnerrel:
`./scripts/nightly-runner.sh --track B`.

A három track a `Platform` modul közös kernelére épül — ezért kemény az M0 blokk.

---

## M0 — Alap

**Cél:** a rendszer felépül, elindul, nulla hitelesítő adattal, és a pénzkezelés alapjai
matematikailag bizonyítottan helyesek. Üzleti funkció még nincs.

**Ez a fázis a legfontosabb.** Amit itt elrontunk — RLS, Money, idempotencia, outbox,
append-only —, azt később nem lehet visszamenőleg javítani, mert addigra pénzügyi adat van rajta.

### M0.1 — Repo, konténerek, csontváz

**Ág:** `feat/m0-skeleton`

```
Olvasd el a CLAUDE.md-t és a docs/ventpay-specifikacio.md 5. és 17. fejezetét.

A repo váza megvan (app/Modules/*, docker/, config/ventpay.php, bootstrap/). A feladat, hogy
ez ténylegesen felálljon és zölden fusson.

TESZT ELŐBB:
- tests/Feature/HealthTest.php: a /up endpoint 200-at ad
- tests/Contract/ModuleBoundariesTest.php: minden modul csak Domain/Contracts, event vagy Query
  úton hivatkozik másik modulra; a szabálysértés bukás
- smoke teszt minden ModuleServiceProviderre: bootolnak, a kötések feloldhatók
- tests/Contract/NoFloatMoneyTest.php: a migrációkban nincs DECIMAL/FLOAT/REAL pénzoszlopon,
  és a Money-t érintő PHP típusjelölésekben nincs float

IMPLEMENTÁCIÓ:
1. composer install, a hiányzó Laravel 12 csontvázfájlok pótlása (Laravel 12 bootstrap/app.php-t
   használ, nincs app/Http/Kernel)
2. Minden ModuleServiceProvider bekötése bootstrap/providers.php-ban
3. docker compose up: app, postgres 17, redis, meilisearch, caddy konténer feláll,
   a health endpoint elérhető
4. php artisan migrate lefut, a down() is működik (migrate:refresh zöld)
5. php artisan ventpay:install generálja a fejlesztői titkokat
6. Pint + Larastan level 6 zöld
7. .github/workflows/ci.yml zölden fut

TILOS:
- új modult létrehozni a meglévő 17-en felül
- bármit implementálni, ami az M0.2-M0.6-hoz tartozik
- külső szolgáltatót hívni bárhonnan
```

**DoD:** `make init` tiszta gépen végigfut · `make check` zöld · CI zöld · `migrate:refresh` zöld.

### M0.2 — Tenancy + RLS + ventSSO identitás

**Ág:** `feat/m0-identity`

```
Olvasd el a spec 17. fejezetét (RLS) és a 4.1 pontot (szerepkörök).

TESZT ELŐBB:
- OIDC callback: érvényes ID token → workspace_member létrejön/frissül, session él
- role mapping: a resource_access.ventpay.roles claimből lesz jogosultság
- client_credentials: service token feloldható, a scope-ok érvényesülnek, aud=ventpay ellenőrizve
- RLS teszt: tenant A session-jében tenant B sora NEM látszik, még nyers DB::select-tel sem
- RLS negatív teszt: tenant kötés nélküli lekérdezés kivételt dob, nem üres halmazt ad
- IDOR teszt: idegen tenant azonosítójával minden erőforrás 404, nem 403
- NEGATÍV: nincs users tábla, nincs password oszlop sehol a sémában

IMPLEMENTÁCIÓ:
1. Identity modul: OIDC Authorization Code + PKCE kliens a ventSSO ellen, és
   client_credentials resource-server oldal a család appoknak
2. A ventSSO sub claim az egyetlen identitás-hivatkozás; workspace_members.sso_sub
3. Tenancy: Tenant, WorkspaceMember, TenantContext, tenant.scope middleware
4. PostgreSQL RLS: minden tenant-scoped táblán policy, ami a current_setting('ventpay.tenant_id')
   értékből olvas; a middleware állítja be a session változót a kapcsolaton
5. Külön DB role az alkalmazásnak, BYPASSRLS nélkül
6. RP-initiated logout

TILOS:
- saját user tábla, saját jelszó, saját session-kezelés a Laravel session-ön túl
- kizárólag alkalmazásszintű where tenant_id = ? szűrésre hagyatkozni
- BYPASSRLS jogot adni az alkalmazás role-nak
```

**DoD:** RLS bizonyítottan zár nyers SQL-re is · nincs `users` tábla · service token scope-olva.

### M0.3 — Money kernel

**Ág:** `feat/m0-money`

> Ez a legkisebb és a legfontosabb packet az egész projektben.

```
Olvasd el a spec 6. fejezetét teljesen.

TESZT ELŐBB (property-based, ahol lehet):
- Money konstruktor: float bemenet kivétel; string bemenet kivétel; csak int minor unit
- eltérő devizájú Money összeadása kivétel
- HUF kitevő 0, EUR kitevő 2 — a formázás ezt tükrözi
- allocate(): bármely összeg, bármely arányra osztva, a részek összege BITRE egyenlő az egésszel
  (property-based, legalább 1000 eset, negatív összegekre is)
- allocate(): largest remainder — a maradék a legnagyobb törtrészű részekhez kerül, determinisztikusan
- percentage(): 27% ÁFA 100,00 EUR-ra pontosan 27,00; 27% 33,33-ra pontosan 9,00 (half_up)
- kettős kerekítés tilalma: ugyanaz az összeg kétszer kerekítve ugyanaz marad
- szerializáció: JSON-ban { "amount_minor": 12700, "currency": "EUR" }, soha nem "127.00"
- Eloquent cast: DB-ből és DB-be oda-vissza veszteség nélkül

IMPLEMENTÁCIÓ:
1. app/Modules/Platform/Domain/Money/Money.php — immutable value object
2. Currency + CurrencyExponent tábla (kód, kitevő), a HUF 0
3. Allocator (largest remainder), Percentage, Rounding (half_up alapértelmezés)
4. MoneyCast Eloquent casthoz (amount_minor + currency oszlop párra)
5. MoneySerializer az API-hoz és a JSON-hoz
6. Larastan stub, hogy a float→Money implicit konverzió típushiba legyen

TILOS:
- float bárhol a Money környékén
- egyetlen oszlopba sűrített "127.00 EUR" reprezentáció
- devizakonverzió a Money-ban (az az Fx modul dolga)
- kerekítés köztes lépésben
```

**DoD:** property-based tesztek zöldek · `NoFloatMoneyTest` zöld · a Money 100% lefedettségű.

### M0.4 — Idempotencia, audit, outbox

**Ág:** `feat/m0-kernel`

```
Olvasd el a spec 18.2 és 5.2 pontját.

TESZT ELŐBB:
- Idempotency-Key nélküli POST/PATCH/DELETE → 400
- ugyanaz a kulcs kétszer → a második válasz BITRE azonos + Idempotent-Replay: true fejléc
- ugyanaz a kulcs eltérő body-val → 422 (konfliktus), nem néma felülírás
- párhuzamos azonos kulcsú kérés → az egyik 409-et kap, nem fut le kétszer (DB unique + lock)
- kulcs lejárat: 24 óra után újrahasználható
- audit: minden írás sort ír (aktor, tenant, erőforrás, előtte/utána diff), és az audit tábla
  UPDATE/DELETE grant nélküli — a próbálkozás DB hibát ad
- outbox: az esemény és az állapotváltozás UGYANABBAN a tranzakcióban mentődik; a tranzakció
  rollbackje az eseményt is visszagörgeti
- outbox relay: idempotens, kétszer futtatva egyszer küld

IMPLEMENTÁCIÓ:
1. Platform/Application/Idempotency: middleware + IdempotencyStore (unique tenant+key+endpoint)
2. Platform/Domain/Audit: AuditLogger, AuditableEvent, append-only migráció grantekkel
3. Platform/Infrastructure/Outbox: outbox_events tábla, OutboxRecorder, OutboxRelay job
4. Egy közös RFC 7807 hibaformázó, trace_id-vel
5. Cursor alapú lapozó helper

TILOS:
- idempotencia-választ cache-ben tárolni DB nélkül
- eseményt közvetlenül dispatchelni az outbox megkerülésével
- audit sort módosítani vagy törölni bárhonnan
```

**DoD:** párhuzamossági teszt zöld · outbox tranzakciós garancia bizonyított · audit append-only.

### M0.5 — Ledger csontváz

**Ág:** `feat/m0-ledger`

```
Olvasd el a spec 14. fejezetét.

TESZT ELŐBB:
- kiegyenlítetlen tétel mentése DB hibát ad (a trigger fog, nem a PHP)
- journal_lines UPDATE és DELETE DB hibát ad
- egy tétel sorai mind ugyanabban a devizában vannak, plusz kötelező HUF ellenérték mező
- ellentételezés: reverses_entry_id kitöltve, az eredeti érintetlen, az egyenleg nulla
- kézi tétel négy szem elv nélkül elutasítva (created_by == approved_by → hiba)
- egyenleg-lekérdezés megegyezik a tételek összegzésével (property-based, 1000 véletlen tétel)
- LEDGER_AUTHORITATIVE=false esetén a ledger ír, de a reporting API "provisional" jelöléssel ad vissza

IMPLEMENTÁCIÓ:
1. ledger_accounts a spec 14.2 számlatükrével, seederrel
2. journal_entries + journal_lines, a kiegyenlítettséget kényszerítő constraint triggerrel
   (DEFERRABLE INITIALLY DEFERRED, hogy a soronkénti insert ne bukjon)
3. Append-only grantek külön migrációban
4. LedgerPoster: egyetlen belépési pont tétel írására, JournalEntryDraft-ból
5. ledger_balances materializált nézet + frissítő job
6. LEDGER_AUTHORITATIVE flag a config/ventpay.php-ban, alapértelmezés false

TILOS:
- a kiegyenlítettséget csak PHP-ban ellenőrizni
- bármely leképzést (esemény → tétel) most implementálni — az M4 dolga
- a számlatükröt véglegesnek tekinteni, amíg nincs könyvelői jóváhagyás (HUMAN-QUEUE #1)
```

**DoD:** a DB fogja a kiegyenlítetlen tételt · append-only bizonyított · a számlatükör
`HUMAN-QUEUE.md`-be írva jóváhagyásra.

### M0.6 — Null driverek, konfiguráció, CI kapuk

**Ág:** `feat/m0-null-drivers`

```
Olvasd el a spec 2.9 pontját és a 12.1, 13.1 interfészeket.

TESZT ELŐBB:
- NullGateway: minden művelet determinisztikus, sikeres, fixture-alapú választ ad,
  és NEM megy ki hálózati kérés (Http::preventStrayRequests)
- NullInvoicer: sorszámot ad NULL-INV-0001 formában, PDF-et fixture-ből
- NullFxProvider: fix árfolyamtáblát ad, quote_date determinisztikus
- NullMailer: nem küld, hanem logol "TODO: ventMail" előtaggal, és az esemény tesztelhető
- NullFileStore: lokális diskre ír, "TODO: ventVault" jelöléssel
- éles kapcsoló teszt: PAYMENTS_LIVE=false esetén a StripeGateway feloldása kivételt dob
- teljes tesztkészlet fut ZÉRÓ környezeti titokkal (a CI ezt üres .env-vel bizonyítja)

IMPLEMENTÁCIÓ:
1. Null implementáció mind az 5 külső kontraktusra, a Domain/Contracts interfészei mögé
2. config/ventpay.php: PAYMENTS_LIVE, INVOICING_LIVE, FX_LIVE, LEDGER_AUTHORITATIVE,
   VENTVAULT_ENABLED, VENTMAIL_ENABLED — mind alapértelmezés false
3. Driver feloldás: a flag dönt, az éles driver kötése flag nélkül kivétel
4. HUMAN-QUEUE.md generátor: minden Null driver használat egy sort ír a fájlba, duplikáció nélkül
5. CI job: titok-szkennelés (kártyaszám-minta is), Http::preventStrayRequests globálisan a
   teszt bootstrapben

TILOS:
- éles SDK-t (Stripe PHP, bármi) feltételes nélkül példányosítani
- a Null drivert "majdnem éles" viselkedésre írni — legyen unalmas és determinisztikus
- flag-et kódból billenteni
```

**M0 DoD:**

- [ ] `make init` tiszta gépen, nulla titokkal végigfut
- [ ] `make check` zöld (Pint + Larastan 6 + Pest párhuzamosan)
- [ ] a teljes tesztkészlet üres `.env`-vel is zöld
- [ ] RLS bizonyítottan zár nyers SQL-re
- [ ] a Money property-based tesztek zöldek
- [ ] a ledger DB-szinten kényszeríti a kiegyenlítettséget és az append-only-t
- [ ] `HUMAN-QUEUE.md` tartalmazza a 9 emberi kaput
- [ ] CI zöld, titok-szkenner zöld
- [ ] `main` zöld, `m0` tag

**Innentől indulhat a három track párhuzamosan.**

---

## M1 — Katalógus és előfizetés-motor (Track A)

**Cél:** valódi pénz nélkül működő teljes előfizetés-életciklus: katalógus, előfizetés,
számlázási futás, arányosítás, számlázási dokumentum. A fizetés a NullGateway.

### M1.1 — Katalógus

**Ág:** `feat/m1-catalog`

```
Olvasd el a spec 8. fejezetét.

TESZT ELŐBB:
- plan_version létrehozás: a meglévő verzió sorai VÁLTOZATLANOK maradnak
- futó előfizetés a régi verzión marad új verzió publikálása után (grandfathering)
- ár devizánként külön sor; ugyanarra a (plan_version, currency, interval) hármasra egy ár
- tiered_graduated és tiered_volume számítás: a spec 8.3 példatáblája bitre kijön
- kupon: percent és amount, once/repeating/forever, lejárat, felhasználási limit
- kupon deviza-kötés: EUR kupon HUF előfizetésre nem alkalmazható
- halmozás alapból tiltva; stackable esetén a sorrend fix (előbb amount, aztán percent)
- feature-ek: a plan_features leképzés adja az entitlement alapját

IMPLEMENTÁCIÓ:
1. Catalog modul: Product, Plan, PlanVersion, Price, PriceTier, Feature, PlanFeature, Coupon
2. PriceCalculator: a 6 árazási modell, kizárólag Money-val
3. CouponApplier → Discount rekord (nem a kupon módosítása)
4. Admin API CRUD, tenant-scoped, auditált, idempotens

TILOS:
- meglévő plan_version vagy price sort módosítani
- árat futásidőben számolni ott, ahol katalógus-sornak kellene lennie
- float bárhol
```

### M1.2 — Ügyfél és előfizetés

**Ág:** `feat/m1-subscriptions`

```
Olvasd el a spec 9. fejezetét.

TESZT ELŐBB:
- állapotgép: minden engedélyezett átmenet működik, minden nem engedélyezett kivételt dob
  (táblázat-vezérelt teszt a spec 9.1 diagramjából)
- minden átmenet subscription_events sort ír okkal
- trial → active a trial végén automatikusan
- incomplete → incomplete_expired 24 óra után
- periódushatár: január 31-i kezdés → február 28/29 → március 31 (NEM ragad be 28-ra)
- időzóna: a tenant időzónája szerint számol, UTC-ben tárol
- ütemezett változás: a fázis a periódushatáron aktiválódik, addig visszavonható
- lemondás at_period_end: az entitlement a periódus végéig él
- lemondás immediate + prorate_on_cancel=false: nincs jóváírás

IMPLEMENTÁCIÓ:
1. Customers modul: Customer, BillingProfile, Address, TaxIdentity
2. Subscriptions modul: Subscription, SubscriptionItem, SubscriptionPhase, SubscriptionSchedule
3. SubscriptionStateMachine: átmenet-tábla, nem szétszórt if-ek
4. PeriodCalculator hónapvég-szabállyal, időzóna-tudatosan
5. Domain eventek az outboxon: subscription.created / .changed / .canceled

TILOS:
- állapotot közvetlenül írni a state machine megkerülésével
- pénzt mozgatni ebből a modulból
- e-mailt küldeni
```

### M1.3 — Arányosítás és preview

**Ág:** `feat/m1-proration`

```
Olvasd el a spec 9.2 pontját.

TESZT ELŐBB:
- plan-váltás félidőben: KÉT sor keletkezik (jóváírás a régire, terhelés az újra),
  soha nem egy nettó különbözet-sor
- a jóváíró sor a RÉGI adókulcsot hordozza, a terhelő az újat
- upgrade és downgrade szimmetrikus: ugyanazon a napon oda-vissza váltva a nettó hatás nulla
- a proration_date mindkét soron azonos
- proration_behavior=immediate esetén azonnali dokumentum, alapból a következő számlán
- preview végpont: a visszaadott összeg BITRE egyezik a később ténylegesen kiszámlázottal
  (ugyanaz a kalkulátor fut, nem külön kód)
- napi arányosítás property-based: a részek összege egyenlő az egésszel

IMPLEMENTÁCIÓ:
1. ProrationCalculator, naptári nap alapon, Money::allocate-tel
2. A preview és a valós számlázás UGYANAZT a kalkulátort hívja
3. POST /v1/subscriptions/{id}/preview végpont

TILOS:
- külön "preview" kalkulátort írni
- nettó különbözetet egy sorba írni
- a jóváírást az új adókulccsal számolni
```

### M1.4 — Számlázási futás és billing_document

**Ág:** `feat/m1-billing-run`

```
Olvasd el a spec 10. fejezetét.

TESZT ELŐBB:
- idempotencia: ugyanarra a (subscription_id, period_start) párra kétszer futtatva
  EGY dokumentum keletkezik (DB unique + a futás átugorja)
- a futás félbeszakítva és újraindítva nem duplikál és nem hagy ki
- draft → open átmenetkor az összegek fagyottak; open dokumentum sora nem módosítható
- open dokumentumhoz sort adni próbálva kivétel
- void: az eredeti érintetlen, státusz void, ledger ellentételezés kérése esemény
- párhuzamos futás ugyanarra az előfizetésre: lock, az egyik vár, nem duplikál
- 10 000 előfizetés < 10 perc (teljesítményteszt, CI-ben nightly)

IMPLEMENTÁCIÓ:
1. Billing modul: BillingDocument, BillingDocumentLine, BillingRun, BillingRunItem
2. BillingRunner: kiválasztás → per előfizetés lock → sorok → kedvezmény → (adó: M3) → draft
3. FinalizeBillingDocument action: draft → open, összegek fagyasztása
4. Horizon sor: billing, külön a payments sortól
5. Esemény: billing_document.finalized az outboxon

TILOS:
- a futást nem-idempotensre írni
- open dokumentumot módosítani
- fiskális bizonylatot kiállítani (M3)
- fizetést indítani (M2)
```

**M1 DoD:** teljes előfizetés-életciklus végigvihető NullGateway-jel · az arányosítás
property-based bizonyított · a számlázási futás megszakítható és folytatható · a preview
és a valós számla bitre egyezik · `m1` tag.

---

## M2 — Stripe végponttól végpontig (Track B)

**Cél:** valódi kártyás fizetés sandboxban, SCA-val, MIT-tel, webhookkal, refunddal,
rekonciliációval. Éles kulcs még nincs.

### M2.1 — Gateway absztrakció és a Stripe adapter

**Ág:** `feat/m2-stripe-adapter`

```
Olvasd el a spec 12. fejezetét.

TESZT ELŐBB:
- capabilities(): a Stripe adapter deklarálja a képességeit; nem deklarált képesség hívása
  UnsupportedCapability kivétel
- a core NEM hivatkozik Stripe-specifikus mezőre sehol (grep-alapú szerződéses teszt)
- HUF összeg a Stripe felé: az adapter a spec 6.2 szabálya szerint alakít, és a szabály
  megsértése (nem 100 többszöröse) kivétel az adapterben, nem a Stripe-nál
- idempotencia-kulcs: a kimenő hívás kulcsa a BELSŐ művelet azonosítójából származik,
  ugyanaz a művelet kétszer ugyanazt a kulcsot küldi
- minden Stripe hívás Http::fake fixture ellen fut; stray request tilos
- hibaleképzés: a Stripe hibakódok a belső hibaosztályokra képződnek (a dunning ezt használja)

IMPLEMENTÁCIÓ:
1. Payments/Domain/Contracts: PaymentGateway, GatewayCapabilities, a request/result DTO-k
2. Payments/Infrastructure/Stripe: StripeGateway, StripeAmountMapper, StripeErrorMapper
3. gateway_accounts tábla, a kulcsok @venture/kms envelope-pal titkosítva
4. PAYMENTS_LIVE flag mögé kötve
5. Fixture-készlet a Stripe sandbox valós válaszaiból (rögzítve, nem kitalálva)

TILOS:
- Stripe típus vagy mezőnév az adapteren kívül
- éles kulcsot bárhová írni
- a HUF szabályt a domainbe szivárogtatni
```

### M2.2 — Payment intent, SCA, MIT

**Ág:** `feat/m2-payment-flow`

```
TESZT ELŐBB:
- állapotgép a spec 12.2 szerint, minden nem engedélyezett átmenet kivétel
- on-session első fizetés: requires_action → a fogyasztó app redirect adatot kap
- mandátum: tárolt fizetési módhoz mandate rekord (időpont, szöveg, IP-ORSZÁG, nem IP)
- MIT megújítás: off_session=true, a mandátumra hivatkozva
- authentication_required MIT esetén NINCS néma retry — értesítés-esemény keletkezik
- ugyanaz a fizetési kísérlet kétszer indítva egyszer terhel (idempotencia-kulcs)
- részleges és teljes refund, a refund összege soha nem haladja meg a fizetést
- dispute életciklus, elveszített dispute → entitlement döntés esemény

IMPLEMENTÁCIÓ:
1. PaymentIntent, PaymentAttempt, Payment, Refund, Dispute, Mandate
2. PaymentOrchestrator: a billing_document open → fizetési kísérlet
3. Horizon sor: payments, legmagasabb prioritás
4. Esemény: payment.succeeded / .failed / .refunded az outboxon

TILOS:
- nyers IP tárolása bárhol (csak országkód)
- néma retry authentication_required esetén
- refund a fizetés összegén felül
```

### M2.3 — Webhook fogadás

**Ág:** `feat/m2-webhook-ingest`

```
Olvasd el a spec 12.5 pontját. Ez a packet a legtöbb éles hibát megelőző rész.

TESZT ELŐBB:
- érvénytelen aláírás → 400, semmi nem tárolódik
- 300 másodpercnél régebbi időbélyeg → 400 (újrajátszás-védelem)
- érvényes esemény → a NYERS törzs gateway_events sorba, majd 200, a feldolgozás előtt
- ugyanaz az esemény-azonosító kétszer → 200, második feldolgozás NINCS (unique)
- a feldolgozó VISSZAKÉRDEZ a Stripe-hoz, és a visszakapott állapotot használja,
  nem a payload mezőit (Http::fake assertálja a kimenő GET-et)
- fordított sorrendű események: régebbi objektum-verzió nem írja felül az újabbat
- ismeretlen esemény-típus → tárolva, feldolgozatlanul, riasztás nélkül
- a végpont válaszideje 100 ms alatt marad feldolgozás nélkül

IMPLEMENTÁCIÓ:
1. StripeWebhookController: aláírás, nyers tárolás, azonnali 200
2. ProcessGatewayEvent job, Horizon gateway-events soron
3. GatewayEventProcessor: visszakérdezés + verzió-alapú sorrendezés
4. Dead letter + admin újrajátszás

TILOS:
- a webhook payload mezőit igazságként kezelni
- szinkron feldolgozás a HTTP kérésben
- esemény eldobása aláírás-ellenőrzés után
```

### M2.4 — Rekonciliáció

**Ág:** `feat/m2-reconciliation`

```
Olvasd el a spec 14.5 pontját.

TESZT ELŐBB:
- a PSP balance-tranzakciók és a ledger 1100 egyenlege összevetve, egyező esetben nulla eltérés
- hiányzó esemény (a PSP-nél van, nálunk nincs) → reconciliation_item, típus: missing_event
- ismeretlen tranzakció (nálunk van, a PSP-nél nincs) → típus: unknown_transaction
- összeg-eltérés → típus: amount_mismatch, a különbözet Money-ban
- devizás eltérés árfolyam miatt → típus: fx_difference, külön kezelve
- a hó végi zárás elutasítja a zárást, ha van nyitott, magyarázat nélküli tétel

IMPLEMENTÁCIÓ:
1. ReconciliationRun, ReconciliationItem
2. StripeBalanceFetcher (lapozva, idempotensen)
3. Napi ütemezett job + admin nézet
4. Riasztás nyitott tételre

TILOS:
- eltérést automatikusan "elsimítani" korrekciós tétellel
- a zárást engedni nyitott tétellel
```

**M2 DoD:** sandbox kártyával végigmegy a teljes flow (first payment + MIT megújítás + refund) ·
a webhook újrajátszásra és fordított sorrendre immunis · a rekonciliáció nulla eltérést ad
egy szimulált hónapra · `PAYMENTS_LIVE` továbbra is `false`, az élesítés HUMAN-QUEUE #2 ·
`m2` tag.

---

## M3 — Adó, FX, fiskális számlázás (Track C)

### M3.1 — MNB FX

**Ág:** `feat/m3-fx`

```
Olvasd el a spec 7. fejezetét.

TESZT ELŐBB:
- napi betöltés idempotens: ugyanarra a napra és devizára egy sor
- az MNB egységszorzót (unit) helyesen kezeli, nem feltételezi az 1-et
- konverzió: minden eredmény eltárolja a felhasznált fx_rate_id-t
- hiányzó friss jegyzés → az utolsó ismert, stale=true, riasztás
- FX_MAX_STALE_DAYS-nél régebbi jegyzés → devizás bizonylat kiállítása LEÁLL, nem becsül
- hétvége és munkaszüneti nap: az előző munkanap jegyzését használja, explicit jelöléssel
- a HUF→HUF konverzió no-op, nem hív semmit

IMPLEMENTÁCIÓ:
1. Fx modul: FxRate, FxConversion, MnbRateProvider, NullFxProvider
2. Napi ütemezett job, retry-jal
3. FxConverter: Money → Money, a rate_id-t visszaadva
4. FX_LIVE flag; a hívási forma élesítés előtt ellenőrizendő (HUMAN-QUEUE #5)

TILOS:
- árfolyamot becsülni vagy interpolálni
- konverziót rate_id rögzítése nélkül elvégezni
```

### M3.2 — Adómeghatározás

**Ág:** `feat/m3-tax`

```
Olvasd el a spec 11. fejezetét. FIGYELEM: ez mérnöki keret, nem adótanács — a szabályok
adótanácsadói megerősítést igényelnek (HUMAN-QUEUE #4). A kódnak ezért ADATVEZÉRELTNEK
kell lennie, hogy a szabály módosítása ne kódváltozás legyen.

TESZT ELŐBB:
- a spec 11.1 döntési fájának MINDEN ága külön teszt, a HU/DE/AT/US/UK mátrixon
- érvényes VIES + EU B2B → 0%, fordított adózás hivatkozással
- érvénytelen VIES + EU B2B → B2C-ként kezelve
- EU B2C más tagállam → a vevő tagállamának kulcsa, OSS jelöléssel
- EU-n kívül → outside scope
- két bizonyíték szükséges B2C-nél; ellentmondó bizonyíték → a dokumentum NEM véglegesíthető
  automatikusan, emberi elbírálásra megy
- a bizonyítékok között NINCS nyers IP, csak országkód
- VIES kimaradás → a VIES_CACHE_DAYS-en belüli utolsó sikeres ellenőrzés használható
- adókulcs-változás: a régi bizonylat a régi tax_rate_id-t őrzi, nem számol újra
- devizás bizonylaton a HUF ÁFA-érték a teljesítés napi MNB árfolyammal

IMPLEMENTÁCIÓ:
1. Tax modul: TaxRate, TaxDetermination, TaxEvidence, ViesCheck
2. TaxEngine: adatvezérelt szabálykiértékelés, a döntési fa konfigurációból
3. ViesClient + cache + bizonyíték-rögzítés
4. A billing_document draft → open átmenet meghívja a TaxEngine-t, és az eredmény RÖGZÜL

TILOS:
- adókulcsot kódba égetni
- "a legvalószínűbb" országot választani ellentmondó bizonyíték esetén
- nyers IP-t tárolni
- utólag újraszámolni az adót open dokumentumon
```

### M3.3 — Számlázz.hu invoicer

**Ág:** `feat/m3-invoicing`

```
Olvasd el a spec 13. fejezetét.

TESZT ELŐBB:
- tenantonként pontosan egy aktív invoicer: a második aktiválás DB hibát ad (részleges unique)
- billing_document open → fiscal_document pending → issued, a külső sorszám eltárolva
- MINDEN kísérlet fiscal_document_attempts sort ír (payload hash, válasz, hibakód)
- a szolgáltató hibája esetén exponenciális retry, a fizetés NEM blokkolódik
- teljes visszatérítés → sztornó; részleges vagy adatjavítás → helyesbítő (a döntés tesztelt)
- devizás számla: a HUF ÁFA-érték átadva, a felhasznált fx_rate_id a bizonylathoz kötve
- a visszakapott PDF a ventVaultba megy, ha engedélyezett, különben lokálisan TODO jelöléssel
- NullInvoicer-rel a teljes flow végigfut hitelesítő adat nélkül
- a ventPay SEHOL nem generál fiskális sorszámot (szerződéses teszt: nincs ilyen kód)

IMPLEMENTÁCIÓ:
1. Invoicing modul: Invoicer interfész, FiscalDocument, FiscalDocumentAttempt, InvoicerAccount
2. SzamlazzHuInvoicer: XML felépítés, agent kulcs, számla/sztornó/helyesbítő/díjbekérő/nyugta
3. StornoOrCorrectionDecider: a szabály egy helyen, tesztelve
4. Retry stratégia külön Horizon soron (invoicing)
5. INVOICING_LIVE flag; a mezőnevek és hibakódok élesítés előtt ellenőrizendők (HUMAN-QUEUE #3)

TILOS:
- fiskális sorszámot generálni
- NAV-ot közvetlenül hívni
- a fiskális kiállítást a fizetéssel egy tranzakcióba tenni
- a Számlázz.hu XML-t az adapteren kívül ismerni
```

**M3 DoD:** az adómátrix minden ága helyes · az adó a véglegesítéskor rögzül · a fiskális
kiállítás független életciklus, retry-jal · NullInvoicerrel a teljes flow zöld ·
`INVOICING_LIVE` és `FX_LIVE` `false`, élesítés HUMAN-QUEUE · `m3` tag.

---

## M4 — Összefutás: ledger, dunning, entitlement, token

**Cél:** a három track eredménye egy rendszerré áll össze. Ez az a fázis, ahol a leképzések
születnek — és ahol a legkönnyebb csendben elrontani a pénzügyet.

### M4.1 — Ledger leképzések

**Ág:** `feat/m4-ledger-mapping`

```
Olvasd el a spec 14.3 pontját. Ehhez a packethez KÖTELEZŐ a venture-security agent második
reviewerként és az aranyminta-fixture.

TESZT ELŐBB (aranyminta / golden ledger):
- egy teljes forgatókönyv-készlet, mindegyik egy JSON fixture: bemenő események sorozata
  → elvárt journal_lines halmaz, bitre. Legalább:
  1. előfizetés indul, fizet, számla kiállítva (HUF)
  2. ugyanez EUR-ban, HUF normalizálással
  3. B2B fordított adózás (0% ÁFA)
  4. plan-váltás arányosítással
  5. részleges refund + helyesbítő
  6. teljes refund + sztornó
  7. chargeback elveszítve, díjjal
  8. token-csomag vásárlás, majd fogyasztás
  9. token lejárat
  10. dunning kimerül, uncollectible leírás
- minden forgatókönyv végén a mérleg egyensúlyban
- ellentételezés után a nettó hatás nulla
- a fixture-ök megváltoztatása KÜLÖN commitot és külön review-t igényel

IMPLEMENTÁCIÓ:
1. LedgerMapper: domain esemény → JournalEntryDraft, egy helyen, táblázat-vezérelten
2. Az outbox relay hívja, idempotensen (esemény-azonosító alapján)
3. FX normalizálás minden nem-HUF tételre
4. Aranyminta futtató: tests/Golden/LedgerScenarioTest.php

TILOS:
- leképzést szétszórni a modulokba
- aranyminta-fixture-t "hozzáigazítani" a kódhoz review nélkül
- a LEDGER_AUTHORITATIVE flaget billenteni (HUMAN-QUEUE #1)
```

### M4.2 — Dunning

**Ág:** `feat/m4-dunning`

```
Olvasd el a spec 15. fejezetét.

TESZT ELŐBB:
- az ütemterv konfigurációból jön, nem kódból
- hibakód-osztályonként eltérő viselkedés a 15.1 tábla szerint
- stolen_card / fraudulent → NULLA retry, a fizetési mód azonnal leválasztva
- authentication_required → nincs néma retry, on-session kérés esemény
- a próbálkozások munkanapi ablakban futnak, a tenant időzónája szerint
- sikeres fizetés dunning közben → dunning.recovered, entitlement visszaáll
- kimerülés → dunning.exhausted, az entitlement lépcső a 15.2 tábla szerint
- e-mail: NullMailer, "TODO: ventMail" logsor, esemény tesztelhető

IMPLEMENTÁCIÓ:
1. Dunning modul: DunningProcess, DunningAttempt, RetrySchedule
2. Ütemezett job, tenantonként
3. Események az outboxon

TILOS:
- saját mailert írni
- retry-t hibakód-osztály nélkül egységesíteni
- azonnal kizárni az ügyfelet
```

### M4.3 — Entitlement

**Ág:** `feat/m4-entitlements`

```
Olvasd el a spec 15.3 pontját.

TESZT ELŐBB:
- GET /v1/entitlements p95 ≤ 50 ms cache hit mellett (teljesítményteszt)
- fizetés sikeres → entitlement él ≤ 5 s (végponttól végpontig teszt)
- a plan_features leképzés adja a feature értékeket, nem külön tábla
- entitlement.changed webhook minden hatásos változásnál, és CSAK akkor
- cache invalidáció: a snapshot ETag-je változik, a fogyasztó app frissít
- fail-open: a ventPay elérhetetlensége esetén az SDK az utolsó ismert snapshotot használja
  ENTITLEMENT_GRACE_HOURS-ig (SDK teszt)
- entitlement_snapshots: minden változás verziózva, visszakereshető

IMPLEMENTÁCIÓ:
1. Entitlements modul: EntitlementResolver, EntitlementSnapshot, cache Redisben
2. Invalidáció a subscription és dunning eseményekre
3. A @venture/sdk entitlement kliens fail-open logikával

TILOS:
- a fogyasztó appban jogosultsági logikát duplikálni
- fail-closed viselkedés kimaradáskor
```

### M4.4 — Token

**Ág:** `feat/m4-tokens`

```
Olvasd el a spec 16. fejezetét.

TESZT ELŐBB:
- consumption_key unique: ugyanaz a kulcs kétszer NEM von le kétszer (párhuzamosan is)
- nulla egyenlegnél InsufficientTokens, nem negatív egyenleg
- overdraft csak explicit engedéllyel, a limitig
- lejárat FIFO szerint, a ledgerben 2300 → 4200 mozgás
- token.balance_low a küszöb átlépésekor egyszer, nem minden fogyasztásnál
- auto_topup MIT-ként, idempotensen
- az egyenleg a tranzakciókból származtatva megegyezik a materializált értékkel
  (property-based, 1000 véletlen tranzakció)
- ventSign forgatókönyv: 1 lezárt aláírás = 1 token, végponttól végpontig

IMPLEMENTÁCIÓ:
1. Metering modul: TokenWallet, TokenTransaction, TokenPackage, Meter, UsageRecord
2. ConsumeTokens action, unique consumption_key-jel
3. Lejárati job FIFO-val
4. POST /v1/tokens/consume, /purchase, GET /balance

TILOS:
- egyenleget közvetlenül írni (csak tranzakcióból származhat)
- fogyasztást consumption_key nélkül engedni
- negatív egyenleget alapból megengedni
```

**M4 DoD:** mind a 10 aranyminta-forgatókönyv zöld · a mérleg minden forgatókönyv végén
egyensúlyban · a dunning lépcső működik · az entitlement fail-open · a token-fogyasztás
párhuzamosan is idempotens · `m4` tag.

---

## M5 — Admin UI, money rail, ventOS API, SDK

### M5.1 — Admin SPA

**Ág:** `feat/m5-admin`

```
Olvasd el a spec 20. fejezetét. Használd a venture-frontend és a venture-mockup agentet.

TESZT ELŐBB:
- Playwright: a 11 képernyő betölt, a fő flow-k végigmennek
- semmilyen szín, spacing vagy font nincs hardcode-olva (lint szabály + teszt)
- prefers-reduced-motion: a money rail statikus állapotjelzővé válik
- a money rail állapota megegyezik az előfizetés tényleges állapotával (nem külön logika)
- connector képernyő: gateway kapcsolóval, invoicer RÁDIÓGOMBBAL; a második invoicer
  aktiválása UI-ban is tiltott, nem csak a DB-ben
- titok soha nem olvasható vissza, csak cserélhető

IMPLEMENTÁCIÓ:
1. Vue 3 + TS + Inertia, kizárólag @venture/design tokenek és @venture/ui komponensek
2. Money rail komponens a 20.2 viselkedéssel
3. A 11 képernyő
4. Vue I18n, EN alap + HU

TILOS:
- saját dizájn-token vagy komponens gyártása (hiányt JELENTENI kell, nem pótolni)
- pénzt a frontenden számolni (minden összeg a backendtől jön, formázva is)
```

### M5.2 — ventOS reporting API és SDK

**Ág:** `feat/m5-reporting`

```
TESZT ELŐBB:
- a reporting végpontok READ-ONLY: bármely írási kísérlet 405
- LEDGER_AUTHORITATIVE=false esetén minden válasz "provisional": true jelölést hordoz
- MRR/ARR számítás definíciója dokumentált és tesztelt (arányosított, deviza-normalizált HUF-ra)
- a @venture/sdk generálva van a docs/openapi/ventpay-v1.yaml-ból, és a szerződéses teszt
  bukik, ha eltérnek
- breaking change a /v1-en → a contract-guard BLOCKING

IMPLEMENTÁCIÓ:
1. Reporting modul: revenue, subscriptions, ledger végpontok, cursor lapozással
2. OpenAPI spec véglegesítése, SDK generálás
3. ventOS oldali példa-integráció a dokumentációban

TILOS:
- a reporting sorból írni bárhová
- a reportingot a payments sorra tenni
```

**M5 DoD:** a 11 képernyő Playwright-tal igazolt · a mockup screenshot-hurokkal ellenőrzött ·
az SDK szinkronban az OpenAPI-val · `m5` tag.

---

## M6 — Család-integráció és v2 előkészítés

| Feladat | Ág | Lényeg |
|---|---|---|
| ventSign token-integráció | `feat/m6-ventsign` | 1 aláírás = 1 token, végponttól végpontig |
| ventCookie előfizetés | `feat/m6-ventcookie` | entitlement szinkron + `subscription.changed` |
| ventStudio / ventURL / ventDocs | `feat/m6-family` | checkout + entitlement, appononként |
| ventMail élesítés | `feat/m6-ventmail` | a TODO-k lecserélése valódi küldésre |
| ventVault archiválás | `feat/m6-ventvault` | fiskális PDF a Vaultba |
| **Második gateway adapter** | `feat/m6-second-gateway` | Barion vagy SimplePay — az absztrakció bizonyítéka |
| Integrációs wizard | `feat/m6-wizard` | megtervezve, `WIZARD_ENABLED=false` |
| v2 csontváz | `feat/m6-v2-stubs` | KYC, payout, platform_accounts — séma és Null driver |

**A második gateway adapter a fázis lakmusztesztje.** Ha a felvételéhez a core-t módosítani
kell, az absztrakció rossz, és azt itt kell javítani, nem a harmadik adapternél.

```
A második gateway adapter közös promptrésze:

TESZT ELŐBB:
- a teljes M1-M4 tesztkészlet lefut a MÁSODIK gateway-jel is, adapter-csere után
- a nem támogatott képességek UnsupportedCapability-t adnak, és a hívó ág ezt kezeli
- egyetlen sor sem változik a Payments/Domain alatt

TILOS:
- bármit módosítani a Payments/Domain vagy a Billing modulban
```

**M6 DoD:** legalább három család-app él ventPay-jel · a második gateway core-változás nélkül
beköthető · a v2 séma-csontváz áll · `m6` tag.

---

## UI v2 (M5/M6-bővítés, 2026-10-14)

Forrás: `docs/plans/ui-v2.md` (jóváhagyott terv, D1–D10), `docs/prompts/ventpay-ui-v2-prompt.md`.
Spec: 17.4 és 20.4–20.13. Minden packet: saját ág (`feat/ui2-<név>`), teszt előbb, `make check`,
venture-reviewer + a packetnél előírt reviewer, PR, **megállás és jelentés, merge csak jóváhagyás után**.
A fázis-szabály: ami még el nem ért fázis backendjét igényli, az M7 BACKLOG (lásd alább), nem kód.

**Sorrend (D3):** U0 → **U2 (livemode)** → U1 → U3 → U4 → U5 → U6 → U7 → U8 → U9 → U10 → U12.
Az U11 teljes egészében M7-be került.

| # | Packet | Ág | Kötelező reviewer |
|---|---|---|---|
| U0 | Spec-sync | `feat/ui2-spec-sync` | `venture-docs`, `venture-architect` |
| U1 | `venture-ui` 0.3.0 komponensek | `feat/ui2-components` (a `venture-ui` repóban) | `venture-reviewer` |
| U2 | Teszt/éles mód | `feat/ui2-livemode` | `venture-security`, `venture-db` |
| U3 | Shell, kereső, értesítési központ | `feat/ui2-shell` | `venture-frontend` |
| U4 | Dashboard | `feat/ui2-dashboard` | `venture-frontend` |
| U5 | Listák | `feat/ui2-lists` | `venture-contract-guard` |
| U6 | Előfizetés/fizetés/bizonylat képernyők | `feat/ui2-screens` | `venture-security` |
| U7 | Katalógus-varázslók | `feat/ui2-catalog-wizards` | `venture-security`, `venture-db` |
| U8 | Connector-panelek | `feat/ui2-connectors` | `venture-security` |
| U9 | Step-up, limitek, tagok | `feat/ui2-roles-stepup` | `venture-security` **kötelező** |
| U10 | Értesítési mátrix, sablonkontraktus | `feat/ui2-notifications` | `venture-contract-guard` |
| U12 | Audit, fejlesztői napló | `feat/ui2-audit-devlog` | `venture-security` |

### U0 — Spec-sync

**Ág:** `feat/ui2-spec-sync`

```
TESZT ELŐBB:
- a spec, a fejlesztési terv, a BACKLOG, a HUMAN-QUEUE, az ADR 0004–0010 és a mockup nem mond ellent egymásnak
  (drift-riport, a tulajdonos által jóváhagyva)
- a mockup minden képernyője screenshot-hurokkal ellenőrzött (go('screenId'), ~350 ms várakozás), a képeket meg is nézed

IMPLEMENTÁCIÓ:
1. spec: 4.1 szerepkör-leképezés, 17.4, 20.4–20.13, 21.1 (D1), 23.2a
2. fejlesztési terv + BACKLOG (M6 tábla javítva, UI v2, M7)
3. ADR 0004–0010; mockup a v1.4.0 shellre és minden új képernyőre

TILOS:
- a spec csendes átírása a kódhoz igazítva — döntést csak a tulajdonos hoz
- kód vagy kapcsoló érintése
```

### U1 — `venture-ui` 0.3.0

**Ág:** `feat/ui2-components` (a `~/Developer/venture/venture-ui` repóban; a ventPay a kiadott verziót fogyasztja)

```
TESZT ELŐBB:
- Playwright komponensteszt (@playwright/experimental-ct-vue, D5) minden komponensre
- a legördülő menü nem csordul túl kis viewporton sem (max-height + belső görgetés, átfordulás)
- prefers-reduced-motion mellett a money rail statikus; mozgás nem hordoz kizárólagos információt
- billentyűzettel kezelhető, ARIA-helyes
- semmilyen szín, spacing vagy font nincs hardcode-olva (csak @venture-co-group/design tokenek)

IMPLEMENTÁCIÓ:
VtMenu, VtCommandPalette, VtFilterBar, VtSavedViews, VtDataTable, VtDayGroupedList, VtTimeline,
VtMetadataEditor, VtWizard, VtSparkline, VtBarChart, VtFunnel, VtKpiHero, VtQuickActions,
VtCurrencyCard, VtModeBanner, VtNotificationCenter, VtCardBrand, VtStatusButton, VtMoneyRail (lépésidőkkel)

TILOS:
- a ventPay repóból szerkeszteni a design vagy ui csomagot; lokális pótlás
- hardcode-olt szín, spacing, font
- külső chart-könyvtár (saját SVG komponens)
- pénz számolása a komponensben (az érték a backendtől jön, formázva)
```

### U2 — Teszt/éles mód (`livemode`)

**Ág:** `feat/ui2-livemode` · ADR 0004 · közvetlenül az U0 után, az U1 ELŐTT (D3); a UI-kapcsoló a v1.4.0 shell meglévő mód-jelvényét használja, az U1-től `VtModeBanner` váltja

```
TESZT ELŐBB:
- livemode izoláció: teszt módban éles sor nem látszik, nyers SQL-lel sem, és fordítva
- riport, export, ventOS API, ledger egyenleg alapból csak éles adatot ad
- a mód a TenantContext-ben él; az RLS policy a módot is szűri (minden pénzügyi táblán, mérve)
- a mód-kapcsoló nem billent éles kapcsolót (PAYMENTS_LIVE stb. változatlan)
- zero-downtime migráció (ADR 0004): konstans `ADD COLUMN livemode boolean NOT NULL DEFAULT false` (csak katalógusbejegyzés, sorírás nélkül), előfeltétel-ellenőrzés (nincs éles `gateway_accounts` sor, `PAYMENTS_LIVE=false`), A/B release, összetett unique/FK `CONCURRENTLY` / `NOT VALID` → `VALIDATE`; a teljes készlet zöld
- a `down()` megtagadja a visszaállítást, ha bármely mód-scoped táblán van `livemode = true` sor
- bejövő gateway-esemény módja az aláíró `gateway_accounts` soré, soha nem a payload `livemode` mezőjéből (4. tiltás); a visszakérdezés ugyanazon mód kulcsával megy
- `StripeKeyGuard` módonként általánosítva: a kulcs prefixe egyezik a móddal; lazítás tilos (negatív kontroll)
- az adapter a kulcs prefixét minden hívásnál a `TenantContext::mode()` ellen ellenőrzi, nem csak bootkor; negatív kontroll: teszt módú kontextusban élő kulcs hívása elutasítva (és fordítva)
- `PAYMENTS_LIVE=false` mellett élő kulcs bármely slotban megállítja a bootot (CLAUDE.md §13 változatlan)
- a payload `livemode` értéke eltér az aláíró fiók módjától → az esemény elutasítva és riasztva, nem csendben figyelmen kívül hagyva
- a `gateway_events` módja a `gateway_account_id` joinból jön, soha nem a payloadból (az U12 replay és a módra szűrt lista erre épül)
- az előfeltétel-ellenőrzés a `gateway_customers.livemode` és a `platform_accounts.livemode` oszlopokra is kiterjed
- kereszt-mód FK: teszt sor nem hivatkozhat éles szülőre (összetett kulcs, szerződéses teszt)
- mód nélküli job nem indul; az owner-parancsok (`export-ledger`, `verify-deployment`, `prune-*`, `forget-customer`, `offboard-tenant`, `compact-tokens`) `--livemode` opciót kapnak, az export default `live`
- UI: teszt módban borostyán (--warn) sáv „Teszt mód — nem valódi pénz"

IMPLEMENTÁCIÓ:
1. livemode BOOLEAN NOT NULL minden pénzügyi táblán
2. TenantContext mód, RLS policy mód-szűréssel
3. UI kapcsoló a fejlécben és a ModeBanner

TILOS:
- éles kapcsoló billentése kódból vagy UI-ból
- destruktív migráció review nélkül
- nullable → backfill → NOT NULL minta; UPDATE-backfill append-only táblán (`journal_lines`, `audit_logs`, `reasons`)
- a gateway-esemény módjának átvétele a payloadból
- a `StripeKeyGuard` lazítása; mód nélküli job vagy `TenantContext::bind` mód-default nélkül
- modulhatár átlépése a mód kezeléséhez
```

### U3 — Shell, kereső, értesítési központ

**Ág:** `feat/ui2-shell` · ADR 0010

```
TESZT ELŐBB:
- Playwright: a „Platform" menüpont nincs; a profilmenü a „Rendszergazdai beállítások" pontot adja
- kereső: idegen tenant és másik mód találata sosem jelenik meg; billentyűzettel teljesen kezelhető (Cmd+K)
- kereső: e-mail, név, utolsó 4 számjegy, bizonylatszám, belső és külső ID alapján talál; PAN-t nem
- értesítési központ: olvasatlan számláló, tenant- és mód-scoped
- a legördülő menü nem csordul túl kis viewporton

IMPLEMENTÁCIÓ:
1. Shell a v1.4.0 top bar mintáján, Platform menü kivezetve, profilmenü (VtMenu)
2. Egyetlen tenant-scoped kereső végpont Postgres-alapon (RLS)
3. Értesítési központ DB-ből, lekérdezéssel; mód-sáv

TILOS:
- Meilisearch és Reverb (M7.1, M7.2)
- lokális komponens a @venture-co-group/ui helyett
- külön, RLS-t megkerülő keresőút
```

### U4 — Dashboard

**Ág:** `feat/ui2-dashboard`

```
TESZT ELŐBB:
- devizakártya: HUF ellenérték és az MNB árfolyam dátuma minden nem-HUF kártyán
- MRR-mozgás: új + bővülés − szűkülés − churn + visszatérés a backendtől; a diagramérték int minor unit, nem float
- FX-riasztás: elavult jegyzésnél és a küszöb feletti napi mozgásnál megjelenik, egyébként nem
- platform-szűrő tenant- és mód-scoped
- Playwright: a hero és a gyorsműveletek működnek; reduced-motion mellett nincs mozgás

IMPLEMENTÁCIÓ:
1. Hero, gyorsműveletek (Visszatérítés, Új kupon, Jóváírás, Export, Új termék)
2. Devizakártyák, MRR-mozgás, sparkline (30 nap), dunning tölcsér, FX-riasztás
3. Dashboard-végpont(ok), a számítás a backendben

TILOS:
- float pénzen, a diagramok adatában és a JSON-ban sem
- pénz számolása a frontenden
```

### U5 — Listák

**Ág:** `feat/ui2-lists`

```
TESZT ELŐBB:
- minden szűrő tenant- és mód-scoped; az URL-állapot visszaállítja a nézetet
- a mentett nézet csak a saját tenantban látszik
- cursor lapozás: nincs ismétlődő és kimaradó sor párhuzamos beszúrás mellett sem
- export: a szűrt halmazt adja, nem a teljeset; nagy halmaznál aszinkron
- drawer ?open= linkelhető; az idővonal és a metadata szerkesztése auditált
- OpenAPI ↔ @venture-co-group/sdk szinkron (SdkTypesInSyncTest)
- XLSX export: az összeg egész (minor unit) cella vagy formázott szöveg, soha nem float
- Playwright fő flow: szűrő → URL-állapot → drawer (`?open=`) megnyitása és visszatöltése

IMPLEMENTÁCIÓ:
1. Szűrősáv, mentett nézetek, export (CSV, XLSX: openspout/openspout, D5)
2. Drawer URL-állapottal, objektum-idővonal, metadata
3. Cursor lapozás minden listán

TILOS:
- /v1 törő változtatás (csak bővítés)
- offset-lapozás
- float pénzen, az exportban sem
- szűrés kliensoldalon tenant-határon át
```

### U6 — Előfizetés, fizetés, bizonylat képernyők

**Ág:** `feat/ui2-screens`

```
TESZT ELŐBB:
- kártyaadat: a fizetés API-válasza és a UI kizárólag márkát, utolsó 4 számjegyet és lejáratot tartalmaz;
  PAN-minta sehol (titok-szkenner is) — a lejárat tárolása a D1 szerint
- a `PayloadRedactionTest` továbbra is eltávolítja az `exp_*` mezőket (a lista nem szűkülhet); a `PayloadRedaction` és a `PaymentMethodRef` docblockja frissítve
- a webhook-payloadban érkező lejárat soha nem tölti ki az oszlopokat — csak az adapter query-back hívása; a domain mezőnevek PSP-semlegesek (`expiry_month` / `expiry_year`)
- a lejárat nincs a `payment_method.stored` audit payloadban; a `forget-customer` nullázza a lejárat-oszlopokat (GDPR)
- a lejárat soha nem kerül a `StripeErrorMapper` üzeneteibe és a kivétel-kontextusba
- díjbontás: bruttó − PSP-díj = nettó, minden devizában, property-based
- következő számla előnézet = a számlázási futás saját kalkulátora (ugyanaz a kód, nem másolat)
- PDF gomb: kiállított bizonylatnál letölt; függő/hibás esetben státuszt mutat (+ újrapróbálás)
- money rail: lépésidők; a rail állapota az entitás tényleges állapota
- FX-átláthatóság: MNB árfolyam, dátum, forrás, HUF ellenérték, fx_rate_id
- ügyfél a sorban; PSP-specifikus mező nincs a publikus API-ban
- Playwright fő flow: fizetés-drawer díjbontással és PDF-státusszal

IMPLEMENTÁCIÓ:
1. Ügyfél a sorban, ügyfél-drawer; napi csoportos fizetéslista
2. Kártya márka + •••• 4242 + lejárat (hó/év), PSP-metaadatból; migráció a lejáratra
3. Díjbontás, PDF státusz-gomb + /v1 PDF-végpont, FX-átláthatóság, money rail lépésidők

TILOS:
- külön „preview" kalkulátor
- PAN vagy CVV bárhol; float pénzen
- várható payout-dátum (M7.12)
- pénz számolása a frontenden (a díjbontás is a backendtől jön)
- PSP-specifikus mező a publikus API-ban
```

### U7 — Katalógus-varázslók

**Ág:** `feat/ui2-catalog-wizards`

```
TESZT ELŐBB:
- minden lépés backend-validált (nem csak kliensoldalon); a mentés idempotens (Idempotency-Key)
- előnézet = backend-számított; pénz nem a frontenden számolódik
- plan: devizánkénti árak HUF kitevő 0, EUR 2; float sehol
- kupon és token-csomag varázsló végigmegy (Playwright)

IMPLEMENTÁCIÓ:
1. Plan-varázsló (alapadatok → modell → devizánkénti árak → feature-ek → előnézet)
2. Kupon-varázsló, token-csomag-varázsló

TILOS:
- ország-felülírás és tax_behavior (M7.3, M7.4)
- adókulcs kódba égetése
- lokális wizard-komponens a VtWizard helyett
```

### U8 — Connector-panelek

**Ág:** `feat/ui2-connectors`

```
TESZT ELŐBB:
- a panel csak olvasható; titok soha nem olvasható vissza
- az éles kapcsolók (*_LIVE, LEDGER_AUTHORITATIVE) csak megjelennek, a UI-ból nem billenthetők (mérve)
- kapcsolat-teszt: Null driverrel és Http::preventStrayRequests mellett fut; az eredmény nem tartalmaz titkot
- utolsó sikeres hívás megjelenik

IMPLEMENTÁCIÓ:
1. Stripe, Számlázz.hu, MNB, VIES panelek (spec 20.9)
2. Kapcsolat-teszt végpontok, tenant-scoped

TILOS:
- titok-bevitel a UI-ból (M7.8)
- éles kapcsoló billentése
- a StripeKeyGuard / TestModeCapable lazítása
```

### U9 — Step-up, szerepkör-limitek, tagok

**Ág:** `feat/ui2-roles-stepup` · ADR 0005 · `venture-security` kötelező

```
TESZT ELŐBB:
- küszöb alatt (100 000 Ft ellenérték, MNB) nincs step-up; felette friss MFA nélkül 403 step_up_required; az owner-nél is
- lejárt auth_time → 403; friss MFA-val siker; ismétlés ugyanazzal az idempotencia-kulccsal nem téríti vissza kétszer
- ventSSO step-up hiányában fail-closed
- a challenge a művelethez, a kérés-törzs hash-éhez, az Idempotency-Key-hez és a módhoz kötött; bármelyik eltérése → elutasítva
- a challenge másodszori felhasználása elutasítva
- a `sub` eltérése → `subject_mismatch`; hiányzó `amr` → elutasítva
- két párhuzamos visszatérítés nem léphet át együtt a napi limiten (`FOR UPDATE`)
- szerepkör-limit: limit felett 403 friss 2FA mellett is; napi limit összegződik; az owner-re összeghatár nincs
- az utolsó owner nem távolítható el, nem fokozható le
- a ledger kézi tételeinek négy szem elve (spec 14.4) változatlan
- a step-up esemény auditált
- Playwright fő flow: küszöb feletti visszatérítés, step-up nélkül (ventSSO nem támogatja) → `step_up_unavailable`, fail-closed

IMPLEMENTÁCIÓ:
1. role_limits tábla (RLS), limit-kényszerítés a backendben
2. Step-up: amr/auth_time ellenőrzés a ventSSO tokenben, step_up_required RFC 7807
3. Admin visszatérítés/jóváírás, taglista read-only

TILOS:
- saját 2FA, TOTP, jelszó vagy user tábla
- a négy szem elvének gyengítése
- tagmeghívás/szerepkör-írás (M7.9)
```

### U10 — Értesítési mátrix, sablonkontraktus

**Ág:** `feat/ui2-notifications`

```
TESZT ELŐBB:
- a mátrix (platform × esemény × csatorna × címzett) tenant-scoped, perzisztens
- a sablonváltozó-kontraktus (docs/notifications/variables.md) és a küldő kód szerződéses teszttel szinkronban
- az előnézet read-only, a beépített alapsablonokkal; a változók közt PAN/titok nincs
- a küldés ventMail nélkül: log + TODO: ventMail

IMPLEMENTÁCIÓ:
1. Értesítési mátrix képernyő és tár
2. Változó-kontraktus, előnézet, „Szerkesztés a ventMailben" deep link

TILOS:
- saját e-mail sablonszerkesztő vagy mailer
- ventMail sablonkulcsok (M7, D10)
```

### U12 — Kompakt audit, fejlesztői napló

**Ág:** `feat/ui2-audit-devlog`

```
TESZT ELŐBB:
- audit: 50 sor/oldal cursor lapozás, szűrők (aktor, erőforrás, művelet, időszak), a diff kinyitható
- fejlesztői napló: a tárolt törzs redaktált (token, titok, e-mail, kártyametaadaton túli adat nincs); 30 nap után törlődik
- a napló törzse kártyametaadatból legfeljebb márkát és utolsó 4 jegyet tartalmazhat — a lejáratot soha
- webhook replay idempotens; bejövő gateway események listázva
- a napló tenant- és mód-scoped
- a fejlesztői napló nyers IP-t soha nem tárol, csak országkódot (5. aranyszabály: 12. tiltás)
- a `/p/{kind}/{token}` útvonal tokenje a kérésnaplóban redaktált: `/p/{kind}/[redacted]` (ADR 0007)

IMPLEMENTÁCIÓ:
1. Kompakt audit képernyő
2. Redaktált API-kérés-napló (30 nap, prune parancs), webhook replay, gateway-események nézet

TILOS:
- redaktálatlan törzs tárolása
- a könyvelési riport és a devizás kimutatás (M7.10, M7.11)
```

**UI v2 DoD:** minden packet saját DoD-ja teljesül · `make check` zöld · a mockup minden képernyője
screenshot-hurokkal ellenőrzött · az SDK szinkronban az OpenAPI-val · a spec, a terv és a BACKLOG nem mond ellent.

---

## M7 — UI v2 folytatás (BACKLOG, még nem épül)

Ezek a packetek el nem ért fázis backendjét, külső emberi döntést (D9, D10, HUMAN-QUEUE) vagy v2-es
motort igényelnek, ezért nem implementálódnak most. Teljes értékű packetek, a meglévő formátumban.

### M7.1 — Meilisearch kereső-index

**Ág:** `feat/m7-meilisearch`

```
Olvasd el: spec 20.4, ADR 0010, docs/plans/ui-v2.md (D4, D8). Előfeltétel: U3 (Postgres kereső), U2 (livemode).

TESZT ELŐBB:
- kereső: idegen tenant és másik mód találata sosem jelenik meg (index-szinten sem)
- az index tenant és mód szerint szűrt; a szűrő a szerveren kényszerített, nem kliens-paraméter
- egy törölt/anonimizált ügyfél kikerül az indexből
- Meilisearch nélkül (Null driver) a Postgres-kereső válaszol, a teljes készlet nulla hitelesítő adattal fut
- a találat nem tartalmaz PAN-t; kártyára csak utolsó 4 számjegy kereshető

IMPLEMENTÁCIÓ:
1. Indexelő job (outbox esemény alapján), tenantonként és módonként szűrt dokumentumok
2. A kereső végpont driver-választó: Postgres (alap) / Meilisearch
3. Újraindexelő parancs, idempotens

TILOS:
- RLS megkerülése az indexen át (szűrés nélküli index, kliensoldali szűrés)
- PAN vagy bármilyen kártyaadat az indexben
- kapcsolót kódból billenteni; titok a repóban
```

### M7.2 — Reverb valós idejű értesítések

**Ág:** `feat/m7-reverb`

```
Olvasd el: spec 20.4, 22 (Realtime). Előfeltétel: U3 (értesítési központ DB-ből), D8 (szerver-átméretezés).

TESZT ELŐBB:
- privát csatorna tenantonként: idegen tenant csatornájára feliratkozás elutasítva
- a csatorna-hitelesítés ventSSO session-nel történik; session nélkül 403
- teszt módban keletkezett esemény éles módú csatornára nem megy (és fordítva)
- a toast tartalma nem hordoz PAN-t, titkot, e-mail címet
- Reverb nélkül az értesítési központ lekérdezéssel működik (graceful degradation)

IMPLEMENTÁCIÓ:
1. Reverb privát csatornák, broadcasting auth ventSSO session-re
2. Toast-sor és olvasatlan számláló élő frissítése a meglévő értesítési központban
3. Dashboard élő frissítése (dunning, rekonciliációs riasztás)

TILOS:
- saját session- vagy token-kezelés a csatornához
- pénz számolása a frontenden az élő frissítésnél
- nyers esemény-payload broadcastolása (csak azonosító + formázott szöveg)
```

### M7.3 — P4 országszintű ár-felülírás

**Ág:** `feat/m7-country-overrides`

```
Olvasd el: ADR 0008, spec 7.4, 8.3, 11. Előfeltétel: adótanácsadói megerősítés (D9).

TESZT ELŐBB:
- ár-feloldás sorrendje: ország-felülírás → deviza ár → MNB fallback (csak ha fx_fallback_enabled)
- a futó előfizetés ára a megújításig nem változik (spec 7.4)
- az ország a számlázási címből jön, ugyanabból a bizonyítéklogikából, mint az adó
- price_country_overrides: unique (price_id, country); tenant- és livemode-scoped RLS
- property-based: az amount_minor int, HUF kitevő 0, EUR 2; float sehol
- a katalógus-varázsló lépése backend-validált, a mentés idempotens

IMPLEMENTÁCIÓ:
1. Migráció (zero-downtime): price_country_overrides (price_id, country, amount_minor, livemode)
2. Ár-feloldó bővítése a három lépcsővel
3. Varázsló-lépés a plan-wizardban (U7)

TILOS:
- külön ár-feloldó logika a preview-nak (egy kalkulátor)
- adókulcs kódba égetése
- futó előfizetés árának visszamenőleges változtatása
- fázis átugrása: adótanácsadói megerősítés nélkül nem indul
```

### M7.4 — P6 `tax_behavior` (bruttó/nettó)

**Ág:** `feat/m7-tax-behavior`

```
Olvasd el: ADR 0008, spec 6.3, 11. Előfeltétel: adótanácsadói megerősítés (D9); M7.3-mal együtt tervezendő.

TESZT ELŐBB:
- property-based: inclusive árból kivont adó + nettó = bruttó bitre, HUF (kitevő 0) és EUR esetén is
- egy kerekítés, largest remainder, a részek összege bitre egyenlő az egésszel
- a bizonylaton mindig mindhárom érték szerepel: nettó, adó, bruttó
- arany-fixture a bruttó árazású bizonylatra (külön review nélkül nem módosítható)
- exclusive (alap) viselkedés nem változik: a meglévő aranyminták érintetlenek

IMPLEMENTÁCIÓ:
1. price.tax_behavior: exclusive (alap) | inclusive — migráció nullable → backfill exclusive → NOT NULL
2. TaxEngine: inclusive ágon az adó kivonása a bruttóból
3. Checkout/hosztolt oldal és varázsló: bruttó/nettó megjelenítés országonként (backendtől formázva)

TILOS:
- float pénzen, bárhol
- második kerekítés egy összeg életében
- adókulcs kódba égetése
- aranyminta-fixture módosítása a kódhoz igazítva
- pénz számolása a frontenden
```

### M7.5 — P2 lemondási flow mentőajánlattal

**Ág:** `feat/m7-cancellation-flow`

```
Olvasd el: ADR 0009, spec 9.4, 20.13. Előfeltétel: U6, M7.6 (token-infrastruktúra, ADR 0007); a jogi szöveg átnézése (HUMAN-QUEUE).

TESZT ELŐBB:
- Playwright: az ajánlat EGY kattintással átugorható, a lemondás végigmegy
- a lemondás nem igényel több lépést, mint a feliratkozás
- lemondási ok: rövid lista + szabad szöveg; a szabad szöveg megőrzési szabállyal
- az ajánlat (kedvezmény vagy szüneteltetés) adminban konfigurált; a kedvezmény a meglévő kupon-motoron át megy
- az elfogadás és a lemondás idempotens (Idempotency-Key), auditált
- admin: lemondási okok statisztikája tenant- és mód-scoped

IMPLEMENTÁCIÓ:
1. API a fogyasztó appoknak + hosztolt oldal
2. Admin: ajánlatok konfigurálása, okok statisztikája
3. Állapotgép-átmenetek a spec 9.4 szerint (nem új állapot)

TILOS:
- rejtett, félrevezető vagy kétértelmű gomb (dark pattern)
- mentőajánlat, ami nem ugorható át egy kattintással
- PSP-specifikus mező a publikus API-ban
```

### M7.6 — P3 hosztolt kártyafrissítő link

**Ág:** `feat/m7-card-update-link`

```
Olvasd el: ADR 0007, spec 15.1, 20.13, 21.1. Előfeltétel: U9 (step-up minta), D7.

TESZT ELŐBB:
- a token kitalálhatatlan (≥ 128 bit), ID-ből nem származtatható; a DB-ben csak hash
- egyszer használható; 72 óra után lejár; visszavonás után 404; rate limit él
- ügyfélhez és előfizetéshez kötött; idegen tenant/mód tokenje 404
- az oldal Stripe Checkout setup módú sessiont nyit; a ventPay oldalán nincs Stripe.js (ADR 0007); a válaszban és a naplóban PAN/CVV nincs (titok-szkenner is)
- a megerősítés a laphoz kötött: a setup session id a linken tárolódik; a visszakérdezett objektum customere és módja egyezik a link gateway_customerével és módjával, különben semmi nem kapcsolódik (negatív teszt: idegen customer, idegen mód)
- a nyers token nincs a Checkout success_url/cancel_url címben, nincs Inertia page propként (history.state), nincs e-mail tárgyában (NullMailer-teszt)
- az elhasználás atomikus (`... where used_at is null`, két párhuzamos kérés közül egy nyer); visszavont token → 404, mint az ismeretlen; a naplóredakció az al-útvonalakat is lefedi
- forget-customer és tenant offboarding visszavonja a card_update_links és document_links sorokat
- csak a pay.ventureco.app aloldalán él (/p/card/{token}), merchant brandinggel
- a dunning e-mail a linket tartalmazza; küldés log + TODO: ventMail, amíg nem él

IMPLEMENTÁCIÓ:
1. Token-kibocsátás és -ellenőrzés (hash, lejárat, visszavonás)
2. Stripe Checkout setup módú átirányítás, a ventPay oldalán nincs PSP-szkript (SAQ-A; beágyazott Elements nem — az SAQ A-EP volna); sikeres frissítés után dunning újrapróbálás ütemezése
3. Dunning e-mail változó (sablonváltozó-kontraktus)

TILOS:
- PAN, CVV, teljes kártyaszám bárhol
- nyersen tárolt vagy ID-ből származtatott token
- a ventPay saját kártyaűrlapja (csak PSP hosztolt elem)
- webhook payload igazságként kezelése — a PSP-t vissza kell kérdezni
```

### M7.7 — P5 publikus bizonylatoldal

**Ág:** `feat/m7-public-invoice`

```
Olvasd el: ADR 0007, spec 13, 20.13. Előfeltétel: D7.

TESZT ELŐBB:
- a token ≥ 128 bit, ID-ből nem származtatható, DB-ben csak hash; visszavonás után 404
- a link a kiállítástól 90 nap után lejár (D13): utána 404, és új link kérhető
- noindex (fejléc és meta); az oldal csak a bizonylathoz szükséges minimális adatot mutatja
- a PDF-letöltés a fiskális bizonylatot adja; ha nincs kiállítva, státusz, nem 500
- idegen tenant/mód tokenje 404; rate limit él
- nyers IP nem tárolódik (csak országkód)

IMPLEMENTÁCIÓ:
1. Token-kibocsátás a kiállított bizonylatra; admin visszavonás
2. /p/invoice/{token} oldal a pay.ventureco.app-on
3. Link a bizonylat-értesítésben (sablonváltozó)

TILOS:
- fiskális sorszám generálása a ventPay-ben vagy közvetlen NAV-hívás
- nyers IP tárolása
- több adat kiadása a bizonylatnál szükségesnél
```

### M7.8 — Connector-titok bevitel a UI-ból (`@venture/kms`)

**Ág:** `feat/m7-connector-secrets`

```
Olvasd el: spec 21.2, HUMAN-QUEUE #22, ADR 0005. Előfeltétel: U8, U9 (step-up), @venture/kms elérhető.

TESZT ELŐBB:
- a titokmezők a Laravel dontFlash listáján vannak (tesztelve)
- a titok csak írható: semmilyen végpont, napló, audit, hibaüzenet nem adja vissza
- envelope encryption, per-tenant KEK (KAT vektorok a kriptó-részre)
- csere step-up-hoz kötött (fail-closed, amíg a ventSSO step-up nem él)
- teszt módban csak test kulcs fogadható el: élő kulcs bevitelekor 422 a bemeneten (nem boot-leállás — az admin által kiváltható DoS volna); a StripeKeyGuard nem lazul
- titkot csak `owner` szerepkör cserélhet
- az env és a DB-titok precedenciája kimondott és tesztelt: a DB-ben tárolt (UI-ból bevitt) titok érvényes, ha van; env csak tartalék (bootstrap). **Tulajdonosi döntés (2026-10-14).**
- az audit rögzíti, hogy ki cserélt titkot — a titok értéke nélkül

IMPLEMENTÁCIÓ:
1. Írható titok-mezők a connector-paneleken
2. Titkosított tárolás @venture/kms-szel
3. Kapcsolat-teszt a csere után

TILOS:
- saját kriptó
- titok az argv-ben, logban, repóban
- éles kapcsoló billentése a UI-ból
```

### M7.9 — Admin tagkezelés írása a ventSSO API-n

**Ág:** `feat/m7-member-writes`

```
Olvasd el: spec 4.1, 20.10, docs/plans/ui-v2.md (D10). Előfeltétel: a ventSSO tagkezelő API él (HUMAN-QUEUE).

TESZT ELŐBB:
- meghívás és szerepkör-változás a ventSSO API-ját hívja, majd a workspace_members tükör frissül
- az utolsó owner nem távolítható el és nem fokozható le
- a szerepkör-írás step-up-hoz kötött, auditált
- a ventSSO nem elérhető: a UI read-only marad, hiba nem csendes
- a mátrix: super_admin=owner, billing_admin=admin+finance, billing_viewer=support+readonly

IMPLEMENTÁCIÓ:
1. ventSSO API kliens (ventPay kezdeményez, ventSSO materializál)
2. Meghívás, szerepkör-hozzárendelés, deaktiválás a Rendszergazdai beállításokban

TILOS:
- saját user tábla, jelszókezelés, token-kibocsátás
- a tükör közvetlen írása az API megkerülésével
- a ventSSO funkció újraimplementálása
```

### M7.10 — Könyvelési riport

**Ág:** `feat/m7-accounting-report`

```
Olvasd el: spec 11, 14, 20.12, 23.2. Előfeltétel: U2 (livemode), U12; a tulajdonos megerősítése a 23.2 nem-cél feszültségről.

TESZT ELŐBB:
- LEDGER_AUTHORITATIVE=false mellett minden kimenet (CSV/XLSX/PDF) "IDEIGLENES" vízjelet kap
- alapból csak éles adat (livemode = true)
- ÁFA-analitika: kulcs, ország, OSS, fordított adózás bontás; a részek összege bitre egyenlő a főkönyvi összeggel (property-based)
- főkönyvi kivonat a ledgerből; fiskális bizonylatlista az invoicer sorszámaival
- PSP-díj és payout egyeztetés; időszakos zárás
- aranyminta-fixture a kivonatra

IMPLEMENTÁCIÓ:
1. Riport-lekérdezések a Reporting modulban (csak olvasás)
2. Képernyő: "Riportok"; export CSV/XLSX/PDF, aszinkron
3. Időszakos zárás a rekonciliációs lefedettségre épülve

TILOS:
- írás a riport-sorból bárhová; ledger sor módosítása
- fiskális sorszám generálása
- float pénzen
- a riport futtatása a `payments` queue-n (a riport nem terhelheti a fizetési sort)
```

### M7.11 — W5 devizánkénti kimutatások

**Ág:** `feat/m7-currency-statements`

```
Olvasd el: spec 6, 7, 14, 20.12. Előfeltétel: M7.10; ventVault (amíg nem él: lokális disk + TODO: ventVault).

TESZT ELŐBB:
- bankszámlakivonat-szerű: nyitó + mozgások = záró, minden devizában, bitre (property-based; HUF kitevő 0)
- időszakhatár: az egyik kimutatás záró egyenlege a következő nyitója
- aszinkron generálás; PDF és CSV; a mentés idempotens
- alapból csak éles adat; LEDGER_AUTHORITATIVE=false esetén "IDEIGLENES"
- tenant- és mód-scoped

IMPLEMENTÁCIÓ:
1. Kimutatás-generátor devizánként és időszakonként a ledger egyenlegeiből
2. Aszinkron job; fájl a ventVaultba (addig lokális + TODO: ventVault)

TILOS:
- float pénzen; második kerekítés
- ventVault funkció újraimplementálása
- pénz számolása a frontenden
```

### M7.12 — Várható payout-dátum

**Ág:** `feat/m7-expected-payout`

```
Olvasd el: spec 20.2, 20.7, 23.3. Előfeltétel: a payout-motor (v2) és gateway adapter payout_reporting képesség.

TESZT ELŐBB:
- a mező csak payout_reporting képességet deklaráló adapternél jelenik meg; különben rejtett, nem becsült
- a dátum az adapter payout-ütemezéséből jön, nem a ventPay-ben hardcode-olt késleltetésből
- a money rail a settled → paid out lépés várható idejét mutatja, múlt idejű lépésnél tényleges időbélyeggel
- hazug képesség-deklaráció esetén a teszt bukik (a képesség olvasója él)

IMPLEMENTÁCIÓ:
1. A várható dátum lekérdezése az adapter képességén át
2. Money rail és fizetés-drawer mező

TILOS:
- becsült vagy kitalált payout-dátum
- PSP-specifikus mező a publikus API-ban
- a payout-motor (v2) felé nyúlás a fázis előtt
```

**M7 DoD:** minden packet saját DoD-ja teljesül · előfeltételei (D9/D10, HUMAN-QUEUE) lezárva ·
`make check` zöld · `venture-security` a pénzt, tokent vagy titkot érintő packeteknél · `m7` tag.

---

## Melléklet A — Prompt sablon

```
Olvasd el: CLAUDE.md, docs/ventpay-specifikacio.md <N>. fejezet,
app/Modules/<Modul>/README.md, docs/adr/<ha van releváns>.

CÉL:
<egy mondat, mi legyen igaz a végén>

TESZT ELŐBB:
- <pozitív eset>
- <negatív eset>
- <határeset>
- <a golden rule-t védő teszt>
- <idempotencia-teszt, ha állapotot ír>
- <property-based teszt, ha pénzt számol>

IMPLEMENTÁCIÓ:
1. <modul>/<réteg>: <mit>
2. ...

TILOS:
- <a golden rule, amit ez a feladat megsérthetne>
- <a modulhatár, amit át lehetne lépni>
- <a shortcut, ami csábító, de rossz>

Írj PLAN-t, mielőtt kódot írnál. Várd meg a jóváhagyást.
```

## Melléklet B — Definition of Done sablon

- [ ] a fázis minden packetjének saját DoD-ja teljesül
- [ ] `make check` zöld (Pint + Larastan 6 + Pest)
- [ ] a teljes tesztkészlet zöld **üres `.env`-vel is**
- [ ] tesztfedettség ≥ 85% (pénzügyi modulokban ≥ 95%), típusfedettség ≥ 95%
- [ ] CI minden jobja zöld, a titok-szkenner is
- [ ] a Playwright flow tesztek zöldek
- [ ] venture-reviewer tiszta (a coderabbit a tulajdonos döntése szerint kimarad (2026-10-12, HUMAN-QUEUE #122))
- [ ] pr-review-toolkit + 2. biztonsági reviewer, ha `Ledger`/`Payments`/`Tax`/`Invoicing`/`Tokens` érintett
- [ ] az aranyminta-fixture-ök zöldek, és nem módosultak indoklás nélkül
- [ ] a spec, a `CLAUDE.md` és ez a terv frissítve, ha a valóság elmozdult
- [ ] `HUMAN-QUEUE.md` frissítve az új emberi kapukkal
- [ ] `main` zöld, a fázis tag-elve

## Melléklet C — Amit soha nem szabad

Ez a lista a PR sablonban van, és minden review kötelezően átnézi:

1. Float pénzen, bárhol.
2. Kártyaadat bárhol — logban és hibaüzenetben sem.
3. Állapotváltoztató művelet idempotencia-kulcs nélkül.
4. A webhook payload igazságként kezelése.
5. Ledger sor módosítása vagy törlése.
6. Fiskális sorszám generálása vagy közvetlen NAV-hívás.
7. PSP-specifikus mező a publikus API-ban vagy a fogyasztó appban.
8. ventSSO / ventMail / ventVault funkció újraimplementálása.
9. Éles kapcsoló billentése emberi jóváhagyás nélkül.
10. Modulhatár átlépése (más modul `Application` vagy `Infrastructure` névtere).
11. Adókulcs kódba égetése.
12. Nyers IP tárolása.
13. Titok a repóban.
14. Aranyminta-fixture módosítása a kódhoz igazítva, külön review nélkül.

## Melléklet D — Az éjszakai runner

A Mac mini futtatja, worktree-izolációval:

```
./scripts/nightly-runner.sh --track A --round 3
./scripts/nightly-runner.sh --track B
./scripts/nightly-runner.sh --track C --dry-run
```

Amit csinál: kiválasztja a következő nyitott packetet a `BACKLOG.md`-ből az adott trackre,
külön worktree-ben ágat nyit, lefuttatja a packet promptját, `make check`-et futtat, és zöld
esetén PR-t nyit. **A runner soha nem merge-öl** (az emberi PR-oknál a CLAUDE.md szerinti
auto-merge engedélyezett; az UI v2 packetjei a `docs/plans/ui-v2.md` szerint jóváhagyás után merge-ölnek). Az M0 lezáratlansága esetén a `--track` argumentumot
elutasítja, és csak az M0 packeteket engedi.

Amit soha nem csinál: éles kapcsolót billent, `HUMAN-QUEUE.md` tételt lezár, aranyminta-fixture-t
módosít, közvetlenül az alapágra push-ol.
