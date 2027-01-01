# ventPay — Master specifikáció

**Verzió:** 1.0 · **Dátum:** 2026-09-09 · **Owner:** Tamás
**Domain:** `ventpay.app` (dev: `dev.ventpay.app`, noindex + Basic Auth)
**Réteg:** Service — a család egyetlen számlázási és előfizetés-motorja
**Kapcsolódó:** `ventpay-fejlesztesi-terv.md` (hogyan építjük) · `CLAUDE.md` (hogyan dolgozunk) ·
`docs/adr/` (miért így) · `venture-platform-spec.md` v4.0 (keresztmetsző kérdésekben az erősebb forrás)

> **Első körös integrációk (LOCKED):** gateway = **Stripe**, invoicer = **Számlázz.hu Agent API**,
> FX forrás = **MNB**. Minden további szolgáltató (Barion, SimplePay v2.1, Billingo v3, PayPal)
> kizárólag új adapter, soha nem core-változás. Ha egy integráció felvétele a core-t érinti,
> az az absztrakció hibája, nem a szolgáltatóé.

---

## Tartalom

1. Pozicionálás
2. Vezérelvek (LOCKED)
3. Helye az ökoszisztémában
4. Szereplők, használati esetek, sikerkritériumok
5. Domain modell és modulhatárok
6. Pénzkezelés — Money, deviza, kerekítés
7. FX — MNB árfolyam
8. Katalógus — termék, plan, ár, feature, kupon
9. Előfizetés-életciklus
10. Számlázási ciklus és a belső számlázási dokumentum
11. Adó — OSS, reverse charge, VIES, bizonyítékok
12. Fizetés — gateway absztrakció és a Stripe adapter
13. Fiskális számlázás — invoicer absztrakció és a Számlázz.hu adapter
14. Kettős könyvvitel — ledger és rekonciliáció
15. Dunning és entitlement
16. Token-alapú árazás
17. Adatmodell
18. API kontraktus
19. Webhookok és események
20. Admin felület, money rail, UX
21. Biztonság, PCI, GDPR, megőrzés
22. Teljesítmény, skálázás, üzemeltetés
23. v1 scope, nem-célok, v2
24. Nyitott döntések és emberi kapuk

---

## 1. Pozicionálás

A ventPay **előfizetés- és számlázási motor**, nem fizetési szolgáltató és nem Stripe-klón.
Egy orchestrátor, ami a meglévő gateway-eket és számlázókat egyetlen kontraktus mögé rejti,
és fölé teszi azt a logikát, amit egyik szolgáltató sem ad meg teljesen: előfizetés-életciklus,
arányosítás, adómeghatározás, dunning, kettős könyvvitel, entitlement.

Amit **nem** csinál v1-ben: pénzt nem tart, kártyaadatot nem lát, fiskális számlaszámot nem oszt,
KYC-t nem végez. A pénz a merchant saját PSP-fiókjába folyik; a ventPay ezt tükrözi és értelmezi.

**A legfontosabb fogalmi elhatárolás, ami az egész architektúrát meghatározza:**

| Fogalom | Ki a gazdája | Mi ez |
|---|---|---|
| `billing_document` | **ventPay** | Belső számlázási dokumentum: mit, mennyiért, milyen adóval terhelünk. Nem számla. |
| `fiscal_document` | **az invoicer** (Számlázz.hu) | A jogilag számlának minősülő bizonylat, saját sorszámmal, NAV-jelentéssel. |

A ventPay soha nem oszt fiskális sorszámot, soha nem állít elő önállóan számlát, és soha nem
jelent közvetlenül a NAV felé. Ez az invoicer dolga. Aki ezt a határt átlépi, jogi kockázatot
gyárt kényelemért.

---

## 2. Vezérelvek (LOCKED)

**2.1 Microservice, tiszta kontraktussal.** REST/JSON API + HMAC-aláírt webhookok. A család appjai
csak a ventPay absztrakciót ismerik, PSP-specifikus mezőt soha nem látnak. Ha egy fogyasztó appban
megjelenik a `stripe` szó, az bug.

**2.2 Egyetlen igazságforrás.** Minden előfizetés, tranzakció, számlázási dokumentum, egyenleg
állapota a ventPay-ben él. A ventOS és a többi app **olvassa**, soha nem duplikálja.

**2.3 Hibrid custody.** *v1:* orchestrátor — a pénz a merchant saját PSP-fiókjába megy, a ventPay
nem tart pénzt. *v2-re felkészítve:* per-tenant facilitator mód (merchant of record), saját
KYC/AML és payout motorral. A séma, a ledger és a KYC modul már most ezt feltételezi, hogy a v2
ne migráció legyen, hanem kapcsoló.

**2.4 Szolgáltató-agnosztikus.** Egyszerre több gateway lehet aktív; **tenantonként pontosan egy
invoicer**. Bővítés = új adapter. A connector képernyő ezt kényszeríti: gateway-ek kapcsolóval,
invoicer rádiógombbal.
*(Megépült, `v1.22.0`, tulajdonosi döntés 2026-11-01: a bérlő világonként EGY gateway-fiókot aktivál
— `gateway_accounts.active`, részleges egyedi index —, és az új terhelések, új kártyák annak
szolgáltatóján mennek; aktivált fiók nélkül a telepítés `PAYMENTS_DRIVER`-e. A már létező objektum
(fizetés, visszatérítés, mentett kártya) a saját gatewayén marad: a visszatérítés és a megújítás oda
megy, ahol a fizetés, illetve a kártya készült. A döntés egy helyen él: `GatewayProviders`. Váltás:
`ventpay:activate-gateway` vagy a connector képernyő, csak tulajdonosnak, indokkal, auditálva. A
hitelesítő továbbra is telepítésenként, szolgáltatónként és világonként egy készlet env-ből — HUMAN-QUEUE
#22.)*

**2.5 PCI scope minimalizálás.** Kártyaadat soha nem érinti a ventPay-t (SAQ-A). Tokenizálás a
PSP-nél, a ventPay tokent és referenciát tárol, PAN-t soha. A fizetőoldal a PSP hosztolt eleme
(Stripe Elements / Checkout), iframe-en belül.

**2.6 Kettős könyvvitel.** Minden pénzmozgás — vagy orchestrátor módban annak tükre — idempotens,
auditált, kettős könyvviteli tétel. A ledger append-only: javítás csak ellentételező tétellel.

**2.7 EU-first.** OSS ÁFA (a hatályos keret, nem a régi MOSS), fordított adózás, VIES-ellenőrzés,
EU adatrezidencia. Alapértelmezett könyvviteli deviza: **HUF** (a magyar entitás miatt),
prezentációs deviza tetszőleges.

**2.8 Két integrációs út.** A család appjai **közvetlenül** integrálnak (közös ventSSO,
client_credentials service token); a bekötésük önkiszolgálóan, a **wizarddal** is történhet. *(Tulajdonosi döntés, 2026-10-01: a
wizard egy fogyasztó (család)appot köt be egy bérlőbe — nem külső ügyfeleknek szóló merchant portál, az v2-ben marad —; v1-ben megépül, a `WIZARD_ENABLED` élő kapcsoló mögött — `docs/adr/0003-integration-wizard.md`.
Élesítése a ventSSO `client_credentials` grantjára és a HUMAN-QUEUE #102-re vár.)*

**2.9 Null driver mindenre.** Minden külső függőségnek (gateway, invoicer, FX, mail, storage) van
Null implementációja. A rendszer **nulla darab hitelesítő adattal** felépül, elindul és a
teljes tesztkészlet lefut. Az éles kapcsolók (`PAYMENTS_LIVE`, `INVOICING_LIVE`, `FX_LIVE`,
`LEDGER_AUTHORITATIVE`) alapértelmezésben `false`, és emberi jóváhagyás nélkül nem billenthetők.

**2.10 Pénz csak BigInt.** Sehol nincs float. Sem PHP-ban, sem a JSON-ban, sem az adatbázisban.
A séma szintjén kikényszerítve: minden összeg `BIGINT` + külön `currency` oszlop.

---

## 3. Helye az ökoszisztémában

### 3.1 Amit birtokol

- előfizetés-életciklus és annak minden állapotátmenete
- árkatalógus, plan-verziózás, kupon és kedvezmény
- adómeghatározás és az azt alátámasztó bizonyítékok
- számlázási ciklus, arányosítás, számlázási dokumentum
- fizetési kísérlet, visszatérítés, chargeback tükrözés
- dunning és a belőle következő entitlement-változás
- token-egyenleg és token-fogyasztás
- kettős könyvviteli ledger és a PSP-rekonciliáció
- konszolidált pénzügyi olvasó API a ventOS-nak

### 3.2 Amit fogyaszt

| Szolgáltatás | Mire | Megjegyzés |
|---|---|---|
| **ventSSO** | admin bejelentkezés, service token | `resource_access.ventpay.roles` claim. Saját user/password tábla **nincs** |
| **ventMail** | dunning e-mail, nyugta, számla-értesítő | amíg nem él: **log + `TODO: ventMail`**, soha nem saját mailer |
| **ventVault** | fiskális PDF archiválás | `VENTVAULT_ENABLED`; amíg nem él: lokális disk + `TODO: ventVault` |
| **Stripe** | kártyás fizetés, SCA, MIT, dispute | első gateway |
| **Számlázz.hu** | fiskális bizonylat, NAV Online Számla | első invoicer, tenantonként egy |
| **MNB** | devizaárfolyam | napi árfolyamlekérés, snapshot |
| **VIES** | közösségi adószám ellenőrzés | eredmény bizonyítékként eltárolva |

### 3.3 Kit szolgál ki

Minden Venture SaaS: **ventStudio, ventURL, ventDocs, ventPass, ventSupport, ventPost, ventCookie,
ventSign, ventVault, ventMail, ventHub**. Ezek leszerelik a saját számlázási kísérleteiket és a
ventPay entitlement API-ját fogyasztják. A **ventOS** pénzügyi modulja read-only konszolidált
API-n olvas — nem appon-ként külön.

A ventSign speciális eset: token-alapú árazás, 1 lezárt aláírás = 1 token.

### 3.4 A kontraktus, amit a fogyasztó app lát

Négy dolog, semmi több:

1. `GET /v1/entitlements?customer_ref=…` — mit használhat az ügyfél
2. `POST /v1/checkout-sessions` — küldd ide az ügyfelet fizetni
3. `POST /v1/usage` — ennyit fogyasztott (metered és token esetén)
4. webhook: `subscription.changed`, `entitlement.revoked`, `payment.failed`

Ha egy fogyasztó appnak ennél többet kell tudnia, az absztrakció szivárog.

---

## 4. Szereplők, használati esetek, sikerkritériumok

### 4.1 Szereplők

| Szereplő | Ki | Mit csinál |
|---|---|---|
| **super_admin** | Tamás | tenantok, gateway/invoicer connectorok, éles kapcsolók, ledger felülvizsgálat |
| **billing_admin** | pénzügyes | katalógus, kupon, számlázási dokumentum, visszatérítés, dunning felülbírálás |
| **billing_viewer** | ventOS / könyvelő | csak olvasás, export |
| **service** (gép) | család app | client_credentials token, szűk scope-okkal |
| **végfelhasználó** | az app ügyfele | checkout, számlatörténet, fizetési mód, lemondás |

**Szerepkörök — a kód az irányadó (tulajdonosi döntés D2, 2026-10-14).** A megépített
rendszer öt admin szerepkört ismer: `owner`, `admin`, `finance`, `support`, `readonly`.
A fenti három névvel jelölt szereplő ezekre képződik le:

| Szereplő (spec) | Kód szerepkör |
|---|---|
| `super_admin` | `owner` |
| `billing_admin` | `admin` és `finance` |
| `billing_viewer` | `support` és `readonly` |

- A spec további szövegében a három szereplőnév a csoportot jelöli; jogosultsági szabályt a kód-szerepkör nevén kell kimondani.
- Tagság: `workspace_members` tükör, az igazság a ventSSO (saját user tábla nincs).
- Az utolsó `owner` nem távolítható el és nem fokozható le.
- Visszatérítési/jóváírási limit szerepkörönként: `role_limits` (lásd 20.10). *Nem implementált (U9).*

### 4.2 Kulcs használati esetek

1. Egy ventStudio-ügyfél előfizet a Pro planre havi EUR-ban → checkout → fizetés → entitlement él → fiskális számla kiállítva.
2. Ugyanez B2B-ként, német adószámmal → VIES ellenőrzés → fordított adózás → 0% ÁFA + hivatkozás a számlán.
3. Havi planről évesre vált félidőben → arányosítás → különbözet a következő számlán.
4. A kártya lejár → dunning indul → 4 újrapróbálkozás → entitlement fokozatosan visszavonva → visszatérés fizetés után.
5. A ventSign 1000 tokent vásárol → token-egyenleg → aláírásonként 1 token fogy → egyenleg fogytán riasztás.
6. Visszatérítés → sztornó vagy helyesbítő bizonylat → ledger ellentételezés → PSP refund.
7. Hó végén a Stripe payout és a ledger egyenleg eltérése nulla.

### 4.3 Sikerkritériumok

| Mérce | Cél |
|---|---|
| Rekonciliációs eltérés hó végén | **0 Ft** magyarázat nélkül |
| Sikeres fizetés → entitlement él | ≤ 5 s (p95) |
| `GET /v1/entitlements` p95 (cache hit) | ≤ 50 ms |
| Dunning visszanyerési arány | ≥ 35% a lejárt kártyákra |
| Számlázási futás egy ciklusra | 10 000 előfizetés < 10 perc |
| Elveszett webhook | 0 — minden PSP esemény nyersen eltárolva |
| Duplán terhelt ügyfél | **0**, mindig, kifogás nélkül |

---

## 5. Domain modell és modulhatárok

Laravel 12 modularizált monolit, `app/Modules/<Name>`. Modulon belül `Domain / Application /
Infrastructure / Http` rétegek. **Modulhatárt átlépni csak `Domain/Contracts` interfészen,
domain eventen vagy read-model Query objektumon keresztül lehet.** Ezt szerződéses teszt őrzi.

| Modul | Felelősség | Amit soha nem tesz |
|---|---|---|
| **Platform** | Money value object, idempotencia, audit, outbox, TenantContext, RLS | üzleti döntést hoz |
| **Identity** | ventSSO OIDC kliens, service token, szerepkör-leképzés | saját jelszót tárol |
| **Customers** | ügyfél, számlázási profil, cím, adóazonosító, fizetési mód referencia | PAN-t tárol |
| **Catalog** | termék, plan, plan-verzió, ár, sáv, feature, kupon | árat számol futásidőben |
| **Subscriptions** | előfizetés state machine, fázisok, ütemezett változás, arányosítás | pénzt mozgat |
| **Metering** | használat-rögzítés, mérőóra, aggregáció, token-fogyasztás | árat dönt |
| **Billing** | számlázási futás, billing_document, sorok, kedvezmény alkalmazása | fiskális számlát állít ki |
| **Tax** | adómeghatározás, OSS, fordított adózás, VIES, bizonyíték | adótanácsot ad |
| **Payments** | gateway absztrakció, payment intent, refund, dispute, mandátum | fiskális bizonylatot ismer |
| **Invoicing** | invoicer absztrakció, fiskális bizonylat, sztornó, helyesbítő | árat vagy adót számol |
| **Ledger** | számlatükör, kettős könyvviteli tétel, egyenleg, rekonciliáció | üzleti eseményt indít |
| **Dunning** | újrapróbálkozási ütemterv, kampány, türelmi idő | e-mailt küld (ventMail) |
| **Fx** | MNB árfolyam betöltés, snapshot, konverzió | árat felülír |
| **Entitlements** | plan → feature leképzés, olvasó API, cache, invalidáció | jogosultságot dönt el az appban |
| **Webhooks** | bejövő nyers esemény, kimenő kézbesítés, retry, dead letter | üzleti logikát futtat inline |
| **Reporting** | ventOS read-only konszolidált API, MRR/ARR, exportok | ír bárhová |
| **Admin** | admin SPA backend, connector kezelés, audit nézet | megkerüli a modulhatárt |

### 5.1 A függési irány

```
Http → Application → Domain ← Infrastructure
```

A `Domain` semmit nem importál kifelé. Az `Infrastructure` implementálja a `Domain/Contracts`
interfészeit. Egy modul `Application` vagy `Infrastructure` névtere **más modulból soha nem
importálható** — ezt a `tests/Contract/ModuleBoundariesTest.php` bukásra viszi.

### 5.2 Az esemény-gerinc

Minden modulközi kommunikáció domain event, **outbox táblán keresztül**, ugyanabban a tranzakcióban
mentve, mint az állapotváltozás. Így nincs olyan eset, hogy az esemény elment, de az állapot nem
mentődött el, vagy fordítva.

---

## 6. Pénzkezelés — Money, deviza, kerekítés

### 6.1 A Money value object

Két mező: `amount` (int, minor unit) és `currency` (ISO 4217). Nincs harmadik. Nincs `float`
konstruktor. Két különböző devizájú Money összeadása kivétel, nem implicit konverzió.

Az adatbázisban: `amount_minor BIGINT NOT NULL`, `currency CHAR(3) NOT NULL`. Sehol nincs
`DECIMAL`, sehol nincs `FLOAT`, sehol nincs egyetlen oszlopba sűrített `"1234.56 EUR"` string.

### 6.2 Devizakitevő

A minor unit nem mindig század. A rendszer egy explicit kitevő-táblát használ, nem feltételezést:

| Deviza | Kitevő | 1 egység = |
|---|---|---|
| EUR, USD, GBP, CHF | 2 | 100 minor |
| **HUF** | **0** | **1 minor** |
| JPY | 0 | 1 minor |

A HUF nulla tizedesjegyű. Aki forintot fillérben tárol, az kétszer téved: egyszer a valóságról,
egyszer a Stripe-ról — mert a Stripe a HUF-ot a saját API-jában eltérően kezeli (a kimenő
összegnek 100 többszörösének kell lennie). Ez **kizárólag a Stripe adapter felelőssége**, a
domain nem tud róla. Az adapternek van rá dedikált tesztje, és a szabály az élesítés előtt
ellenőrizendő a hatályos Stripe dokumentációban.

### 6.3 Kerekítés

- **Allokáció:** kedvezmény, arányosítás és adó szétosztásánál a *largest remainder* módszer.
  A részek összege bitre egyenlő az egésszel. Property-based teszt őrzi: bármely összeg, bármely
  osztásra, az összeg megmarad.
- **Adókerekítés:** DOKUMENTUM-szinten, egyszer: az adót a bizonylat nettóján (bruttó soroknál a bruttón) számoljuk egy
  kerekítéssel, a soronkénti adó ennek largest remainder szerinti szétosztása — nem soronkénti kerekítés, amit utólag
  összegzünk. A nettó (exclusive) út is mindig így működött (`LineTax`); a korábbi „soronként számolunk" mondat a kódra
  sosem volt igaz, ezt javítja a mostani szöveg. A kerekítési irány konfigurált (`half_up`), és a bizonylaton látszik.
- **Bruttó (inclusive) ár** (M7.4, ADR 0008): az adó a bruttóból vonódik ki, `adó = kerekít(bruttó × kulcs / (1 + kulcs))`,
  egész aritmetikával, egyetlen kerekítéssel; `nettó = bruttó − adó` kivonással, nem második kerekítéssel. A sorok adója largest
  remainder módszerrel osztódik, a részek összege bitre az egész. A bizonylaton mindig mind a három érték áll: nettó, adó, bruttó.
- **Tilos:** kerekíteni köztes lépésben, majd újra kerekíteni. Egy összeg életében egy kerekítés van.

---

## 7. FX — MNB árfolyam

### 7.1 Miért MNB

Két különböző okból kell árfolyam, és fontos, hogy ne keveredjenek:

1. **Jogi kötelezettség.** Devizás számlán a fizetendő ÁFA összegét forintban is fel kell tüntetni.
   A választott árfolyamforrás (MNB) alkalmazása következetes kell legyen, és az adóhatóság felé
   bejelentendő. Ez a HUMAN-QUEUE tétele, nem kódfeladat.
2. **Belső normalizálás.** A ledger könyvviteli devizája HUF; minden nem-HUF tétel HUF
   ellenértékkel is könyvelődik, hogy az egyenlegek összeadhatók legyenek.

Ez a kettő **nem ugyanaz az árfolyam-pillanat**, és a rendszer külön is tárolja őket.

### 7.2 Árfolyam-pillanat

| Használat | Melyik árfolyam |
|---|---|
| Adó forintosítása a bizonylaton | a teljesítés napjára érvényes MNB középárfolyam |
| Ledger normalizálás | a könyvelési tétel napjára érvényes MNB középárfolyam |
| Katalógus fallback konverzió | a legutolsó sikeres napi snapshot |

Minden konverzió eltárolja a felhasznált `fx_rate_id`-t. Egy összeg utólag mindig rekonstruálható:
melyik napi jegyzésből, milyen szorzóval lett.

### 7.3 Betöltés és hibatűrés

Napi ütemezett job húzza az MNB jegyzéseket, és `fx_rates` táblába írja (`currency`, `unit`,
`rate`, `quote_date`, `source`, `fetched_at`). Idempotens: ugyanarra a napra és devizára egy sor.
Az MNB szolgáltatás elérhetőségét és a pontos hívási formát az élesítés előtt ellenőrizni kell.

Ha nincs friss jegyzés: a rendszer **nem talál ki árfolyamot**. Az utolsó ismert jegyzést
használja, `stale=true` jelöléssel, és riasztást ad. Ha a jegyzés a küszöbnél (`FX_MAX_STALE_DAYS`,
alap 5 naptári nap — a leghosszabb hazai közlési szünet, húsvét és karácsony, HUMAN-QUEUE #5, 2026-10-28) régebbi,
a devizás bizonylat-kiállítás **leáll**, nem becsül.

### 7.4 A multi-currency modell — döntés

*Ár-feloldás: ADR 0008. Az MNB-fallback (`fx_fallback_enabled`, bérlőnként) megvalósítva (`v1.48.0`, HUMAN-QUEUE #178 (e)): a származtatott ár a fázison rögzül, a `derived=true` a `price_source = 'fx_derived'`. Az országszintű felülírás megvalósítva (M7.3, `v1.40.0`): a futó előfizetés országát a fázis nyitásakor rögzítjük, a megújítás önmagában nem áraz újra. A `tax_behavior` még nem implementált (M7.4).*

> **Ez a nyitott döntés le van zárva, felülírható.** A választás: **fix per-deviza katalógus
> az elsődleges, MNB konverzió a másodlagos.**

- Egy `plan_version`-höz devizánként külön `price` sor tartozik. Ez az ár az, amit az ügyfél lát
  és fizet. Kerek, marketingelt szám, nem árfolyam-függő.
- Ha egy devizára nincs explicit ár, és a tenanton be van kapcsolva a `fx_fallback_enabled`
  (alap: **false**), akkor a rendszer az alap-deviza árából számol MNB-vel, a `fx_rounding_rule`
  szerint kerekítve, és a származtatott árat **eltárolja** `derived=true` jelöléssel. Nem számol
  újra minden kérésnél — az árnak stabilnak kell lennie.
- Meglévő előfizetés árát árfolyammozgás **soha** nem változtatja meg. Az ár a `subscription_item`-en
  rögzül a megújításig.

**Miért így:** az automatikus FX-konverzió ügyféloldalon kiszámíthatatlan árat, támogatási terhet
és a megújításkor felbukkanó „miért lett drágább" beszélgetést szüli. A fix katalógus drágább
karbantartani, de az ár termékdöntés, nem árfolyamdöntés.

---

## 8. Katalógus — termék, plan, ár, feature, kupon

### 8.1 Hierarchia

```
Product (ventStudio)
  └── Plan (Pro)
        └── PlanVersion (v3, hatályos 2026-07-01-től)
              ├── Price (EUR / month / 29.00)
              ├── Price (HUF / month / 11 900)
              └── PlanFeature (projects: 50, storage_gb: 100, ai_credits: 2000)
```

### 8.2 Plan-verziózás

Az ár- és feature-változás **soha nem módosít meglévő sort**. Új `plan_version` jön létre.
A futó előfizetések a saját verziójukon maradnak, amíg explicit migráció nem történik.
Ez a grandfathering alapja, és utólag nem pótolható, ha az első naptól nincs meg.

### 8.3 Árazási modellek

| Modell | Leírás |
|---|---|
| `flat` | fix díj periódusonként |
| `per_unit` | egységár × mennyiség |
| `tiered_graduated` | sávos, sávonként eltérő egységár, halmozódó |
| `tiered_volume` | sávos, az egész mennyiség a legmagasabb elért sáv áron |
| `package` | csomagegység (pl. 1000 token / 50 EUR) |
| `metered` | utólagos, a periódus végén aggregált használat alapján |

### 8.4 Kupon és kedvezmény

Kupon: `percent` vagy `amount`, `duration` (`once` / `repeating(n)` / `forever`), érvényességi
ablak, felhasználási limit, plan- és deviza-kötés. Az alkalmazott kedvezmény külön rekord
(`discounts`), nem a kuponsor módosítása — mert a kupon utólag változhat, az alkalmazás nem.

**Halmozás:** alapértelmezésben egy előfizetésre egy aktív kupon. Halmozás csak explicit
`stackable=true` esetén, és a sorrend rögzített (előbb az összeg, aztán a százalék).

---

## 9. Előfizetés-életciklus

### 9.1 Állapotgép

```
                  ┌──────────────┐
                  │  incomplete  │──(24h)──> incomplete_expired
                  └──────┬───────┘
                 első fizetés ok
                         ▼
   ┌──────────┐    ┌──────────┐    ┌───────────┐    ┌──────────┐
   │ trialing │──> │  active  │──> │ past_due  │──> │  unpaid  │
   └──────────┘    └────┬─────┘    └─────┬─────┘    └────┬─────┘
                        │  ▲             │ fizetés ok    │
                        │  └─────────────┘               │
                        ▼                                ▼
                   ┌────────┐                      ┌───────────┐
                   │ paused │                      │ canceled  │
                   └────────┘                      └───────────┘
```

Az átmenetek **táblázatban** vannak definiálva, nem `if`-ekben szétszórva. Nem engedélyezett
átmenet kivételt dob. Minden átmenet `subscription_events` sort ír, okkal és kiváltó eseménnyel.

| Állapot | Entitlement | Számlázás |
|---|---|---|
| `incomplete` | nincs | függő első fizetés |
| `trialing` | teljes | nincs |
| `active` | teljes | ciklikus |
| `past_due` | teljes, türelmi időn belül | dunning fut |
| `unpaid` | **visszavonva** | dunning kimerült |
| `paused` | konfigurált (alap: nincs) | szünetel |
| `canceled` | periódus végéig vagy azonnal | nincs |

### 9.2 Arányosítás (proration)

**Döntés:** az arányosítás alapértelmezésben **a következő számlán jelenik meg sorként**, nem
azonnali számlaként. Azonnali számlázás opcionális, plan-változásonként (`proration_behavior`).

Algoritmus, naptári nap alapon:

1. A régi tételre jóváíró sor: a hátralévő napokra eső, fel nem használt összeg.
2. Az új tételre terhelő sor: a hátralévő napokra eső összeg.
3. Mindkettő ugyanazzal a `proration_date`-tel, ugyanarra a periódusra hivatkozva.
4. A két sor adója külön kerül meghatározásra — a jóváírás a **régi** adókulccsal, mert az
   eredeti ügylet akkor keletkezett.

Ami tilos: nettó különbözetet számolni és egy sorként kiírni. A könyvelés és a helyesbítő
bizonylat is a két külön sort igényli.

**Rövidített ablak** (M6.5, tulajdonosi döntés 2026-09-18, HUMAN-QUEUE #20): ha az előfizetés a
periódusban csomagot vált, majd a periódus vége előtt megszűnik, az alapsor a periódus eleji
plan leszolgált napjaié, és minden váltás a váltástól a **leszolgált végig** arányosul. Egy
nap ára ilyenkor is a TELJES periódusból jön. Egy szakasz [b, u) része az első u nap része
mínusz az első b napé (`allocate([d, T−d])[0]`, ugyanaz a felosztás, mint a leszolgált
alapsoré), így a részek kioltják egymást: egy plan sorai együtt pontosan egy kerekítést adnak
az érvényben töltött napjaira — ugyanazt, amit rövidítés nélkül fizetne értük.

### 9.3 Ütemezett változások

A `subscription_schedules` tábla jövőbeli fázisokat tárol (pl. „a következő megújuláskor Pro-ról
Business-re"). A számlázási futás a fázist a periódushatáron aktiválja. Az ütemezett változás
visszavonható, amíg nem hajtódott végre.

### 9.4 Lemondás

Két mód: `at_period_end` (alap) és `immediate`. Az azonnali lemondás arányos jóváírást
generálhat (`prorate_on_cancel`, alap: false). Visszaállítás (`resume`) a periódus végéig
lehetséges, utána új előfizetés jön létre.

*A mentőajánlatos lemondási flow: ADR 0009 (M7.5), megvalósítva a `v1.37.0`-ban — `POST /v1/subscriptions/{id}/cancellation-sessions` → `/p/cancel/{token}`, `GET …/save-offer`, `POST …/save-offer/accept`, a `/cancel` opcionális `reason_code`/`reason_text`-tel; admin `/admin/retention`. A hosztolt oldal a periódus végére mond le; új állapot nincs. Nyitott: HUMAN-QUEUE #175.*

---

## 10. Számlázási ciklus és a belső számlázási dokumentum

### 10.1 A számlázási futás

Ütemezett job, tenantonként, órás bontásban futtatva. Minden lépés idempotens és folytatható.

```
kiválasztás → per előfizetés lock → sorok gyűjtése → kedvezmény → adó
  → billing_document draft → finalize → fizetési kísérlet → fiskális bizonylat kérése
```

Idempotencia kulcsa: `(subscription_id, period_start, period_end)`. Ha ugyanarra a periódusra
már van dokumentum, a futás átugorja. Ez az a garancia, ami miatt a job biztonságosan
újraindítható a nap közepén is.

### 10.2 A billing_document állapotai

```
draft ──> open ──> paid
   │        │
   │        ├──> void
   │        ├──> uncollectible
   │        └──> credited
   └──> void
```

- **draft:** még módosítható, sorok hozzáadhatók (pl. arányosítás, metered használat).
- **open:** véglegesítve, összegei fagyottak, adó meghatározva, fizetésre vár. Innen sor nem
  módosítható — csak jóváíró dokumentummal ellentételezhető.
- **credited:** a helyesbítők a még ki nem fizetett bizonylatot teljesen kivezették — semmivel
  nem tartozik (HUMAN-QUEUE #65, 2026-09-28). Csak `open`-ből, és csak ha a helyesbített
  összeg pontosan a végösszeg (adatbázis-kényszer). A kifizetett, teljesen helyesbített
  bizonylat `paid` marad: ott a helyesbítő visszajárót hozott létre. Ha egy függő fizetés
  mégis befut egy `credited` bizonylatra, az `payment.money_after_close` riasztás, nem fizetés.
- **paid / void / uncollectible / credited:** végállapotok.

A `draft → open` átmenet az a pont, ahol az adómeghatározás lefut és **rögzül**. Utólag az
adókulcs változása nem hat vissza.

### 10.3 Sorok

| Sor típus | Mikor |
|---|---|
| `subscription` | ciklikus díj |
| `proration_credit` / `proration_debit` | plan-váltás |
| `usage` | metered aggregátum |
| `one_time` | egyszeri tétel |
| `discount` | kedvezmény (negatív) |
| `token_package` | token-csomag vásárlás |

Minden sor hordozza: `quantity`, `unit_amount_minor`, `amount_minor`, `currency`, `tax_rate_id`,
`tax_amount_minor`, `period_start`, `period_end`, `plan_version_id`.

---

## 11. Adó — OSS, reverse charge, VIES, bizonyítékok

> **Figyelem:** ez a fejezet mérnöki keret, nem adótanács. Az OSS-regisztráció, az árfolyamválasztás
> bejelentése, a számlaszöveg-követelmények és a küszöbértékek **adótanácsadói megerősítést
> igényelnek az élesítés előtt**. Ez HUMAN-QUEUE tétel, kódból nem oldható meg.

### 11.1 A döntési fa

```
Digitális szolgáltatás (TBE), teljesítési hely = a vevő helye
        │
        ├── vevő EU-n kívül ────────────> nincs EU ÁFA, „outside scope" hivatkozás
        │
        ├── vevő B2B, EU, érvényes VIES ─> fordított adózás, 0%, „reverse charge" hivatkozás
        │
        ├── vevő B2B, EU, érvénytelen VIES ─> B2C-ként kezelve
        │
        ├── vevő B2C, EU, más tagállam ──> a vevő tagállamának kulcsa, OSS bevallás
        │
        └── vevő B2C vagy B2B belföld ───> magyar kulcs, belföldi ÁFA
```

### 11.2 Bizonyítékok

B2C esetén a vevő helyét **legalább két, egymásnak nem ellentmondó bizonyítékkal** kell
alátámasztani. A rendszer gyűjti és a bizonylathoz csatolja:

| Bizonyíték | Forrás |
|---|---|
| számlázási cím országa | ügyfél megadja |
| IP-cím országa | a checkout kérésből, **országra redukálva**, nyers IP nélkül |
| fizetési eszköz országa | a PSP adja (BIN ország) |
| telefonszám országhívó | ha van |

Ha a bizonyítékok ellentmondanak, a dokumentum nem véglegesíthető automatikusan — emberi
elbírálásra kerül. Nem „a legvalószínűbbet" választja.

### 11.3 VIES

A közösségi adószám ellenőrzése a véglegesítés előtt fut, az eredmény `vies_checks` sorban
rögzül (kérés időbélyeg, konzultációs azonosító, válasz). A VIES kimaradása gyakori: ha nem
elérhető, a rendszer a **legutóbbi sikeres ellenőrzést** használja, ha az `VIES_CACHE_DAYS`-nél
frissebb; egyébként a bizonylat B2C-ként vagy emberi elbírálásra megy.

### 11.4 Adókulcs-tábla

`tax_rates`: `country`, `kind` (standard / reduced / zero / exempt), `rate_bps` (bázispont, int),
`valid_from`, `valid_to`, `source`. Kulcsváltozás = új sor, soha nem UPDATE. A bizonylat a
konkrét `tax_rate_id`-t tárolja, nem a százalékot — így visszamenőleg is rekonstruálható.

A kulcs a bruttó (inclusive) áraknál is innen jön (M7.4): a `prices.tax_behavior` csak azt mondja meg, hogy az összeg
tartalmazza-e az adót, a kulcsot soha nem.

---

## 12. Fizetés — gateway absztrakció és a Stripe adapter

### 12.1 A `PaymentGateway` interfész

```php
interface PaymentGateway
{
    public function capabilities(): GatewayCapabilities;
    public function createSetupIntent(SetupIntentRequest $r): SetupIntentResult;
    public function createPaymentIntent(PaymentIntentRequest $r): PaymentIntentResult;
    public function confirmOffSession(OffSessionRequest $r): PaymentIntentResult;
    public function refund(RefundRequest $r): RefundResult;
    public function detachPaymentMethod(string $token): void;
    public function verifyWebhook(string $payload, array $headers): WebhookVerification;
    public function parseEvent(string $payload): GatewayEvent;
}
```

A `GatewayCapabilities` deklarálja, mit tud az adapter: `recurring`, `mit`, `three_ds`,
`delayed_capture`, `partial_refund`, `multi_currency`, `payout_reporting`. A core **soha nem
feltételez képességet** — ha egy művelet nem támogatott, az `UnsupportedCapability` kivétel,
és a hívó ág ezt kezeli. Így vehető fel a SimplePay és a Barion törés nélkül.

### 12.2 Állapotgép

```
requires_payment_method → requires_confirmation → requires_action → processing
                                                                        ├─> succeeded
                                                                        ├─> failed
                                                                        └─> canceled
```

### 12.3 SCA, 3DS, MIT

- **Első fizetés:** on-session, 3DS challenge lehetséges, `requires_action` állapotban a
  fogyasztó app redirectel.
- **Megújítás:** off-session MIT (merchant-initiated transaction), a tárolt mandátumra
  hivatkozva. Ha a bank challenge-t kér, a fizetés `requires_action`-be esik, és a rendszer
  **nem próbálja meg némán újra** — értesítést generál, hogy az ügyfél on-session megerősítse.
- **Mandátum:** minden tárolt fizetési módhoz mandátum-rekord tartozik (mikor, milyen szöveggel,
  milyen IP-ről járult hozzá a jövőbeli terhelésekhez). Enélkül a MIT vitatható.

### 12.4 Idempotencia

Minden kimenő gateway hívás visz idempotencia-kulcsot, ami a **belső művelet** azonosítójából
származik, nem véletlenszám. Így egy megismételt job ugyanazt a kulcsot küldi, és a PSP nem
terhel kétszer. A kulcs a `payment_attempts` sorban eltárolva.

### 12.5 Bejövő webhook

**Soha nem bízunk a webhook payloadban közvetlenül.** A folyamat:

1. Aláírás ellenőrzés (Stripe: `Stripe-Signature`, időtűrés 300 s).
2. A törzs `gateway_events` táblába, append-only, a szolgáltatói esemény-azonosítóval
   mint unique kulccsal. Duplikátum = 200 OK, feldolgozás nélkül. **A törzs SZŰRVE íródik**
   (`PayloadRedaction`: kártyalejárat, nyers IP és kártyaszám-gyanús szöveg nélkül — 2. és 12. tiltás),
   mellette a ténylegesen érkezett bájtok SHA-256 lenyomata. Vitában a nyers üzenet nem mutatható be,
   csak az, hogy amit kaptunk, annak ez volt a lenyomata (tulajdonosi döntés, 2026-10-26 és 2026-10-28,
   HUMAN-QUEUE #31).
3. Válasz azonnal 200-zal. **A feldolgozás aszinkron.**
4. A feldolgozó job **visszakérdez a PSP-hez** a hivatkozott objektum aktuális állapotáért,
   és azt tekinti igaznak. A webhook csak trigger, nem adatforrás.
5. Sorrend-függetlenség: az események érkezhetnek fordítva. A feldolgozó a szolgáltatói
   objektum-verziót nézi, és régebbi állapotot nem ír felül.

### 12.5a Az Elavon adapter (`v1.22.0`, tulajdonosi döntés 2026-11-01)

Az Elavon Payment Gateway (EPG) a harmadik adapter; a Vemoa-előfizetés 2026-11-01 és 2026-12-11 között erre volt tervezve (lásd lent). Képességek:
`recurring`, `mit`, `three_ds`, `partial_refund`, `hosted_checkout` — **nincs** `disputes`,
`payout_reporting` (az API-ban nincs olvasható vita és elszámolási riport), `delayed_capture` (a
szerződésben nincs capture-művelet; minden terhelés azonnal capture-ölt) és `multi_currency`.

- **Kártyamentés:** az Elavon hosztolt oldalán (`payment-method-sessions`, teljes oldalas átirányítás,
  3-D Secure) — SAQ-A marad. A checkout hivatkozása a session, a token a mentett kártya.
- **Megújítás:** kereskedő által kezdeményezett eladás a mentett kártyán (`merchantInitiated` +
  credential-on-file típus); az Elavon saját plan/subscription objektumát nem használjuk.
- **Idempotencia (12.4):** az Elavonnak nincs idempotencia-fejléce; minden írás a belső műveletből
  származtatott `customReference`-et visz, és írás előtt, valamint meg nem hallott válasz után erre
  keresünk — újraírás csak akkor, ha nincs ilyen objektum.
- **Visszatérítés:** elszámolt eladásra `refund`; el nem számoltra a teljes összeg `void`-dal;
  el nem számolt részleges visszatérítés később.
- **Webhook (12.5):** push (`signature-<SignerID>` = Base64(SHA-512(base64decode(titok) ‖ törzs)),
  időbélyeg nélkül, konstans idejű összehasonlítás, 201-es nyugta) ÉS pull (`ventpay:poll-gateway-
  notifications`, ötpercenként, `GET /notifications`) — ugyanabba a csővezetékbe, az értesítés
  azonosítójával deduplikálva, és mindig visszakérdezve. *(`v1.24.0`, tulajdonosi döntés 2026-12-11: a pull csak
  akkor olvas, ha valamely bérlőnek az adott világban AKTÍV Elavon-fiókja van, vagy egy nem aktív fiókján még élő
  objektum: le nem választott kártya, nyitott kártyaoldal, le nem zárt fizetés vagy visszatérítés (bármilyen korú),
  illetve `poll_object_horizon_days` (180, padló 120) napon belüli fizetés. Üres, nem aktív
  fiókra nem hív és nem riaszt.)*
- **A `vemoa` bérlő 2026-12-11 óta ismét Stripe-on** (Connect-prompt 0.3); az adapter él, a bérlőnél nem aktív,
  `ventpay:activate-gateway`-jel visszakapcsolható (`docs/elesitesi-lepesek.md` 0.4).
- A sandboxban megerősítendő feltevések: HUMAN-QUEUE #142; a hozzájárulás-szöveg és az ÁSZF-elfogadás
  az Elavon oldalán nem jeleníthető meg: #143.

**A NovoPayment integrációs jegyzetei (a kereskedői szerződéssel, 2026-11-03)** — mind az EPG v1-re
mutatnak, amire az adapter épült; az összevetés eredménye:

- **Hosztok (EU):** sandbox (UAT) `https://uat.api.converge.eu.elavonaws.com/`, éles
  `https://api.eu.convergepay.com/`. A sandbox-rés zárt listáján csak az UAT-hoszt van
  (`ElavonCredentials::SANDBOX_HOSTS`); a korábbi `api.sandbox.elavonpayments.com` nem az EU-kereskedők
  sandboxa, lekerült. A hosztolt kártyaoldal csak a világa zárt kódbeli listáján lévő hosztra visz
  (sandbox: `uat.hpp.converge.eu.elavonaws.com`; éles: `hpp.eu.convergepay.com`, `hpp.eu.elavonpayments.com`; az
  `ELAVON_HOSTED_HOSTS` csak szűkíthet; éles világban sandbox/UAT hoszt soha) — a valódi oldalhoszt a sandboxban
  ellenőrizendő, élesítési kapu (#142 a).
- **Hitelesítő adatok:** a NovoPayment négyet ad: *Processor Id, Public Key, Private Key, Merchant Alias*.
  A ventPay a **Merchant Alias**-t és a **Private Key**-t (`sk_…`) használja (HTTP Basic); a Public Key
  csak beágyazott mezőkhöz (hosted fields) kellene, a Processor Id-t az API egyik általunk használt hívása
  sem kéri — egyiket sem tároljuk.
- **Fizetőoldal (payment session) és a 3DS „N” szabály:** a ventPay nem nyit payment sessiont (nincs
  vevő jelenlétében induló eladás, a `createPaymentIntent` elutasít), így a NovoPayment payment-page
  folyamata (order → payment session → visszatérés → visszakérdezés) és a „10 EUR fölött
  `threeDSecure.transactionStatus = "N"` → eldobni” ajánlás itt nem alkalmazható. A payment sessiont és a
  payment-method sessiont nem keverjük: kártyát csak `payment-method-sessions` ment, `doThreeDSecure: true`.
- **Kártyamentés értesítés nélkül:** a NovoPayment szerint mentett kártya létrehozásakor *nem* keletkezik
  értesítés. A ventPay nem is vár rá: a pull-feed ötpercenként a `payment-method-sessions` listát olvassa
  (`modifiedAt`), és a kész oldalt visszakérdezi (`findCheckoutSession` → `findSetup`). Visszatéréskor a
  ventPay nem olvas azonnal (a visszatérési cím a hívó appé) — a késés legfeljebb egy pull-ciklus.
- **Előfizetés:** az Elavon Plans/Subscriptions terméke terhelésenként értesít, de *„in Subscriptions there
  is no ThreeDSecureV2 on transactions, hence Liability is always on Merchants”*. Döntésünk marad: saját
  ütemező, kereskedő által kezdeményezett (MIT) terhelés a mentett kártyán — ennek is a kereskedőé a
  felelőssége (liability shift nincs); az első, kártyamentő oldal 3DS-sel fut.
- **Webhook:** a NovoPayment ajánlása a push a polling helyett. Kereskedőnként a NovoPayment regisztrálja:
  *Merchant alias, Company name, E-mail, Specific Endpoint Url* + a domain tulajdonjogának igazolása
  (a módját a NovoPayment adja meg). A ventPay végpontja `https://pay.ventureco.app/webhooks/elavon`
  (201-gyel nyugtáz); a pull marad, a push nélkül is minden működik.
- **Payment links:** elérhető lehetőség (link küldése a vevőnek), most nem használjuk.
- **Back office:** `https://portal.eu.convergepay.com` (e-mail + jelszó + e-mailes egyszer használatos
  kód). Elszámolás előtt void, utána refund — egyezik az adapter logikájával; a napi automatikus
  elszámolás (auto-settle) időpontja a portálon állítható.

### 12.6 Dispute / chargeback

A dispute külön életciklus (`warning_needs_response` → `needs_response` → `under_review` →
`won` / `lost`). Elveszített dispute: ledger ellentételezés + dispute-díj ráfordítás +
entitlement-döntés (alap: azonnali visszavonás, felülbírálható). **Token-rendelésen** (HUMAN-QUEUE #87,
2026-10-28) a fel nem használt tokenek visszavonódnak, és pontosan az értékükre helyesbítő készül, ami
a követelést csökkenti — visszajárót nem könyvel, mert a pénz a vevő bankján át már visszament
(37-es aranyminta). A vita gazdája a tulajdonos (HUMAN-QUEUE #7).

---

## 13. Fiskális számlázás — invoicer absztrakció és a Számlázz.hu adapter

### 13.1 Az `Invoicer` interfész

```php
interface Invoicer
{
    public function capabilities(): InvoicerCapabilities;
    public function issue(IssueInvoiceRequest $r): FiscalDocumentResult;
    public function storno(StornoRequest $r): FiscalDocumentResult;
    public function correct(CorrectionRequest $r): FiscalDocumentResult;
    public function proforma(ProformaRequest $r): FiscalDocumentResult;
    public function receipt(ReceiptRequest $r): FiscalDocumentResult;
    public function fetchPdf(string $externalId): PdfResult;
}
```

**Tenantonként pontosan egy invoicer.** Ezt adatbázis-szintű részleges unique index kényszeríti
ki (`WHERE kind = 'invoicer' AND active`).

### 13.2 A kiállítás folyamata

```
billing_document (open) ──> fiscal_document (pending)
                              │
                              ├─ sikeres ─> issued (külső sorszám + PDF + NAV státusz)
                              └─ hiba ───> failed ─(retry, exponenciális)─> pending
```

A `fiscal_document_attempts` minden kísérletet rögzít: kimenő payload hash, válasz, hibakód,
időpont. Ez az, ami egy adóhatósági vitában megvédhető.

**Kritikus szabály:** a fiskális kiállítás **soha nem blokkolja a fizetést**, és fordítva.
A kettő külön életciklus, külön retry-jal. Egy Számlázz.hu kimaradás nem állíthatja meg a
bevételt, és egy kártyahiba nem hagyhat számlázatlan teljesítést.

### 13.3 Számlázz.hu adapter

XML alapú Agent API, agent kulccsal. A használt műveletek: számla kiállítás, sztornó,
helyesbítő, díjbekérő, nyugta; a válasz tartalmazza a kiállított sorszámot és a PDF-et,
hiba esetén hibakódot. A NAV Online Számla jelentést a Számlázz.hu végzi — a ventPay
**nem hív NAV-ot közvetlenül**, csak a visszakapott státuszt tárolja.

Az adapter felelősségei, amik nem szivárognak ki:

- XML felépítés és karakterkódolás
- a fizetési mód és teljesítési dátum leképzése a szolgáltató szótárára
- devizás számla esetén a HUF ÁFA-érték átadása a 7. fejezet szerinti árfolyammal
- a sztornó és a helyesbítő közti választás: **teljes visszatérítés → sztornó**,
  **részleges vagy adatjavítás → helyesbítő**

A mezőnevek és a hibakód-szótár az élesítés előtt a hatályos Agent API dokumentáció ellen
ellenőrizendő — HUMAN-QUEUE tétel.

### 13.4 PDF archiválás

A visszakapott PDF a ventVaultba kerül (`VENTVAULT_ENABLED=true` esetén), különben lokális
diskre `TODO: ventVault` jelöléssel. Megőrzés: a számviteli bizonylatokra vonatkozó törvényi
határidő (Magyarországon 8 év) — konfigurált, nem beégetett érték.

---

## 14. Kettős könyvvitel — ledger és rekonciliáció

### 14.1 Miért van saját ledger orchestrátor módban is

Mert a PSP nem tudja, mi az árbevétel. Tudja, hogy pénz jött; nem tudja, hogy abból mennyi
halasztott bevétel, mennyi ÁFA, mennyi token-kötelezettség. A ledger a ventPay értelmezése a
pénzről, és ez az, amit a ventOS és a könyvelés olvas.

### 14.2 Számlatükör (javaslat — emberi jóváhagyás előtt)

| Kód | Név | Típus |
|---|---|---|
| 1100 | PSP követelés | eszköz |
| 1200 | Vevőkövetelés | eszköz |
| 1300 | Bankszámla (v2) | eszköz |
| 2100 | Fizetendő ÁFA | kötelezettség |
| 2200 | Halasztott bevétel | kötelezettség |
| 2300 | Token-kötelezettség | kötelezettség |
| 2400 | Visszatérítési kötelezettség | kötelezettség |
| 2500 | Merchant tartozás (v2) | kötelezettség |
| 4100 | Előfizetési bevétel | bevétel |
| 4200 | Token bevétel | bevétel |
| 4300 | Egyszeri díj bevétel | bevétel |
| 5100 | PSP díj | ráfordítás |
| 5200 | Chargeback díj | ráfordítás |
| 5300 | Árfolyam-különbözet | ráfordítás / bevétel |

> **A számlatükör emberi kapu.** A `LEDGER_AUTHORITATIVE=true` kapcsoló csak azután billenthető,
> hogy a fenti tükröt és a leképzéseket könyvelő átnézte. Addig a ledger fut, tételt ír, de
> nem tekintjük hivatalos forrásnak. Ugyanaz a minta, mint a Clave escrow moduljánál.

### 14.3 Tipikus tételek

**Bizonylat véglegesítése (nettó 100 EUR + 27% ÁFA):**

| Számla | Tartozik | Követel |
|---|---|---|
| 1200 Vevőkövetelés | 127,00 | |
| 4100 Előfizetési bevétel | | 100,00 |
| 2100 Fizetendő ÁFA | | 27,00 |

**Sikeres fizetés (PSP díj 3,20):**

| Számla | Tartozik | Követel |
|---|---|---|
| 1100 PSP követelés | 123,80 | |
| 5100 PSP díj | 3,20 | |
| 1200 Vevőkövetelés | | 127,00 |

**Token-csomag vásárlás → fogyasztás:** vásárláskor `2300 Token-kötelezettség` javára,
fogyasztáskor `2300` terhére és `4200 Token bevétel` javára. Így a fel nem használt token
kötelezettségként látszik, nem bevételként.

### 14.4 Kényszerek

- Minden `journal_entry` kiegyenlített: a hozzá tartozó `journal_lines` tartozik- és
  követel-összege egyenlő. **Adatbázis trigger kényszeríti**, nem alkalmazáslogika.
- Append-only: `journal_lines`-ra nincs UPDATE és DELETE grant az alkalmazás role-nak.
- Javítás kizárólag ellentételező tétellel, `reverses_entry_id` hivatkozással.
- Kézi tétel csak négy szem elvvel (`created_by` ≠ `approved_by`), és csak `finance` vagy magasabb szerepkörrel (D2, ADR 0006).

### 14.5 Rekonciliáció

Napi job: a PSP payout- és balance-tranzakció listáját összeveti a ledger `1100` egyenlegével.
Eltérés esetén `reconciliation_items` sor keletkezik, típusonként (hiányzó esemény, ismeretlen
tranzakció, összeg-eltérés, árfolyam-különbözet). A hó végi zárás feltétele: **nyitott,
magyarázat nélküli rekonciliációs tétel nincs.**

---

## 15. Dunning és entitlement

### 15.1 Újrapróbálkozási ütemterv

Konfigurálható, alapértelmezés: **1. nap, 3. nap, 5. nap, 7. nap**, majd feladás.
A próbálkozások helyi idő szerint munkanapi ablakban futnak (a hétvégi kísérlet rosszabbul
teljesít), és a hibakód szerint differenciálnak:

| PSP hibakód-osztály | Viselkedés |
|---|---|
| `insufficient_funds` | teljes ütemterv, célszerűen fizetésnap környékén |
| `expired_card` | azonnali ügyfél-értesítés, kártyafrissítés kérése, ritkább retry |
| `do_not_honor` | teljes ütemterv |
| `stolen_card` / `fraudulent` | **nincs retry**, fizetési mód azonnal leválasztva |
| `authentication_required` | nincs néma retry, on-session megerősítés kérése |

### 15.2 Entitlement-lépcső

| Nap | Állapot | Entitlement |
|---|---|---|
| 0 | `past_due` | teljes |
| 7 | `past_due` | teljes, banner az appban |
| 14 | `unpaid` | **read-only** (adat elérhető, írás tiltva) |
| 30 | `canceled` | visszavonva, adat megőrizve a retenciós ideig |

A fokozatosság szándékos: az azonnali kizárás visszaszerezhetetlenné teszi az ügyfelet, a
végtelen türelem pedig ingyen szolgáltatás.

### 15.3 Az entitlement kontraktus

```
GET /v1/entitlements?customer_ref=ventstudio:tenant_42
→ {
    "plan": "pro",
    "status": "active",
    "features": { "projects": 50, "storage_gb": 100, "ai_credits": 2000 },
    "access": "full",
    "valid_until": "2026-10-09T00:00:00Z",
    "etag": "..."
  }
```

A fogyasztó app **cache-eli** `valid_until`-ig vagy az `entitlement.changed` webhookig.
Ha a ventPay nem érhető el, a fogyasztó app az utolsó ismert entitlementet használja
(fail-open, `ENTITLEMENT_GRACE_HOURS`, alap 24) — mert a számlázási szolgáltatás kimaradása
nem zárhatja ki a fizető ügyfelet a saját adatából.

---

## 16. Token-alapú árazás

### 16.1 Modell

A token az elszámolási egység olyan szolgáltatásoknál, ahol a használat diszkrét és
számolható. Kanonikus eset: **ventSign — 1 lezárt aláírás = 1 token.**

- `token_wallets`: tenantonként és termékenként egyenleg.
- `token_transactions`: append-only, `+` vásárlás/jóváírás, `−` fogyasztás. Az egyenleg
  ebből származtatott, és materializált nézetben cache-elt.
- Fogyasztás idempotens: `consumption_key` (pl. `ventsign:envelope_9f3a`) unique. Ugyanaz a
  kulcs kétszer nem von le kétszer. **Ez a legfontosabb szabály az egész modulban.**

### 16.2 Csomagok és lejárat

Token-csomag = a katalógus saját tétele (`token_packages` + `token_package_prices`): termék,
tokenszám, opcionális lejárat (`expires_after_days`), ár (egy, HUF vagy EUR) és az
**adókulcs FAJTÁJA** (soha nem a kulcs). Publikálás után befagyasztott; csak kivezetni lehet.
Egy termék minden csomagja egy fajtájú — ezt az adatbázis tartja.

**A csomag egycélú utalvány** (tulajdonosi döntés, 2026-09-26): az ÁFA a vásárláskor, a
fiskális számlával keletkezik. A lánc (M6.4b):

1. `POST /v1/token-orders` — a rendelés maga a bizonylat (`source: token_package`), az
   azonosítója a bérlőből, a hívó kliensből és az idempotencia-kulcsból (a kulcs a rendelést
   örökre köti). Éles fizetésnél mandátumos kártya nélkül a rendelés el sem indul (422). A Tax modul a csomag fajtáján dönt; eldöntött
   adónál a bizonylat azonnal véglegesedik, és a mandátumos kártya off-session terhelődik.
   Felülvizsgálatra váró adónál a ciklus a teljesítés napján belül véglegesíti, utána a
   rendelés lemondott.
2. Véglegesítéskor: `token_package.purchased` → 1200 T bruttó / 2300 K nettó / 2100 K ÁFA.
   A bizonylat saját `billing_document.*` eseményei `ledger_scope` jelzéssel kihagynak.
3. **Fizetéskor** kerül a token a tárcába, a tétel **nettó értékével** (N). Minden token, ami
   elhagyja — fogyasztás vagy lejárat —, a még álló értékből largest remainderrel kap részt;
   a kiürítő allokáció a maradékot viszi, tehát — jóváírás nélkül — a felszabadítások összege bitre N (jóváírt tételnél a visszavont rész értéke a helyesbítőn megy ki, nem bevételként). Allokációnként
   `tokens.consumed` / `tokens.expired` → 2300 T / 4200 K.
4. Lejárt token FIFO szerint évül el; az ÁFA nem fordul vissza (egycélú utalvány).
5. Jóváírás (`ventpay:credit-token-order`) csak a **fel nem használt** értékre: a még álló
   tokenek visszavonódnak, a helyesbítő nettója pontosan az ő értékük, az adója a még álló adó
   ugyanakkora aránya. A kötelezettség fordul vissza, a felhasznált rész bevétele marad.
   Fizetetlen token-bizonylatot void-olni kell; leírni nem lehet.

Részletek: `docs/m6-4b-token-afa-terv.md`; aranyminták: `tests/Golden/fixtures/08`, `09`, `19–25`.

### 16.3 Alacsony egyenleg

Küszöb alatt (`low_balance_threshold`) esemény: `token.balance_low` webhook + ventMail
értesítés (amíg nem él: log + TODO). Auto-feltöltés (`auto_topup`) opcionális, tárolt
fizetési móddal, MIT-ként.

### 16.4 Negatív egyenleg

Alapértelmezésben tilos: a fogyasztás nulla egyenlegnél `InsufficientTokens` hibát ad, és a
hívó app dönt (blokkol vagy felajánlja a vásárlást). Overdraft csak explicit engedéllyel,
tenant szinten, limittel.

---

## 17. Adatmodell

Multi-tenant izoláció **PostgreSQL Row Level Security**-vel, adatbázis szinten. Minden
tenant-scoped táblán `tenant_id` + RLS policy, ami a session változóból olvas. Alkalmazásszintű
`where tenant_id = ?` nem elég, mert egyszer kimarad.

### 17.1 Táblák

**Platform / identitás**
`tenants` · `workspace_members` · `service_clients` · `idempotency_keys` · `audit_logs` ·
`outbox_events`

**Ügyfél**
`customers` · `customer_billing_profiles` · `addresses` · `tax_identities` · `payment_methods` ·
`mandates`

**Katalógus**
`products` · `plans` · `plan_versions` · `prices` · `price_tiers` · `features` · `plan_features` ·
`coupons` · `discounts`

**Előfizetés**
`subscriptions` · `subscription_items` · `subscription_phases` · `subscription_schedules` ·
`subscription_events`

**Használat és token**
`meters` · `usage_records` · `token_wallets` · `token_transactions` · `token_packages`

**Számlázás**
`billing_documents` · `billing_document_lines` · `billing_runs` · `billing_run_items`

**Adó**
`tax_rates` · `tax_determinations` · `tax_evidences` · `vies_checks`

**Fizetés**
`gateway_accounts` · `payment_intents` · `payment_attempts` · `payments` · `refunds` ·
`disputes` · `gateway_events`

**Fiskális**
`invoicer_accounts` · `fiscal_documents` · `fiscal_document_attempts`

**Ledger**
`ledger_accounts` · `journal_entries` · `journal_lines` · `ledger_balances` ·
`reconciliation_runs` · `reconciliation_items`

**Dunning és entitlement**
`dunning_processes` · `dunning_attempts` · `entitlement_snapshots`

**FX**
`fx_rates` · `fx_conversions`

**Webhook**
`webhook_endpoints` · `webhook_deliveries`

**v2 csontváz (üres, Null driverrel)**
`kyc_profiles` · `payouts` · `platform_accounts`

### 17.2 Séma-szintű kényszerek

| Kényszer | Hogyan |
|---|---|
| nincs float pénzre | CI ellenőrzi a migrációkat: `DECIMAL`/`FLOAT`/`REAL` pénzoszlopon tilos |
| tenantonként egy invoicer | részleges unique index |
| kiegyenlített tétel | trigger a `journal_entries` commitján |
| append-only ledger | grant: `INSERT` igen, `UPDATE`/`DELETE` nem |
| append-only audit | ugyanaz |
| duplikált PSP esemény | unique a `(gateway_account_id, external_event_id)` páron |
| duplikált tokenfogyasztás | unique a `consumption_key`-en |
| duplikált számlázási periódus | unique a `(subscription_id, period_start)` páron |
| idempotens API | unique az `(tenant_id, idempotency_key, endpoint)` hármason |

### 17.3 Időkezelés

Minden időbélyeg UTC-ben, `TIMESTAMPTZ`. A számlázási periódushatár a tenant időzónája
szerint számolódik, de UTC-ben tárolódik. A hónapvég szabálya rögzített: január 31-i
kezdés esetén február 28/29, majd vissza 31-re — nem „mindig a 28.".

### 17.4 Teszt/éles mód (`livemode`) — ADR 0004

*Döntés D3 (2026-10-14): M6-bővítésként, a többi UI v2 packet előtt (U2). Nem implementált.*

- Minden mód-scoped pénzügyi táblán `livemode BOOLEAN NOT NULL`. Zero-downtime minta (ADR 0004): konstans `ADD COLUMN livemode boolean NOT NULL DEFAULT false` (csak katalógusbejegyzés, sorírás nélkül; a `false` igaz állítás, mert a telepítés soha nem futott `PAYMENTS_LIVE=true`-val), majd a default cseréje a GUC-ra. Előfeltétel-ellenőrzés; A/B release; összetett unique/FK `CONCURRENTLY` / `NOT VALID` → `VALIDATE`; a `down()` megtagadja a visszaállítást, ha van `livemode = true` sor. UPDATE-backfill append-only táblán (`journal_lines`, `audit_logs`, `reasons`) tilos.
- Bejövő gateway-esemény módja az aláíró `gateway_accounts` soré, **soha nem** a payload `livemode` mezőjéből.
- A `TenantContext` hordozza az aktuális módot; az **RLS policy a módot is szűri** — teszt módban éles sor nem látszik és fordítva, nyers SQL-lel sem.
- Teszt mód: Stripe test kulcsok + Null invoicer (vagy Számlázz.hu teszt fiók, ha van). Éles mód: a `*_LIVE` kapcsolók szerint — a mód-választó **nem** billent éles kapcsolót.
- Riport, export, ventOS API, ledger egyenleg: **alapértelmezésben csak éles adat** (`livemode = true`).
- UI: mód-kapcsoló a fejlécben; teszt módban borostyán (`--warn`) sáv: „Teszt mód — nem valódi pénz".

---

## 18. API kontraktus

Base: `https://pay.ventureco.app/v1` · OpenAPI: `docs/openapi/ventpay-v1.yaml` (a `@venture/sdk`
ebből generálódik, szerződéses teszt őrzi a szinkront).

Auth: ventSSO JWT, `aud: ventpay`. Család app: `client_credentials`, scope-olva.
Végfelhasználói művelet: a felhasználó tokenje, `customer_ref` kötéssel.

### 18.1 Végpontok

| Metódus | Útvonal | Scope |
|---|---|---|
| `GET` | `/entitlements` | `entitlements:read` |
| `POST` | `/customers` | `customers:write` |
| `GET` | `/customers/{id}` | `customers:read` |
| `POST` | `/checkout-sessions` | `checkout:write` |
| `POST` | `/subscriptions` | `subscriptions:write` |
| `PATCH` | `/subscriptions/{id}` | `subscriptions:write` |
| `DELETE` | `/subscriptions/{id}` | `subscriptions:write` |
| `POST` | `/subscriptions/{id}/preview` | `subscriptions:read` |
| `GET` | `/billing-documents` | `billing:read` |
| `GET` | `/billing-documents/{id}` | `billing:read` |
| `GET` | `/fiscal-documents/{id}/pdf` | `billing:read` |
| `POST` | `/refunds` | `payments:write` |
| `POST` | `/usage` | `usage:write` |
| `GET` | `/tokens/balance` | `tokens:read` |
| `POST` | `/tokens/consume` | `tokens:write` |
| `POST` | `/tokens/purchase` | `tokens:write` |
| `GET` | `/reporting/revenue` | `reporting:read` |
| `GET` | `/reporting/subscriptions` | `reporting:read` |
| `GET` | `/reporting/ledger` | `reporting:read` |
| `POST` | `/webhooks/stripe` | publikus, aláírás-ellenőrzött |

### 18.2 Kötelező konvenciók

- Minden állapotváltoztató kérés `Idempotency-Key` fejlécet **követel meg** (400 nélküle).
- A válasz idempotens ismétlésre bitre azonos, `Idempotent-Replay: true` fejléccel.
- Lapozás cursor alapú (`cursor`, `limit`), soha nem offset.
- Hibaformátum RFC 7807 `application/problem+json`, `type` URI-val és `trace_id`-vel.
- Verziózás útvonalban (`/v1`). A `/v1`-en belüli breaking change **BLOCKING**.
- Rate limit minden végponton, tenantonként és IP-nként.
- A `preview` végpont a plan-váltás pontos pénzügyi hatását adja vissza számlázás nélkül.
  Ez nem kényelmi funkció: enélkül a fogyasztó app kitalálja az összeget, és az mindig hazudni fog.

---

## 19. Webhookok és események

### 19.1 Kimenő események

| Esemény | Mikor |
|---|---|
| `subscription.created` / `.changed` / `.canceled` | előfizetés-állapot |
| `entitlement.changed` / `.revoked` | jogosultság-hatású változás |
| `billing_document.finalized` / `.paid` / `.voided` | számlázási dokumentum |
| `payment.succeeded` / `.failed` / `.refunded` | fizetés |
| `dispute.opened` / `.closed` | chargeback |
| `fiscal_document.issued` / `.failed` | fiskális bizonylat |
| `token.balance_low` / `.consumed` / `.purchased` | token |
| `dunning.started` / `.recovered` / `.exhausted` | dunning |

### 19.2 Kézbesítés

HMAC-SHA256 aláírás (`X-VentPay-Signature`, `t=` időbélyeggel), újrajátszás-védelemmel.
Exponenciális retry (1 p, 5 p, 30 p, 2 ó, 6 ó, 24 ó), majd dead letter. A dead letter
manuálisan újraküldhető az adminból. Minden kézbesítés naplózott (státusz, válasz, késleltetés).

**A fogyasztó appnak idempotensnek kell lennie** — ezt a `@venture/sdk` webhook helper
kikényszeríti event-id deduplikációval.

---

## 20. Admin felület, money rail, UX

Vue 3 + TypeScript + Inertia, kizárólag `@venture/design` tokenekkel és `@venture/ui`
komponensekkel. Sehol nincs hardcode-olt szín, spacing vagy font.

### 20.1 Képernyők

1. **Dashboard** — MRR, ARR, churn, dunning tölcsér, rekonciliációs állapot
2. **Előfizetések** — lista, szűrő, részletnézet a money raillel
3. **Ügyfelek** — profil, adóazonosító, fizetési módok, előzmény
4. **Katalógus** — termék / plan / verzió / ár / feature / kupon
5. **Számlázási dokumentumok** — draft/open/paid, sorok, adóbontás, fiskális státusz
6. **Fizetések** — intent, kísérlet, refund, dispute
7. **Dunning** — folyamatban lévő kampányok, ütemterv, felülbírálás
8. **Ledger** — számlatükör, tételek, egyenlegek, rekonciliáció
9. **Tokenek** — pénztárcák, tranzakciók, csomagok
10. **Connectorok** — gateway-ek kapcsolóval, invoicer rádiógombbal, éles kapcsolók
11. **Audit** — minden írás, ki, mikor, miből mi lett

### 20.2 A money rail

A ventPay aláírás-eleme. Egy izzó hajszálvonal, ami két életciklust vizualizál:

- **tranzakció:** `authorized → captured → settled → paid out`
- **előfizetés:** `trial → active → dunning → canceled`

Viselkedés: alapállapotban lassú, halvány áramlás az akcentusszínben (`#5B7CFF`).
`past_due` / `dunning` alatt borostyán pulzálás, a pulzus frekvenciája a dunning-lépéssel nő.
Kimerült dunningnál danger szín, a vonal megszakad. `prefers-reduced-motion` esetén statikus
állapotjelző, mozgás nélkül — a mozgás soha nem hordoz kizárólagos információt.

### 20.3 Lokalizáció

Alap EN, fordítva HU/DE/FR/IT/ES/RU. Vue I18n, lazy-loaded csomagok. Pénz- és
dátumformázás locale-tudatos, de **a bizonylat nyelve a vevő nyelve**, nem az admin nyelve.

**Szerveroldali szövegek (tulajdonosi döntés, 2026-09-28).** A válasz nyelvét az
`Accept-Language` választja a termék nyelvei közül (`ventpay.locales.supported`):
az API-n a hívó appé, az adminon a személy böngészőjéé. Alap és visszaesés az angol;
a magyar lefordítva (`lang/hu/`), a többi nyelv felismerve, és — amíg a fordítása nincs
meg — angol választ kap, angolt bejelentve. A válasz `Content-Language` fejlécet és
`Vary: Accept-Language`-t visz; az admin `<html lang>`-ja ugyanazt mondja. A nyelv csak a
SZÖVEGET mozdítja (validációs üzenetek, admin-feliratok); a **szerződést soha**: a problem
`type`, `title` és `detail`, a mezőnevek és a kódok minden nyelven azonosak (angolok), mert a
kliens ezekre ágazik el — egy magyar hívó problem-válasza tehát vegyes nyelvű: angol cím és
leírás, magyar `errors`. Egy lefordított nyelv minden VALIDÁCIÓS kulcsot és annak helyőrzőit
lefedi — szerződéses teszt őrzi. Új nyelv: a `lang/<kód>/` fájlok és egy sor a
`ventpay.locales.translated`-ben.

### 20.4 UI v2 — keret és navigáció (2026-10-14, terv: `docs/plans/ui-v2.md`)

Állapotjelölés: **[v1.4.0]** megépült · **[U#]** a jelzett packetben épül · **[M7]** BACKLOG, most nem.

| Elem | Leírás | Állapot |
|---|---|---|
| Shell | felső sáv (top bar), **nincs oldalsáv**; csoportosított képernyők, tenant-váltó | [v1.4.0] |
| „Platform" menüpont | **megszűnik**; tartalma (platformonkénti bontás) a dashboardon, platform-szűrővel | [U3/U4] |
| Profilmenü | profil gomb → `VtMenu`, benne **Rendszergazdai beállítások** (tagok, szerepkörök, limitek, értesítések, connectorok, teszt/éles mód) | [U3] |
| Legördülő menük | max-height + belső görgetés, viewport-ütközésnél átfordulás, csonkolás tooltippel; javítás a `@venture-co-group/ui`-ban, nem lokálisan | [U1] |
| Cmd+K kereső | ügyfél, előfizetés, fizetés, bizonylat, kupon — e-mail, név, utolsó 4 számjegy, bizonylatszám, belső/külső ID alapján; billentyűzettel teljesen kezelhető. **Postgres-alapú**, tenant- és mód-scoped végpont (RLS érvényes) — ADR 0010 | [U3] |
| Kereső: Meilisearch | index, RLS-tisztelő indexeléssel | [M7] |
| Értesítési központ | csengő, olvasatlan számláló; DB-ből, lekérdezéssel (polling) | [U3] |
| Valós idejű toast (Reverb) | privát csatorna tenantonként | [M7] |
| Mód-sáv | lásd 17.4 | [U2/U3] |

Komponensek: kizárólag `@venture-co-group/design` tokenek és `@venture-co-group/ui` (a `venture-ui` 0.3.0, U1); hiányzó komponenst jelenteni kell. `prefers-reduced-motion` tisztelete, billentyűzet-kezelés, ARIA; grafikon saját SVG komponens (külső chart-könyvtár tilos, amíg az `ui` nem hoz ilyet).

### 20.5 Listák — közös konvenciók [U5]

Minden lista (előfizetések, fizetések, számlázási dokumentumok, ügyfelek, audit):

- **Szűrők az URL-ben** (megosztható, visszaléptethető): platform, szabad szöveg (név, e-mail, ID), státusz, deviza, időszak + listánként további. Minden szűrő tenant- és mód-scoped.
- **Mentett nézetek:** névvel, felhasználónként és tenant-szinten megoszthatóan; csak a saját tenantban látszik.
- **Export** CSV/XLSX a **szűrt** halmazra (nem a teljesre); nagy halmaznál aszinkron. XLSX: `openspout/openspout` (D5).
- **Részletek drawerben**, URL-állapottal: `?open=sub_123`.
- **Cursor alapú lapozás** mindenhol; párhuzamos beszúrás mellett sincs ismétlődő vagy kimaradó sor.
- **Objektum-idővonal** a drawer alján: státuszváltás, webhook, retry, e-mail kiküldés, admin művelet — ki és mikor.
- **Metadata:** kulcs-érték párok szerkeszthetők a drawerben.

### 20.6 Dashboard [U4]

- **Hero:** fő egyenleg/bevétel nagy számmal; **gyorsműveletek:** Visszatérítés, Új kupon, Jóváírás, Export, Új termék.
- **Devizánkénti kártyák** (EUR, HUF, USD …): mindegyiken a **HUF ellenérték és a felhasznált MNB árfolyam dátuma**.
- **MRR-mozgás** (új, bővülés, szűkülés, churn, visszatérés; havi oszlopdiagram), **bevételi sparkline** (30 nap), **dunning tölcsér** (`past_due` → recovered / exhausted). SVG, a diagramok adata a backendtől jön, pénz float nélkül.
- **FX-riasztás:** elavult MNB jegyzés vagy a konfigurált küszöbnél nagyobb napi árfolyammozgás.
- Platformonkénti bontás platform-szűrővel (a megszűnt „Platform" menü helyett).

### 20.7 Előfizetések, fizetések, bizonylatok [U6]

| Képernyő | Kiegészítés |
|---|---|
| Előfizetések | **ügyfél minden sorban** (név, e-mail, platform ikon, ügyfél-azonosító; kattintásra ügyfél-drawer). Szűrők: platform, ügyfél, státusz, plan, deviza, megújulás időszaka, dunning-állapot. **Következő számla előnézet** a drawerben (tételek, arányosítás, kedvezmény, adó, végösszeg, dátum) — **a számlázási futás saját kalkulátorával**, külön „preview" logika tilos. |
| Money rail | minden lépés **időbélyeggel** és a következő lépés várható idejével (trial → active → dunning → canceled; authorized → captured → settled → paid out). **Várható payout-dátum (M7.12, `v1.51.0`, tulajdonosi döntés 2026-12-26):** csak `payout_reporting` képességű adapternél jelenik meg (ma: Stripe), a PSP saját kifizetési ütemezéséből visszakérdezve, kizárólag az adminban; a payout-motor v2 nélkül. Képesség nélküli adapternél a mező rejtett, nem becsült. |
| Fizetések | **napok szerint csoportosított**, egysoros sűrű lista, platform-ikonnal. **Kártya:** márka ikon + `•••• 4242` + lejárat (hó/év) — kizárólag a PSP-től kapott metaadat (21.1). **Díjbontás:** bruttó → PSP-díj → nettó (kompakt a sorban, részletes a drawerben; bruttó − díj = nettó minden devizában). Szűrők: platform, ügyfél, státusz, deviza, kártyamárka, utolsó 4 számjegy, összegsáv, időszak. |
| Bizonylatok | szűrők: platform, ügyfél, státusz (draft/open/paid/void/uncollectible), fiskális státusz, deviza, adótípus (belföldi / OSS / fordított adózás / EU-n kívüli), időszak. |
| PDF (fizetés és bizonylat) | a fiskális bizonylat PDF-je soronként; ha nincs kiállítva vagy hibás: **státusz-gomb** (függőben / hiba + újrapróbálás), nem rejtőzik el. `/v1` PDF-végpont kapcsolódik. |
| FX-átláthatóság | devizás tételnél egy kattintással: MNB árfolyam, jegyzés dátuma, forrás, HUF ellenérték, `fx_rate_id`. |

### 20.8 Katalógus-varázslók [U7]

Lépésenkénti varázsló, előnézettel a végén; minden lépés backend-validált, a mentés idempotens.

- **Plan:** alapadatok → árazási modell → devizánkénti árak → feature-ek → előnézet → mentés. A **országszintű ár-felülírás** (`price_country_overrides`, feloldás: ország → deviza ár → MNB fallback) és az **adókezelés** (`tax_behavior` `exclusive`/`inclusive`) lépései **[M7]** — ADR 0008; adótanácsadói megerősítésig nem épülnek (D9).
- **Kupon:** típus → érték → időtartam → érvényesség és limitek → plan- és deviza-kötés → előnézet.
- **Token-csomag:** termék → mennyiség → ár devizánként → lejárat → előnézet.

### 20.9 Connector-panelek [U8]

Drawer minden connectorhoz, **csak olvasható** állapotmegjelenítéssel + **kapcsolat-teszt** gomb + utolsó sikeres hívás.

| Connector | Megjelenített |
|---|---|
| Stripe | támogatott fizetési módok, payout ütemezés, webhook állapot; kulcsok soha nem olvashatók vissza |
| Számlázz.hu | számlatömb/előtag, alapértelmezett fizetési határidő, nyelv, e-mail kiküldés az invoicer oldalán |
| MNB | lekérési időpont, `FX_MAX_STALE_DAYS`, mozgási riasztási küszöb, utolsó jegyzés |
| VIES | cache napok, utolsó sikeres hívás |

- Az éles kapcsolók (`*_LIVE`, `LEDGER_AUTHORITATIVE`) **csak megjelennek** állapottal és a blokkoló HUMAN-QUEUE tétellel; a UI-ból nem billenthetők.
- **Titok-bevitel a UI-ból: [M7]** (`@venture/kms`, HUMAN-QUEUE #22); addig a titok csak `set-secret.sh`-val kerül a szerverre.

### 20.10 Visszatérítés, jóváírás, limitek, tagok [U9]

- **Admin visszatérítés/jóváírás** a UI-ból, `Idempotency-Key`-jel, auditálva.
- **Szerepkör-limit** (`role_limits`, ventPay-ben, mert pénzügyi szabály): tranzakciónkénti és napi maximum, HUF ellenértékben (MNB). A backend kényszeríti; a step-up a limitet **nem** írja felül; napi limit összegződik. Az `owner`-re összeghatár nincs (D6). A napi limit értéke: HUMAN-QUEUE.
- **2FA step-up** (ADR 0005): **100 000 Ft ellenérték** (MNB) tranzakciónként feletti visszatérítés/jóváírás/kézi kiigazítás friss MFA-t kér, **az `owner`-nél is**. A 2FA a ventSSO-tól jön (saját TOTP/2FA tábla tilos): az `amr` claim MFA-t jelez, az `auth_time` az ablakon belül van (alap 5 perc). Hiányában `403` RFC 7807 `step_up_required`; a UI step-up flow-t indít és ugyanazzal az idempotencia-kulccsal ismétel. **Amíg a ventSSO step-up nem él: fail-closed** (a küszöb feletti művelet tiltott; HUMAN-QUEUE). A step-up esemény auditálódik. A ledger kézi tételeinek négy szem elve (14.4) **változatlan**.
- **Taglista read-only** (a `workspace_members` tükör; igazság: ventSSO). **Meghívás/szerepkör-írás a ventSSO API-n: [M7]** (D10). Az utolsó `owner` védett.

### 20.11 Értesítések és e-mail sablonok [U10]

- **Mátrix:** platform × esemény × csatorna × címzett (ügyfél / admin / könyvelő) × be/ki.
- **Sablon = ventMail.** A ventPay nem kap sablonszerkesztőt. Helyette: **sablonváltozó-kontraktus** (`docs/notifications/variables.md`), előnézet a beépített alapsablonokkal (read-only), **„Szerkesztés a ventMailben"** deep link. Amíg a ventMail nem él: küldés = `log + TODO: ventMail`. Sablonkulcsok eseményenként: **[M7]**, HUMAN-QUEUE (D10).

### 20.12 Audit és fejlesztői napló [U12]

- **Kompakt audit:** sűrű táblázat, 50 sor/oldal cursor lapozással, szűrők (aktor, erőforrás, művelet, időszak), a diff kinyitható sorként.
- **Fejlesztői napló:** bejövő API-kérések (metódus, útvonal, státusz, latencia, service client, request ID, **redaktált** törzs — token, titok, e-mail, kártyametaadaton túli adat nincs benne; a kártyametaadat legfeljebb márka és utolsó 4 jegy — a lejárat soha); kimenő webhook-kézbesítések **replay** gombbal; bejövő gateway események. **Megőrzés 30 nap** (utána törlődik).
- **Könyvelési riport** (ÁFA-analitika, főkönyvi kivonat, fiskális bizonylatlista, PSP-díj/payout egyeztetés, időszakos zárás; `LEDGER_AUTHORITATIVE=false` mellett „IDEIGLENES" vízjel) és **devizánkénti kimutatás (W5)**, bankszámlakivonat-szerűen (nyitó, mozgások, záró; PDF/CSV, aszinkron, ventVault — addig lokális + `TODO: ventVault`): **[M7]**.

### 20.13 Ügyféloldali felületek és ügyfélmegtartás [M7]

Egyik sem épül most (fázis-szabály: a hozzájuk tartozó backend nincs elérve); teljes értékű BACKLOG packetek.

- **Lemondási flow mentőajánlattal** (ADR 0009): ok → ajánlat (kedvezmény vagy szüneteltetés) → megerősítés. **Az ajánlat egy kattintással átugorható**; a lemondás nem igényelhet több lépést, mint a feliratkozás; rejtett vagy félrevezető gomb tilos. A jogi szöveg átnézése: HUMAN-QUEUE.
- **Hosztolt kártyafrissítő link** (ADR 0007): `pay.ventureco.app/p/card/{token}` (D7); egyszer használható, 72 óra, rate limit, Stripe Checkout setup módú átirányítás, a ventPay oldalán nincs PSP-szkript (SAQ-A; beágyazott Elements nem — az SAQ A-EP volna).
- **Publikus bizonylatoldal** (ADR 0007): `pay.ventureco.app/p/invoice/{token}`; a kiállítástól **90 nap** után lejár (tulajdonosi döntés, 2026-10-14, D13), visszavonható, `noindex`, minimális adat. Ez **lezárja a 24.3 „Ügyfélportál" nyitott kérdés** bizonylat-részét; az önálló portál kérdése nyitott marad.
- **Token-szabály mindkettőre:** ≥ 128 bit entrópia, ID-ből nem származtatható, DB-ben csak hash, visszavonható.

---

## 21. Biztonság, PCI, GDPR, megőrzés

### 21.1 PCI

SAQ-A. A kártyaadat kizárólag a PSP hosztolt elemében él. A ventPay soha nem fogad PAN-t
vagy CVV-t — még logban, még hibaüzenetben, még support-exportban sem.
A CI titok-szkennere kártyaszám-mintára is illeszkedik, és a build bukik rá.

**Módosítás (tulajdonosi döntés D1, 2026-10-14):** a PSP-től kapott **lejárati hó/év**
(PAN nélkül) a fizetési mód metaadataként tárolható és megjeleníthető, a márkával és az
utolsó 4 számjeggyel együtt. A lejárat korábbi teljes tilalma ennek megfelelően szűkül;
PAN és CVV tilalma változatlan, SAQ-A érintetlen. **A lejárat kizárólag a PSP visszakérdezett objektumából kerül be** (az adapter query-back hívásából), soha nem a bejövő webhook-payloadból. A bejövő `gateway_events` payloadból redaktált; a ventPay saját kimenő webhook-eseményeibe (`webhook_deliveries`) **nem** kerül; logba, hibaüzenetbe, auditba nem kerül. A `/v1` válasz additív mezőként tartalmazhatja.

**Kiegészítés (2026-10-28, `v1.21.0`):** a SAQ A v4.0.1 (r1) mai követelménykészlete szerint a
6.4.3 és a 11.6.1 kikerült; az új szkript-feltétel (FAQ 1588) átirányító kereskedőre nem vonatkozik
— a ventPay és a Vemoa a Stripe Checkoutra és a Portalra átirányít, nem ágyaz be; a negyedéves
ASV-vizsgálat (11.3.2, FAQ 1604) viszont vonatkozik az átirányító oldalakra. Kitöltött önértékelés:
`docs/pci-saq-a-kitoltes.md`.

### 21.1a Nyilvános ÁSZF-oldalak

**Tulajdonosi döntés (2026-10-28, HUMAN-QUEUE #113):** a ventPay maga szolgálja ki az ÁSZF-et és a
mellékleteit nyilvános, magyar, nyomtatható HTML-ként — szkript, süti és harmadik feles erőforrás
nélkül, `default-src 'none'` CSP-vel: `/aszf` (hatályos), `/aszf/{verzió}` (állandó), `/aszf/vemoa`
és `/aszf/vemoa/{verzió}` (a C. melléklet a teljes ÁSZF-fel). A közzétett szöveg forrása
`resources/legal/<dokumentum>/<verzió>.md`, megváltoztathatatlan (a hash-et teszt rögzíti); javítás
= új verzió. A checkout elfogadó mondata és mandátumszövege a verziót nevezi meg (globálisan `1.0`,
`hosted-card-setup-2026-10d`; bérlőnként `ventpay:set-tenant-terms`). Az oldal stílusa a CLAUDE.md 11.
(design-tokenek) alóli **kimondott kivétel**: a jogi szöveg CSP-je (`default-src 'none'`) külső
stíluslapot nem enged, ezért egy rövid inline stílus áll rajta szín és márkafont nélkül — az olvasó
rendszerszínei és generikus `system-ui` betűje, hogy világos/sötét módban és nyomtatva is olvasható
legyen. A tulajdonos ezt felülírhatja (akkor a `@venture-co-group/design` tokenek inline változata).

### 21.2 Titkok

Gateway és invoicer kulcsot a tulajdonos az admin felületről adhat meg fiókonként; a kulcs a
`gateway_account_secrets` / `invoicer_account_secrets` táblában **pecsételve** áll (`venture/kms`
SealedSecret v2, per-tenant KEK HKDF-fel, a kötés a bérlőt, a világot, a fiókot és a rekeszt
tartalmazza). Feloldáskor a DB-beli titok nyer; env-kulcs csak annak a fióknak, amelynek még soha
nem volt tárolt kulcsa (átmenetileg, `ventpay:secrets:import-env` után egy kiadásig). A tárolt, de
nem nyitható kulcs fail-closed. A titok soha nem olvasható vissza az admin felületen, csak cserélhető
vagy eltávolítható; értéke, hash-e és hossza sem auditba, sem naplóba nem kerül. ADR 0014.

### 21.3 Jogosultság

Minden végponton explicit policy. IDOR-védelem: az objektum tenant-hovatartozását nem az
útvonal paramétere dönti el, hanem az RLS. Szerződéses teszt: idegen tenant azonosítójával
minden végpont 404-et ad, nem 403-at — a létezés ténye is információ.

### 21.4 GDPR

| Adat | Kezelés |
|---|---|
| nyers IP | **soha nem tárolt**; a checkoutból csak országkód képződik |
| számlázási név, cím, adószám | jogi kötelezettség alapján megőrzött, törlési kérelemmel nem törölhető |
| fizetési mód metaadat | brand, utolsó 4 jegy, lejárat — az ügyfél azonosításához |
| audit log | pszeudonimizált aktor-azonosító |

A törlési kérelem és a számviteli megőrzés ütközése **dokumentált**: a bizonylatok a törvényi
határidőig (8 év) megmaradnak, a marketing- és viselkedési adat törlődik. Ezt a szöveget az
adatkezelési tájékoztatóba is át kell vinni — HUMAN-QUEUE tétel.

### 21.5 Megőrzés

| Adatkör | Megőrzés |
|---|---|
| bizonylat, fiskális dokumentum, ledger | 8 év (konfigurált) |
| gateway nyers esemény | 24 hónap |
| webhook kézbesítési napló | 90 nap |
| audit log | 8 év |
| entitlement snapshot | 24 hónap |
| nyilvános bizonylatlink (`document_links`, lejárt vagy visszavont) | a lejárat / visszavonás után 30 nap (`ventpay:prune-document-links`, a napi owner-karbantartás része, `ventpay:run-owner-maintenance`) |

---

## 22. Teljesítmény, skálázás, üzemeltetés

| Metrika | Budget |
|---|---|
| `GET /v1/entitlements` p95 (cache hit) | ≤ 50 ms |
| `POST /v1/usage` p95 | ≤ 80 ms |
| webhook fogadás → 200 | ≤ 100 ms (a feldolgozás aszinkron) |
| számlázási futás | 10 000 előfizetés < 10 perc |
| fizetés sikeres → entitlement él | ≤ 5 s p95 |
| webhook kézbesítési késleltetés p95 | ≤ 10 s |

**Sorok (Horizon):** `payments` (magas prioritás) · `billing` · `invoicing` · `webhooks-out` ·
`gateway-events` · `reporting` (alacsony). A `payments` sor soha nem oszt erőforrást a
reportinggal — egy nehéz riport nem késleltetheti a fizetést.

**Realtime (Reverb):** az admin dashboard élő frissítése, dunning és rekonciliációs riasztás. *Megépült (M7.2, `v1.43.0`), opcionálisan: az értesítési központ DB-ből, lekérdezéssel megy, és ha a `BROADCAST_CONNECTION=reverb`, a privát bérlő+mód csatornán élő frissítést kap (toast, olvasatlan számláló, dashboard). Reverb nélkül minden ugyanúgy működik; a bekapcsolás tulajdonosi döntés — D8, HUMAN-QUEUE #181.*

**Megfigyelhetőség:** minden pénzmozgáshoz `trace_id`, ami végigmegy az API → job → gateway →
webhook láncon. Riasztás: rekonciliációs eltérés, dead letter növekedés, fiskális kiállítás
hibaarány, FX stale, dunning arány esés.

**Zero-downtime migráció:** add column nullable → backfill → constraint (kivétel: `livemode`, 17.4 — konstans `NOT NULL DEFAULT`, append-only táblán backfill tilos). Destruktív migráció
review nélkül nem mehet — ezt a `venture-db` agent és hook is őrzi.

---

## 23. v1 scope, nem-célok, v2

### 23.1 v1

Család és super-admin használat. Egy Stripe gateway, egy Számlázz.hu invoicer, MNB FX.
Teljes előfizetés-motor, adómeghatározás, dunning, entitlement, token, ledger, ventOS API.

### 23.2 Nem-célok v1-ben

- pénz tartása vagy továbbítása (facilitator mód)
- KYC / AML folyamat
- merchant portál külső ügyfeleknek
- ~~self-service integrációs wizard~~ — 2026-10-01-től v1-cél, a `WIZARD_ENABLED` kapcsoló mögött (ADR 0003)
- bevételelszámolás (ASC 606 / IFRS 15) teljes mélységben — csak a halasztott bevétel alapja
- könyvelőprogram-szintű riportok — a ventOS dolga a ledgerből
- fizikai termék, szállítás, készlet
- előfizetés-analitika mélyben (kohorsz, LTV predikció)

### 23.2a M7 — UI v2 folytatás (BACKLOG, még nem épül; 2026-10-14)

| Tétel | Hivatkozás |
|---|---|
| Meilisearch kereső-index | D4, D8 |
| Reverb valós idejű értesítések | D8 |
| Országszintű ár-felülírás (`price_country_overrides`) | ADR 0008, D9 |
| `tax_behavior` bruttó/nettó | ADR 0008, D9 |
| Lemondási flow mentőajánlattal | ADR 0009 |
| Hosztolt kártyafrissítő link | ADR 0007 |
| Publikus bizonylatoldal | ADR 0007 |
| Connector-titok bevitel a UI-ból (`@venture/kms`) | HUMAN-QUEUE #22 |
| Tagmeghívás/szerepkör-írás a ventSSO API-n | D10 |
| Könyvelési riport | 20.12 |
| Devizánkénti kimutatások (W5) | 20.12 |
| Várható payout-dátum | payout-motor: v2 |

A 23.2 „könyvelőprogram-szintű riportok" nem-cél a könyvelési riport M7-es felvételével feszültségben volt: a riport a ledger kivonata, nem könyvelőprogram. **Megválaszolva (tulajdonos, 2026-12-26): a teljes változat készül** — CSV/XLSX/PDF export, PSP-díj és payout egyeztetés, időszakzárás (HUMAN-QUEUE #186). A riport továbbra is a ledger olvasása; könyvelőprogram-funkció (főkönyvi írás, ellenszámlázás) nem épül.

### 23.3 v2 irány

Per-tenant facilitator mód (merchant of record) · KYC/AML onboarding · payout motor ·
merchant portál · további gateway adapterek (Barion, SimplePay v2.1,
PayPal) · további invoicer (Billingo v3) · bevételelszámolás · usage-based árazás mélyítése.

---

## 24. Nyitott döntések és emberi kapuk

### 24.1 Lezárt döntések (felülírhatók)

| Döntés | Választás | Indok |
|---|---|---|
| Első gateway | **Stripe** | legjobb dokumentáció, SCA/MIT érett, sandbox erős |
| Első invoicer | **Számlázz.hu** | NAV Online Számla lefedve, magyar entitás |
| FX forrás | **MNB** | jogi elfogadottság a HUF ÁFA-átszámításhoz |
| Multi-currency | **fix per-deviza katalógus + MNB fallback (alap: ki)** | 7.4 fejezet |
| Arányosítás | **következő számlán sorként** | kevesebb bizonylat, tisztább könyvelés |
| Ledger könyvviteli deviza | **HUF** | magyar entitás, NAV |
| Entitlement kimaradáskor | **fail-open, 24 óra türelem** | a számlázás hibája nem zárhat ki fizető ügyfelet |
| Negatív token-egyenleg | **tiltva** | overdraft csak explicit engedéllyel |

### 24.2 Emberi kapuk (`HUMAN-QUEUE.md`)

Ezek nem kódfeladatok, és a runner soha nem lépi át őket:

1. **Számlatükör jóváhagyása** könyvelővel → `LEDGER_AUTHORITATIVE=true`
2. **Stripe éles kulcsok** és a HUF kezelés ellenőrzése → `PAYMENTS_LIVE=true`
3. **Számlázz.hu agent kulcs**, számlaszám-tartomány, teljesítési dátum konvenció,
   Agent API mezőnév-ellenőrzés → `INVOICING_LIVE=true`
4. **Adótanácsadói megerősítés:** OSS-regisztráció, MNB árfolyamválasztás bejelentése,
   fordított adózás számlaszövege, számlaszöveg-követelmények
5. **MNB szolgáltatás hívási formájának ellenőrzése** → `FX_LIVE=true`
6. **Adatkezelési tájékoztató** frissítése a 21.4 tábla alapján
7. **Dispute képviseleti folyamat** — ki válaszol, milyen bizonyítékkal
8. **Visszatérítési politika** — mikor sztornó, mikor helyesbítő, ki hagyja jóvá
9. **PCI SAQ-A önértékelés** kitöltése és évenkénti megújítása

### 24.3 Ami még valóban nyitott

- Ügyfélportál: önálló ventPay felület vagy kizárólag ventHubon keresztül? *(Részben lezárva, UI v2 D7: a tokenes kártyafrissítő link és a publikus bizonylatoldal a `pay.ventureco.app` aloldalain él — M7, ADR 0007; az önálló portál kérdése nyitott.)*
- Éves plan előre fizetve: halasztott bevétel havi feloldása v1-ben vagy v2-ben?
- Adómotor: saját `tax_rates` tábla marad hosszú távon, vagy külső adószolgáltató?
- Több jogi entitás egy ventPay példányban (HU / UK / UZ) — mikortól kell?

---

## Melléklet — Golden rules (BLOCKING, minden PR-ban ellenőrizve)

1. **Float pénzre sehol.** Sem PHP-ban, sem JSON-ban, sem migrációban.
2. **Kártyaadat sehol.** PAN, CVV — logban és hibaüzenetben sem. (A PSP-től kapott lejárati hó/év metaadatként tárolható, D1, 2026-10-14; lásd 21.1. A lejárat csak a PSP visszakérdezett objektumából jön; logba, hibaüzenetbe, auditba és a ventPay kimenő webhook-eseményeibe nem kerül, a bejövő payloadból redaktált.)
3. **Idempotencia-kulcs nélkül nincs állapotváltoztató művelet**, sem befelé, sem kifelé.
4. **A webhook payload nem adatforrás** — csak trigger; a PSP-t vissza kell kérdezni.
5. **A ledger append-only.** Javítás csak ellentételező tétellel.
6. **Fiskális sorszámot a ventPay nem oszt**, és NAV-ot közvetlenül nem hív.
7. **Modulhatárt csak `Domain/Contracts`, event vagy Query keresztez.**
8. **PSP-specifikus mező nem szivároghat ki** a publikus API-ba vagy a fogyasztó appba.
9. **E-mail = ventMail** (amíg nem él: log + `TODO: ventMail`). **Fájl = ventVault.**
   **Identitás = ventSSO.** Újraimplementálás soha.
10. **Éles kapcsoló emberi jóváhagyás nélkül nem billen.**
11. **Titok nem kerül a repóba.** Dev = noindex + Basic Auth.
12. **Pénzügyi logikát érintő PR-hoz második biztonsági reviewer** és aranyminta-tesztvektorok.
