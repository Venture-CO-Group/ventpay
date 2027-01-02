# Kimenő webhookok — amit a fogyasztó appnak tudnia kell

**Verzió:** 1.10 (2027-01-02: `quantity` a termékre szűkített jogosultságban, 3.0.15; előtte 1.9, 2026-12-27: 3.0.15 — termékre szűkített jogosultság, `GET /v1/entitlements?product=`; előtte 1.8, 2026-12-13: `subscription.changed` `change: quantity` és `quantity`, 3.0.14; a `checkout-sessions` / `billing-portal-sessions` új `hosted_url` mezője, az `url` elavult, 3.0.14; előtte 1.7, `merchant.off_platform_charge_detected`, 3.0.13; előtte 1.6, 2026-12-12: `merchant_invoice.issued` és `merchant_invoice.failed`, 3.0.12; előtte 1.5, 2026-12-12: `merchant_payment.disputed` és `merchant_dispute.closed`, 3.0.11; előtte 1.4, 2026-12-12: `merchant_payment.requires_action` és `merchant_payment.refunded`, 3.0.10; előtte 1.3, 2026-12-12: `merchant_payment.succeeded` és `merchant_payment.failed`, 3.0.9; előtte 1.2, 2026-12-12: `merchant.updated` és a `merchant_ref`-előtag szűrő, 3.0.8; előtte 1.1, 2026-10-23: v2 aláírás, 1.1 fejezet; `entitlement.changed.cancel_at_period_end`, 3.0.7) · **Kapcsolódó:** `docs/ventpay-specifikacio.md` 19. fejezet

Ez a ventPay és a család-appok közti megállapodás. Ami itt le van írva, az
ígéret; ami nincs, arra ne épüljön kód.

## 1. Az aláírás

Minden kérés `X-VentPay-Signature` fejlécet visz:

```
t=<unix másodperc>,v1=<hex sha256>[,v1=<hex sha256>]
```

Az ellenőrzés, sorrendben:

1. **A `t` csak számjegy.** Ha nem az, a kérés hamis.
2. **Az időbélyeg toleranciája ±300 másodperc.** Régebbi vagy jövőbeli
   időbélyeg elutasítandó — a jövőbeli ugyanúgy hamisítás jele, mint a régi, és
   csak a múltat nézve egy elkapott kérés az óra előretekerésével újrajátszható.
3. **Az aláírt üzenet:** `"{t}.{nyers kérés-törzs}"`. A törzs BÁJTRA az, amit
   megkaptál — ne parse-old és ne sorosítsd újra, mert a kulcsok sorrendje és a
   szóközök megváltoznak.
4. **A kulcs a `ventpay:webhook-key` által kiadott HEX STRING**, ahogy van.
   Ne `hex2bin`-eld: a HMAC kulcsa maga a 64 karakteres szöveg.
5. **Több `v1=` is jöhet.** Kulcsforgatás alatt a jelenlegi ÉS az előző kulcs
   aláírása is kimegy, egy konfigurált átfedési ablakon át. Fogadd el a kérést,
   ha BÁRMELYIK `v1` egyezik.
6. **Konstans idejű összehasonlítás** (`hash_equals` vagy megfelelője). Egy sima
   `===` elárulja, hány bájt egyezett, és abból az aláírás bájtonként
   kitalálható.

## 1.1 A v2 aláírás — az esemény azonosítója és típusa is alá van írva (1.1, 2026-10-23)

A v1 aláírás a törzset és az időbélyeget fedi, az `X-VentPay-Event-Id` és az
`X-VentPay-Event` fejlécet NEM. Aki ezekre deduplikál és ezek szerint
ágazik el, két aláíratlan állításra épít: egy útközben módosított fejléc egy
aláírt törzset új azonosítóval (a deduplikáción át) újrajátszhat, vagy más
eseménynek címkézhet. Ezért minden kézbesítés mostantól egy második fejlécet
is visz:

```
X-VentPay-Signature-V2: t=<unix másodperc>,v2=<hex sha256>[,v2=<hex sha256>]
```

- **Az aláírt üzenet:** `"{t}\n{event_id}\n{event_type}\n{nyers törzs}"` —
  négy rész, egy-egy sortöréssel (`\n`, 0x0A) elválasztva. Az `event_id` az
  `X-VentPay-Event-Id`, az `event_type` az `X-VentPay-Event` fejléc értéke,
  BÁJTRA, ahogy megkaptad. Egyik sem tartalmazhat sortörést (a ventPay ilyet
  nem ír alá), így az üzenetnek egyetlen olvasata van.
- **A `t`, a kulcs, a kulcsforgatás és a ±300 másodperces tolerancia
  ugyanaz, mint a v1-nél** (1. fejezet, 4–6. pont): ugyanaz a hex-string
  kulcs, forgatás alatt két `v2=`, bármelyik egyezése elég, konstans idejű
  összehasonlítás.
- **Ellenőrzés:** számold ki a HMAC-ot a FOGADOTT fejlécekből és törzsből;
  ha egyezik, a fejlécben lévő azonosító és típus a miénk, és arra
  deduplikálhatsz és ágazhatsz el.

```php
[$t, $sigs] = /* t= és a v2= értékek az X-VentPay-Signature-V2-ből */;
$message = $t."\n".$request->header('X-VentPay-Event-Id')."\n"
    .$request->header('X-VentPay-Event')."\n".$request->getContent();
$ok = collect($sigs)->contains(fn ($s) => hash_equals(hash_hmac('sha256', $message, $key), $s));
```

**A v1 változatlanul érvényes és kimegy** — egyetlen meglévő fogyasztó sem
törik; a v2 bővítés. Új fogyasztó a v2-t ellenőrizze. A próbaküldés
(`webhook.test`, 3.0.5) mindkét lábon v2-t is visz, és a rontott láb v2
aláírása sem illeszkedik: a csak v2-t ellenőrző végpont ugyanúgy átmegy a
próbán.

## 2. Az idempotencia

Minden kérés visz egy `X-VentPay-Event-Id` fejlécet, ami **minden kísérletnél
és minden újraküldésnél ugyanaz**. Ez az, amire deduplikálni kell.

Mellette: `X-VentPay-Delivery` (a kézbesítés azonosítója), `X-VentPay-Attempt`
(hányadik kísérlet) és `X-VentPay-Key-Version` (melyik kulcsnak KELLENE
verifikálnia) — ezek a supporté, nem a logikáé. A kulcsverzió a forgatási
ablakban hasznos: naplózd, melyik aláírás vált be.

## 3. Amit NEM ígérünk

**A sorrendet.** Két esemény ugyanarra az előfizetésre fordítva is megérkezhet:
az első kísérlet bukik és egy percet vár, a második azonnal sikerül. Aki
sorrendre épít, hibás állapotot fog felvenni. Az esemény payloadja mindig
elegendő ahhoz, hogy a jelen állapotot megkérdezd tőlünk — ha kétség van,
kérdezz vissza a `/v1` API-n.

**A szabad szöveget.** Ami az eseményben ember által írt mező volt (`reason`,
`note`, `description`), az `[not published]` értékkel érkezik. Belül hasznos,
egy bizalmi határon át nem.

### 3.0.15 Több app előfizetése egy ügyfélen: mire figyeljen egy app (2026-12-27)

Az `entitlement.changed` az ügyfél EGY, termékre nem szűkített (nyertes)
jogosultságáról szól. Ha egy másik app előfizetése a nyertes, a te terméked
változása **nem ad `entitlement.changed` eseményt**, és az esemény `plan`,
`status`, `access`, `etag` mezője nem feltétlenül a te termékedé. A payload nem
visz termékkulcsot.

Ezért egy több termékes bérlőn (`venthub`):

- iratkozz fel a `subscription.changed` és a `subscription.canceled`
  eseményre is — ezek MINDEN előfizetés állapotváltásakor kimennek, és viszik
  a `customer_ref`-et;
- mindhárom eseményt csak jelzésnek vedd, és kérdezz vissza:
  `GET /v1/entitlements?customer_ref=…&product=<a te kulcsod>`;
- az app saját végpontot kaphat `venthub` `customer_ref_prefix` szűrővel,
  a ventHubé mellett. A szűrő az ügyfélre szűr, termékre nem: a többi app
  eseményeit is megkapod.

Amit a lekérdezés adhat, és kezelni kell:

- **ventSuite-csomag (`v1.56.0`-tól):** akinek ventSuite-ja van, az a
  `product=<app>` kérdésre a csomagban foglalt app-csomagot kapja (`plan`,
  korlátok), a ventSuite állapotával és lejáratával. Az appnak semmit nem kell
  tudnia a ventSuite-ról, és a `product=ventsuite` sem kell neki. Ha az appra
  saját előfizetés is él (aktív vagy türelmi időben), a kettő közül a nagyobb csomag érvényes;
  a korlátok nem adódnak össze. A korlát az app-csomag aktuális verziójából
  jön: új verzió közzététele után legfeljebb 5 percig a régi érkezhet, esemény
  nélkül. Amit a csomag fejenként
  ad, ott a `people.max` a ventSuite létszáma; a ventStudio és a ventCookie egy
  oldalt, illetve domaint kap (`sites.max: 1`). A tartalom:
  `ventpay.entitlements.suites`. **A `product` nélküli kérdés nem bont:** ott a
  ventSuite saját korlátai jönnek, ezért appból mindig `product`-tal kérdezz.
- **Megszakadt fizetés:** `status: incomplete`, lejárva `incomplete_expired`,
  `access: revoked`. A `plan` ilyenkor is kitöltött, ezért az `access` dönt,
  nem a `plan` megléte.
- **Plan-engedélylistás hívó:** 404 `customer-not-found` arra az ügyfélre,
  akinek a planja nincs a listán. Új csomag felvétele után a listát is frissíteni
  kell, különben az új csomag vevője 404.

**`quantity` — hány egységet vettek meg (`v1.57.0`).** A `product`-tal kérdezett válasz `quantity` mezője (egész, >= 1,
vagy null) a válaszadó előfizetés MOST érvényes darabszáma: fő, oldal vagy domain; átalánydíjas csomagnál 1. Enélkül a
fejenkénti korlát (például a ventVault `team` `storage_gb.per_unit`-ja) nem számolható ki.

- **Férőhelyek száma egy fejenkénti csomagnál: `quantity ?? features['people.max']`.** Saját előfizetésnél a megvett
  darabszám; ventSuite-ból jövő csomagnál a `quantity` null (a ventSuite darabszáma nem az app létszáma), a létszám a
  `people.max`. A sorrend számít: a saját ventPass `team` csomagon a `people.max: 50` a csomag felső határa, nem a
  megvett férőhelyek száma.
- **KIVÉTEL az átalánydíjas, többfős csomag** (például ventPost `team`: `quantity` 1, `people.max` 3): ott a fenti szabály
  1-et adna, a létszám a `features['people.max']`.
- Ha az ügyfélnek egy termékre több saját előfizetése van, a darabszámok **nem adódnak össze**: a `quantity` csak a
  válaszadó előfizetésé.
- **ventCookie, ventStudio:** a domainek, illetve oldalak száma a `quantity`; ventSuite-ból jövő csomagnál a `quantity`
  null, és a `sites.max` (1) a szám. A ventCookie nyitott tétele („a domainek száma nem jön vissza”) ezzel megoldódott.
- `quantity` null akkor is, ha nincs előfizetés, vagy az `access` `revoked`.
- Az időszak végére ütemezett csökkentés a fordulóig nem látszik: a mező a most érvényes darabszámot adja.
- A darabszám változása új `etag`-et ad a `product`-os kérdésre. `entitlement.changed` **nem** jön róla: a jelzés a
  `subscription.changed` (azonnali váltásnál `change: quantity`, ütemezettnél `change: plan_version`, `quantity` mező
  nélkül). Mindkettőre kérdezz vissza.

Ajánlott regisztráció egy appnak: csak olvasó társ-kliens a SAJÁT terméke
plan-azonosítóival:
`ventpay:register-service-client venthub <client-id> --prefix=venthub
--scope=entitlements.read --reader --plan=<plan-id> … --attest`. A
plan-azonosító a planhez tartozik, új verzió (például `--revise-limits`) nem
változtatja meg.

Ismert hiány: a `subscription.created` payloadja nem visz `customer_ref`-et,
tehát egy azonnal próbaidővel induló, nem nyertes előfizetésről csak
`customer_id` érkezik. Ugyanígy egy nem nyertes előfizetés megújulása (a
`valid_until` elmozdulása) állapotváltás nélkül nem ad `customer_ref`-es
előfizetés- vagy jogosultság-eseményt. Időszakos visszakérdezés (ETaggel)
mindkettőt lefedi.

### 3.0.0 Pontosan a rögzített mezők mennek ki (HUMAN-QUEUE #64)

Minden esemény payloadja **pontosan** a számára rögzített mezőket hordozza
(`ventpay.webhooks.published_fields`), mást nem. Ami nincs a listán, az akkor
sem megy ki, ha a belső esemény tartalmazza. Új mező csak a listára vétellel
kerül a szerződésbe — ez `/v1` bővítés. A szabad szöveges mezők (pl. `reason`)
`[not published]` értékkel jelennek meg.
Minden kimenő mező skalár; beágyazott (tömb) érték nem publikálható.

**Egyetlen korábban kimenő mező sem szűnt meg** a belső könyvelési mezőkön
túl, amik már korábban sem voltak a szerződés részei (`payment_reference`,
`receivable_relief_minor`, `refund_due_minor`, `ledger_*`). A listák a gyártók
valódi mezőihez igazodnak; a kulcsok sorrendje a lista sorrendje.

A `token_wallet.credited` `reference` mezője azt mondja meg, mi írta jóvá a
tételt. Fizetett token-rendelésnél ez `token-order:<rendelés-azonosító>`;
egyéb jóváírásnál a jóváíró művelet saját hivatkozása. Nem fizetési
azonosító, és nem a PSP-é.

A `dunning.recovered` / `.exhausted` `reason` mezője `[not published]` — a
nyelvi szabály (szabad szöveg nem megy ki) szerint, akkor is, ha egy kód áll
benne. Ha egy fogyasztónak kell az ok, azt külön, kódlistaként vesszük fel.

### 3.0 A `billing_document.*` események forrása (M6.4b)

A `billing_document.finalized`, `.paid` és `.voided` mostantól `source` mezőt
visz: `subscription` vagy `token_package`. Token-csomag bizonylatánál nincs
előfizetés, ezért ott a **`subscription_id` `null`**. Ez bővítés: egyetlen
meglévő bizonylat sem változik, de aki eddig mindig szöveget várt a
`subscription_id` helyén, annak a `source` mezőt kell néznie, nem a null-ból
következtetnie.

### 3.0.1 A `token_wallet.debited` visszavonásnál (M6.4b)

Egy jóváírt token-rendelés fel nem használt tokenjeit a ventPay visszavonja a
tárcából; ez `token_wallet.debited` eseményként érkezik, `revoke:` előtagú
`consumption_key`-jel. Ez nem a fogyasztó app fogyasztása — az előtag foglalt,
az app maga ilyen kulcsot nem küldhet.

### 3.0.3 `action_url` és `payment.refund_reversed.customer_id` (v1.15.0, 2026-10-15)

- **`payment.requires_action.action_url`** (HUMAN-QUEUE #25/#90 a): a ventPay SAJÁT, rövid életű címe
  (`https://<ventpay>/r/{token}`), nem a szolgáltatóé. A vevőt erre kell irányítani, változatlanul. **24 óráig él**
  (`PAYMENTS_ACTION_LINK_HOURS`), utána `410 Gone` — egy napokkal később kiküldött e-mail halott linket ad, ezért
  az értesítést az esemény beérkezésekor kell elküldeni. A szolgáltató címe és a `client_secret` többé nem jön át.
- **`payment.refund_reversed`** új mező: `customer_id` (additív). A visszajött visszatérítés a ventPay-ben a vevő
  jóváírása lesz, és a következő, általa egészben fedezett bizonylatát fizeti ki (#93 b) — az ilyen bizonylatra
  `billing_document.paid` érkezik, `payment.succeeded` nélkül (nincs kártyás terhelés).

### 3.0.2 `payment.refund_reversed` és `dispute.won.funds_withdrawn` (2026-09-29)

**Új esemény: `payment.refund_reversed`** (HUMAN-QUEUE #37). Egy visszatérítés
kimehet (`payment.refunded`), és utólag elbukhat — például megszűnt kártyán. A
pénz ilyenkor visszajön, és a vevőnek újra jár. Aki a `payment.refunded`-re
épít (pl. „visszautaltuk” üzenet), annak ezt is hallania kell. Mezők:
`payment_id`, `refund_id`, `amount_minor`, `currency`.

**Új mező: `dispute.won.funds_withdrawn`** (HUMAN-QUEUE #28). Egy lezárt
inquiry is `won`-ként zárul, pedig pénz sosem ment el. `false` esetén nem egy
visszanyert chargebackről van szó.

### 3.0.3 Új mező: `customer_ref` a jogosultság- és előfizetés-eseményeken (M6 family-integration, 2026-09-29)

Egy `entitlement.changed` vagy `subscription.*` webhook eddig csak a **ventPay
saját** `customer_id`-ját vitte — azt az azonosítót, amit MI adtunk ki. Egy
fogyasztó app viszont a SAJÁT hivatkozását ismeri, amit `create()`-kor adott át
(`customers.external_ref`, pl. `ventcookie:tenant_42`), és amivel a
`GET /v1/entitlements?customer_ref=…`-t hívja. `customer_id`-ból önmagában nem
derül ki, MELYIK saját bérlőjét kell frissíteni — ez a hiba, amit egy család-app
(elsőként a ventCookie) a bevezetéssel jelzett.

A `customer_ref` mostantól minden ilyen esemény payloadjában ott van, a lista
végén (a kulcsok sorrendje a `ventpay.webhooks.published_fields` lista
sorrendje — 3.0.0):

- `entitlement.changed`
- `subscription.changed`
- `subscription.canceled`

**Az alakja `<app-előtag>:<opak-azonosító>`**, pl. `ventcookie:tenant_42` —
ugyanaz az alak, amit `create()` a `external_ref`-en kikényszerít. Az előtag
mondja meg, MELYIK család-appé a hivatkozás; enélkül két, ugyanazon a
bérlőn futó család-app hivatkozása megkülönböztethetetlen lenne egymástól.
Szabad szöveg és e-mail cím nem érvényes érték — a ventPay ezeket a
`create()`-nél visszautasítja. Az azonosító rész OPAK: a fogyasztó app belső
kulcsa, nem ember által olvasható név. Egyetlen kivétel az alak alól a
`[forgotten]` érték, lásd lent.

**Hiányzó kulcs és `null` érték két KÜLÖNBÖZŐ dolgot jelent — ne keverd őket:**

- **A kulcs HIÁNYZIK** a payloadból: vagy egy régebbi (a bevezetés előtti
  alakú) kézbesítés — akár egy még várakozó, akár egy már kézbesített sor —,
  vagy egy `X-VentPay-Attempt` szerint korábbi kísérlet, amit egy retry a
  bevezetés UTÁN ismételt meg. A `PublishedPayload` egy hiányzó mezőt nem
  talál ki (3.0.0), tehát egy ilyen kézbesítés attól még sikeresen megy ki.
  **Ez ISMERETLEN, nem `null`**: nem tudod, volt-e valaha hivatkozása az
  ügyfélnek — kérdezd vissza a `/v1`-en.
- **A kulcs OTT VAN, de az érték `null`**: a ventPay tudja a választ, és a
  válasz az, hogy ennek az ügyfélnek NINCS hivatkozása nálunk — vagy mert a
  fogyasztó app soha nem adott át egyet `create()`-kor, vagy mert az ügyfelet
  azóta elfelejtettük (GDPR-törlés, `ventpay:forget-customer`) és a törlés a
  hivatkozást is kiürítette. **Csak ez az eset mond bármit `create()`-ről** —
  egy hiányzó kulcs nem.
- **Az érték `[forgotten]`**: az ügyfelet elfelejtettük, és ez a kézbesítés a
  törlés ELŐTT állt sorba (újrapróbált vagy holtlevélből újraküldött esemény);
  a törlés a már tárolt payloadban is kicserélte a hivatkozást. Ne kérdezz
  vissza vele, és ne kezeld hibának: a helyi hivatkozást a saját
  GDPR-folyamatod szerint kezeld. Kettőspont nincs benne, tehát a saját-előtag
  szabály (lent) amúgy is kiszűri.

**Egy fogyasztó app csak a SAJÁT előtagú `customer_ref`-eket dolgozza fel, a
többit figyelmen kívül hagyja — ez AKKOR IS igaz marad, ha a végponton be van
állítva az előtag-szűrő (3.0.4).** A szűrő a legtöbb keresztbe-látást
megszünteti, de nem helyettesíti az alkalmazás saját ellenőrzését: egy
hiányzó `customer_ref` kulcsú esemény (lásd lent) a szűrővel ELLÁTOTT
végpontra is megérkezik, mert a szűrő egy hiányzó kulcsból nem tud dönteni.
Egy `ventsign:…` előtagú hivatkozású eseményt a ventCookie kódja nézze meg és
lépjen tovább, ne próbálja értelmezni.

**A `customer_ref` NEM felhatalmazási alap — csak azt mondja meg, KIT
kérdezz vissza.** Az, hogy egy esemény a te előtagoddal érkezett, nem
bizonyítja, hogy a benne szereplő ügyfél valóban a TE nyilvántartásodban van,
vagy hogy a hívó jogosult rá — ezt a visszakérdezés (`GET /v1/entitlements`,
service tokennel, `entitlements.read` scope-pal) dönti el, nem a payload.

**Ez bővítés, nem törés**: egyetlen korábban kimenő mező sem szűnt meg,
és egy `customer_ref` nélküli régi kézbesítés — lásd fent — attól még
sikeresen megy ki.

**Az ajánlott feldolgozás egy `entitlement.changed` vagy `subscription.*`
eseményre** — ez nem újdonság, csak most van kimondva egy helyen:

1. **Ellenőrizd az aláírást** (1. fejezet). Egy ellenőrizetlen payload nem
   trigger, hanem bárki állítása.
2. **Dedupe-olj az `X-VentPay-Event-Id`-n** (2. fejezet). Ugyanaz az esemény
   többször is megérkezhet — újrapróbálás, holtlevél-visszatétel — és minden
   kísérlet ugyanazt az azonosítót viszi.
3. **Nézd meg a `customer_ref` előtagját, és ha nem a tiéd, állj meg itt.**
   Egy másik család-app hivatkozása nem a te dolgod, még akkor sem, ha a
   payload egyébként érvényes és alá van írva.
4. **Az eseményt TRIGGERKÉNT kezeld, nem adatforrásként** (3. fejezet: a
   sorrend sincs ígérve). A payload elég ahhoz, hogy eldöntsd, KIRŐL szól — a
   `customer_ref`-ből —, de a friss állapotot mindig kérdezd vissza:
   `GET /v1/entitlements?customer_ref=<a payload customer_ref mezője>`.
5. **Küldd az utoljára eltárolt `ETag`-et `If-None-Match`-ként.** `304` esetén
   a nálad lévő pillanatkép még érvényes, törzs nélkül; ezt egy generált
   kliensnek külön kezelnie kell. `200` esetén az új pillanatkép (és `ETag`)
   lecseréli a régit.
6. **`404` a visszakérdezésre**: nincs ilyen hivatkozású ügyfél ebben a
   bérlőben. Ez NEM azt jelenti, hogy az ügyfél jogosultság nélküli — az egy
   `200`, `access: revoked` (spec 15.3) —, hanem hogy a hivatkozás ismeretlen
   nálunk. Ilyenkor **ne adj hozzáférést**, és **ne írd felül vakon a helyi
   állapotot**: egy 404 jele lehet egy elgépelt vagy még be nem állított
   `customer_ref`-nek is, és egy ilyen válasz alapján törölt vagy nullázott
   helyi rekord egy elírás miatt veszíti el a hozzáférését.

### 3.0.4 Végpontonkénti `customer_ref`-előtag szűrő (HUMAN-QUEUE #101, tulajdonosi döntés, 2026-10-01)

A 3.0.3-as szakasz nyitva hagyta: egy bérlő minden feliratkozott végpontja
megkapta a jogosultság- és előfizetés-eseményeket, akkor is, ha a
`customer_ref` egy MÁSIK család-appé volt — a ventSign végpontja látta a
ventCookie saját bérlő-leképezését, és fordítva. A döntés: **végpontonkénti
szűrő a kézbesítésben**, nem csak a fogyasztó oldali figyelmen-kívül-hagyás.

**Hogyan állítható be.** Egy végpont regisztrálásakor (`WebhookEndpoints::register()`
— ma admin-jogosultsággal futó kontraktushívás, ugyanaz a hívó, mint aki az
URL-t és az eseménylistát adja) megadható egy `customer_ref_prefix`: egy
kisbetűs szlug, pl. `ventcookie` — **az `<app-előtag>:<opak-azonosító>` alak
ELŐTAG fele, kettőspont nélkül**, alakja `^[a-z][a-z0-9-]*$`, legfeljebb 50
karakter. `null` (az alapértelmezés) azt jelenti, hogy a végpont nincs
beállítva a szűrőre, és a MAI viselkedést kapja: minden feliratkozott
eseményt megkap, `customer_ref`-fel együtt, válogatás nélkül. Egy meglévő
végpont ettől a migrációtól nem veszít forgalmat.

Egy MEGLÉVŐ végpont előtagja utólag is módosítható —
`WebhookEndpoints::setCustomerRefPrefix($endpointId, $prefix, $actor)`,
ugyanúgy admin-jogosultsággal, és auditálva a régi és az új értékkel —, akár
egy második család-app bérlőre kerülésekor, akár a szűrő levételére (`null`).
Egy ekkor MÁR SORBAN ÁLLÓ, de még ki nem küldött kézbesítés a RÉGI előtaggal
lett felvéve; a kézbesítéskor `HttpWebhookSender::attempt()` ÚJRA megnézi az
aktuális előtagot, és ha az már nem egyezik, a sort leállítja
(`dead_lettered`, `customer_ref_prefix_mismatch`) — nem küldi ki, és nem is
próbálja újra. Ugyanez a vészfék, mint amit egy kikapcsolt végpont kap. Ha a
sorban álló kézbesítés `customer_ref`-je időközben `'[forgotten]'`-re
változott (`ventpay:forget-customer` írta át) — nem pedig egy másik előtagra —,
a végpont külön hibakódot kap (`customer_forgotten`): az ELŐTAGGAL rendelkező
tulajdonos app az elfelejtett ügyfél még sorban álló eseményeit SEM kapja meg.
Az előtag-módosítás tehát a KÖVETKEZŐ kézbesítési kísérlettől érvényes, nem egy
épp folyamatban lévőtől — egy már elindított HTTP-hívást nem szakít félbe,
csak az azután induló kísérleteket ítéli meg az új előtaggal. Egy holtlevélre
került, előtag-eltérés vagy felejtés miatt megállt sor továbbá NEM küldhető
vissza (`WebhookDeadLetter::resend()` ugyanazzal a mondattal utasítja vissza,
mint egy kikapcsolt végpontét) — egy visszaküldés ugyanazt a hivatkozást vinné
ki, amit a szűrő épp megállított.

**Mit csinál a szűrő egy ELŐTAGGAL beállított végponttel** (a döntés a
leképezés 4 esetére, kimondva — `HttpWebhookSender::fanOut()`):

| A payload `customer_ref` mezője | Kézbesítve ELŐTAGOS végpontra? | Miért |
|---|---|---|
| hiányzik (a kulcs nincs a payloadban) | **igen** | minden más eseménytípus, és egy `customer_ref` bevezetése ELŐTTI régi `subscription.*`/`entitlement.changed` payload idetartozik — a szűrő egy hiányzó kulcsból nem tud dönteni, tehát nem is dönt: a mai viselkedés marad, MINDEN feliratkozott végpontra, előtagosra is |
| `null` (a kulcs ott van, az érték üres) | **nem** | ennek az ügyfélnek nincs hivatkozása nálunk — egyik app sem tulajdonosa — csak előtag nélküli végpontra megy |
| `'[forgotten]'` | **nem** | ugyanaz az ok, elfelejtett ügyfélre — csak az ELŐTAG NÉLKÜLI végpontokra megy |
| `'<prefix>:…'`, pontosan a végpont saját előtagjával | **igen** | ez a végpont magáé |
| bármilyen más előtag, pl. `'<prefix>2:…'` vagy egy másik appé | **nem** | nem ez a végpont magáé — és a `<prefix>2:…` NEM egyezés: az összehasonlítás `<prefix>:`-re megy, a kettősponttal együtt, úgyhogy egy hosszabb előtag nem szivárog át |

**A `null` és `'[forgotten]'` eset indoklása, kimondva:** egy app nem lehet
tulajdonosa egy neki soha át nem adott hivatkozásnak. Ha egy ügyfélnek nincs
`customer_ref`-je (vagy mert sosem adtak át egyet `create()`-kor, vagy mert
elfelejtettük), egyik előtaggal szűrt végpont sem az övé — az esemény ettől
még eljut minden ELŐTAG NÉLKÜLI, szűretlen végpontra, pont úgy, mint ma.

**A szűrő a PUBLIKÁLT payloadon dönt, nem a nyersen — mert `record()` is azt
írja a sorba.** Egy `customer_ref`, ami a nyers eseményben ott van, de az
adott esemény `published_fields` listáján (3.0.0) nincs rajta, SOSEM hagyja
el a rendszert — tehát a szűrő sem tud, és nem is kell, hogy ítéljen rajta: a
fenti táblázat „hiányzik" sora érvényesül, mert a KIKÜLDÖTT payloadban a
kulcs tényleg hiányzik, függetlenül attól, mi volt a nyers eseményben.

**Ami NEM változik.** A szűrő a `customer_ref`-et NEM a tartalma, hanem a
JELENLÉTE alapján engedi át, amikor nincs mire szűrnie: a `customer_ref`-et
sosem hordozó eseménytípusok (pl. `payment.succeeded`, `dunning.*`,
`billing_document.*`) a szűrővel ellátott végpontra is ugyanúgy mennek, mint
eddig. A 3.0.3-ban leírt fogyasztói ellenőrzés (3. pont: „nézd meg a
`customer_ref` előtagját, és ha nem a tiéd, állj meg itt") továbbra is
KÖTELEZŐ — a szűrő a keresztbe-látást megszünteti a leggyakoribb esetben, de a
hiányzó-kulcs eset miatt nem helyettesíti az alkalmazás saját döntését.

### 3.0.5 A próbaküldés (`webhook.test`, ADR 0003 §2 step 7)

A bekötési varázsló — amíg ki van kapcsolva, sehol nem fut — a végpont
felvétele után egy **szinkron** próbát küld: két `webhook.test` eseményt,
EGYMÁS UTÁN, ugyanazzal az aláíró konstrukcióval, amivel minden más esemény
megy (`WebhookSignature::sign()`). Az egyik helyesen aláírt, a másik
SZÁNDÉKOSAN rontott — egy olyan aláírás, ami egy SOSEM KÜLDÖTT, véletlen
32 bájtos tartalomra illeszkedik, a saját időbélyegével, nem a ténylegesen
küldött törzsre.

**A próba nem játszható ki azzal, hogy egy fogyasztó a próba ALAKJÁT ismeri
fel ellenőrzés helyett** (owner review, wizard packet 1):

- a payload mindkét kérésben AZONOS ALAKÚ, és nem árulja el, melyik láb
  melyik — nincs `"probe": "valid"`/`"tampered"` mező;
- mindkét láb `X-VentPay-Attempt: 1`-et visz, egyik sem jelöli magát retry-ként;
- a KÉT LÁB SAJÁT, EGYMÁSTÓL FÜGGETLEN `nonce`-ot visz (owner review, PR #97)
  — szándékosan NEM egy közös korrelációs azonosító: egy olyan fogyasztó,
  ami a törzs hash-e vagy a nonce alapján deduplikál, a két lábat különben
  EGY kérésnek látná, megválaszolná az elsőt, és ugyanazt a választ adná
  vissza a másodikra is — meghamisítva az eredményt;
- a rontott láb aláírása egy FRISS véletlen érték HMAC-ja, a maga
  időbélyegével — nem a hiteles láb aláírásának újrafelhasználása.

A payload mindkét kérésben (a rontott láb aláírása ennek EGYIK bájtjára sem
illeszkedik):

```json
{ "event": "webhook.test", "test": true, "nonce": "…", "setup_id": "…" }
```

— a `nonce` egy véletlen azonosító, KÜLÖN mindkét lábon, a `setup_id` a
bekötési folyamat saját azonosítója (ez AZONOS mindkét lábon), és `null` a
varázslón kívül (pl. parancssorból futtatott próbánál).

**Ez a próba NEM megy a szokásos kézbesítési úton.** Nincs retry, nincs
holtlevél, és a `webhook_deliveries` táblánkban sem hagy nyomot — egy
elutasított próba nem él tovább harminchat órát a létrán. Rövidebb timeout-tal
és connect-timeout-tal fut, mint egy valódi kézbesítés, és bérlőnként
korlátozott: ez admin-jogosultságot igénylő, élő HTTP-kérés egy általad
megadott címre, nem ingyenes.

**Mit várunk tőled.** A helyesen aláírt eseményre 2xx, a rontottra **4xx** —
vagyis hogy a te ellenőrződ ténylegesen megnézze az aláírást, és a rosszat
visszautasítsa. Ha mindkettőre 2xx jön, az nálunk **blokkoló**: a bekötés nem
léphet tovább, mert ez azt jelenti, hogy a végpontod bármilyen aláírást — vagy
akár aláírás nélküli kérést is — elfogad, és a webhook-od gyakorlatilag nyitva
áll bárkinek, aki ismeri az URL-jét. Egy 3xx vagy 5xx válasz a rontott lábra —
vagy egy időtúllépés bármelyik lábon — nálunk `failed`, nem `passed`: ezek
semmit nem mondanak arról, hogy ellenőrzöd-e az aláírást.

**Figyelmeztetés egy naiv fogyasztónak.** Ha a webhook-végpontod ma minden
2xx-re visszaadott kérést simán feldolgoz — például egy generikus
"újra lekérdezem az állapotot" logikával, ami nem néz aláírást —, a rontott
próba is lefuthat nálad, és egy OLYAN monitoring, ami minden bejövő
`webhook.test`-et riaszt (mert "ismeretlen esemény"), **mindkét próbára
riasztani fog**, nem csak a rontottra. Ez a viselkedés várható és nem jelent
hibát a mi oldalunkon — de ha a riasztásod a "helyes" próbára is tüzel, az jó
alkalom megnézni, hogy valóban ellenőrzöd-e az `X-VentPay-Signature`-t, mielőtt
bármit csinálsz a payloaddal.

### 3.0.6 Eseménynevek — amit a család-appok keresnek, és ami a `/v1`-ben él (deploy-test-mode, 2026-10-12)

A család-appok integrációs leírásai néha más neveket használnak. A `/v1`-ben ezek élnek, és ezek is
maradnak (a `/v1` bővíthető, nem változtatható; egy duplikált esemény minden fogyasztónál kettős
feldolgozás lenne):

| Amit keresel | Amit a ventPay küld | Megjegyzés |
|---|---|---|
| `subscription.created` | `subscription.created` | azonos |
| `subscription.updated` | `subscription.changed` | állapot- vagy csomagváltás |
| `subscription.canceled` | `subscription.canceled` | azonos |
| `payment.succeeded` / `payment.failed` | `payment.succeeded` / `payment.failed` | azonos |
| `entitlements.changed` | `entitlement.changed` | egyes számban |
| `invoice.issued` | `invoice.issued` (2026-10-13-tól) | a **fiskális** bizonylat kiállítása, a számával; a belső bizonylat véglegesítése továbbra is `billing_document.finalized` |

**`invoice.issued`** (additív, tulajdonosi döntés 2026-10-12, HUMAN-QUEUE #120) — a mezők sorrendben:
`fiscal_document_id`, `billing_document_id`, `customer_id`, `kind` (`invoice`, `storno`, `correction`,
`proforma`, `receipt`), `number` (a számlázó sorszáma), `is_fiscal` (teszt módban a Null invoicer
`NULL-INV-…` címkéi `false`-ok: ezeket adóhatóság soha nem látja), `total_minor`, `currency`,
`issued_at`, `customer_ref`. Bizonylatonként egyszer megy ki.

A javasolt feldolgozás változatlan: aláírás → deduplikálás az `X-VentPay-Event-Id`-n → visszakérdezés
a `/v1`-en (3.0.3).

### 3.0.7 `entitlement.changed.cancel_at_period_end` és a `/v1` előfizetés-végpontok (Vemoa M3.4, 2026-10-23)

- **Új mező az `entitlement.changed` végén:** `cancel_at_period_end` (logikai,
  additív, a `customer_ref` után). `true`: az ügyfél a periódus végére
  lemondta az előfizetést — a hozzáférés `valid_until`-ig az, amit az `access`
  mond, utána nem újul meg. A `GET /v1/entitlements` válasza ugyanezt a mezőt
  viszi.
- **A lemondás most már jogosultság-változás:** a periódus végi lemondás
  (`POST /v1/subscriptions/{id}/cancel`) és a visszavonása
  (`POST /v1/subscriptions/{id}/resume`) egy-egy `subscription.changed`
  (`change`: `cancel_at_period_end`, illetve `cancellation_revoked`) MELLETT
  egy-egy `entitlement.changed`-et is ad, verzióugrással és új `etag`-gel.
  Azonnali lemondásnál (`at_period_end: false`) `subscription.canceled` és
  `entitlement.changed` (`access: revoked`) jön.
- **Egyetlen más pillanatkép etagje sem változott:** a mező csak `true`
  értéknél kerül az etag számításába, tehát a bővítés miatt senki nem kap
  fölösleges `entitlement.changed`-et.
- Az előfizetés jelen állapota: `GET /v1/subscriptions/{id}`; a kiállított
  számlák: `GET /v1/invoices?customer_ref=` és `GET /v1/invoices/{id}/pdf`
  (OpenAPI: `docs/openapi/ventpay-v1.yaml`).

### 3.0.8 `merchant.updated` — egy merchant fiókja változott (Connect V3b, ADR 0012 13., 2026-12-12)

Akkor megy ki, amikor a merchant **visszakérdezett** fiókállapota (a követelményekkel együtt) megváltozott — a
szolgáltatói esemény csak trigger. Ugyanaz az állapot másodszor nem küld eseményt; egy követelmény-változás akkor is
küld, ha a `status` ugyanaz maradt. Mezők, pontosan ezek (3.0.0): `merchant_id`, `status` (`not_started` ·
`in_progress` · `pending_verification` · `active` · `restricted` · `rejected` · `disconnected`), `charges_enabled`,
`payouts_enabled`, `merchant_ref` — csak skalárok. A követelménylista nincs benne: a `GET /v1/merchants/{id}` adja.
A `disconnected` és a `rejected` végleges.

**A `merchant_ref` az előtag-szűrő alá esik (3.0.4):** egy előtaggal beállított végpont csak a SAJÁT előtagú
merchant eseményét kapja (`vemoa:…` a `vemoa` végpontra); más előtagú vagy üres `merchant_ref` nem megy ki rá.
Előtag nélküli végpont mindent megkap. A kézbesítéskori újraellenőrzés ugyanaz, mint a `customer_ref`-nél.

### 3.0.9 `merchant_payment.succeeded` és `merchant_payment.failed` — egy vendég fizetése a merchantnak (Connect V4a, ADR 0012 13., 2026-12-12)

Akkor megy ki, amikor a vendég `POST /v1/merchant-payments`-szel indított fizetése a merchant fiókjáról
**visszakérdezve** sikeres, illetve végleg sikertelen — a szolgáltatói esemény csak trigger. Ugyanaz az állapot
másodszor nem küld eseményt. A lejárt (`expired`) és a megszakított fizetésről nincs esemény: azt a
`GET /v1/merchant-payments/{id}` mutatja. Főkönyvi tétel egyikhez sem tartozik (a merchant bevétele nem a Venture CO-é).

Mezők, pontosan ezek (3.0.0), csak skalárok: `merchant_payment_id`, `merchant_id`, `status` (`succeeded` · `failed`),
`purpose` (`deposit` · `balance` · `full` · `pass`), `amount_minor`, `currency`, `external_ref` (a hívó saját
hivatkozása a `metadata.external_ref`-ből, vagy `null`), `customer_ref`, `merchant_ref`; a `failed`-en ezen felül
`failure_code` (`card_declined` · `insufficient_funds` · `expired_card` · `incorrect_cvc` · `authentication_failed` ·
`processing_error` · `other` — a ventPay zárt listája, soha a szolgáltató kódja). A mentett kártya nincs benne: a
`GET /v1/merchant-payments/{id}` `payment_method` mezője adja.

**Mindkét hivatkozás az előtag-szűrő alá esik (3.0.4, 3.0.8):** egy előtaggal beállított végpont csak akkor kapja meg,
ha a `merchant_ref` ÉS a `customer_ref` is a saját előtagjával kezdődik.

### 3.0.10 `merchant_payment.requires_action` és `merchant_payment.refunded` (Connect V4b, ADR 0012 13., 2026-12-12)

**`merchant_payment.requires_action`:** egy mentett kártyára indított off-session terhelésnél a kártyakibocsátó a
vendéget kéri (SCA). Az `action_url` a ventPay SAJÁT, rövid életű címe (`/r/{token}`), ami egy új hosztolt
fizetőoldalra visz a merchant fiókján — soha a szolgáltató címe. Küldd el a vendégnek; a kimenetel
`merchant_payment.succeeded` vagy `.failed` lesz. Ugyanarra a linkre másodszor nem megy ki.
Mezők: `merchant_payment_id`, `merchant_id`, `status` (`requires_action`), `purpose`, `amount_minor`, `currency`,
`action_url`, `external_ref`, `customer_ref`, `merchant_ref`.

**`merchant_payment.refunded`:** egy visszatérítés pénze visszament — a ventPay-en át indított (`origin: api`) vagy a
merchant által a szolgáltató felületén, egy ventPay-terhelésen adott (`origin: provider`). Visszatérítésenként
egyszer. A merchant ventPay-en kívüli fizetéseinek visszatérítéséről nincs esemény. Főkönyvi tétel nem tartozik hozzá.
Mezők: `merchant_payment_id`, `merchant_id`, `status` (`partially_refunded` · `refunded`), `purpose`, `amount_minor`,
`currency`, `merchant_refund_id`, `refund_amount_minor`, `amount_refunded_minor` (az összes eddigi), `origin`,
`external_ref`, `customer_ref`, `merchant_ref`.

**Csak a sikeres visszatérítésről jön esemény.** Az elutasított vagy a szolgáltatónál később sikertelen visszatérítésről
(`canceled`, `failed`) nincs kimenő esemény: a `GET /v1/merchant-payments/{id}/refunds` mutatja minden állapotban.

Mindkettő az előtag-szűrő alá esik, mint a 3.0.9.

### 3.0.11 `merchant_payment.disputed` és `merchant_dispute.closed` (Connect V4c, ADR 0012 13., spec 12.6, 2026-12-12)

A vita a merchant fiókján él: a pénzt a szolgáltató a merchant egyenlegéből vonja le, a bizonyítékot a merchant a
szolgáltató felületén adja be. A ventPay csak tükröz — főkönyvi tétel nincs (ADR 0012 6.). Csak egy ventPay-terhelés
vitájáról jön esemény; a merchant ventPay-en kívüli fizetéseinek vitájáról nem.

**`merchant_payment.disputed`:** a ventPay először értesül egy vitáról — vitánként egyszer. A `status` a FIZETÉS
állapota, mint minden `merchant_payment.*` eseményen; a vitáé a `dispute_status` (`needs_response` · `under_review` ·
`won` · `lost`). Egy megkeresés (inquiry, még nem chargeback) is így indul. A `reason_code` a ventPay zárt listája
(`fraudulent` · `not_received` · `not_as_described` · `duplicate` · `canceled` · `credit_not_processed` · `unrecognized`
· `other`), soha a szolgáltató kódja. Az `evidence_due_by` (ISO 8601, UTC, vagy `null`) a merchant bizonyíték-határideje.
Az `inquiry` `true`, ha ez még megkeresés (a kártyatársaság kérdése, chargeback nélkül). **Eszkaláció:** ha egy
megkeresés ugyanazzal az azonosítóval chargebackké válik, a `merchant_payment.disputed` még EGYSZER kimegy, ugyanazzal a
`merchant_dispute_id`-vel, `inquiry: false`-szal és a chargeback `evidence_due_by`-jával — vitánként tehát legfeljebb két
`disputed` esemény jön, és a második mindig a chargeback. Mezők: `merchant_payment_id`, `merchant_id`, `status`, `purpose`,
`amount_minor`, `currency`, `merchant_dispute_id`, `dispute_status`, `reason_code`, `dispute_amount_minor`,
`evidence_due_by`, `inquiry`, `external_ref`, `customer_ref`, `merchant_ref`.

**`merchant_dispute.closed`:** a vita lezárult — vitánként egyszer. `outcome`: `won` · `lost`. A `funds_withdrawn`
`false` egy chargeback nélkül lezárt megkeresés: pénz sosem ment el (a 3.0.2 `dispute.won.funds_withdrawn` jelentésével).
Mezők: `merchant_dispute_id`, `merchant_payment_id`, `merchant_id`, `outcome`, `funds_withdrawn`,
`dispute_amount_minor`, `currency`, `external_ref`, `customer_ref`, `merchant_ref`.

A köztes állapotváltozásokról (`needs_response` → `under_review`) nincs külön esemény. Mindkettő az előtag-szűrő alá
esik, mint a 3.0.9.

### 3.0.12 `merchant_invoice.issued` és `merchant_invoice.failed` (Connect V7b, ADR 0012 8., 2026-12-12)

A merchant nevében, a merchant saját számlázó-fiókjából kiállított számla (előleg-, vég-, sima számla, sztornó,
helyesbítő) eseménye. A bizonylat a fizetés életciklusától független: a `merchant_payment.succeeded` nem vár rá.
Főkönyvi tétel nincs. A sorszámot a számlázó adta, a ventPay nem oszt.

**`merchant_invoice.issued`:** a számla kiállt — bizonylatonként egyszer. Mezők: `merchant_fiscal_document_id`,
`merchant_payment_id`, `merchant_id`, `kind` (`advance_invoice` · `final_invoice` · `invoice` · `storno` · `correction`),
`number`, `external_ref`, `merchant_ref`, `customer_ref`. A PDF a `GET /v1/merchant-fiscal-documents/{id}/pdf`-en jön; ha
az archiválás még nem ért véget, az 409 `invoice-pdf-not-ready` — később újra kell kérni.

**`merchant_invoice.failed`:** a bizonylat nem állt ki. Az `error_code` zárt lista (`invoicer_not_configured` ·
`invoicer_key_invalid` · `invoicer_agent_api_not_in_plan` · `invoicer_rejected` · `invoicer_unavailable` ·
`invoicer_key_not_test_account` · `buyer_data_missing` · `tax_profile_incomplete` · `advance_invoice_ambiguous`), a
`retryable` pedig megmondja, hogy a hiba elmúlhat-e: `true` esetén a teendő a merchanté vagy a fogyasztó appé (új kulcs,
vevőadat a `PUT /v1/merchants/{id}/customers/{id}/billing`-en), és a javítás után a bizonylat magától újrasorba áll és
kiállítódik — erről új `merchant_invoice.issued` jön. `false` (`invoicer_rejected`: a számlázó elutasította; `advance_invoice_ambiguous`: a foglaláshoz nincs egyetlen levonható előleg — vagy az előleg részben vissza van térítve): a
bizonylatot csak ember kezeli, az `advance_invoice_ambiguous` újranyitása el is utasított (zsákutca, a foglalás előlegeit kell rendezni). Egy bizonylatról több `failed` is jöhet (minden új hiba újra), `issued` legfeljebb egy.
Mezők: `merchant_fiscal_document_id`, `merchant_payment_id`, `merchant_id`, `kind`, `error_code`, `retryable`,
`external_ref`, `merchant_ref`, `customer_ref`. A vevő neve, címe és adószáma egyik eseményen sincs.

Mindkettő az előtag-szűrő alá esik, mint a 3.0.9.

**`v1.35.0` — új mező és új esemény nincs.** A `POST /v1/merchant-payments/{id}/final-invoice` („az időpont után"
végszámla a csak foglalót fizetett foglaláshoz) ugyanezt a két eseményt adja `kind: final_invoice`-szal; a
`merchant_payment_id` ilyenkor a FOGLALÓ fizetése (a végszámlának saját fizetése nincs), tehát egy foglalóhoz két
`issued` is jöhet: az előlegszámláé és a végszámláé. Az egyeztető söprés (`ventpay:reconcile-merchant-invoices`) egy
elveszett fizetési esemény után pótolja a bizonylatot — erről is a szokásos `merchant_invoice.*` jön, késve.

### 3.0.13 `merchant.off_platform_charge_detected` (Connect V6b, ADR 0012 14. (a), HUMAN-QUEUE #169 (b), 2026-12-13)

Egy vendég platform-szintű mentett kártyáját a vendég a merchantra szóló mandátum elfogadása után a merchant fiókjára
klónoztatta és csatolta (`offer_saved_cards`). A csatolt kártyát a merchant a saját Stripe Dashboardjáról a ventPay
mandátumán **kívül** is terhelheti — ezt technikailag nem lehet megakadályozni, ezért jelezzük. Az esemény azt mondja:
a ventPay egy olyan terhelést látott a merchant fiókján, amely a ventPay által klónozott kártyán történt, és amelyet a
ventPay nem indított.

Mezők: `merchant_off_platform_charge_id`, `merchant_id`, `merchant_payment_method_id` (a klón ventPay-azonosítója, a
`GET /v1/merchants/{id}/customers/{id}/payment-methods` listában is ez), `amount_minor`, `currency`, `state`
(`succeeded` · `processing` · `requires_action` · `failed` · `canceled`), `customer_ref`, `merchant_ref`. Kártyaadat,
szolgáltatói azonosító nincs benne. **Megfigyelés, nem pénzmozgás:** a ventPay nem könyvel semmit, nincs hozzá
`merchant_payment` sor és főkönyvi tétel, és nem is térít vissza.

Terhelésenként egyszer jön (a későbbi állapotváltozás — például `processing` után `succeeded` — a megfigyelés sorát
frissíti, de új eseményt nem küld). A teendő a fogyasztó appé: a vendég tájékoztatása vagy a merchant megkeresése, és ha a
vendég a mandátumon kívüli terhelést nem fogadja el, a kártya-törlés (`DELETE …/payment-methods/{id}`) a klónt a
merchantnál leválasztja. A ventPay csak a saját klónozott kártyáit figyeli; a merchant más kártyáin tett terhelés a
merchant ügye. Előtag-szűrő alá esik, mint a 3.0.9.

### 3.0.14 Férőhelyváltás, `quantity`; `hosted_url` a hosztolt oldalakhoz (`v1.33.0`, 2026-12-13)

**Az esemény a meglévő `subscription.changed`** (a `subscription.updated` néven keresőknek: lásd a 3.0.6 táblát — új
eseménynév nem jött, mert egy duplikált esemény minden fogyasztónál kettős feldolgozás volna).

- **Új mező a `subscription.changed` végén: `quantity`** (egész, additív): az előfizetés férőhelyszáma a váltás után. A
  csomagváltás (`change: plan_version`) eseménye is viszi.
- **Új `change` érték: `quantity`.** A `POST`-os csomagváltásnál `plan_version`, a férőhelyváltásnál (`PATCH
  /v1/subscriptions/{id}` `{quantity}`, vagy a `/change` azonos plan-verzióval és más darabszámmal) `quantity`. A
  `plan_version_id` ilyenkor a változatlan verzió, az `effective` `immediately`. Aki eddig a `change` értékéből ágazott el,
  az ismeretlen értéket hagyja figyelmen kívül, ne dobja el az eseményt.
- A váltás arányosít: az összegeket a `PATCH` válasza (`data.proration`) adja, minor egységben; az esemény összeget nem
  visz. A teendő változatlan: aláírás → deduplikálás → visszakérdezés (`GET /v1/subscriptions/{id}` most már `quantity`-t
  is ad).

**Nem webhook, de a fogyasztóra tartozik: új `hosted_url` a hosztolt oldalaknál (additív).** A `POST
/v1/checkout-sessions` és a `POST /v1/billing-portal-sessions` válasza új `data.hosted_url` mezőt kap: a ventPay
`https://<ventpay>/r/<token>` címe, ami átirányít (302) a gateway oldalára. A `data.url` **változatlan**: továbbra is a
gateway oldalának címe, ugyanazzal az értékkel, mint eddig — de **elavult (deprecated)**, a fogyasztó app álljon át a
`hosted_url`-re. A `hosted_url` a gateway-oldal lejáratáig él (checkout), illetve alapból 5 percig (kártyacsere-portál),
utána 410. **Teendő:** a fogyasztó app átirányítás-engedélylistáján a ventPay origin kell (a `/r/` hosztja); ha már csak a
`hosted_url`-t használja, a gateway hosztjai (`checkout.stripe.com`, `billing.stripe.com`) kivehetők. Az `url` elhagyása a
`/v1`-ből tulajdonosi döntés (v2 vagy kivezetési ablak), nem ennek a kiadásnak a része.

### 3.0.15 A lemondási flow és a mentőajánlat (M7.5, ADR 0009, `v1.37.0`, 2026-12-24)

**Új esemény nincs.** A lemondás a meglévő `subscription.changed` (`change: cancel_at_period_end`), az ajánlat elfogadása a
kedvezmény meglévő útja; a `reason_code` és a szabad szöveg **nem** kerül a webhookba (ADR 0009 nyitott kérdés 3, #175).

**A szabályok annak az appnak, amelyik saját lemondási képernyőt épít** (a hosztolt oldal ezeket magától tartja):

- **Az ajánlat egy kattintással átugorható**: a lemondó gomb ugyanazon a képernyőn van, mint az ajánlat, azonos méretű és
  súlyú; nincs megerősítő lépés, nincs rejtett vagy kétértelmű gomb.
- **A lemondás nem több lépés, mint a feliratkozás.** Az ok opcionális, soha nem kötelező mező.
- **Legfeljebb egy ajánlat**, láncolt ajánlat nincs: amit a `GET /v1/subscriptions/{id}/save-offer` ad (`available:
  false` = nincs mit mutatni). A `description` a kérés nyelvén kész mondat; a kuponkód soha nem jön.
- **Elfogadás:** `POST /v1/subscriptions/{id}/save-offer/accept` a `save_offer_id`-vel és `Idempotency-Key`-jel;
  előfizetésenként egyszer, utána 409 (`save-offer-unavailable`).
- **Lemondás:** `POST /v1/subscriptions/{id}/cancel`, opcionális `reason_code` (zárt lista) és `reason_text` (≤ 500
  karakter; 730 napig őrizzük, auditba és webhookba nem kerül). Az app írja ki, mikor szűnik meg a hozzáférés.
- **Hosztolt oldal helyett:** `POST /v1/subscriptions/{id}/cancellation-sessions` → `data.url` (`/p/cancel/{token}`),
  egyszer adja vissza (ugyanazzal a kulccsal ismételve `url: null`), 60 percig él; titokként kezelendő. A `return_url`
  originjének a bérlő visszatérési listáján kell lennie (`tenant_return_urls`).

## 3.1 Kulcsforgatás — és ami szivárgáskor történik

Tervezett cserénél a régi kulcs egy ablakon át elfogadott marad, és mindkét
aláírás kimegy: van időd deployolni, és ami épp a létrán van, nem vész el.

**Szivárgáskor ez nem így megy.** Az aláírás az EGYETLEN dolog, ami megmondja,
hogy tőlünk jött — egy kiszivárgott kulcs tehát esemény-hamisítási képesség, és
az átfedési ablak az incidens után már a támadóé. Ilyenkor a forgatás átfedés
NÉLKÜL fut (`rotateSecret(overlap: false)`), a régi kulcs azonnal érvénytelen,
és neked azonnal kell váltanod. Ha ezt látod — egyetlen `v1=` aláírás, új
`X-VentPay-Key-Version`, és a régi kulcsod nem verifikál —, az nem hiba,
hanem incidens-válasz.

## 4. A válasz

- **2xx** = megkaptad. Bármi más újrapróbálást vált ki.
- A válasz **törzsét sikeres esetben nem tároljuk**; hibánál az első 500
  karakterét igen, hogy meg lehessen mondani, mi romlott el. Ne írj bele
  semmit, amit nem akarsz a mi hibanaplónkban látni.
- **Gyorsan válaszolj.** 10 másodperc után elvágjuk, és az kísérletnek számít.
  A munkát tedd sorba, ne a kérésben végezd.

## 5. Az újrapróbálás

1 perc, 5 perc, 30 perc, 2 óra, 6 óra, 24 óra — utána **holtlevél**. A
holtlevélből egy ember tudja visszatenni a sorba; addig az esemény nem érkezik
meg, és a te oldaladon nem lesz róla nyom.

Ha a végpontodat kikapcsolják, a már sorban álló kézbesítések is megállnak —
nem kapsz utólag harminchat órán át payloadot egy olyan címre, amit lekapcsoltak.

## 6. A végpont

Csak `https`, hitelesítő adat nélkül az URL-ben (`https://user:pass@…` el van
utasítva — használj fejlécet). Publikus címre kell mutatnia: belső hálózatra,
loopbackre vagy felhő-metaadat címre mutató végpontot nem fogadunk el, sem
regisztrációkor, sem kézbesítéskor.
