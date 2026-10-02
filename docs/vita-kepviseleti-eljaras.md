# ventPay — Vita- (chargeback-) képviseleti eljárás

**Kapcsolódó:** `docs/ventpay-specifikacio.md` 12.5–12.6 · `HUMAN-QUEUE.md` #28, #35, #37 ·
`docs/webhook-consumers.md` 3.0.2 · `docs/szamlatukor.md` 2.1

> A jogszabályi és kártyatársasági (Visa/Mastercard) szabályok e dokumentumban **általános
> tájékoztatásként** szerepelnek, **nem jogi tanácsként**. A tényleges válaszadási határidőt és
> bizonyíték-formátumot minden esetben a Stripe dashboard (vagy az adott kártyatársaság) adja meg.

---

## 1. Hogyan érkezik egy vita

1. A kártyatársaság a chargeback-et a **PSP-nél** (Stripe) nyitja, nem a ventPay-nél.
2. A Stripe webhookot küld: `charge.dispute.created` / `.updated` / `.closed` /
   `.funds_withdrawn` / `.funds_reinstated`
   (`app/Modules/Webhooks/Infrastructure/RoutingEventProcessor.php:54`).
3. A **negyedik tiltás** szerint a webhook payload sosem adatforrás: a feldolgozó a bérlőt a
   vitatott `payment_intent` mezőn (`gateway_events.related_reference`) azonosítja, majd
   **visszakérdez** a szolgáltatótól a vita tényleges állapotáért
   (`Payments::syncFromProvider()` → `PaymentGateway::findDispute()`,
   `app/Modules/Payments/Domain/Contracts/PaymentGateway.php:99`). A webhook csak kiváltó ok, a
   válasz a Stripe API-hívásé. (Megépült: HUMAN-QUEUE #28, 2026-09-29.)
4. Csak Stripe-adapter deklarálja a `disputes` képességet
   (`app/Modules/Payments/Infrastructure/Stripe/StripeGateway.php:76`); a SimplePay-adapter nem
   (`SimplePayGateway.php:116` — `$this->capabilities()->require('disputes')` dob, ha meghívnák).
   Egy SimplePay-fizetésen érkező vitát tehát ma **nem tud** a rendszer szinkronizálni a
   szolgáltatótól — ez a SimplePay-gateway ismert korlátja, nem hiba.

---

## 2. Életciklus

```
warning_needs_response → needs_response → under_review → won | lost
```

(`app/Modules/Payments/Domain/Payment/DisputeState.php:17`, specifikáció 12.6.) A rajz
egyszerűsít: a `warning_needs_response` és a `needs_response` állapot közvetlenül is léphet
`won`-ra vagy `lost`-ra, az `under_review` fázis kihagyásával — ez a kártyahálózat döntésétől
függ, nem hiba (`DisputeState::next()`, `warning_needs_response` sora `DisputeState.php:50`,
`needs_response` sora `DisputeState.php:51`).

| Állapot | Jelentés | A pénz nálunk van-e |
|---|---|---|
| `warning_needs_response` | Előzetes figyelmeztetés (egyes kártyahálózatok korábban szólnak) — még **nincs** formális vita | igen (`isWithheld()` hamis) |
| `needs_response` | Formális vita, válasz vár | **nem** — az acquirer már visszatartotta |
| `under_review` | A válasz beérkezett, elbírálás alatt | nem |
| `won` | A kereskedő javára dőlt | igen (visszakerül, ha korábban levonták) |
| `lost` | A kártyabirtokos javára dőlt | nem, véglegesen |

Egy **lezárt** (`won`/`lost`) vita nem nyitható újra: ha egy lezárt vita "visszatér", az egy ÚJ
vita, saját referenciával. **Fontos, a kódból pontosított tény:** a
`ForbiddenDisputeTransition` (`app/Modules/Payments/Domain/Payment/ForbiddenDisputeTransition.php:19`)
kivétel **csak** egy nyitott (nem lezárt) állapotból induló, meg nem engedett átmenetnél dobódik
(`DatabasePayments.php:1557`, a `from` állapot NEM `isResolved()`). Ha a jelentett `from` már
`won` vagy `lost`, egy további, „szabálytalan” átmenetet a kód **csendben eldob** — visszaadja a
meglévő sort, nem hibázik (`DatabasePayments.php:1548-1555`: „the newer state wins and the older
one is dropped”). Ennek indoka a webhookok sorrend-függetlensége (12.5. fejezet): egy lezárás
után érkező, elavult állapotüzenet nem eshet hibára, mert az örökre megállítaná a feldolgozó
jobot. Ugyanazon állapot kétszeri jelentése (webhook-ismétlés) szintén csendben nyugtázott
(`DatabasePayments.php:1540`, `advanceDispute()`).

**Kikövetkeztetett dátumok, nem az esemény dátuma** (HUMAN-QUEUE #35, megépült 2026-09-29): a
`provider_opened_at` / `provider_resolved_at` nem a dispute-objektum `created` mezője, hanem a
szolgáltató saját pénzmozgásának napja — a vita `balance_transactions` negatív tételének napja
a nyitás, a pozitívé (megnyert vita) a feloldás. Egy `inquiry` (figyelmeztetésből lett, sosem
mozdult pénz) dátum nélkül marad.

**Az összeg meghaladhatja a fizetést** — ezt a rendszer **nem utasítja el**, csak jelzi
(`dispute.exceeds_payment` riasztás, `config/ventpay.php:1152`): egy chargeback egy kártyahálózat
döntése, nem a mi beleegyezésünk, tehát elutasítani a feldolgozó jobot örökre leállítaná, amíg a
válaszadási határidő lejár. Ilyenkor emberi döntés kell.

---

## 3. Mit csinál a ventPay automatikusan, és mit kell embernek

| Lépés | Automatikus? | Hol |
|---|---|---|
| Vita rögzítése, állapot-szinkron a Stripe-tól | **igen** | `Payments::openDispute()` / `advanceDispute()` / `syncFromProvider()` |
| A vita megjelenítése az admin felületen | **igen** (csak megjelenítés) | `resources/js/admin/Pages/Payment.vue:137` |
| Kimenő esemény a fogyasztó appnak (`dispute.opened`/`.lost`/`.won`) | **igen** | `config/ventpay.php:305` (`published_fields`) |
| Ledger-ellentételezés vesztes vitánál (1200 D / 1100 K) | **igen** | `docs/szamlatukor.md` 2. — `dispute.lost` |
| A chargeback-díj könyvelése (5200 D / 1100 K) | **NEM — a díj eseményének nincs termelője**, lásd `docs/szamlatukor.md` 3. szakasz, 5. pont | `dispute.fee_charged` mappingje és aranymintája létezik, kiváltó kódja nem |
| Entitlement korlátozása | **igen, a ventPay maga lép** (2026-10-02, HUMAN-QUEUE #96 b): az előfizetés `unpaid`, a jogosultság `read_only` | lásd 3.1 |
| **Bizonyíték benyújtása a kártyatársaságnak** | **NEM** — a Stripe dashboardon történik | lásd 3.2 |
| Válaszadási határidő figyelése | részleges: `respond_by` rögzítve és megjelenítve, de nincs emlékeztető/riasztás-job a kódban | lásd 3.3 |

### 3.1 Az entitlement-döntés — a ventPay maga lép

*(Tulajdonosi döntés, 2026-10-01, HUMAN-QUEUE #96 (b); megépült 2026-10-02.)* A Payments a vita
`lost` átmenetét könyveli és a `dispute.lost` eseményt kiadja; erre a **Dunning** modul lép: a
vitatott fizetés bizonylatához tartozó előfizetést `past_due`-n át `unpaid`-re mozgatja, ugyanazon
az állapotgépen és auditált úton, amit a behajtási lépcső használ. A jogosultság ebből
következően `read_only` (`EntitlementResolver::accessFor()`); az `entitlement.changed` a
szokásos módon, a jogosultság következő kiszámításakor keletkezik.

- **Egyszer, vitánként:** webhook-ismétlés, újraküldés vagy egy `lost` utáni `won` nem ismétli és
  nem fordítja vissza; az előfizetés eseménytörténete megnevezi a vitát.
- **A könyvelés és az értesítés nem függ tőle:** ha az előfizetés-lépés elbukik (párhuzamos
  módosítás, még be nem söpört lejárt próbaidő), a vita lezárása, a főkönyvi ellentételezés és a
  fogyasztó appnak menő `dispute.lost` webhook akkor is megy; a lépést egy saját, sorba tett feladat
  próbálja újra.
- **Amit nem mozgat:** lemondott (`canceled`) előfizetést nem éleszt fel; ahol az állapotgép nem
  enged lépést, ott nem lép; előfizetés nélküli fizetésnél (token-rendelés, egyszeri bizonylat)
  csak az esemény megy ki.
- **Kivezetett bérlő** (#80 a): a vita könyvelése és az esemény megy, az előfizetés nem mozdul.
- A `dispute.lost` `entitlement_decision: "revoke"` mezője megmarad: a fogyasztó app ezen felül is
  dönthet saját hatásról, de a ventPay jogosultság-válasza (`GET /v1/entitlements`) már `read_only`.
- **Nyitott (HUMAN-QUEUE #105):** az így `unpaid`-re lépett előfizetésnek ma nincs kijárata —
  nincs megszüntetés és nincs visszaállás; tulajdonosi döntésre vár.

### 3.2 Bizonyíték benyújtása — a Stripe dashboardon, nem a ventPay-ben

A kódban **nincs** `submitEvidence`, `respondToDispute` vagy hasonló metódus sem a
`PaymentGateway` interfészen (`app/Modules/Payments/Domain/Contracts/PaymentGateway.php`), sem
a `StripeGateway` adapterben. A `findDispute()` csak **olvas** (`respond_by`, `state`, `amount`,
`reason`, a pénzmozgások dátumai) — a válasz beküldése **kizárólag a Stripe dashboardon**
történik, kézzel, a válaszadási határidőn (`respond_by`) belül.

**Következmény:** aki a vitára válaszol, a Stripe felületén dolgozik, de az odavaló bizonyítékot
(számla, kommunikáció, teljesítés-igazolás) a ventPay-ből és a családi appokból kell
összegyűjtenie — lásd a 4. szakasz checklistáját.

### 3.3 Határidő-figyelés — részleges

A `respond_by` mező rögzítve van (`disputes.respond_by`,
`DatabasePayments.php:1432`) és megjelenik az admin felületen figyelmeztető stílussal, ha a vita
még nincs lezárva (`resources/js/admin/Pages/Payment.vue:150`). **Nem található** a kódban
automatikus emlékeztető, e-mail-riasztás vagy ütemezett job, ami a közelgő határidőre
figyelmeztetne (a `ventMail` e-mail-küldés `TODO: ventMail` állapotban van egyébként is,
`app/Modules/Platform/Infrastructure/Mail/NullMailer.php:45`, amíg a `ventMail` nem él). A
határidő-figyelés ma **kizárólag** azon múlik, hogy valaki megnézi az admin képernyőt.

---

## 4. Bizonyíték-checklist reason code szerint

A kódban nincs reason code-onkénti sablon vagy automatizált csomag-összeállítás — az alábbi
checklist azt sorolja fel, **mit tud ma ténylegesen felmutatni a ventPay** az egyes gyakori
Stripe reason code-okhoz, forrás szerint. A `reason` mező maga a `disputes.reason` oszlopban van
(`DatabasePayments.php:1420`), a Stripe válaszából érkezik, tovább nem szabályozott szótár.

| Reason code | Mit kérnek tipikusan (kártyatársasági gyakorlat, nem jogi tanács) | Mit tud adni a ventPay | Forrás a kódban |
|---|---|---|---|
| `fraudulent` | Vevő-azonosítás, IP/eszköz-nyom, korábbi sikeres tranzakciók, 3DS-eredmény | audit log a mandátum elfogadásáról (`acceptMandate`, ország csak, nyers IP **soha** — 12. tiltás); a fizetés akkori SCA/3DS állapota — **ez nem tárolt bizonyíték, ld. 4.1 pont** | `app/Modules/Payments/Domain/Contracts/Payments.php:55` (`acceptMandate`) |
| `product_not_received` | Teljesítés-igazolás, hozzáférési napló | entitlement-**verziótörténet** (`entitlement_snapshots` — plan, status, access, `valid_until`, **nem** egy hozzáférési/használati napló) és — ha releváns — token-fogyasztási rekord (`Metering` modul, `tokens.consumed` események); **tényleges használati/bejelentkezési napló csak a fogyasztó appnál lehet, ld. 4.1 pont** | `app/Modules/Entitlements/Infrastructure/DatabaseEntitlements.php:224`, `docs/szamlatukor.md` 2. (`tokens.consumed`) |
| `subscription_canceled` | A lemondás dátuma és az addigi jogos díjazás igazolása | előfizetés-állapotgép audit trail-je és a számlázási dokumentum életciklusa (`billing_document.*` események, fiskális bizonylat) | `app/Modules/Invoicing` (fiskális dokumentum), audit log |
| `duplicate` | A két állítólag duplikált tranzakció szétválasztása | a **`payment_attempts.idempotency_key`** (a `payments` táblának magának nincs saját idempotencia-kulcs oszlopa — az attempt szintjén él), valamint a fiskális bizonylatok egyedi sorszámai | `Payments::find()`, `database/migrations/2026_09_15_100000_create_payment_tables.php:139,152`, `Invoicing` modul fiskális rekordjai |
| `credit_not_processed` | A visszatérítés ténye és dátuma | a `payment.refunded` / `.refund_reversed` ledger-tételek és a hozzájuk tartozó audit sor — **bitre** igazolható, mert a ledger append-only | `docs/szamlatukor.md` 2. (`payment.refunded`, `payment.refund_reversed`) |

**Ügyfél-kommunikáció (minden reason code-hoz releváns lehet):** ha a bizonyíték ügyfélnek küldött
e-mailt igényelne (visszaigazolás, emlékeztető), ez ma `TODO: ventMail` állapotban van — nincs
saját ventPay-mailer, a tényleges e-mail-történet a `ventMail` éles állapotáig **nem áll
rendelkezésre bizonyítékként** (`CLAUDE.md` 7., `NullMailer.php:45`).

**Fiskális dokumentum, mint bizonyíték:** a kiállított számla PDF-je a `ventVault` éléséig egy
`ventvault-pending/` jelölésű, **titkosítatlan** helyi lemezterületen van
(`app/Modules/Invoicing/Infrastructure/PendingVaultArchive.php:38`) — bizonyítékként felhasználható,
de az archívum maga nem a végleges, titkosított tárolási forma.

### 4.1 Két korlát, amit a fenti táblázat csak jelez

1. **A 3DS/SCA hitelesítés kimenetele nem tárolt, hosszú távú bizonyíték.** A
   `PaymentIntentResult` (`app/Modules/Payments/Domain/Gateway/PaymentIntentResult.php`) egy
   **tranziens DTO**: a gateway-hívás válaszaként jön létre, a `payments`/`payment_attempts`
   táblák állapot-oszlopait frissíti belőle a hívó, majd eldobódik — a részletes SCA/3DS-kimenet
   (pl. a hitelesítés pontos módja) nem kerül saját, lekérdezhető oszlopba. Ha egy vitánál ez
   kell, azt a **Stripe dashboard charge-nézetében** kell megnézni, nem a ventPay-ből.
2. **Az `entitlement_snapshots` verziótörténet, nem hozzáférési/használati napló.** A tábla azt
   rögzíti, hogy egy adott pillanatban milyen `plan_key`/`status`/`access`/`valid_until` érvényes
   (`DatabaseEntitlements.php:224`) — vagyis hogy MENNYI jogosultsága volt az ügyfélnek, nem hogy
   TÉNYLEGESEN belépett-e vagy használta-e a szolgáltatást. Egy „nem kaptam meg a terméket”
   típusú vitánál a tényleges használati/bejelentkezési bizonyíték **csak a fogyasztó appnál**
   (ventStudio, ventURL stb.) lehet — a ventPay ezt nem tárolja.

### 4.2 Bizonyíték-minimalizálás

- **Csak az adott vitatott ügyfél és tranzakció** adatait szabad összegyűjteni és beküldeni —
  nincs `gateway_events` nyers export, nincs admin-képernyőről készült képernyőkép, ami MÁS
  ügyfelek adatát is mutatja, és nincs teljes audit-napló dump.
- **Kártyaadat soha nem kerül a bizonyítékba** — sem a ventPay-ből (nincs is nála), sem az
  ügyféltől: a chargeback-válasz nem indok arra, hogy az ügyféltől kártyaadatot kérjenek vagy
  attól elfogadjanak (lásd `docs/pci-saq-a-eljaras.md` 5. szakasz, 0. lépés).
- **Ne duplikáljuk, amit a Stripe már úgyis lát** (pl. a saját tranzakciós adatait) — csak azt
  kell csatolni, amit a ventPay/a család tud, amit Stripe nem.
- **A bizonyíték beküldése nem e-mailben vagy chaten** történik, hanem a Stripe dashboard
  vita-űrlapján keresztül.
- **A helyi munkapéldányokat törölni kell beküldés után** — pl. egy a bizonyítékhoz letöltött,
  titkosítatlan `ventvault-pending/` PDF-másolatot nem szabad ott hagyni tovább, mint amíg a
  beküldéshez szükséges.

---

## 5. Határidők

- A `respond_by` időpontot a Stripe adja meg a dispute objektumon (`evidence_details.due_by`,
  `StripeGateway.php:305`), és ez kerül a `disputes.respond_by` oszlopba. **Nincs ventPay-oldali
  szabály** ami ezt módosítaná vagy értelmezné — a kártyahálózat/Stripe határideje az irányadó,
  jellemzően a vita megnyitásától számított néhány nap (a pontos szám kártyahálózatonként és
  Stripe-szerződésenként változik — **ezt a repóból nem lehet megállapítani**, TODO a
  tulajdonosnak/Stripe-szerződésnek).
- A `warning_needs_response` állapot külön ablakot ad — ez az egyetlen fázis, ahol egy önkéntes
  visszatérítés még elkerülheti a formális vitát és annak díját (`DisputeState.php:14`
  dokumentáció-komment).

---

## 6. A ledger-hatás — győzelem és vesztés

Lásd részletesen: `docs/szamlatukor.md` 2. és 2.1. Röviden:

- **Vesztes vita:** a pénz kikerül a PSP-egyenlegből, a vevő tartozása **visszaáll**
  (`1200 Vevőkövetelés` terhelve, `1100 PSP követelés` jóváírva) — ez **nem** azonos egy
  visszatérítéssel, mert nem egyeztünk bele semmibe.
- **A chargeback-díj (`5200 Chargeback díj` terhelve, `1100` jóváírva) ma NEM könyvelődik
  automatikusan.** A mapping és az aranyminta (`07-dispute-lost.json`) létezik, de a
  `dispute.fee_charged` eseménynek nincs kiváltó kódja: a `dispute.lost` payloadja
  (`DatabasePayments.php:1642-1650`) nem hordoz `fee_minor` mezőt, és a repóban sehol nincs olyan
  hely, ami ezt az eseményt kiadná. Részletesen: `docs/szamlatukor.md` 3. szakasz, 5. pont.
- **Megnyert vita:** **nincs** ledger-tétel — semmi nem fordul vissza, mert csak a vesztes vita
  vitte ki a pénzt a könyvekből. Egy `inquiry`-ből lett `won` esetén (soha nem mozdult pénz) a
  kimenő esemény `funds_withdrawn: false` mezővel jelzi, hogy ez nem egy visszanyert
  chargeback (`config/ventpay.php:307`, `docs/webhook-consumers.md` 3.0.2).
- **A vita összege meghaladhatja az eredeti fizetést, ha azzal együtt más is már visszament**
  (pl. egy korábbi részleges refund) — ezt a rendszer könyveli, de riasztást is küld
  (`dispute.exceeds_payment`), mert ilyenkor a matek helyes, de valaki nézze meg, miért.

---

## 7. Szerepek

| Szerep | Felelősség |
|---|---|
| **Ügyfélszolgálat / pénzügy** | a Stripe dashboardon figyeli a `needs_response` vitákat, összegyűjti a bizonyítékot (4. szakasz), beküldi a válasz Stripe-on keresztül |
| **ventPay engineering** | a `findDispute` szinkron helyes működése, az admin képernyő pontossága, a ledger-leképzés helyessége |
| **Tulajdonos** | az entitlement-visszavonás alapértelmezésének felülbírálati szabálya (ha a fogyasztó appban ez a döntés owner-szintű) |
| **Stripe** | a tényleges kártyatársasági képviselet lebonyolítása, a válasz továbbítása a hálózat felé |

---

## 8. Amit ez a dokumentum nem tud megerősíteni a kódból

1. A pontos válaszadási határidő hossza kártyahálózatonként — Stripe/kártyatársasági szerződés
   kérdése, nem kód.
2. Van-e a Stripe dashboardon kívül bármilyen automatizált emlékeztető a `respond_by` közeledtére
   — a kódban nem található ilyen job.
3. A SimplePay-fizetéseken érkező viták tényleges kezelési útja — a `disputes` képesség hiánya
   miatt ma nincs szinkron; hogy ez emberi (kézi) folyamattal pótolva van-e a SimplePay
   dashboardon, azt a repó nem mondja meg.
4. Hogy a `dispute.lost` `entitlement_decision: "revoke"` mezőt bármelyik fogyasztó app a
   ventPay saját `read_only` lépésén túl is feldolgozza-e — ez az adott app repójában dől el.
