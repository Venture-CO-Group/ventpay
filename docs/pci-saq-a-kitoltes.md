# ventPay — PCI DSS SAQ A önértékelés (v4.0.1), kitöltött TERVEZET

**Állapot:** KITÖLTVE, ami a kódból, az infrából és a dokumentumokból igazolható; a tulajdonos
néhány saját bizonyítéka és az aláírás hiányzik (HUMAN-QUEUE #9) · **Készült:** 2026-10-28,
kiegészítve 2026-10-28 (`v1.21.0`) és 2026-11-01 (Elavon mint bérlőnként választható második
kártyás gateway) · **Alap:** `docs/pci-saq-a-eljaras.md` és az ott hivatkozott kód

> Ez a tervezet a hivatalos PCI SSC SAQ A (v4.0.1, 2025. januári revízió) kérdőív kitöltéséhez
> készült. Nem helyettesíti a hivatalos űrlapot: a válaszokat onnan kell átvezetni, és a hivatalos
> űrlapot kell aláírni. Ahol a válasz a repóból nem igazolható, mert a tulajdonos saját
> bizonyítéka vagy döntése kell hozzá, `<TULAJDONOS>` jelzés áll — a teendők az 5. részben. Nem
> jogi és nem QSA-vélemény.

---

## Mi ez? — öt mondatban

1. A PCI DSS a kártyatársaságok (Visa, Mastercard stb.) biztonsági szabványa mindenkinek, aki bankkártyás fizetést fogad.
2. A SAQ A a legrövidebb önértékelő kérdőív: azoknak a kereskedőknek szól, akik a kártyaadathoz soha nem nyúlnak, mert azt egy minősített szolgáltató (nálunk a Stripe) saját oldala kéri be.
3. A ventPay ilyen: a vevőt a Stripe által üzemeltetett oldalra **irányítja át**, a kártyát ott adja meg, a ventPay csak a Stripe azonosítóját és a kártya utolsó négy számjegyét kapja meg.
4. Az aláírással Ön mint ügyvezető kijelenti, hogy a válaszok igazak; a kérdőívet évente meg kell újítani, és minden nagyobb változás után újra kell értékelni.
5. Beküldeni általában nem kell, de a bank vagy a Stripe bármikor kérheti — ezért aláírva, bizonyítékként meg kell őrizni.

**2026-11-01-től:** a fizetési szolgáltató bérlőnként (Venture-szolgáltatásonként) választható: a
Stripe mellett az **Elavon** (Elavon Financial Services DAC, Elavon Payment Gateway, EPG). A fenti
öt mondat az Elavonra is igaz: a kártyát az Elavon saját fizetési oldala kéri be (teljes oldalas
átirányítás, 3-D Secure 2), a ventPay csak az Elavon mentett-kártya-azonosítóját, a kártya
típusát, utolsó négy számjegyét és lejárati hó/évét kapja meg. Elsőként a `vemoa` bérlő (a
Vemoa-előfizetés) fizet Elavonon, a Venture CO Group Kft. saját Elavon-kereskedői fiókjába. Az
Elavon élesítése után a SAQ A-t újra meg kell erősíteni (5. rész 10.).

---

## 0. A SAQ A v4.0.1 mai követelménykészlete — kutatás (2026-10-28)

| Kérdés | Válasz | Forrás |
|---|---|---|
| Melyik változat érvényes? | **SAQ A v4.0.1, a 2025. januári revízió (r1)**; a v4.0.1 jövőre datált követelményei 2025. március 31-től kötelezők | PCI SSC blog, 2025. január–február |
| A 6.4.3 (fizetési oldal szkriptjeinek leltára) és a 11.6.1 (manipuláció-észlelés) benne van? | **Nincs.** Az r1 a 6.4.3-at, a 11.6.1-et és a 12.3.1-et kivette a SAQ A-ból, helyette egy új jogosultsági feltétel áll: „a kereskedő megerősítette, hogy a webhelye nem sérülékeny olyan szkriptalapú támadásra, amely az e-kereskedelmi rendszerét érintheti”. | PCI SSC, SAQ A r1; FAQ 1588 |
| Vonatkozik-e ez az új szkript-feltétel ránk? | **A ventPay díjfizetésére nem, a Vemoa vendég-kártyamentésére igen.** A PCI SSC FAQ 1588 szerint a feltétel azokra vonatkozik, akik a szolgáltató fizetési űrlapját **beágyazzák** (iframe); arra az oldalra, amely **átirányít** (HTTP 30x, meta refresh, JavaScript-átirányítás), nem. A ventPay (és a Vemoa-előfizetés) a Stripe Checkoutra és a Portalra átirányít. A Vemoa vendégoldala (`vemoa.app`) viszont a vendég kártyáját a Stripe **beágyazott** Payment Elementjével menti a platform Stripe-fiókjára (2.4) — erre a csatornára a feltétel vonatkozik. | PCI SSC FAQ 1588 (2025. február) |
| Az Elavon-bérlőkre (2026-11-01) mi vonatkozik? | **Ugyanaz, mint a Stripe-ra: átirányítás.** Az Elavon EPG hosztolt fizetési oldala (Hosted Payment Page) és kártyamentő oldala (payment-method session) **teljes oldalas átirányítással** nyílik, nem iframe-ben; a ventPay oldalán nincs Elavon-szkript. A FAQ 1588 szerint a szkript-feltétel így a ventPay Elavon-útjára sem vonatkozik. Hogy az EPG hosztolt oldala és a teljes integráció a SAQ A-ra jogosító átirányításos modell, azt az Elavon AOC-ja és az Elavon/QSA erősíti meg (5. rész 7.). | PCI SSC FAQ 1588; Elavon EPG dokumentáció |
| Kell-e negyedéves külső sérülékenységvizsgálat (ASV, 11.3.2)? | **Igen.** A PCI SSC FAQ 1604 szerint a 11.3.2 és a 11.3.2.1 a SAQ A része azoknak is, akiknek az oldala átirányít a szolgáltatóhoz: a vizsgálat tárgya az átirányító oldalt kiszolgáló rendszer (nálunk a `pay.ventureco.app`, 2026-12-12-től a hosztolt onboarding saját originje, az `onboard.ventureco.app` is, és a Vemoa szolgáltatói felülete, a `biz.vemoa.app`), és értelemszerűen a beágyazó oldal is (`vemoa.app`). | PCI SSC FAQ 1604 |

**Következmény:** a 6.4.3 és a 11.6.1 sora a kérdőívben nincs; a szkript-feltétel a ventPay fizetési útjára nem
vonatkozik (a merchant-onboarding szolgáltatói szkriptjének olvasatát a tulajdonos erősíti meg, 5. rész 11.), a Vemoa beágyazott kártyamentésére igen, és ott a Vemoa CSP-je igazolja (3. rész 7. sor);
az ASV-vizsgálat kell (4. rész, 11.3.2).

---

## 1. rész — A kereskedő adatai

| | |
|---|---|
| Cégnév | Venture CO Group Kft. |
| Kereskedelmi név | ventPay (a Venture-szolgáltatások, elsőként a Vemoa előfizetési díjainak beszedése) |
| Székhely | 1036 Budapest, Pacsirtamező utca 65. VI. em. 4. ajtó |
| Cégjegyzékszám | 01-09-437392 |
| Adószám | 32687062-1-41 |
| Közösségi adószám | HU32687062 |
| Weboldal | https://pay.ventureco.app (ventPay); a vevő a Vemoa szolgáltatói felületéről (biz.vemoa.app) indul |
| Kapcsolattartó | Vezér Tamás Dániel, ügyvezető |
| Kapcsolattartó e-mail | director@ventureco.group |
| Kapcsolattartó telefon | `<TULAJDONOS>` |
| QSA közreműködött? | nem |
| Acquirer / fizetési szolgáltató | bérlőnként: **Stripe Payments Europe Ltd.** (Írország) a Stripe-on lévő bérlőkre; **Elavon Financial Services DAC** (Block F1, Cherrywood Business Park, Loughlinstown, Dublin 18, Írország; cégjegyzékszám 418442; VAT IE9568650O) az Elavonon lévő bérlőkre — 2026-11-01-től elsőként a `vemoa` |
| Stripe-fiók azonosítója | `<TULAJDONOS>` (Stripe Dashboard → Settings → Account details, `acct_…`) |
| Elavon kereskedői azonosító (merchant ID / EPG merchant alias) | `<TULAJDONOS>` (az Elavon szerződéséből, illetve az EPG kereskedői portálról) |
| Elavon magyarországi értékesítője | NOVOPAYMENT Kft. (1034 Budapest, Tímár utca 20. IV. em.; adószám 26118853-2-41; cégjegyzékszám 01 09 302898) — szerződéskötés és értékesítés; PCI-szerepe: 2.3 |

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
  nyit, és a Stripe által adott címet adja vissza; a vevő böngészője oda **átirányítódik**
  (`app/Modules/Payments/Infrastructure/Stripe/StripeGateway.php`, `createCheckoutSession()`,
  `'mode' => 'setup'`, `'payment_method_types' => ['card']`; `routes/api.php`).
- **Kártyacsere:** Stripe Customer Portal, csak kártyacsere engedélyezve
  (`POST /v1/billing-portal-sessions`; `deploy/stripe-portal-configuration.sh`) — szintén átirányítás.
- **3DS-hitelesítés:** a ventPay saját, rövid életű `/r/{token}` címe szerveroldali átirányítással
  (HTTP-redirect, szkript nélkül) a Stripe hitelesítő oldalára visz
  (`app/Modules/Payments/Http/Controllers/ActionRedirectController.php`, `routes/web.php`).
- **Terhelés:** a ventPay a mentett kártya Stripe-azonosítójával (`pm_…`) terhel; kártyaszámot nem
  küld és nem kap (`app/Modules/Payments/Domain/Gateway/PaymentIntentRequest.php`).
- A ventPay **fizetési** oldalain (`/m/pay`, `/r/{token}`, a Checkout- és Portal-átirányítás) **nincs
  kártyamező, és nem töltődik be szolgáltatói szkript** (a CSP `script-src 'self'`:
  `docker/prod/caddy/snippets/security-headers.caddy`; a nyilvános ÁSZF-oldalaké `default-src 'none'`).
  **Egy kivétel van (Connect V5a, `v1.28.0`):** a merchant hosztolt onboardingja (`/m/onboarding/{token}`,
  ADR 0012 7.) — egyetlen útvonal, **saját originen** (`onboard.ventureco.app`; tulajdonosi döntés, 2026-12-12), **nem
  a fizetési oldalak és az admin originjén** (`pay.ventureco.app`, ahol a `/m/onboarding` 404) — betölti a
  Stripe Connect.js-t (`https://connect-js.stripe.com`, `https://js.stripe.com`), és azzal a Stripe
  **onboarding- és fiókkezelő** komponensét (cégadat, képviselő, bankszámla). Ez a komponens **kártyaadatot nem
  kér és nem kezel**; a kivétel CSP-je csak ezen az útvonalon él, és csak a fenti forrásokat nevezi
  (`docs/connect-embedded-csp.md`). Hogy ez a szkript a FAQ 1588 szkript-feltétele szempontjából mit jelent,
  azt a tulajdonos erősíti meg (5. rész 11.).
- A ventPay admin és API **soha nem kap kártyaszámot (PAN)**. Amit tárol: kártyamárka, utolsó négy
  számjegy, lejárati hó/év (a Stripe visszakérdezett válaszából, PAN nélkül — `CLAUDE.md` 4.,
  2. tiltás), a Stripe azonosítója.

**Elavon-bérlőknél (2026-11-01-től) ugyanez az Elavon EPG-vel:**

- **Kártya rögzítése (és első terhelés):** az Elavon EPG **hosztolt fizetési oldala** (Hosted
  Payment Page), **teljes oldalas átirányítással** (nem iframe), 3-D Secure 2 hitelesítéssel az
  Elavon oldalán. A ventPay szerveroldalon nyitja a fizetési munkamenetet, és a vevő böngészőjét
  az Elavon által adott címre irányítja; a kártyamező kizárólag az Elavon domainjén van.
- **Kártyacsere:** új Elavon hosztolt kártyamentő oldal (payment-method session) — szintén
  átirányítás.
- **Ismétlődő díjak:** a ventPay saját ütemezője indítja, **kereskedő által kezdeményezett
  (merchant-initiated) terhelésként** az Elavon mentett-kártya-azonosítójával; Elavon-oldali
  előfizetés nincs. Kártyaszámot a ventPay nem küld és nem kap.
- **API-hívások:** szerver–szerver, TLS-en, a kereskedői alias és a titkos kulcs (secret key)
  hitelesítésével; a titkos kulcs a szerver titokkezelésében van, a repóban nincs.
- **Értesítések:** az Elavon webhookjának aláírását a ventPay SHA-512-es, megosztott titkon
  alapuló aláírással ellenőrzi, és az eseményt az Elavon API-jából visszakérdezve (pull)
  dolgozza fel — a webhook csak trigger.
- **Amit tárol:** az Elavon mentett-kártya-azonosítója, a kártya típusa, utolsó négy számjegye és
  lejárati hó/éve — PAN és CVV nélkül, mint a Stripe-nál.

### 2.3 Harmadik fél szolgáltatók (TPSP)

| Szolgáltató | Mit csinál | Kártyaadatot kap? | PCI-szerep |
|---|---|---|---|
| Stripe Payments Europe Ltd. | a kártyaadat bekérése, tárolása, a terhelés | igen | TPSP, PCI DSS Level 1 szolgáltató — az AOC-ból igazolandó (5. rész 1.) |
| Vultr (tárhely, EU, Frankfurt) | a `pay.ventureco.app` szervere (trust box), amely a vevőt a Stripe-ra irányítja | nem | a 12.8.1 listán szerepel, mert az átirányító oldalt kiszolgáló rendszer biztonságát érintheti; kártyaadatot nem tárol, nem dolgoz fel, nem továbbít |
| Elavon Financial Services DAC (2026-11-01-től, az Elavon-bérlőkre) | az EPG hosztolt fizetési és kártyamentő oldala (teljes oldalas átirányítás, 3-D Secure 2), a kártyaadat tárolása, a terhelés; acquirer az Elavon-bérlőkre | igen | TPSP — a PCI DSS-megfelelés az Elavon AOC-jából igazolandó (5. rész 7.) |
| NOVOPAYMENT Kft. (az Elavon magyarországi értékesítője) | az Elavon-szerződés értékesítése, ügyfélkapcsolat | a mi ismereteink szerint nem | a mi ismereteink szerint **nem TPSP**, mert kártyaadatot nem kezel, és a fizetési oldalt nem ő üzemelteti — **tulajdonosi/QSA-kérdés**: az Elavontól írásban megerősíteni, hogy a NOVOPAYMENT a kártyaadat-környezethez nem fér hozzá (5. rész 7.); ha igen, TPSP-ként kell felvenni |
| Számlázz.hu (KBOSS.hu Kft.) | számla kiállítása | nem (a számlán a fizetési mód „bankkártya”, kártyaszám nincs) | nem TPSP: a kártyaadat-környezet biztonságát nem érinti |

### 2.4 Hatókör

A kártyaadat-környezet teljesen a Stripe-nál van. Hatókörben csak az van, ami a vevőt a Stripe
fizetési oldalára irányítja: a `pay.ventureco.app` (`/r/{token}`, az API, amely a Checkout és a
Portal címét kiadja) és a Vemoa szolgáltatói felülete (`biz.vemoa.app`), amely a ventPay-től kapott
Checkout-címre irányítja a vevőt. A Vemoa-oldali átirányítás a Vemoa ventPay-integrációjában (M3.4)
épül, és szintén átirányítás, nem beágyazás.

**Második csatorna ugyanannál a jogi személynél — a Vemoa vendég-kártyamentése.** A Vemoa
üzemeltetője is a Venture CO Group Kft. A Vemoa vendégoldala (`vemoa.app`) a vendég kártyáját a
**platform saját Stripe-fiókján** (`stripeAccount` nélkül) menti, a Stripe **beágyazott** Payment
Elementjével (`js.stripe.com`-ról betöltve, a kártyamező a Stripe iframe-jében): vemlo
`resources/js/consumer/components/CardSetup.vue`, `resources/js/consumer/stripe.ts`. Kártyaadat a
Vemoához sem jut (SAQ A-képes), de ez **beágyazás**, ezért a 3. rész 7. feltétele itt alkalmazandó.
A Vemoa szkript-védelme: minden oldalon kikényszerített CSP — `script-src 'self' https://js.stripe.com
https://*.js.stripe.com` + a ventCookie-loader origója, inline szkript nincs, `frame-ancestors 'none'`
(vemlo `app/Http/Middleware/ContentSecurityPolicy.php`; a `vemoa.csp.report_only` éles értéke
`false` kell legyen). A foglalási előleg és a bérlet a szolgáltató SAJÁT (Connect Standard)
Stripe-fiókjában fut (ADR-0003) — az a szolgáltató kereskedői tevékenysége, nem része ennek az
értékelésnek. Hogy a Vemoa platform-Stripe-fiókja ugyanaz-e, mint a ventPay-é (egy `acct_…`, egy
SAQ A), vagy külön kereskedői azonosító (külön SAQ A), azt a tulajdonos erősíti meg (5. rész 4.).

**Elavon (2026-11-01).** Az Elavon-bérlőknél a kártyaadat-környezet teljesen az Elavonnál van; a
hatókör ugyanaz a két átirányító felület (`pay.ventureco.app`, `biz.vemoa.app`), mint a Stripe-nál.
Mivel a ventPay két acquirerrel dolgozik, a Venture CO Group Kft. két kereskedői azonosítóval
rendelkezik (Stripe `acct_…`, Elavon merchant ID); hogy acquirerenként külön SAQ A kell-e (és az
Elavon kér-e saját formában önértékelést), azt a tulajdonos az Elavonnal tisztázza (5. rész 10.).
**A Vemoa vendégfizetései** 2026-11-01-től kizárólag Elavonon mennek, minden szolgáltató **saját**,
a NOVOPAYMENT Kft.-n keresztül szerződött Elavon-kereskedői fiókjába — ez a szolgáltató kereskedői
tevékenysége, nem része ennek az értékelésnek. Hogy a fent leírt beágyazott Stripe Payment Element
(a vendég kártyájának mentése a platform Stripe-fiókján) ezzel megszűnik-e, és a Vemoa vendégoldalán
mi lép a helyébe (átirányítás vagy beágyazás — ettől függ a 3. rész 7. sora), az a Vemoa (vemlo)
oldalán dől el — `<TULAJDONOS>` (5. rész 10.).

> Az eljárás-dokumentum (`docs/pci-saq-a-eljaras.md`) 1.3 és 3.5 pontja még úgy írja, hogy a
> checkout nem épült meg. Azóta megépült (HUMAN-QUEUE #119, `v1.2.0`, 2026-10-13); a fenti leírás
> a mai kódot követi.

---

## 3. Jogosultsági feltételek (SAQ A, e-kereskedelem)

| # | Feltétel | Válasz | Indoklás / bizonyíték |
|---|---|---|---|
| 1 | Csak card-not-present (e-kereskedelmi) fizetést fogadunk | **Igen** | nincs POS/terminál-integráció a kódban; telefonos vagy e-mailes kártyafelvétel nincs — policy: `docs/vita-kepviseleti-eljaras.md` 4.2 |
| 2 | A kártyaadat teljes kezelése PCI DSS-megfelelő szolgáltatónál (Stripe; az Elavon-bérlőknél az Elavon) | **Igen** | 2.2 pont; a megfelelést a Stripe AOC, illetve az Elavon AOC igazolja (5. rész 1. és 7.) |
| 3 | Kártyaadatot a saját rendszereinkben nem tárolunk, nem dolgozunk fel és nem továbbítunk elektronikusan | **Igen** | `app/Modules/Payments/Domain/Contracts/Payments.php` (csak tokenizált hivatkozás); bejövő webhookból a kártyaadat a tárolás előtt eltávolítva: `app/Modules/Webhooks/Domain/PayloadRedaction.php`, teszt: `tests/Feature/Webhooks/PayloadRedactionTest.php`; Luhn-szűrés a naplókban: `app/Support/Security/LuhnCardNumber.php` |
| 4 | Átnéztük a TPSP AOC-ját, és az lefedi az általunk használt szolgáltatásokat | **Igen, az AOC letöltése után** | a Stripe AOC-ja a Checkoutot és a Billing/Customer Portalt is lefedi; a letöltött példányt dátummal kell megőrizni (5. rész 1.). Elavon: az AOC-nak az EPG hosztolt fizetési oldalát, a kártyamentő oldalt (payment-method session) és a mentett kártyás terhelést kell lefednie — az Elavontól bekérendő (5. rész 7.); addig az Elavon-bérlőkre a válasz nem „Igen” |
| 5 | Kártyaadatot csak papíron tartunk meg, elektronikusan nem kapunk | **Igen** (papíron sincs) | munkatárs nem fogad el kártyaadatot semmilyen csatornán — policy, `docs/vita-kepviseleti-eljaras.md` 4.2 |
| 6 | A fizetési oldal minden eleme közvetlenül és kizárólag a PCI DSS-megfelelő szolgáltatótól (Stripe; az Elavon-bérlőknél az Elavon) érkezik | **Igen** | átirányításos modell: a Checkout és a Portal teljes egészében a Stripe domainjén fut; az Elavon-bérlőknél a hosztolt fizetési és kártyamentő oldal teljes egészében az Elavon domainjén (teljes oldalas átirányítás); a ventPay fizetési oldala nem ágyaz be iframe-et, és nem tölt be sem Stripe-, sem Elavon-szkriptet. Az egyetlen szolgáltatói szkript a merchant-onboarding saját originjén (`onboard.ventureco.app/m/onboarding`) él, kártyaadat nélküli komponensekkel (2. rész; 5. rész 11.) |
| 7 | A kereskedő webhelye nem sérülékeny olyan szkriptalapú támadásra, amely az e-kereskedelmi rendszerét érintheti (r1 új feltétele) | **Igen** | ventPay (a fizetés átirányít, ott nem is alkalmazandó, FAQ 1588): a fizetési oldalakon CSP `script-src 'self'`, harmadik feles szkript nincs; a merchant-onboarding saját originjén (`onboard.ventureco.app`, nem a fizetési oldalakén) saját CSP-vel a Stripe Connect.js tölt, kártyaadat nélküli komponensekkel — a feltétel erre vonatkozó olvasatát a tulajdonos erősíti meg (5. rész 11.). Vemoa vendég-kártyamentés (beágyaz, alkalmazandó): kikényszerített CSP, a szkriptforrás csak a saját origó, a Stripe és a ventCookie-loader, inline szkript nincs (2.4) |

---

## 4. A követelmények

Válaszok: **Igen** (teljesül) · **Nem alkalmazható** (indokkal) · **Nem** · `<TULAJDONOS>`
(aláírás előtt a tulajdonos saját bizonyítéka kell).

| Követelmény | Röviden | Válasz | Indoklás | Bizonyíték |
|---|---|---|---|---|
| **2.2.2** | Gyári alapértelmezett fiókok/jelszavak lecserélve vagy letiltva | **Igen** | az alkalmazás titkai és adatbázis-jelszavai telepítéskor véletlenszerűen generáltak, két külön adatbázis-szerep (`ventpay_app`, séma-tulajdonos); a szerveren root-belépés és jelszavas belépés tiltva, csak a `deploy` felhasználó kulccsal, egyetlen forrás-IP-ről; a Vultr első bootkor adott `linuxuser`/root-jelszó/`ssh_pwauth` beállítását a `00-venture-hardening.conf` felülírja, `sshd -T`-vel ellenőrizve | `deploy/init-env.sh` (`openssl rand`), `CLAUDE.md` 13.; venture-infra `docs/RUNBOOK-trust.md` („Belépés”, bootstrap 2–4. lépés) |
| **3.1.1** | A kártyaadat-tárolás szabályai dokumentálva, ismertek | **Igen** | kártyaadat tárolása tilos, ezt a projekt alapszabálya rögzíti | `CLAUDE.md` 4. (2. tiltás), `docs/pci-saq-a-eljaras.md` |
| **3.2.1** | Ha tárolunk kártyaadatot, a megőrzés korlátozott | **Nem alkalmazható** | nem tárolunk kártyaadatot, papíron sem; a kártyamárka, utolsó négy számjegy és lejárat PAN nélkül nem kártyabirtokosi adat | `docs/pci-saq-a-eljaras.md` 1.2/3 |
| **6.3.1** | Biztonsági sérülékenységek azonosítása és kockázati besorolása | **Igen** | minden PR-on `composer audit` és `npm audit` (high szinttől) fut, a CI zöldje kötelező (a `master` védett, kötelező ellenőrzésekkel) | `.github/workflows/ci.yml` (`supply-chain` job) |
| **6.3.3** | Kritikus javítások egy hónapon belül telepítve | **Igen** | folyamat: 4.2 pont (kritikus sérülékenység javítása 30 napon belül kiadásban és deployban); a gyakorlat ennél gyorsabb — a PHP2Shell (CVE-2026-109618/109619) javítása a `v1.17.1`-ben (2026-10-22) jelent meg | `CHANGELOG.md` [1.17.1]; 4.2 pont |
| **8.2.1** | Minden felhasználónak egyedi azonosító | **Igen** | az admin belépés kizárólag ventSSO-n át, személyes fiókkal; közös fiók nincs; a Stripe Dashboardon egyetlen, személyes tulajdonosi fiók (5. rész 2.); az Elavon EPG kereskedői portálján ugyanígy személyes fiók kell, MFA-val (5. rész 8.) | `app/Modules/Identity/Infrastructure/Sso/VentSsoOidc.php`, `app/Modules/Admin/Http/Controllers/SignInController.php`, `docs/adr/0006-admin-tagsag.md` |
| **8.2.2** | Közös/csoportos fiók csak kivételesen, ellenőrzötten | **Igen** (nincs ilyen) | ventPay-ben és a szerveren nincs közös fiók; a gépi hozzáférés (`client_credentials`) kliensenként külön, auditálva | `ventpay:register-service-client`, ADR 0006 |
| **8.2.5** | Kilépett felhasználó hozzáférése azonnal megszűnik | **Igen** | kiléptetési folyamat: 4.3 pont — a ventSSO-ban a ventPay-szerepkör elvétele és a fiók letiltása (a ventPay minden kérésnél a token szerepköreit nézi, a tükröt soha), a Stripe Dashboard csapatból törlés, az SSH-kulcs törlése. Ma egyetlen admin van (a tulajdonos) | ADR 0006 1. pont („az igazság a ventSSO”); 4.3 pont |
| **8.3.1** | Felhasználói hitelesítés legalább egy tényezővel | **Igen** | ventSSO OIDC, a tulajdonos fiókján második faktor; a 100 000 Ft feletti pénzmozgáshoz kötelező MFA step-up (`acr_values=urn:venture:acr:mfa`, `amr ∋ mfa`) | `VentSsoOidc.php`, HUMAN-QUEUE #125 |
| **8.3.5** | Első/visszaállított jelszó egyedi, első használatkor cserélendő | **Nem alkalmazható a ventPay-re** | a ventPay-nek nincs jelszava (8. tiltás); a jelszót a ventSSO kezeli, a felhasználó maga állítja be | `CLAUDE.md` 4. (8. tiltás) |
| **8.3.6** | Jelszó legalább 12 karakter, betű és szám | **Igen (a ventSSO-ban)** | a ventSSO regisztrációkor, jelszócserekor és -visszaállításkor is legalább 12 karaktert és kiszivárgott-jelszó-ellenőrzést (HIBP) követel | ventsso `RegisterController`, `UpdatePasswordRequest`, `ResetPasswordController` (`min(12)->uncompromised()`) |
| **8.3.7** | Az utolsó négy jelszó nem használható újra | **folyamatban (ventSSO PR)** | a ventSSO jelszócseréje csak a JELENLEGI jelszó újrahasználatát tiltja (`different:current_password`), az utolsó négyét nem; a 8.3.7-nek nincs MFA-kivétele. Javítás: jelszó-előzmény (4) a ventSSO-ban — **a ventSSO PR-ja készül (2026-12-12)**; a merge és a telepítés után a válasz „Igen”, addig nem | ventsso `UpdatePasswordRequest`, `ResetPasswordController` |
| **8.3.9** | Egytényezős jelszónál 90 napos csere vagy dinamikus elemzés | **Nem alkalmazható** | a hozzáférés nem egytényezős: ventSSO MFA, Stripe Dashboard kétlépcsős azonosítással (5. rész 2.) | mint fent |
| **8.3.10.1** | Ugyanez a szolgáltatók ügyfélfiókjaira | **Nem alkalmazható** | csak szolgáltatóra (service provider) vonatkozik; ez kereskedői értékelés | — |
| **9.4.1–9.4.7** | Kártyaadatot tartalmazó adathordozók (papír, eszköz) kezelése | **Nem alkalmazható** | kártyaadat semmilyen adathordozón nincs, papíron sem | 3. rész 5. sor |
| **11.3.2** | Negyedéves külső sérülékenységvizsgálat (ASV) | **`<TULAJDONOS>`** | vonatkozik ránk (0. rész, FAQ 1604): a `pay.ventureco.app`, az `onboard.ventureco.app` (2026-12-12-től, a hosztolt onboarding saját originje — HUMAN-QUEUE #167), a `biz.vemoa.app` és a `vemoa.app` negyedéves vizsgálata egy PCI SSC által jóváhagyott ASV-vel; az első „passing” jelentés előtt a válasz nem „Igen” | az ASV-jelentések negyedévente (5. rész 3.) |
| **11.3.2.1** | Külső vizsgálat jelentős változás után | **`<TULAJDONOS>`** | a 11.3.2 ASV-szerződésével együtt; jelentős változás: új nyilvános végpont, új domain, a fizetési út változása (`docs/pci-saq-a-eljaras.md` 4.); **2026-12-12: új nyilvános hoszt, az `onboard.ventureco.app`** — az első ASV-vizsgálat terjedelmébe tartozik | ASV-jelentés |
| **12.8.1** | A TPSP-k listája | **Igen** | Stripe; Elavon (2026-11-01-től, az Elavon-bérlőkre); Vultr (az átirányító szerver tárhelye); a NOVOPAYMENT Kft. mint az Elavon értékesítője külön sorban, nyitott PCI-szereppel — 2.3 pont | ez a dokumentum |
| **12.8.2** | Írásos megállapodás a TPSP-vel, amelyben elismeri a felelősségét | **Igen, a letöltés után** (Elavon: **`<TULAJDONOS>`**) | a Stripe Services Agreement kimondja a Stripe felelősségét a kártyaadatért; a hatályos példányt dátummal kell lementeni (5. rész 1.). Elavon: a kereskedői szerződésben (a NOVOPAYMENT Kft.-n keresztül kötve) az Elavon felelősségvállalását a kártyaadatért meg kell keresni, és dátummal megőrizni (5. rész 7.). A Vultr kártyaadatot nem kap; az ő szerződése a tárhely biztonságára szól | stripe.com/legal; az Elavon kereskedői szerződése |
| **12.8.3** | A TPSP kiválasztása előtti átvilágítás | **Igen** | a Stripe-ot azért választottuk, mert PCI DSS Level 1 szolgáltató, hosztolt Checkoutot és Customer Portalt ad (így a SAQ A alkalmazható), és EU-s entitással (Stripe Payments Europe Ltd.) szerződik. Az Elavont (tulajdonosi döntés, 2026-11-01) azért, mert hosztolt, átirányításos fizetési és kártyamentő oldalt ad 3-D Secure 2-vel (így a SAQ A alkalmazható), és EU-s entitással (Elavon Financial Services DAC, Írország) szerződik; a PCI DSS-szintjét az AOC-ból kell igazolni (5. rész 7.) | `CLAUDE.md` 2., `docs/ventpay-specifikacio.md` |
| **12.8.4** | A TPSP PCI-megfelelésének legalább éves ellenőrzése | **Igen** | minden évben, a SAQ A megújításakor a Stripe AOC és az Elavon AOC újra letöltendő, illetve bekérendő (`docs/pci-saq-a-eljaras.md` 2.) | a letöltött AOC-k dátummal |
| **12.8.5** | Mely követelmény kié (TPSP vagy kereskedő) | **Igen, a letöltés után** | a Stripe az AOC-csomagban felelősségi összefoglalót ad; az Elavontól ugyanezt (responsibility matrix) kell kérni; a kereskedőé: a 4. rész fenti sorai | Stripe AOC-csomag (5. rész 1.); Elavon AOC és felelősségi mátrix (5. rész 7.) |
| **12.10.1** | Incidenskezelési terv kártyaadat-incidensre | **Igen** | a terv a `docs/pci-saq-a-eljaras.md` 5. pontja, a tulajdonos 2026-10-28-án jóváhagyta (HUMAN-QUEUE #96 (f)); az éves kipróbálás forgatókönyve: `docs/pci-incidens-asztali-gyakorlat.md`, javasolt időpont 2026-11-04 | `docs/pci-saq-a-eljaras.md` 5.; a gyakorlat jegyzőkönyve |

A **6.4.3** és a **11.6.1** a kérdőív mai (r1) változatában **nem szerepel** (0. rész) — nincs mit
megválaszolni.

### 4.1 Kiegészítő tények, amiket érdemes ismerni

- A kártyaszám-alakú adat a naplókból és a webhookokból Luhn-ellenőrzéssel is kiszűrődik
  (HUMAN-QUEUE #96 (e), lezárva): `app/Support/Security/LuhnCardNumber.php`,
  `app/Support/Logging/SafeReason.php`, `scripts/secret-scan.sh`.
- A gateway válaszának nyers törzse nem kerülhet naplóba: `tests/Contract/GatewayResponseNotLoggedTest.php`.
- A `FACILITATOR_LIVE` bekapcsolása (a ventPay maga tartaná a pénzt) a SAQ A-t érvényteleníti; akkor
  új értékelés kell (`docs/pci-saq-a-eljaras.md` 4.).
- Ha a Vemoa (vagy bármely fogyasztó app) a jövőben **beágyazná** a Stripe fizetési elemét
  (Payment Element, embedded Checkout) a díjfizetéshez, a 3. rész 7. sora alkalmazandóvá válik, és a
  beágyazó oldal szkript-védelmét igazolni kell — új értékelés.
- Ugyanez igaz az Elavonra: az EPG fizetési oldalát a ventPay **teljes oldalas átirányítással**
  nyitja. Ha bármely bérlő a jövőben az Elavon beágyazott (iframe-es vagy lightbox-os) űrlapját
  használná, a 3. rész 7. sora arra a beágyazó oldalra alkalmazandóvá válik — új értékelés.
- Az Elavon titkos kulcsa (secret key) és a webhook-aláírás megosztott titka szivárgás esetén
  forgatandó, mint a Stripe kulcsai (`docs/pci-saq-a-eljaras.md` 5./5.).

### 4.2 Folyamat: kritikus javítások (6.3.3)

1. A CI minden PR-on és kiadáskor futtatja a `composer audit`-ot és az `npm audit`-ot; a piros
   eredmény blokkolja a merge-et.
2. A PHP-, Caddy- és alap-image-biztonsági kiadásokat (és a GitHub biztonsági értesítéseit) a
   tulajdonos követi; kritikus (CVSS ≥ 9, vagy ismerten aktívan kihasznált) sérülékenységnél a
   javítás **30 napon belül** kiadásba (patch verzió) és deployba kerül; magas súlyosságúnál a
   következő rendes kiadással.
3. A javítást a `CHANGELOG.md` „Security” szakasza rögzíti (minta: `v1.17.1`).

### 4.3 Folyamat: kiléptetés (8.2.5)

Ha valaki elveszíti a ventPay-hozzáférési jogát (kilép, szerepe megszűnik), **aznap**:

1. ventSSO: a `ventpay` kliens szerepköreinek elvétele, szükség esetén a fiók letiltása — a ventPay
   minden kérésnél a token szerepköreit nézi, a tükröt soha (ADR 0006).
2. Stripe Dashboard → Settings → Team and security: a felhasználó eltávolítása; az Elavon EPG
   kereskedői portálján ugyanígy (ha volt ott fiókja).
3. Szerver: az SSH-kulcsa törlése a `deploy` felhasználó `authorized_keys`-éből (ha volt).
4. Ha az érintett titkot láthatott: a titok forgatása (`deploy/set-secret.sh`).
5. Egy sor a tulajdonosi naplóba (ki, mikor, melyik lépés).

---

## 5. Aláírás előtt — a tulajdonos teendői (ami a repóból nem igazolható)

1. [ ] **Stripe-dokumentumok letöltése és megőrzése:** a Stripe PCI DSS AOC-ja a felelősségi
   összefoglalóval (Stripe Dashboard, illetve stripe.com/docs/security → „PCI compliance”), és a
   hatályos Stripe Services Agreement — dátummal (3. rész 4.; 12.8.2, 12.8.4, 12.8.5).
2. [ ] **Stripe Dashboard → Settings → Team and security:** megerősíteni, hogy egyetlen, személyes
   fiók van (a tulajdonosé), és rajta a kétlépcsős azonosítás be van kapcsolva (8.2.1, 8.3.9). *(A
   ventSSO-n a második faktor már be van kapcsolva — az a ventPay-adminra vonatkozik; a Stripe
   Dashboard belépése külön.)*
3. [ ] **ASV-vizsgálat megrendelése** egy PCI SSC listáján szereplő ASV-nél, negyedévente, a
   `pay.ventureco.app`, az `onboard.ventureco.app`, a `biz.vemoa.app` és a `vemoa.app` címre; az első „passing” jelentés után a 11.3.2 válasza
   „Igen” (11.3.2, 11.3.2.1).
4. [ ] **Az 1. rész két adata és egy döntés:** a kapcsolattartó telefonszáma, a Stripe-fiók
   azonosítója (`acct_…`), és hogy a Vemoa platform-Stripe-fiókja ugyanez-e (egy SAQ A mindkét
   csatornára) vagy külön fiók (külön SAQ A) — 2.4.
5. [ ] **8.3.7:** a ventSSO jelszó-előzménye (az utolsó négy jelszó tiltása) — **folyamatban: ventSSO PR
   (2026-12-12)**; a merge és a telepítés után a válasz „Igen”.
6. [ ] **Aláírás** a hivatalos PCI SSC SAQ A v4.0.1 (r1) űrlapon, a válaszok átvezetése után; az
   aláírt példány megőrzése és a megújítás dátuma (egy év) — 6. rész.

**Elavon (2026-11-01, tulajdonosi döntés) — további teendők:**

7. [ ] **Elavon-dokumentumok bekérése és megőrzése:** az Elavon PCI DSS AOC-ja (az EPG hosztolt
   fizetési oldalára, a kártyamentő oldalra és a mentett kártyás terhelésre), a felelősségi
   mátrix, és a kereskedői szerződés azon része, amelyben az Elavon a kártyaadatért felelősséget
   vállal — dátummal (3. rész 2., 4.; 12.8.2–12.8.5). Ugyanekkor írásban megerősíteni: (a) az EPG
   teljes oldalas átirányításos integrációja SAQ A-ra jogosít; (b) a NOVOPAYMENT Kft. mint
   az Elavon értékesítője nem fér hozzá kártyaadathoz, így nem TPSP (2.3) — ha az Elavon mást mond, a QSA-val
   egyeztetni.
8. [ ] **Elavon EPG kereskedői portál:** személyes fiók(ok), közös fiók nélkül, és a kétlépcsős
   azonosítás (MFA) bekapcsolva; a kiléptetési folyamat (4.3) erre is vonatkozik (8.2.1, 8.3.9).
9. [ ] **Elavon az incidenstervben:** az Elavon incidens-/biztonsági kapcsolattartójának
   (telefon, e-mail, a szerződés szerinti értesítési út) beírása a `docs/pci-saq-a-eljaras.md` 5./3.
   pontjába és a `docs/pci-incidens-asztali-gyakorlat.md` jegyzőkönyvébe (12.10.1).
10. [ ] **A SAQ A újbóli megerősítése az Elavon élesítése után:** az első éles Elavon-terhelés után
    az 1.2 táblázat (`docs/pci-saq-a-eljaras.md`) és a 3. rész újrafuttatása; döntés arról, hogy
    acquirerenként külön SAQ A kell-e (Stripe és Elavon), és hogy az Elavon kér-e saját
    önértékelést; az Elavon-integráció jelentős változás (11.3.2.1), ezért az élesítés után egy
    soron kívüli ASV-vizsgálat is kell a `pay.ventureco.app`-ra (az Elavon webhook-fogadójával és
    visszatérési címeivel együtt). A Vemoa
    vendégoldali kártyamentésének új módja (2.4) is itt dől el.
11. [ ] **A szkript-feltétel és a merchant-onboarding (Connect V5a):** megerősíteni (szükség esetén a
    QSA-val vagy az acquirerrel), hogy a saját originen (`onboard.ventureco.app`, a fizetési oldalakétól elválasztva)
    betöltött
    Stripe Connect.js — kártyaadat nélküli onboarding- és fiókkezelő komponensek, útvonalra szűkített CSP — a
    FAQ 1588 szkript-feltételét (3. rész 7. sor) és a 6. sor „Igen” válaszát nem változtatja meg. Javaslat: a
    Connect éles világa (`CONNECT_LIVE`) ne nyíljon e megerősítés előtt.

Az asztali gyakorlat (12.10.1) lefuttatása nem feltétele az aláírásnak, de az első éves ciklusban
meg kell történnie: `docs/pci-incidens-asztali-gyakorlat.md`.

---

## 6. rész — Nyilatkozat (Attestation)

A Venture CO Group Kft. a fenti önértékelés alapján kijelenti, hogy a PCI DSS SAQ A v4.0.1
követelményeinek a fent megjelölt módon megfelel, a SAQ A alkalmazásának feltételei fennállnak, és
a kártyaadat kezelését teljes egészében a Stripe Payments Europe Ltd.-re, az Elavont használó
bérlőknél az Elavon Financial Services DAC-ra szervezte ki.

Eredmény: ☐ Megfelel (Compliant) ☐ Nem felel meg (Non-Compliant) ☐ Megfelel jogi kivétellel

| | |
|---|---|
| Az aláíró neve | Vezér Tamás Dániel |
| Beosztása | ügyvezető, Venture CO Group Kft. |
| Aláírás | ______________________________ |
| Dátum | ______________________________ |
| A következő önértékelés esedékes | ______________________________ |

---

### Források (0. rész)

- PCI SSC: „FAQ Clarifies New SAQ A Eligibility Criteria for E-Commerce Merchants” (2025. február) —
  https://blog.pcisecuritystandards.org/faq-clarifies-new-saq-a-eligibility-criteria-for-e-commerce-merchants
- PCI SSC FAQ 1604 (ASV-vizsgálat átirányító és iframe-es kereskedőknél) — https://pcisecuritystandards.org/faqs/1604
- PCI SSC: „Resource Guide: Vulnerability Scans and Approved Scanning Vendors” —
  https://blog.pcisecuritystandards.org/resource-guide-vulnerability-scans-and-approved-scanning-vendors
