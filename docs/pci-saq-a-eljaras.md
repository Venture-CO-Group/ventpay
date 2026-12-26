# ventPay — PCI DSS SAQ-A eljárás

**Kapcsolódó:** `docs/ventpay-specifikacio.md` 21.1 · `CLAUDE.md` 4. (2. tiltás) ·
`.claude/rules/payments.md` · ADR 0001 (`docs/adr/0001-orchestrator-not-processor.md`)

> Ez a dokumentum a **kódból megállapítható** tényállapotot írja le, és minden pontnál jelzi, ha
> valami nem ellenőrizhető a repóból. **Nem jogi vagy PCI QSA-vélemény** — a tényleges SAQ-A
> önértékelést és a QSA-egyeztetést a tulajdonos/megfelelőségi felelős végzi, ez a dokumentum az
> ahhoz szükséges bizonyítékokat és lépéseket gyűjti össze.

---

## 1. Hatályossági (scope) állítás

### 1.1 Miért alkalmazható a SAQ-A

A SAQ-A azoknak a kereskedőknek szól, akik **teljes egészében kiszervezik** a kártyaadat
kezelését egy PCI DSS-megfelelő szolgáltatónak, és a saját rendszerük **soha nem látja, nem
tárolja, nem dolgozza fel és nem továbbítja** a kártyaadatot (PAN, CVV, lejárat) — még
átmenetileg, memóriában sem.

A ventPay pozicionálása erre épül (ADR 0001, `docs/adr/0001-orchestrator-not-processor.md:12-13`,
**parafrázis, nem szó szerinti idézet**): egyetlen szolgáltatás működik orchestrátorként, a pénz
a merchant saját PSP-fiókjába folyik, a ventPay nem tart pénzt, kártyaadatot nem lát (SAQ-A),
fiskális sorszámot nem oszt.

### 1.2 A feltételek, aminek a kódban fenn kell állnia

| # | Feltétel | Kódbeli bizonyíték |
|---|---|---|
| 1 | A kártyaadat kizárólag a PSP hosztolt elemében él; a ventPay soha nem fogad tokent megelőző kártyaadatot | `PaymentIntentRequest` csak `paymentMethodToken`-t (Stripe `pm_…`) hordoz, sosem PAN-t (`app/Modules/Payments/Domain/Gateway/PaymentIntentRequest.php:15`). A `SetupIntentRequest` ennél is kevesebbet visz — se tokent, se kártyaadatot, csak `customerReference`/`idempotencyKey`/`returnUrl`-t (`SetupIntentRequest.php`) — a válasza (`SetupIntentResult`) csak `reference`-t és `clientSecret`-et ad a hosztolt oldalnak; a `pm_…` token a hosztolt elem megerősítése után keletkezik. |
| 2 | A `Payments::storePaymentMethod()` egy **már tokenizált** hivatkozást rögzít | `app/Modules/Payments/Domain/Contracts/Payments.php:30` — „The token arrives from the provider's hosted element; the card never touches this system (SAQ-A)” |
| 3 | Amit a rendszer a kártyáról megtart, az azonosításra szolgáló metaadat, nem a kártya maga | `payment_methods.brand` / `.last_four` (`DatabasePayments.php:134`) — se PAN, se CVV nincs oszlopként. **2026-10-14 (UI v2 D1, U6):** a lejárati hó/év is oszlopként tárolódik (és megjelenik), a PSP visszakérdezett válaszából; PAN nélkül a lejárat nem kártyabirtokosi adat a PCI DSS szerint (a PAN-nal együtt tárolva volna az), ezért a SAQ-A alkalmazhatósága nem változik. A webhook-redaktor (3.2) továbbra is eltávolítja a payloadból. |
| 4 | A `SetupIntentResult::$clientSecret` (a hosztolt fizetési oldal megerősítéséhez kell) doksora szerint soha nem naplózódik, nem tárolódik (`SetupIntentResult.php:13`) — **ez a mező önmagában igaz, de nem a teljes kép, lásd 3.6** | a webhook-redaktor a bejövő oldalon kiszűri (`PayloadRedaction::FORBIDDEN_FIELDS`, lásd 3.2); a kimenő gateway-válasz nyers törzsének naplózását egy szerződéses teszt őrzi (`tests/Contract/GatewayResponseNotLoggedTest.php`) |
| 5 | A CI folyamatosan ellenőrzi, hogy kártyaszám-mintázat nem került a repóba | `scripts/secret-scan.sh:93-95` (`PAN-like number`, részletek 3.1-ben), CI job `secret-scan` (`.github/workflows/ci.yml:248`) |
| 6 | A webhookban érkező kártyaadatot (ha a PSP küldi) a feldolgozás előtt eltávolítjuk | `app/Modules/Webhooks/Domain/PayloadRedaction.php` — lásd 3.2, tesztje `tests/Feature/Webhooks/PayloadRedactionTest.php` |

### 1.3 Amit ez a scope **nem** fed le — nyitott pont a tulajdonos felé

A ventPay maga **nem épített még** nyilvános checkout-oldalt vagy fizetésimód-felvételi
felületet: a specifikáció 3.4 fejezete `POST /v1/checkout-sessions` végpontot ígér, de sem az
OpenAPI-ban (`docs/openapi/ventpay-v1.yaml`), sem a route-okban (`routes/api.php`) nem található
ilyen végpont ma. A tényleges kártyamező (Stripe Elements / Checkout / hosztolt oldal) a
fogyasztó appok (ventStudio, ventURL stb.) oldalán, vagy egy még meg nem épült ventPay
checkout-felületen fog megjelenni.

**TODO a tulajdonosnak / a checkout-felület fejlesztőjének:** amikor ez a felület megépül, a
SAQ-A hatályossági feltételei (script-leltár a fizetési oldalon, kizárólag Stripe-hosztolt mező,
CSP) csak AKKOR igazolhatók a kódból, ha az adott felület is ebben a repóban (vagy egy
ellenőrizhető, hasonlóan auditált repóban) él. Amíg ez nem így van, a scope-állítás a
**backend** oldalára korlátozódik: a ventPay soha nem kap, nem tárol, nem küld tovább
kártyaadatot — de a kártyamezőt ténylegesen hosztoló oldal script-leltárát és
integritás-ellenőrzését (lásd 3.5) **ez a repó nem tudja igazolni**.

### 1.4 Jogosultsági (eligibility) feltételek — amiket a kód nem garantál, mert nem is tudja

A SAQ-A önmagában betöltési feltételekhez kötött, amik **részben szervezeti, nem kódbeli**
kérdések. Ezeket nem hallgatjuk el, még ha a repóból nem is dönthetők el egyértelműen:

1. **Csak card-not-present e-kereskedelem.** A SAQ-A kifejezetten az e-kereskedelmi,
   kártya-jelenlét nélküli esetre szól. A ventPay-nek nincs POS- vagy kártyaolvasó-integrációja
   (nincs is ilyen modul a kódban), ez konzisztens — de a tényleges értékesítési csatornák
   listája (van-e telefonos rendelésfelvétel bárhol a családban) **szervezeti kérdés**, nem
   ellenőrizhető kódból.
2. **Egyetlen munkatárs sem fogadhat el kártyaadatot telefonon, e-mailben, ticketen vagy a
   ventSupport-on keresztül — vita esetén sem.** Ez policy-szabály, nem kódba írt kényszer: a
   `.claude/rules/venture-platform.md` szerint a ticketing kizárólag ventSupport dolga, a
   ventPay „saját ticket modellt” nem építhet — de az, hogy egy ügyfélszolgálati munkatárs
   ténylegesen mit fogad el egy hívásban, **nem kódkérdés**, betanítás és folyamat kérdése.
   Lásd `docs/vita-kepviseleti-eljaras.md` 4.2 — ott a vita-bizonyíték gyűjtésénél is kimondva.
3. **PCI DSS 12.10.1 (incidenskezelési terv) a SAQ-A része, és ez MA nincs készen.** Az 5.
   szakasz ebben a dokumentumban egy **javaslat**, amit a tulajdonosnak kell jóváhagynia és
   tényleges runbookká tennie — amíg ez nem történt meg, a 12.10.1 követelmény **nem
   jelölhető „megfelelő”-nek** (In Place) egy tényleges önértékelésben.
   **Frissítés (2026-10-28):** a tulajdonos a tervet jóváhagyta (HUMAN-QUEUE #96 (f)); az éves
   kipróbálás forgatókönyve `docs/pci-incidens-asztali-gyakorlat.md` — a 12.10.1 „Igen”
   (`docs/pci-saq-a-kitoltes.md`).
4. **A Stripe (és ha él, SimplePay) dashboard hozzáférés-kezelése hatályon belül van.** A SAQ-A
   megköveteli, hogy a hosztolt fizetési felületet kezelő adminisztrációs felület (a PSP
   dashboard) hozzáférése is védett legyen: egyedi felhasználói fiókok, MFA (PCI DSS 8.x
   szellemében). **Ez a ventPay repóján kívül eső, a Stripe/SimplePay fiók
   beállításaiban élő kérdés** — a kód nem tudja sem bizonyítani, sem cáfolni.
   **Kiegészítés (2026-11-01):** ugyanez vonatkozik az **Elavon EPG kereskedői portáljára**:
   személyes fiókok, MFA bekapcsolva — tulajdonosi teendő (`docs/pci-saq-a-kitoltes.md` 5. rész 8.).
5. **Ha a tenantok külön jogi entitások (önálló kereskedők), a ventPay TPSP** (Third-Party
   Service Provider) a kártyatársasági/acquirer szabályok szerint, és erre a PCI DSS 12.8/12.9
   vonatkozik: a TPSP-k listázása és az írásos elismerés (acknowledgement), hogy a TPSP felelős
   a birtokolt/érintett kártyaadat-környezet biztonságáért. **Ez a viszony (ventPay mint TPSP a
   tenantok felé) a repóból nem dönthető el** — a `docs/ventpay-specifikacio.md` szerint a
   ventPay minden Venture SaaS-t kiszolgál, ami arra utal, hogy a tenantok a családon belüliek
   lehetnek, nem feltétlenül külső jogi entitások — ez tulajdonosi/jogi tisztázást igényel.
   **Frissítés (2026-10-28):** ma egyetlen bérlő él (a Vemoa), és a Vemoa üzemeltetője ugyanaz a
   jogi személy (Venture CO Group Kft.), mint a ventPay-é — a ventPay így ma nem TPSP más
   kereskedő felé. Ha egyszer külső jogi személy lesz bérlő, ez a pont újra nyílik.
6. **Elavon mint második PSP (2026-11-01, tulajdonosi döntés).** A gateway bérlőnként
   választható: Stripe vagy Elavon (Elavon Financial Services DAC, Elavon Payment Gateway, EPG);
   elsőként a `vemoa` bérlő fizet Elavonon, a Venture CO Group Kft. saját Elavon-kereskedői
   fiókjába. Az Elavon-út is SAQ-A-képes **átirányításos modell**: a kártyát az EPG hosztolt
   fizetési oldala (és kártyacserénél a hosztolt kártyamentő oldal, payment-method session) kéri
   be, **teljes oldalas átirányítással**, 3-D Secure 2-vel; a ventPay PAN-t és CVV-t soha nem lát,
   csak az Elavon mentett-kártya-azonosítóját, a kártya típusát, utolsó négy számjegyét és
   lejárati hó/évét tárolja. Az ismétlődő díjat a ventPay saját ütemezője terheli
   kereskedő által kezdeményezett (merchant-initiated) terhelésként; Elavon-oldali előfizetés
   nincs. Az API-hívások szerver–szerver, TLS-en, a kereskedői alias és a titkos kulcs
   hitelesítésével mennek; a bejövő értesítés aláírását SHA-512-es, megosztott titkon alapuló
   aláírással ellenőrizzük, és az eseményt az Elavon API-jából visszakérdezve (pull) dolgozzuk fel.
   Az Elavon-bérlőkre az **acquirer az Elavon** (a Stripe-bérlőkre a Stripe). A **NOVOPAYMENT
   Kft.** (az Elavon magyarországi értékesítője) a mi ismereteink szerint kártyaadatot nem kezel,
   így nem TPSP — **ezt az Elavonnak írásban, illetve a tulajdonosnak/QSA-nak kell megerősítenie**
   (`docs/pci-saq-a-kitoltes.md` 2.3, 5. rész 7.). Az Elavon élesítése után a SAQ-A-t újra meg kell
   erősíteni (4. szakasz).

---

## 2. Éves önértékelés — lépések

A `PAYMENTS_LIVE` kapcsoló alapértelmezés `false` (`.env.example:54`), és élesben tartás emberi
jóváhagyáshoz kötött (9. tiltás, `CLAUDE.md` 4.). A SAQ-A-t **az éles gateway-fiók
tulajdonosának** (a kereskedőnek) kell benyújtania a kártyatársaságok/acquirer felé; az alábbi
lépések ezt a benyújtást készítik elő.

1. **Hatályosság megerősítése.** Az 1.2 táblázat minden sorát újra kell futtatni (kód-review vagy
   automatikus teszt) minden olyan PR-nál, ami a `Payments` modult vagy a webhook-feldolgozást
   érinti — ezt a `venture-security` második reviewer kötelezettsége fedi (`CLAUDE.md` 10.).
2. **A kérdőív kitöltése.** A Stripe (és amennyiben él, a SimplePay) hosztolt oldal PCI DSS
   megfelelőségi igazolása (AOC — Attestation of Compliance) a szolgáltató irányából szükséges;
   ez **a repóból nem szerezhető meg**, a Stripe/SimplePay partnerfelületről kell letölteni.
   **2026-11-01-től az Elavon AOC-ja is kell** (az EPG hosztolt fizetési és kártyamentő oldalára
   és a mentett kártyás terhelésre), az Elavontól bekérve, dátummal megőrizve.
3. **CI-bizonyíték csatolása.** A `secret-scan` job zöld futása (kártyaszám-minta, CVV/PAN
   mezőnév, kliens titok) az adott naptári év utolsó zöld futásával dokumentálható
   (`.github/workflows/ci.yml:248`).
4. **Hálózati/TLS-bizonyíték.** A dev környezet Caddy-konfigurációja Basic Auth-ot, `noindex`-et,
   HSTS-t és szigorú CSP-t kényszerít ki (`docker/caddy/Caddyfile.dev:11`). **Fontos, hogy a
   `docker/caddy/Caddyfile` (a `:80`-on figyelő, TLS-terminálást nem tartalmazó változat) a
   HELYI fejlesztői stack része, nem éles konfiguráció** — a `docker-compose.yml:1` szerint ez a
   „Local development stack”, és a `caddy` szolgáltatás kizárólag a gépi loopback címre kötve fut
   (`127.0.0.1:${VENTPAY_HTTP_PORT:-8092}`, `docker-compose.yml:160`). **A repóban nincs külön,
   éles Caddy-konfiguráció** — sem az, hogy létezik-e ilyen máshol (pl. egy Vultr LB mögött), sem
   annak TLS-beállítása nem állapítható meg innen. **TODO a tulajdonosnak**, hogy az éles TLS-t
   hol és hogyan igazolja a SAQ-A-hoz.
5. **Aláírás.** A kérdőívet a kereskedői fiók tulajdonosa írja alá; a ventPay csapata a technikai
   mellékleteket szolgáltatja.
6. **Dátum és nyilvántartás.** Az önértékelés dátuma és eredménye a HUMAN-QUEUE-ba vagy egy
   megfelelőségi nyilvántartásba kerül — ennek helye **ma nincs kijelölve a repóban**; ezt a
   tulajdonosnak kell megneveznie (pl. HUMAN-QUEUE új tétel, vagy külön compliance-napló).

### 2.1 Szerepek

| Szerep | Felelősség |
|---|---|
| **Tulajdonos (owner)** | a SAQ-A aláírása, a `PAYMENTS_LIVE` kapcsoló engedélyezése, a Stripe/SimplePay AOC és (2026-11-01-től) az Elavon AOC begyűjtése, az Elavon EPG kereskedői portál MFA-ja |
| **ventPay engineering** | az 1.2 táblázat feltételeinek fenntartása, a `secret-scan` zöld tartása, a `venture-security` review-k lebonyolítása |
| **Üzemeltetés (ops)** | a TLS/Caddy-konfiguráció és a dev-környezet Basic Auth-jának karbantartása |
| **Stripe / SimplePay** | a saját PCI DSS megfelelőségük igazolása (jellemzően Level 1 szolgáltatói szint — **ezt magát az AOC-ból kell igazolni, nem a ventPay repójából**), amit a ventPay nem állít elő, csak begyűjt |
| **Elavon (Elavon Financial Services DAC)** | 2026-11-01-től az Elavon-bérlők TPSP-je és acquirere: a saját PCI DSS-megfelelőségének igazolása (AOC, felelősségi mátrix) — a szintjét az AOC-ból kell igazolni, nem a ventPay repójából |
| **NOVOPAYMENT Kft.** | az Elavon magyarországi értékesítője (szerződéskötés, ügyfélkapcsolat); a mi ismereteink szerint kártyaadatot nem kezel, ezért nem TPSP — tulajdonosi/QSA-kérdés, az Elavontól megerősítendő |

---

## 3. Bizonyítékok, amiket össze kell gyűjteni

### 3.1 CI szkennelés eredménye

`scripts/secret-scan.sh` mintázatai (kivonat):

- `PAN-like number` (`scripts/secret-scan.sh:93-95`) — **pontosan** 13–16 jegyű, elválasztásokkal
  is felismert szám, amit **Visa (`4`), Mastercard régi tartomány (`51`–`55`) és Amex (`34`/`37`)**
  prefixummal kezdődik. **Nyílt rés, amit ki kell mondani:** ez a minta **nem** kapja el a
  Mastercard 2-sorozatot (`2221`–`2720`), a Discovert (`6011`, `65`, `644`–`649`), a JCB-t
  (`35`), az UnionPay-t (`62`) vagy a 19 jegyű Maestrót. A CI szkennelés tehát **részleges**
  hálót ad a repóra, nem teljeset — ez nyitott pont, nem javítottam a scriptet. A tágabb, 12–19
  jegyű, prefix-független alak (`PAN_SHAPE`) a `PayloadRedaction`-ben él, nem itt — lásd 3.2.
- `CVV / PAN field name` — `cvv`, `cvc`, `card_number`, `pan_number` mezőnevek, Stripe
  form-kódolt alakban is (`card[cvc]`) (`scripts/secret-scan.sh:100`).
- `provider client secret` — a Stripe `pi_…_secret_…` alakú titok mintázata
  (`scripts/secret-scan.sh:107`).
- Élő kulcsok (`sk_live_…`, `rk_live_…`, `pk_live_…`) bárhol a repóban
  (`scripts/secret-scan.sh:89`).

A job a `secret-scan` néven fut minden PR-on (`.github/workflows/ci.yml:248`); a zöld futás
maga a bizonyíték.

### 3.2 Kártyaadat-mentesítés a webhook-feldolgozásban

A `PayloadRedaction` osztály (`app/Modules/Webhooks/Domain/PayloadRedaction.php`) a nyers
webhook-törzs eltárolása **előtt** fut:

- Névre szűrt mezők: `exp_month`, `exp_year`, `number`, `card_number`, `pan`, `cvc`, `cvv`,
  `cvv2`, `fingerprint` stb. (`PayloadRedaction.php:52`).
- Egész objektumok kidobva: `card`, `payment_method`, `payment_method_details`,
  `billing_details`, `address`, egy dispute bizonyítékcsomagja (`evidence`)
  (`PayloadRedaction.php:83`).
- Alak alapú szűrés (nem csak névre): egy kártyaszám-alakú string bármely mezőnévvel
  `[redacted]`-re cserélődik (`PAN_SHAPE`, `PayloadRedaction.php:101`), ugyanígy egy IPv4/IPv6
  literál (12. tiltás — nyers IP sehol).
- Beágyazott alakok (pl. egy 3DS-redirect URL query stringjében utazó `client_secret`) is
  kiszűrve (`EMBEDDED_SHAPES`, `PayloadRedaction.php:128`).

**Megjegyzés:** ez a szűrés **provider-agnosztikus** (nem Stripe-sémára épít), tehát egy második
gateway is ugyanezt a védelmet kapja bevezetéskor, feltéve hogy a mezőnevei felismerhetők vagy
az alakja illeszkedik a mintákra.

**Korlát, amit ki kell mondani:** a `PAN_SHAPE` a `scrub()` metódusban fut
(`PayloadRedaction.php:197-209`), és **a teljes mezőértékre van horgonyozva** (`^\s*…\s*$`),
**csak string típusú értékeken**. Egy kártyaszám, ami egy hosszabb szöveg **részeként** (nem
önálló mezőértékként) utazik, vagy ami a JSON-ban **számként** (nem stringként) érkezik, nem
esik ezen a szűrőn át — csak a névre szűrt mezők (`FORBIDDEN_FIELDS`/`FORBIDDEN_OBJECTS`) vagy a
`EMBEDDED_SHAPES` regexei fogják el az ilyet, ha egyáltalán elfogják. **Lehetséges kódkövetkező
lépés (opcionális, nem elvégzett):** egy beágyazott-PAN mintát felvenni az `EMBEDDED_SHAPES`
közé, ahogy a `client_secret` és az IPv4-literál mintája már ott van.

### 3.3 Hibaüzenetek és naplók — mit csinál a `SafeReason`, és mit NEM

**Pontosítás egy korábbi, túl tág állítás után:** a `SafeReason` (`app/Support/Logging/SafeReason.php:31-44`)
**nem szűr kártyaszám-alakot**. Amit ténylegesen csinál:

- adatbázis-kivételeket (bármi, aminek a láncában `QueryException` vagy `PDOException` van) az
  osztálynevükre és SQLSTATE-jükre redukál (`databaseCause()`) — a kötött értékek (pl. egy `email`
  mező tartalma egy `unique violation` üzenetben) így nem kerülnek ki;
- egyéb kivételeknél az üzenetből URL-beágyazott hitelesítőt (`user:pass@host`) és
  lekérdezés-stringet távolít el, sortörést escape-el, a hosszat 300 karakterre vágja.

**Ami NEM igaz rá:** nincs benne kártyaszám-alakra (PAN) illesztő minta. Ha egy kivétel üzenete
(pl. egy PSP-kliens hibaüzenete) szó szerint tartalmazna egy kártyaszámot, a `SafeReason` azt nem
venné észre és nem redaktálná. Ez ~17 hívási helyen fut (`grep -rn "SafeReason::of" app/ | wc -l`),
tipikusan webhook- és rekonciliáció-feldolgozásban — de **nem mindenhol**: Laravel alapértelmezett
kivétel-jelentése (a `report()` lánc, amit a `SafeReason`-t nem hívó kód ér el) a nyers
`getMessage()`-et naplózza, szűrés nélkül.

**A tényleges garanciák, amik a kártyaadat-mentességet adják, NEM ez a réteg:**

1. **1.2. szakasz** — a ventPay soha nem *kap* PAN-t: nincs olyan típus vagy mező, amin
   keresztül egyáltalán beérkezhetne, tehát nincs mit egy hibaüzenetben véletlenül kiírni.
2. **`PayloadRedaction`** (3.2. szakasz) — a bejövő webhook nyers törzsét PAN-alakra és
   névre is szűri, mielőtt bármi eltárolná vagy feldolgozná.
3. **`tests/Contract/GatewayResponseNotLoggedTest.php`** — statikus elemzéssel őrzi, hogy a
   gateway-válasz nyers törzsét hordozó változó (`$body`, `$response`, `$row`, `$source`,
   `$charge`, `$intent`, `$refund` stb.) a Payments és a Webhooks modulban ne kerüljön `Log::`, kivétel-üzenetbe vagy
   sorosításba — csak egy belőle kiolvasott **skalár** (pl. `$refund->id`) mehet át. A teszt névlista
   alapján őriz, és ezt maga is gyenge pontként nevezi meg (`GatewayResponseNotLoggedTest.php:28-31`).

**Opcionális kódkövetkező lépés (nem elvégzett, csak javaslat):** a `SafeReason::of()` kapjon egy
beágyazott-PAN szűrőt is (hasonlót a `PayloadRedaction::EMBEDDED_SHAPES`-hoz), hogy egy jövőbeli,
nem `SafeReason`-on átfutó naplózási út se maradjon védtelen egy PSP-hibaüzenet szó szerinti
kártyaszám-töredékével szemben. Ez ma nincs megépítve.

### 3.4 A titkok kezelése

A specifikáció (21.2) per-tenant KMS-envelope-titkosítást ír elő a gateway-hitelesítőkre. **Ez az M7.8b-vel
(`v1.48.0`, ADR 0014) megépült**: a tulajdonos az admin felületről, fiókonként adja meg a kulcsot; az a
`gateway_account_secrets` / `invoicer_account_secrets` táblában áll, a `venture/kms` SealedSecret v2 formájában
(per-tenant KEK HKDF-fel; a kötés a bérlőt, a világot, a fiókot és a rekeszt tartalmazza, így egy másik sorba
másolt érték nem nyílik). A mező csak írható: sem a képernyő, sem az audit, sem a napló nem mutat kulcsot, hash-t
vagy hosszat. Éles kulcs teszt módban a bevitelnél 422.

**Ami még env:** amíg az `import-env` nem futott, és még egy kiadásig utána, az env-kulcs tartalék (a DB-beli titok
nyer, a nem nyitható tárolt kulcs fail-closed). A webhook-titkok és az Elavon-kulcsok tenantonkénti bevitele nincs
megépítve (BACKLOG). A gyűrű üres állapotában a funkció inert, minden env-ből működik. A merchantok Számlázz.hu
agent-kulcsa az átvezetés után szintén a KMS-ben áll (`ventpay:secrets:migrate-merchant-keys`).

Ez nem PAN-t érint (SAQ-A hatályát nem befolyásolja).

### 3.5 Script-leltár a fizetési oldalon — 6.4.3 és 11.6.1, külön-külön

**Ez a szakasz általános PCI DSS ismeretet ír le, nem a kódból megállapított tényt** — jelezve,
hol kell a tulajdonosnak/QSA-nak megerősítenie, melyik SAQ-A verzió és melyik követelmény-kör él.

**Melyik követelmény mit kér, és kire vonatkozik:**

- **6.4.3** (szkript-leltár, engedélyezőlista, integritás) és **11.6.1** (a fizetési oldal
  fejléceinek és tartalmának változás-/manipuláció-észlelése, riasztással) a kötelezettséget arra
  a **kereskedői oldalra** teszi, ami az iframe-et beágyazza vagy az átirányítást elindítja —
  **nem** a Stripe által hosztolt oldalra magára. Ez a két követelmény tehát nem ugyanaz: 6.4.3
  egy eszköz/leltár-kérdés, 11.6.1 egy változás-észlelési/riasztási kérdés — ezt a korábbi
  szövegezés összemosta.
- **A Stripe.js-t verziózatlanul, közvetlenül a `js.stripe.com`-ról kell betölteni** — ez Stripe
  saját, dokumentált követelménye a saját integrációjához. Emiatt a Subresource Integrity (SRI)
  **nem alkalmazható** erre a szkriptre (az SRI egy rögzített hash-hez köti a fájlt, a
  verziózatlan, folyamatosan frissülő betöltés pedig kizárja ezt) — ez egy **elfogadott
  kivétel**, nem egy hiányosság, amit ez a repó pótolhatna.
- **A SAQ-A 2025 januári (v4.0.1) revíziója állítólag kivezette a 6.4.3-at és a 11.6.1-et magából
  a SAQ-A kérdőívből**, és helyette egy **jogosultsági (eligibility) nyilatkozatot** vezetett be
  arról, hogy az oldal nem érintett szkript-alapú támadás által. **Ezt a repó nem tudja
  megerősíteni vagy cáfolni** — ez PCI SSC-dokumentáció kérdése. **A tulajdonosnak/QSA-nak kell
  megerősítenie, melyik SAQ-A verziót veszi alapul** ennek a dokumentumnak bármely további
  felhasználása előtt.
- **A script-leltár — a verziótól függetlenül — egy KÖVETELMÉNY, nem egy „hatályossági
  feltétel”**: korábbi szövegezésünk tévesen "scope condition"-ként említette. Egy scope-feltétel
  azt dönti el, alkalmazható-e a SAQ-A; egy követelmény azt, mit kell teljesíteni, ha igen.

**Ami a repóból tényleg megállapítható:** a tényleges fizetési oldal (kártyamezőt hosztoló
felület) ma nem él ebben a repóban (lásd 1.3) — így sem a szkript-leltár, sem a 11.6.1 szerinti
változás-riasztás nem dokumentálható innen. Amikor a felület megépül, ezen a helyen kell
felvenni: a fizetési oldalon futó minden szkript listáját és eredetét (6.4.3), valamint a
fejléc-/tartalom-változás észlelésének és riasztásának mechanizmusát (11.6.1) — a dev Caddyfile
CSP-je (`Content-Security-Policy "default-src 'self'; …"`, `docker/caddy/Caddyfile.dev:26`)
mintaként szolgálhat egy `script-src`-szűkítéshez, de ez ma a `dev.*` hoszton fut, nem a leendő
fizetési oldalon, és CSP önmagában nem azonos sem az SRI-vel, sem egy 11.6.1-riasztással.

### 3.6 A `client_secret` „soha nem tárolt” állítása — pontosítás

Az 1.2. szakasz 4. sora igaz a `SetupIntentResult`/`PaymentIntentResult` **top-szintű**
`clientSecret` mezőjére. **Van azonban egy másik útvonal, amit ki kell mondani, mert ellentmond
egy leegyszerűsített „soha nem tárolt” állításnak:**

- A Stripe 3DS-átirányítás címét a `StripeGateway::redirectUrl()` bontja ki
  (`next_action.redirect_to_url.url`, `StripeGateway.php:1106-1117`).
- Ezt a címet a `Payments` a `payment.requires_action` kimenő eseményben `action_url` néven
  írja az outbox táblába (`DatabasePayments.php:2518-2523`), amit a fogyasztó app kézbesítéskor
  megkap.
- A `PayloadRedaction` saját kommentje mondja ki, hogy **ennek az URL-nek a query stringjében
  utazik a `client_secret`** — pontosan ezért szűri ki a bejövő webhook-oldalon
  (`PayloadRedaction.php:122-127`).
- Vagyis: a kimenő `payment.requires_action` esemény — ami a specifikáció szerint szándékosan
  megy ki, hogy a fogyasztó app oda tudja irányítani az ügyfelet a 3DS-kihíváshoz — **egy
  capability-t hordozó URL-t tesz közzé titkosítatlanul** az `outbox_events.payload`-ban és a
  kézbesítési sorban. Az outbox-sorok megőrzése 30 nap (`config/ventpay.php:769`,
  `VENTPAY_OUTBOX_RETENTION_DAYS`).

**Ez pontosan HUMAN-QUEUE #90 tárgya**, ami nyitva áll, és `PAYMENTS_LIVE` előtti kapuként van
megjelölve. A tétel két lehetséges megoldást vet fel: (a) saját, rövid élettartamú átirányító
végpont a nyers cím helyett, vagy (b) a két tár (outbox, kézbesítési sor) megőrzésének
lerövidítése/titkosítása. **Ez nem PAN-t vagy kártyaadatot érint** (a SAQ-A hatályát emiatt nem
változtatja meg), de a „semmilyen titok nem szivárog” állítást pontosítani kell: a `client_secret`
egy *másik*, hosztolt-oldal-megerősítő képesség, aminek a kezelése ma nem lezárt kérdés.

---

## 4. Változás-kiváltó okok, amik újraértékelést igényelnek

Bármelyik alábbi esemény után az 1.2 táblázatot és a scope-állítást újra kell futtatni, mielőtt
a következő SAQ-A-t benyújtják:

- Új fizetési gateway-adapter hozzáadása (`app/Modules/Payments/Infrastructure/<Provider>/`) —
  a `GatewayCapabilities`-nek nyilatkoznia kell, milyen képességeket support-ál, és az új
  adapternek is kizárólag tokent szabad átvennie.
  **2026-11-01:** az Elavon-adapter (EPG) ilyen új gateway — az élesítése után az 1.2 táblázatot
  az Elavon-útra is újra kell futtatni, és a SAQ-A-t újra meg kell erősíteni
  (`docs/pci-saq-a-kitoltes.md` 5. rész 10.).
- A `PaymentGateway` interfész (`app/Modules/Payments/Domain/Contracts/PaymentGateway.php`)
  bármilyen módosítása, ami PAN-szerű mezőt vezetne be — ez a 2. tiltás miatt PR-review-n
  buknia kell, de a SAQ-A szempontjából is újraértékelést kíván.
- A `POST /v1/checkout-sessions` (vagy bármilyen kártyamezőt hosztoló felület) tényleges
  megépülése — ez az első alkalom, hogy az 1.3 pontban leírt nyitott kérdés lezárható.
- A `PayloadRedaction::FORBIDDEN_FIELDS` / `FORBIDDEN_OBJECTS` listák szűkítése (bővítés nem
  kockázat, szűkítés igen).
- ~~A `@venture/kms` bevezetése (HUMAN-QUEUE #22)~~ — kész az M7.8b-vel (`v1.48.0`): a 3.4 pont eltérése lezárva; az env-tartalék eltávolítása és a webhook/Elavon-kulcsok tenantonkénti bevitele nyitva.
- **A `FACILITATOR_LIVE` kapcsoló bekapcsolása.** A v2 facilitátor-séma már megépült
  (`database/migrations/2026_09_30_100000_create_facilitator_skeleton.php`), és a kapcsoló
  bekapcsolásával a ventPay a tenant helyett **merchant of record**-dá válik — más szóval a
  ventPay maga tartja a pénzt. Ez a PCI DSS-megfelelőségi státuszt is megváltoztatja: egy
  merchantból **szolgáltatóvá (service provider)** lép elő, aminek jellemzően **SAQ D-SP** vagy
  egy teljes **ROC** (Report on Compliance) a válasza, **nem a SAQ-A** — ez nem ugyanaz a
  kérdőív, más követelmény-kör. `FACILITATOR_LIVE` bekapcsolása előtt ezt a dokumentumot
  érdemben újra kell írni, nem csak felülvizsgálni.
- Bármilyen incidens, ami kártyaadatot érintett vagy érinthetett (lásd 5.).

---

## 5. Incidens: ha mégis kártyaadat kerülne a rendszerbe

Ez az eljárás **nincs kész, tesztelt runbookként** ebben a repóban — az alábbi lépéssor a
meglévő építőelemekre (titok-forgatás mintája, append-only naplók, redaktálás) támaszkodó
javaslat, amit a tulajdonosnak kell jóváhagynia és egy tényleges incidens-runbookba emelnie. A
sorrend szándékosan **kontain → bizonyíték megőrzése → értesítés → törlés**, nem a törlés
elsőként: egy elhamarkodott törlés pont azt semmisítheti meg, amit egy vizsgálat (kártyatársaság,
PFI) utólag kérne.

0. **Nulladik lépés, mindenki számára, mindvégig: a kártyaadatot SOHA nem másoljuk, idézzük vagy
   fényképezzük be** ticketbe, chatbe, gitbe, a `HUMAN-QUEUE.md`-be, e-mailbe vagy egy AI-eszközbe
   (beleértve ezt a dokumentumot és bármilyen jövőbeli, hasonló elemzést). Az incidens leírásakor
   kizárólag **mezőnévre, sor-azonosítóra és időablakra** szabad hivatkozni (pl. „a
   `gateway_events` tábla `id = …` sora, `payload` mező, 2026-09-29 14:00–14:05 UTC között”), soha
   nem a tényleges értékre. Ez a lépés minden további lépés előtt és alatt is érvényes — egy
   izolálási vagy törlési lépés jegyzőkönyve maga is új incidens, ha kártyaadatot idéz.

1. **Kontain (izolálás).** Az érintett bejövő csatorna (webhook endpoint, log-gyűjtő) azonnali
   leállítása vagy a kérdéses mező forrásának azonosítása — cél, hogy a kártyaadat **ne
   terjedjen tovább**, mielőtt bármi mást tennénk.

2. **Bizonyíték megőrzése.** Mielőtt bármit törölnénk: ha a kártyatársaság, az acquirer vagy egy
   PFI (Payment Forensic Investigator) vizsgálatot indíthat, egy **korlátozott hozzáférésű,
   kizárólag tulajdonosi kapcsolaton készített** forensic másolat készül az érintett sor(ok)ról —
   nem mindenki számára elérhető helyen, és csak akkor, ha ezt a PSP/PFI ténylegesen kéri. Ez a
   lépés feszül a purge-cél ellen (2. tiltás — kártyaadat sehol), ezért **csak tulajdonosi
   döntéssel**, időben korlátozva, és a lehető legszűkebb körben történhet. Ha a PSP vagy a PFI
   30 napon belül nem kéri a másolatot, a tulajdonos dönt a törléséről — a megőrzés nem csúszhat
   határozatlan ideig.

3. **Értesítés.**
   - **Stripe:** a szerződés szerint, **késedelem nélkül** — a PSP-nek saját megfelelőségi
     kötelezettségei vannak, amiket egy be nem jelentett incidens sért.
   - **Elavon (2026-11-01-től):** ha az incidens Elavon-bérlőt vagy Elavon-eseményt érint, az
     Elavont is a kereskedői szerződés szerint, **késedelem nélkül** — az Elavon az Elavon-bérlők
     acquirere. Kapcsolattartó (telefon, e-mail, a szerződés szerinti értesítési út):
     `<TULAJDONOS>` — a kereskedői szerződésből, illetve a NOVOPAYMENT Kft.-től bekérve beírandó
     (`docs/pci-saq-a-kitoltes.md` 5. rész 9.).
   - **Lehetséges PFI-vizsgálat:** a kártyatársaság/acquirer dönthet úgy, hogy formális
     vizsgálatot indít — ennek folyamata és költsége a Stripe-szerződés és a kártyatársasági
     szabályzat kérdése, nem ez a repó.
   - **GDPR 33. cikk:** ha az incidens személyes adatot (is) érintett, a NAIH felé **72 órán
     belül** be kell jelenteni.
   - **GDPR 34. cikk:** ha az incidens az érintettek jogaira és szabadságaira nézve magas
     kockázattal jár, az érintetteket is tájékoztatni kell.
   - Az értesítés pontos sablonja, felelőse és határidő-számítása **nincs ebben a repóban**,
     TODO a tulajdonosnak/jogi felelősnek.

4. **Törlés (purge) — csak a fenti két lépés után.** A hatókör ennél szélesebb, mint egyetlen
   tábla:
   - **Alkalmazás-naplók és a naplógyűjtő** (bármi, ami a `Log::` csatornákon átment, és a
     gyűjtőjük, ha van ilyen — ez a repóból nem verifikálható, TODO).
   - **Caddy JSON-naplók** (`docker/caddy/Caddyfile.dev:31-34` — `log { output stderr; format
     json }` — a dev stack stderr-je; az éles naplógyűjtés célhelye a repóból nem állapítható
     meg, TODO).
   - **Redis/Horizon queue payloadok és a `failed_jobs` tábla** — egy feldolgozás alatt álló vagy
     elbukott job payloadja ugyanúgy hordozhatja az adatot, amíg a queue-driver (`config/queue.php`,
     `'driver' => 'redis'`, Horizon — `config/horizon.php`) vagy az adatbázis (`failed_jobs`,
     `config/queue.php:126,128`) tárolja.
   - **Az `outbox_events` tábla** — ez, a `journal_lines`-szal és a `gateway_events`-szel
     ellentétben, **UPDATE grantot is kap** az alkalmazás-role-nak
     (`TenantPolicy::apply('outbox_events', ['select', 'insert', 'update'])`,
     `2026_09_10_120200_create_outbox_events_table.php:52`) — egy incidens során ez a
     **reálisan elérhető purge-célpont**, nem a journal.
   - **Adatbázis-mentések, WAL/PITR, replikák, Wasabi-backup** — ezek megléte és pontos
     visszatartási/lejárati szabálya **nem ellenőrizhető ebből a repóból** (infrastruktúra-szintű
     kérdés, Vultr/Wasabi oldalon). A gyakorlati megközelítés nem a mentés visszamenőleges
     módosítása (ami PITR-t tör), hanem a **megőrzési/lejárati idő** figyelembevétele: egy
     hibás mentés önmagától lejár, ha a retenciós szabály rövidebb, mint amíg az adat kárt
     okozhatna — ezt a szabályt a tulajdonosnak kell megneveznie, TODO.

   **A `journal_lines` külön eset: itt strukturálisan nem is landolhat kártyaadat**, mert a
   ledger sorai kizárólag a `LedgerMapper` konfigurált leképzésein át, számított `Money`
   értékekkel keletkeznek (lásd `docs/szamlatukor.md`) — nincs olyan mező, ami egy PSP nyers
   válaszát vagy egy PAN-t átvezetne. Ha egy jövőbeli hiba miatt ez mégis megtörténne: a törlés
   ott sem alkalmazói DELETE-tel történne (nincs grant hozzá, `TenantPolicy::apply('journal_lines',
   ['select', 'insert'])`, `create_journal_tables.php:136`), hanem — ha egyáltalán szükséges —
   kizárólag a **tulajdonosi kapcsolaton**, ami a `session_user`-ellenőrzést megkerülheti
   (`ventpay_refuse_journal_removal()`, `create_journal_tables.php:267`). Ugyanez a `gateway_events`
   táblára is igaz (`grant select, insert` — UPDATE sincs —
   `2026_09_16_100000_create_gateway_events.php:119`, guard
   `ventpay_refuse_gateway_event_removal()`, `:150`) — itt a reálisabb út egy **owner UPDATE**,
   ami a sort megtartja, de a `payload` mezőt újra-redaktált (kitisztított) tartalomra cseréli, a
   `payload_digest` oszlopot pedig érintetlenül hagyja, hogy megmaradjon a bizonyíték arra, MI
   érkezett, anélkül hogy MAGA az érték továbbra is ott állna.
   - **Fontos, kimondandó hézag:** a tulajdonosi kapcsolaton végzett műveletek **nem futnak át az
     alkalmazás audit logján** (`AuditLog` az alkalmazás-role-lal ír) — tehát egy owner-szintű
     purge önmagában **nyomtalan** marad, hacsak nincs mellé PostgreSQL-szintű auditálás
     (`pgaudit` kiterjesztés) vagy egy kézi, dokumentált jegyzőkönyv. **Ez ma nincs megépítve
     vagy bekonfigurálva ebben a repóban** — TODO a tulajdonosnak/üzemeltetésnek: `pgaudit`
     bevezetése az owner-kapcsolatra, vagy legalább egy kötelező, aláírt kézi jegyzőkönyv-sablon
     minden owner-szintű törlési/módosítási művelethez.

5. **Titok-forgatás — pontosítva, két különböző kulcs.**
   - **A BEJÖVŐ Stripe webhook-titok** (`whsec_…`) forgatása a **Stripe dashboardon** történik,
     **azonnali érvénytelenítéssel** — ez a ventPay oldaláról csak a `config/ventpay.php`
     `stripe.webhook_secret` konfigurációjának cseréje, magát a kulcsot Stripe adja ki és vonja
     vissza.
   - **A `docs/webhook-consumers.md` 3.1. szakasza a ventPay KIMENŐ (a fogyasztó appok felé
     kézbesített) webhook-aláíró kulcsára vonatkozik**, nem a Stripe-tól bejövőre — ez egy
     korábbi pontatlanság volt. A kimenő kulcsra igaz, hogy „szivárgáskor a forgatás átfedés
     nélkül fut, a régi kulcs azonnal érvénytelen” (`rotateSecret(overlap: false)`) — ha a
     szivárgás ezt a kulcsot (is) érinti, ugyanez a minta alkalmazandó.
   - **Az Elavon titkai (2026-11-01-től):** az EPG titkos kulcsa (secret key) és a webhook-aláírás
     megosztott titka az EPG kereskedői portálon forgatandó, majd a szerveren cserélendő
     (`deploy/set-secret.sh`); a régi érték azonnal érvénytelen.
   - **`PAYMENTS_LIVE` kikapcsolása vagy ideiglenesen tiltott állapotban tartása kizárólag a
     tulajdonos döntése** (9. tiltás, `CLAUDE.md` 4.) — ezt a lépést nem lehet automatizálni
     vagy egy incidens-válaszoló csapatra bízni anélkül, hogy a tulajdonos jóváhagyta volna.

6. **Gyökérok.** A `PayloadRedaction` szűrőlistáinak bővítése, ha az incidens egy addig ismeretlen
   mezőnevet vagy alakot tárt fel — ez külön review-t igényel (a lista bővítése biztonsági
   javítás, nem rutin PR). Ha az incidens azt mutatta, hogy a `SafeReason` egy naplózási úton
   szó szerinti kártyaadatot engedett át, a 3.3. szakasz „opcionális kódkövetkező lépése” innentől
   nem opcionális.

7. **Utólagos SAQ-A.** Az incidens utáni újraértékelés a 2. szakasz szerint, dokumentált
   gyökérokkal.
