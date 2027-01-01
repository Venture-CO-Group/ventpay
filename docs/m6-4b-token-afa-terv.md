# M6.4b terv — a token-lánc nettó + ÁFA bontással (#52)

**Állapot:** JÓVÁHAGYVA (tulajdonos, 2026-09-26 — `PHASE.md`, „Tulajdonosi
döntések (2026-09-26)”): a token-csomag **egycélú utalvány**, az adó bekötése
(#73) az M6.4b előtt. A nyitott kérdésekben (5. pont) a tulajdonos delegálta a
döntést; ezek a 7. pontban állnak, és nem minősülnek szakmai adótanácsnak.
PR 1 (leképzés + aranyminták): #71. PR 2 (Catalog: token-csomagok, `/v1/token-packages`): #72. PR 3 (egyszeri token-bizonylat, Tax, `token_package.purchased`/`voided`): #73. PR 4 (rendelés, `/v1/token-orders`): #74 — a 7. pont PR 4-es feltételei teljesítve: nyitás és véglegesítés egy folyamatban; parkolt draft csak a teljesítés napján belül véglegesedik, utána lemondott (`abandonDraft`, könyvelés nélkül, a vevő törlését sem akasztja meg); a dunning a void előtt visszamondja az élő terhelést; a void utáni pénz `payment.money_after_close` riasztást ad. PR 5 (Metering: fizetett tétel, tételérték, `tokens.*`): #75 — a 7. pont PR 5-ös feltételei: `Allocator::largestRemainder` [elvitt, megmaradó] arányban, property-teszt a felszabadítások összegére, a `tokens.*` payload a tétel és a bizonylat azonosítójával, overdraft-rendezés tesztje. PR 6 (jóváírás token-bizonylaton): #76 — a 7. pont PR 6-os feltételei: csak a fel nem használt érték írható jóvá (a tétel még álló tokenjei a tárcából visszavonódnak, a jóváírás nettója pontosan az ő értékük, egy tranzakcióban), az adó a még álló adó azonos aránya egy kerekítéssel, és új aranyminta (25) a részfogyasztás utáni jóváírásra.

## 0. Amire a terv épül — és egy nagyobb felismerés

1. **Ma egyetlen bizonylat sem kap adót.** A számlázási futás minden sorra
   beégetett `tax_minor => 0` / `tax_amount_minor => 0` értéket ír
   (`app/Modules/Billing/Infrastructure/DatabaseBillingRun.php` ~557, ~581),
   és a `TaxEngine::determine()`-ot a Tax modulon kívül senki nem hívja. A
   PHASE.md annak idején az M3.3-ra halasztotta a bekötést, ami elmaradt, és
   nyitott tételként sehol nem szerepelt. **Élesben ma kárt nem okoz**
   (`INVOICING_LIVE` ki van kapcsolva), de az élesítés előtt kötelező —
   különben minden számla ÁFA nélkül menne ki. Külön tétel: HUMAN-QUEUE #73.
   A token-lánc lenne az adómotor első éles hívója; az adókulcs-tábla üres
   (#45), tehát a kulcsok betöltéséig minden token-vásárlás felülvizsgálatra
   megy.
2. **Bizonylat ma csak előfizetéshez nyitható:** a
   `billing_documents.subscription_id` NOT NULL, az időszak kötelező.
3. **A katalógusban nincs egyszeri ár:** minden ár plan-verzión ül,
   számlázási intervallummal. A `LineKind::OneTime` csak enum. A spec ismeri a
   `token_packages` táblát (17. fejezet) és a `token_package` sortípust (13).

## 1. A folyamat végig

- **A csomag a Catalog modulban él** (új `TokenPackages` szerződés):
  `token_packages` (termék, kulcs, tokenszám, opcionális lejárat napokban,
  `tax_rate_kind`; publikálás után befagyasztva, mint a plan-verziók) és
  `token_package_prices` (deviza, összeg). Adókulcs soha nem kerül a
  katalógusba — csak a kulcs FAJTÁJA, amit a `TaxContext` a hívótól vár.
- **A Billing vezényel** (új `TokenPackageOrders::place`): ár → egyszeri
  bizonylat egy `token_package` sorral → a Tax modul dönt, a Billing beírja →
  felülvizsgálatnál a bizonylat draft marad (`202 tax_review`) → véglegesítés.
- **A véglegesítés** két eseményt ír egy tranzakcióban: a meglévő
  `billing_document.finalized`-ot (a számlázó és a fizetés rá fut) egy
  `ledger_scope: token_package` jelzéssel, és a `token_package.purchased`-ot a
  befagyasztott sorból (determinisztikus azonosítóval).
- **A token FIZETÉSKOR kerül a tárcába**, nem véglegesítéskor: érvényteleníteni
  csak fizetetlen bizonylatot lehet, így egy void sosem fordít vissza olyan
  csomagot, amiből már költöttek; pénz nélkül nincs token. Az ÁFA viszont a
  véglegesítéskor kerül a 2100-ra, mert a fiskális számla akkor keletkezik.
- A Metering továbbra is csak darabszámot kezel; új `creditPaidLot` jóváírás a
  tétel nettó értékével. A meglévő árazatlan `purchase()` megmarad.

## 2. Tételenkénti érték

- A tétel nettó értéke **N = total − tax** a bizonylatról — kész szám, a
  Metering nem számol adót.
- Minden allokáció (fogyasztás vagy lejárat) a hátralévő értékből
  largest remainder módszerrel kap értéket, **egy kerekítéssel**; amikor a
  tétel kiürül, a teljes maradék kimegy, tehát a felszabadítások összege
  **pontosan N**. Az érték az allokációs sorra íródik (`value_minor`).
- Allokációnként egy ledger-esemény (`tokens.consumed` / `tokens.expired`),
  determinisztikus azonosítóval, a vásárlás árfolyam-pillanatával
  (`ledger_fx_as_of`).
- **Overdraft tétel nélkül:** a fogyasztáskor nincs mit felszabadítani; a
  következő fizetett tételnél a meglévő `settleOverdraft()` allokál, és akkor
  megy ki az esemény.
- **Javaslat v1-re: csak HUF-os csomag** — a devizás fiskális bizonylat ma úgyis
  kiállíthatatlan (#3 (d)), és a devizás felszabadítás pontos HUF-kezelése
  külön munka.

## 3. Főkönyvi leképzések

| Esemény | Tartozik | Követel |
|---|---|---|
| `token_package.purchased` | 1200 bruttó | 2300 nettó, 2100 ÁFA |
| `billing_document.finalized` (`ledger_scope: token_package`) | nem könyvel | |
| `payment.succeeded` | változatlan (1100 / 1200) | |
| `tokens.consumed`, `tokens.expired` | 2300 érték | 4200 érték |
| `token_package.credited` (új) | 2300 nettó, 2100 ÁFA | 1200 / 2400 |
| `token_package.voided` (új) | 2300, 2100 | 1200 |

**Aranyminták (14. tiltás: külön PR, könyvelői review-val):** a 08 és 09
vásárlása háromsoros lesz (1200 T 63 500 / 2300 K 50 000 / 2100 K 13 500),
a fizetés 63 500; új fixture-ök: fordított adózás, overdraft rendezése,
jóváírás, void, a `finalized` nem könyvel, tétel kimerülése = pontosan N.

## 4. API, modulhatár, migrációk, idempotencia

- **/v1 (csak bővítés):** `GET /v1/token-packages`, `POST /v1/token-orders`
  (idempotencia-kulccsal), `GET /v1/token-orders/{id}`, `token.purchased`
  webhook. A régi `POST /v1/tokens/purchase` marad (lásd 5. kérdés).
- **Modulhatár:** a Billing a Catalog, a Tax, a Customers és a Metering
  Domain-szerződéseit hívja; a Metering semmi újat. A Ledger csak konfigot és
  egy „kihagyás” szabályt kap.
- **Migrációk:** két új katalógustábla; a `billing_documents` új `source`
  oszlopot kap, és a `subscription_id`/időszak NOT NULL-ja forrásfüggővé
  lazul — **ez nem tisztán bővítés, csak visszafelé kompatibilis, a PR-ban ki
  kell mondani**; új sortípus; a tétel-sorok és az allokációk új, nullable
  oszlopai.

## 5. Kérdések a tulajdonosnak és a könyvelőnek

1. **Egycélú vagy többcélú utalvány?** (2016/1065/EU irányelv, Áfa tv.
   utalvány-szabályai — a pontos paragrafust ellenőrizni kell.) A „vásárláskor
   ÁFA” egycélú utalványt vagy előleget feltételez: a teljesítés helye és a
   kulcs kibocsátáskor ismert. Ez igaz, ha egy tárca egy termékhez és egy
   kulcsfajtához tartozik. **A kód ezt nem dönti el.**
2. Átutalásos, B2B vevőnél is fizetéskor kerüljön a token a tárcába?
3. Az overdrafton elfogyasztott, soha ki nem fizetett token: maradjon számla és
   ÁFA nélkül, vagy használati sorként számlázzuk?
4. Token-bizonylatnál tiltsuk a behajthatatlanná minősítést (void helyette)?
5. A régi árazatlan `/v1/tokens/purchase` legyen csak adminisztrátori,
   ingyenes jóváírás?
6. v1-ben elég csak HUF-os csomag?
7. **És a #73:** az adó bekötése az előfizetéses számlázásba — az M6.4b előtt,
   vele együtt, vagy utána?

## 6. PR-bontás (mindegyik teszttel kezdve)

0. Csak aranyminták (08/09 módosítás, újak pirosan), könyvelői review.
1. Ledger: kihagyás-szabály, új leképzések.
2. Catalog: token-csomag entitás és lekérdező API.
3. Billing: egyszeri bizonylat, a Tax bekötése egyszeri bizonylatra.
4. Rendelés-folyamat és `token_package.purchased`, `POST /v1/token-orders`.
5. Metering: fizetett tétel jóváírása, tételérték, `tokens.*` események,
   invariáns: a felszabadítások összege = N.
6. Jóváírás és void token-bizonylaton.
7. Admin-felület és spec-szinkron.

## 7. Döntések a delegált kérdésekben és feltételek a további PR-okra

A PR #71 két reviewere (venture-reviewer, venture-security könyvelői szemmel)
nem talált blokkolót, de az alábbiakat a KÉSŐBBI PR-ok blokkoló feltételének
kérte. A 5. pont kérdéseire a tulajdonos delegálásából hozott döntések:

- **5.2 — átutalásos B2B vevő:** a token ott is fizetéskor kerül a tárcába. Egy
  szabály, egy út.
- **5.3 — soha ki nem fizetett overdraft:** fizetett tételes tárcán az
  overdraft-limit alapértelmezése 0, és nem nulla limitet csak adminisztrátor
  adhat, amíg a fedezetlen fogyasztás számlázott útja meg nem épül. A
  fedezetlen, sosem rendezett fogyasztás könyvelése a HUMAN-QUEUE #82-ben áll.
- **5.4 — behajthatatlanná minősítés token-bizonylaton:** TILOS, helyette void
  (fizetetlen bizonylatnál). A Dunning a token-bizonylatot nem minősíti le; a
  ledger ma is hangosan megáll rajta (`unhandledScope`).
- **5.5 — a régi `/v1/tokens/purchase`:** adminisztrátori, ingyenes jóváírás
  marad, könyvelés nélkül (nincs mögötte pénz).
- **5.6 — csak HUF** *(felülírva: M6.14, 2027-01-01 — HUF és EUR, csomagonként egy ár; ADR 0011, HUMAN-QUEUE #188)*: a Catalog csak HUF-os token-csomag árat fogad el; a
  `token_package.*` kibocsátó HUF-on kívül megtagad.

**Feltételek:**

- **PR 2 (Catalog):** egy tárca = egy termék és egy `tax_rate_kind` — a
  csomagok invariánsa, különben a csomag valójában többcélú utalvány, és az egész
  ÁFA-kezelés rossz.
- **PR 3/4 (Billing, rendelés):** a véglegesítés a `billing_document.finalized`
  (`ledger_scope: token_package`) és a `token_package.purchased` eseményt EGY
  tranzakcióban írja — integrációs teszt; a token-bizonylat MINDEN
  `billing_document.*` eseménye hordozza a scope-ot — teszt; egyeztetés: minden
  kihagyott `billing_document_id`-hoz tartozik egy `token_package.purchased`.
- **PR 4 (rendelés) — a PR #73 review-jaiból:** a nyitás és a véglegesítés egy
  folyamatban fusson (különben a teljesítési nap és a könyvelési pillanat
  éjfélen vagy hónapfordulón szétválik); a felülvizsgálatra parkolt token-draftot
  a rendelés véglegesítse, amint a ciklus eldöntötte az adót (a ciklus csak
  újraértékel, nem véglegesít); legyen út a fizetetlen DRAFT eldobására, mert a
  `void` csak nyitott bizonylatot fogad, és egy ott ragadt draft a vevő törlését
  (`ForgetCustomer`) is megakasztja; a void mondja vissza a függő fizetési
  szándékot, és a void UTÁN beérkező pénz riasszon (ma a `markPaid` kivételt
  dob, és a pénz token és könyvelés nélkül marad).
- **PR 5 (Metering):** az érték `Allocator::largestRemainder` a hátralévő
  értéken, [allokált, megmaradó] arányban; property-teszt: a felszabadítások
  összege tételenként bitre N; a `tokens.*` payload vigye a tétel (lot) és a
  bizonylat azonosítóját; overdraft-rendezés tesztje (a 20-as aranyminta csak a
  leképzést dokumentálja).
- **PR 6 (jóváírás/void):** jóváírni legfeljebb a fel nem használt tételértéket
  lehet — sorzárral, a fogyasztási allokációval egy tranzakcióban; a jóváírás
  adója a fel nem használt nettó × kulcs, egy kerekítéssel; új aranyminta a
  „részfogyasztás után jóváírás” esetre.

**PR 7 (admin + spec):** az admin katalógusban token-csomag fül (csak olvasás, `finance`-tól),
a spec 16.2 a láncot írja le. **A terv ezzel lezárult.** Élesítés előtti nyitott tételek:
HUMAN-QUEUE #82 (overdraft, lejárt utalvány bevétele, Áfa tv. hivatkozás), #84 (a számla
szövege), #85 (void utáni pénz), #86 (`requires_confirmation`), #87 (chargeback), #88
(`paid_at`), #89 (a helyesbítő ÁFA-módszere), és a kulcsok betöltése (#45).
