# ventPay — PCI DSS SAQ A önértékelés (v4.0.1), kitöltött TERVEZET

**Állapot:** TERVEZET, a tulajdonos átnézésére és aláírására vár (HUMAN-QUEUE #9) · **Készült:**
2026-10-28 · **Alap:** `docs/pci-saq-a-eljaras.md` és az ott hivatkozott kód

> Ez a tervezet a hivatalos PCI SSC SAQ A (v4.0.1) kérdőív kitöltéséhez készült. Nem helyettesíti
> a hivatalos űrlapot: a válaszokat onnan kell átvezetni, és a hivatalos űrlapot kell aláírni.
> Ahol a válasz a repóból nem igazolható, vagy emberi lépés kell hozzá, `<TULAJDONOS>` jelzés áll.
> Nem jogi és nem QSA-vélemény.

---

## Mi ez? — öt mondatban

1. A PCI DSS a kártyatársaságok (Visa, Mastercard stb.) biztonsági szabványa mindenkinek, aki bankkártyás fizetést fogad.
2. A SAQ A a legrövidebb önértékelő kérdőív: azoknak a kereskedőknek szól, akik a kártyaadathoz soha nem nyúlnak, mert azt egy minősített szolgáltató (nálunk a Stripe) saját oldala kéri be.
3. A ventPay ilyen: a kártyát a vevő a Stripe által üzemeltetett oldalon adja meg, a ventPay csak a Stripe azonosítóját és a kártya utolsó négy számjegyét kapja meg.
4. Az aláírással Ön mint ügyvezető kijelenti, hogy a válaszok igazak; a kérdőívet évente meg kell újítani, és minden nagyobb változás után újra kell értékelni.
5. Beküldeni általában nem kell, de a bank vagy a Stripe bármikor kérheti — ezért aláírva, bizonyítékként meg kell őrizni.

---

## 1. rész — A kereskedő adatai

| | |
|---|---|
| Cégnév | Venture CO Group Kft. |
| Kereskedelmi név | ventPay (a Venture-szolgáltatások, elsőként a Vemoa előfizetési díjainak beszedése) |
| Székhely | 1036 Budapest, Pacsirtamező utca 65. VI. em. 4. ajtó |
| Cégjegyzékszám | 01-09-437392 |
| Adószám | 32687062-1-41 |
| Weboldal | https://pay.ventureco.app (ventPay); a vevő a Vemoa szolgáltatói felületéről (biz.vemoa.app) indul |
| Kapcsolattartó | Vezér Tamás Dániel, ügyvezető |
| Kapcsolattartó e-mail | director@ventureco.group |
| Kapcsolattartó telefon | `<TULAJDONOS>` |
| QSA közreműködött? | nem |
| Acquirer / fizetési szolgáltató | Stripe Payments Europe Ltd. (Írország) |
| Stripe-fiók azonosítója | `<TULAJDONOS>` (Stripe Dashboard → Settings → Account details) |

---

## 2. rész — Összefoglaló

### 2.1 Fizetési csatornák

| Csatorna | Használjuk? |
|---|---|
| E-kereskedelem (card-not-present, interneten) | **igen** — egyetlen csatorna |
| Levél/telefon (MOTO) | nem |
| Kártya jelenlétében (POS, terminál) | nem — a kódban nincs ilyen modul |

### 2.2 Hogyan fogadunk kártyát

- **Kártya rögzítése:** Stripe Checkout `setup` módban, a Stripe saját domainjén
  (`checkout.stripe.com`). A ventPay `POST /v1/checkout-sessions` végpontja egy Checkout Session-t
  nyit, és a Stripe által adott címre irányít (`app/Modules/Payments/Infrastructure/Stripe/StripeGateway.php`,
  `createCheckoutSession()`, `'mode' => 'setup'`, `'payment_method_types' => ['card']`;
  `routes/api.php` 69. sor).
- **Kártyacsere:** Stripe Customer Portal, csak kártyacsere engedélyezve
  (`POST /v1/billing-portal-sessions`, `routes/api.php` 70. sor;
  `deploy/stripe-portal-configuration.sh`).
- **3DS-hitelesítés:** a ventPay saját, rövid életű `/r/{token}` címe szerveroldali átirányítással
  (HTTP-redirect, szkript nélkül) a Stripe hitelesítő oldalára visz
  (`app/Modules/Payments/Http/Controllers/ActionRedirectController.php`, `routes/web.php`).
- **Terhelés:** a ventPay a mentett kártya Stripe-azonosítójával (`pm_…`) terhel; kártyaszámot nem
  küld és nem kap (`app/Modules/Payments/Domain/Gateway/PaymentIntentRequest.php`).
- A ventPay oldalain **nincs kártyamező, és nem töltődik be Stripe.js** (a ventPay `resources/`
  könyvtárában nincs Stripe-szkript; a CSP `script-src 'self'`:
  `docker/prod/caddy/snippets/security-headers.caddy`).
- A ventPay admin és API **soha nem kap kártyaszámot (PAN)**. Amit tárol: kártyamárka, utolsó négy
  számjegy, lejárati hó/év (a Stripe visszakérdezett válaszából, PAN nélkül — `CLAUDE.md` 4.,
  2. tiltás), a Stripe azonosítója.

### 2.3 Harmadik fél szolgáltatók (TPSP)

| Szolgáltató | Mit csinál | PCI DSS-státusz |
|---|---|---|
| Stripe Payments Europe Ltd. | a kártyaadat bekérése, tárolása, a terhelés | Level 1 szolgáltató — **az AOC-ból igazolandó** `<TULAJDONOS>` |

A Vultr (tárhely) és a Számlázz.hu (számla) kártyaadatot nem kap, ezért PCI szempontból nem TPSP
— `<TULAJDONOS>`: ezt a besorolást az aláíró erősítse meg.

### 2.4 Hatókör

A kártyaadat-környezet teljesen a Stripe-nál van. A ventPay-rendszerek közül hatókörben az van, ami
a vevőt a Stripe fizetési oldalára irányítja: a `pay.ventureco.app` (`/r/{token}`, az API, amely a
Checkout címét kiadja) és a Vemoa szolgáltatói felülete, amely a vevőt a Checkoutra küldi.
`<ELLENŐRIZENDŐ>`: a Vemoa-oldali átirányítás helye a Vemoa repóban; ennek a felületnek a
szkriptjeit ez a repó nem igazolja (`docs/pci-saq-a-eljaras.md` 1.3).

> **Az eljárás-dokumentum egy pontja elavult:** a `docs/pci-saq-a-eljaras.md` 1.3 és 3.5 szerint a
> checkout még nem épült meg. Azóta megépült (HUMAN-QUEUE #119, `v1.2.0`, 2026-10-13): Stripe által
> hosztolt Checkout és Customer Portal. A fenti leírás a mai kódot követi.

---

## 3. Jogosultsági feltételek (SAQ A, e-kereskedelem)

| # | Feltétel | Válasz | Indoklás / bizonyíték |
|---|---|---|---|
| 1 | Csak card-not-present (e-kereskedelmi) fizetést fogadunk | **Igen** | nincs POS/terminál-integráció a kódban; telefonos vagy e-mailes kártyafelvétel nincs — szervezeti tény, `<TULAJDONOS>` erősíti meg (`docs/pci-saq-a-eljaras.md` 1.4/1–2) |
| 2 | A kártyaadat teljes kezelése PCI DSS-megfelelő szolgáltatónál (Stripe) | **Igen** | 2.2 pont; a megfelelést a Stripe AOC igazolja `<TULAJDONOS>` |
| 3 | Kártyaadatot a saját rendszereinkben nem tárolunk, nem dolgozunk fel és nem továbbítunk elektronikusan | **Igen** | `app/Modules/Payments/Domain/Contracts/Payments.php` (csak tokenizált hivatkozás); bejövő webhookból a kártyaadat a tárolás előtt eltávolítva: `app/Modules/Webhooks/Domain/PayloadRedaction.php`, teszt: `tests/Feature/Webhooks/PayloadRedactionTest.php` |
| 4 | Átnéztük a TPSP AOC-ját, és az lefedi az általunk használt szolgáltatásokat | **`<TULAJDONOS>`** | a Stripe AOC-t le kell tölteni (Stripe Dashboard / stripe.com, „PCI compliance”), és megőrizni |
| 5 | Kártyaadatot csak papíron tartunk meg, elektronikusan nem kapunk | **Igen** (papíron sincs) | munkatárs nem fogad el kártyaadatot semmilyen csatornán — policy, `docs/vita-kepviseleti-eljaras.md` 4.2 |
| 6 | A fizetési oldal minden eleme közvetlenül és kizárólag a PCI DSS-megfelelő szolgáltatótól (Stripe) érkezik | **Igen** | átirányításos modell: a Checkout és a Portal teljes egészében a Stripe domainjén fut; a ventPay nem ágyaz be iframe-et és nem tölt be Stripe-szkriptet |
| 7 | A kereskedő webhelye nem sérülékeny olyan szkriptalapú támadásra, amely a kereskedő e-kereskedelmi rendszerét érintheti (v4.0.1 új feltétele) | **Igen a ventPay-re, `<TULAJDONOS>` a Vemoára** | ventPay: szigorú CSP (`script-src 'self'`, `docker/prod/caddy/snippets/security-headers.caddy`), harmadik feles szkript nincs; a Vemoa átirányító felületét a Vemoa repójában kell igazolni. Az eljárás szerint a v4.0.1 SAQ A változatot a tulajdonos/QSA erősítse meg (`docs/pci-saq-a-eljaras.md` 3.5) |

---

## 4. A követelmények

Válaszok: **Igen** (teljesül) · **Igen, kompenzáló kontroll nélkül** · **Nem alkalmazható** (indokkal)
· **Nem** · `<TULAJDONOS>` (aláírás előtt emberi lépés kell).

| Követelmény | Röviden | Válasz | Indoklás | Bizonyíték |
|---|---|---|---|---|
| **2.2.2** | Gyári alapértelmezett fiókok/jelszavak lecserélve vagy letiltva | **Igen** | a szerveren minden jelszó és titok telepítéskor véletlenszerűen generált; adatbázis-szerepek külön (`ventpay_app` és séma-tulajdonos) | `deploy/init-env.sh` (`openssl rand`), `CLAUDE.md` 13.; a szerver (trust box) alap-fiókjai: `<TULAJDONOS>` (venture-infra `docs/RUNBOOK-trust.md`) |
| **3.1.1** | A kártyaadat-tárolás szabályai dokumentálva, ismertek | **Igen** | kártyaadat tárolása tilos, ezt a projekt alapszabálya rögzíti | `CLAUDE.md` 4. (2. tiltás), `docs/pci-saq-a-eljaras.md` |
| **3.2.1** | Ha tárolunk kártyaadatot, a megőrzés korlátozott | **Nem alkalmazható** | nem tárolunk kártyaadatot, papíron sem; a kártyamárka, utolsó négy számjegy és lejárat PAN nélkül nem kártyabirtokosi adat | `docs/pci-saq-a-eljaras.md` 1.2/3 |
| **6.3.1** | Biztonsági sérülékenységek azonosítása és kockázati besorolása | **Igen** | minden PR-on és kiadáskor `composer audit` és `npm audit` (high szinttől) fut | `.github/workflows/ci.yml` (`supply-chain` job) |
| **6.3.3** | Kritikus javítások egy hónapon belül telepítve | **`<TULAJDONOS>`** | a CI jelzi a sérülékeny függőséget, a telepítés kiadással (`release.yml` → `deploy.sh`) történik; az „egy hónapon belül” vállalás folyamata nincs leírva | `.github/workflows/ci.yml`, `deploy/deploy.sh`; a vállalást a tulajdonos rögzítse |
| **6.4.3** | A fizetési oldal szkriptjeinek leltára, engedélyezése, integritása | **Nem alkalmazható a ventPay-re** (`<TULAJDONOS>` erősítse meg) | a v4.0.1 SAQ A-ból a 6.4.3 kikerült, helyette a 3. rész 7. feltétele áll — az eljárás szerint ezt a tulajdonos/QSA erősítse meg; a ventPay nem ágyaz be fizetési oldalt, és nem tölt be Stripe-szkriptet | `docs/pci-saq-a-eljaras.md` 3.5, `docker/prod/caddy/snippets/security-headers.caddy` |
| **8.2.1** | Minden felhasználónak egyedi azonosító | **Igen** | az admin belépés kizárólag ventSSO-n át, személyes fiókkal; közös fiók nincs | `app/Modules/Identity/Infrastructure/Sso/VentSsoOidc.php`, `app/Modules/Admin/Http/Controllers/SignInController.php`; a Stripe Dashboard felhasználói: `<TULAJDONOS>` |
| **8.2.2** | Közös/csoportos fiók csak kivételesen, ellenőrzötten | **Igen** | ventPay-ben nincs közös fiók; a Stripe Dashboardon: `<TULAJDONOS>` | mint fent |
| **8.2.5** | Kilépett felhasználó hozzáférése azonnal megszűnik | **`<TULAJDONOS>`** | a ventPay-hozzáférés a ventSSO-fiókhoz és az admin-tagsághoz kötött; a kiléptetés folyamata (ventSSO + Stripe Dashboard) nincs leírva | `docs/adr/0006-admin-tagsag.md` |
| **8.3.1** | Felhasználói hitelesítés legalább egy tényezővel | **Igen** | ventSSO OIDC; a Stripe Dashboard saját belépése | `app/Modules/Identity/Infrastructure/Sso/VentSsoOidc.php` |
| **8.3.5** | Első/visszaállított jelszó egyedi, első használatkor cserélendő | **Nem alkalmazható a ventPay-re** | a ventPay-nek nincs saját jelszava (a ventSSO kezeli); a ventSSO és a Stripe Dashboard jelszószabálya: `<TULAJDONOS>` | `CLAUDE.md` 4. (8. tiltás) |
| **8.3.6** | Jelszó legalább 12 karakter, betű és szám | **Nem alkalmazható a ventPay-re** | mint fent | mint fent |
| **8.3.7** | Az utolsó négy jelszó nem használható újra | **Nem alkalmazható a ventPay-re** | mint fent | mint fent |
| **8.3.9** | Egytényezős jelszónál 90 napos csere vagy dinamikus elemzés | **Nem alkalmazható a ventPay-re** | mint fent; ha a Stripe Dashboardon MFA be van kapcsolva, ott sem alkalmazandó — `<TULAJDONOS>` | Stripe Dashboard → Team and security |
| **8.3.10.1** | Ugyanez a szolgáltatók ügyfélfiókjaira | **Nem alkalmazható** | csak szolgáltatóra (service provider) vonatkozik; ez kereskedői értékelés | — |
| **9.4.1–9.4.7** | Kártyaadatot tartalmazó adathordozók (papír, eszköz) kezelése | **Nem alkalmazható** | kártyaadat semmilyen adathordozón nincs, papíron sem | 3. rész 5. sor |
| **11.3.2** | Negyedéves külső sérülékenységvizsgálat (ASV) | **`<TULAJDONOS>`** | a `pay.ventureco.app` (és a Vemoa átirányító felülete) külső vizsgálata egy PCI SSC által jóváhagyott ASV-vel; ilyen vizsgálat még nem készült | az ASV-jelentések (negyedévente) |
| **11.6.1** | A fizetési oldal változásának/manipulációjának észlelése, riasztás | **Nem alkalmazható a ventPay-re** (`<TULAJDONOS>` erősítse meg) | a v4.0.1 SAQ A-ból kikerült (lásd 6.4.3); a ventPay oldalain nincs fizetési elem, a 3DS-átirányítás szerveroldali | `docs/pci-saq-a-eljaras.md` 3.5 |
| **12.8.1** | A TPSP-k listája | **Igen** | egyetlen TPSP: Stripe (2.3 pont) | ez a dokumentum |
| **12.8.2** | Írásos megállapodás a TPSP-vel, amelyben elismeri a felelősségét | **`<TULAJDONOS>`** | a Stripe szolgáltatási szerződése (Stripe Services Agreement) tartalmazza — a hatályos példányt le kell menteni | Stripe Dashboard / stripe.com/legal |
| **12.8.3** | A TPSP kiválasztása előtti átvilágítás | **`<TULAJDONOS>`** | a Stripe kiválasztásának indoka (Level 1 szolgáltató) rögzítendő | — |
| **12.8.4** | A TPSP PCI-megfelelésének legalább éves ellenőrzése | **`<TULAJDONOS>`** | a Stripe AOC éves letöltése | a letöltött AOC dátummal |
| **12.8.5** | Mely követelmény kié (TPSP vagy kereskedő) | **`<TULAJDONOS>`** | a Stripe felelősségi mátrixa (PCI responsibility matrix) letöltendő | Stripe dokumentáció |
| **12.10.1** | Incidenskezelési terv kártyaadat-incidensre | **Igen** (a kipróbálás `<TULAJDONOS>`) | a terv a `docs/pci-saq-a-eljaras.md` 5. pontja, a tulajdonos 2026-10-28-án jóváhagyta (HUMAN-QUEUE #96 (f)); az éves kipróbálás (asztali gyakorlat) még nincs ütemezve | `docs/pci-saq-a-eljaras.md` 5. |

### 4.1 Kiegészítő tények, amiket érdemes ismerni

- A kártyaszám-alakú adat a naplókból és a webhookokból Luhn-ellenőrzéssel is kiszűrődik
  (HUMAN-QUEUE #96 (e), lezárva): `app/Support/Security/LuhnCardNumber.php`,
  `app/Support/Logging/SafeReason.php`, `scripts/secret-scan.sh`. A `docs/pci-saq-a-eljaras.md`
  3.1 és 3.3 pontja ezt még hiányként írja — a kód azóta túllépett rajta.
- A gateway válaszának nyers törzse nem kerülhet naplóba: `tests/Contract/GatewayResponseNotLoggedTest.php`.
- A `FACILITATOR_LIVE` bekapcsolása (a ventPay maga tartaná a pénzt) a SAQ A-t érvényteleníti; akkor
  új értékelés kell (`docs/pci-saq-a-eljaras.md` 4.).

---

## 5. Aláírás előtt — a tulajdonos teendői

- [ ] A hivatalos PCI SSC SAQ A v4.0.1 űrlap letöltése; megerősíteni, hogy ez az alkalmazandó változat (6.4.3 és 11.6.1 helyett a szkript-feltétel).
- [ ] A Stripe AOC letöltése és megőrzése (3. rész 4. sor; 12.8.4).
- [ ] A Stripe szolgáltatási szerződés és a felelősségi mátrix lementése (12.8.2, 12.8.5); a Stripe kiválasztásának indoka egy mondatban (12.8.3).
- [ ] A Stripe-fiók azonosítójának és a kapcsolattartó telefonszámának kitöltése (1. rész).
- [ ] Megerősíteni: nincs telefonos/e-mailes kártyafelvétel, és a munkatársak ezt tudják (3. rész 1. és 5. sor).
- [ ] Megerősíteni: a Vultr és a Számlázz.hu nem TPSP (2.3).
- [ ] Stripe Dashboard: minden felhasználó egyedi, MFA bekapcsolva, kilépett tag eltávolítva (8.2.1, 8.2.2, 8.2.5, 8.3.9).
- [ ] A kiléptetési folyamat leírása (ventSSO + ventPay admin-tagság + Stripe Dashboard) (8.2.5).
- [ ] Vállalás a kritikus javítások egy hónapon belüli telepítésére (6.3.3).
- [ ] A szerver (trust box) gyári fiókjainak ellenőrzése (2.2.2).
- [ ] Negyedéves ASV-vizsgálat megrendelése a `pay.ventureco.app`-ra és a Vemoa átirányító felületére (11.3.2).
- [ ] A Vemoa átirányító felületének szkript-ellenőrzése a Vemoa repójában (3. rész 7. sor).
- [ ] Az incidensterv asztali gyakorlatának ütemezése és lefuttatása (12.10.1).
- [ ] Az aláírt önértékelés helyének kijelölése (megőrzés; `docs/pci-saq-a-eljaras.md` 2./6.) és a megújítás dátuma (egy év).

---

## 6. rész — Nyilatkozat (Attestation)

A Venture CO Group Kft. a fenti önértékelés alapján kijelenti, hogy a PCI DSS SAQ A v4.0.1
követelményeinek a fent megjelölt módon megfelel, a SAQ A alkalmazásának feltételei fennállnak, és
a kártyaadat kezelését teljes egészében a Stripe Payments Europe Ltd.-re szervezte ki.

Eredmény: ☐ Megfelel (Compliant) ☐ Nem felel meg (Non-Compliant) ☐ Megfelel jogi kivétellel

| | |
|---|---|
| Az aláíró neve | Vezér Tamás Dániel |
| Beosztása | ügyvezető, Venture CO Group Kft. |
| Aláírás | ______________________________ |
| Dátum | ______________________________ |
| A következő önértékelés esedékes | ______________________________ |
