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
  → ha zöld: coderabbit review + aikido + nightvision
  → pénzügyi logika esetén: pr-review-toolkit + 2. biztonsági reviewer
  → ha tiszta: commit descriptive message + push, PR nyitás
```

Metodológia: **Superpowers**, kizárólag. PR-only, auto-merge soha.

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
| **coderabbit** | minden PR |
| **aikido + nightvision** | minden PR, ami publikus endpointot vagy titkot érint |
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
- [ ] coderabbit tiszta
- [ ] aikido + nightvision tiszta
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
esetén PR-t nyit. **Auto-merge soha.** Az M0 lezáratlansága esetén a `--track` argumentumot
elutasítja, és csak az M0 packeteket engedi.

Amit soha nem csinál: éles kapcsolót billent, `HUMAN-QUEUE.md` tételt lezár, aranyminta-fixture-t
módosít, `main`-re push-ol.
