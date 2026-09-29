# Kimenő webhookok — amit a fogyasztó appnak tudnia kell

**Verzió:** 1.0 · **Kapcsolódó:** `docs/ventpay-specifikacio.md` 19. fejezet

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

### 3.0.0.1 `payment.refund_reversed` és `dispute.won.funds_withdrawn` (2026-09-29)

**Új esemény: `payment.refund_reversed`** (HUMAN-QUEUE #37). Egy visszatérítés
kimehet (`payment.refunded`), és utólag elbukhat — például megszűnt kártyán. A
pénz ilyenkor visszajön, és a vevőnek újra jár. Aki a `payment.refunded`-re
épít (pl. „visszautaltuk” üzenet), annak ezt is hallania kell. Mezők:
`payment_id`, `refund_id`, `amount_minor`, `currency`.

**Új mező: `dispute.won.funds_withdrawn`** (HUMAN-QUEUE #28). Egy lezárt
inquiry is `won`-ként zárul, pedig pénz sosem ment el. `false` esetén nem egy
visszanyert chargebackről van szó.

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
