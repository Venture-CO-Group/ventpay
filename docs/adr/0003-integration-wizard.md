# ADR 0003 — Önkiszolgáló integrációs wizard

**Állapot:** elfogadva (tulajdonosi döntések, 2026-10-01)
**Kapcsolódó:** spec §2.8, §19, §23; HUMAN-QUEUE #58, #101; `docs/webhook-consumers.md`

## Kontextus

A spec §2.8 és §23.2 szerint a wizard „megtervezve, nem élesítve”. A tulajdonos
2026-10-01-i döntése ezt felülírja. A wizard teljes és élesíthető, a
`WIZARD_ENABLED=false` élő kapcsoló mögött. Az owner és az admin szerepkör is
használhatja.

A wizard egy fogyasztó appot köt be egy bérlőbe, végponttól végpontig. Négy
meglévő kényszer határozza meg:

- **Kiadható hitelesítő adat nincs.** A `service_clients` tábla csak a
  scope-plafont tárolja; a credential a ventSSO-é. A `client_credentials` grant
  ma nem él, a `DevServiceTokenVerifier` pedig csak local/testing környezetben
  fut.
- **Az aláírókulcs levezetett, és sehol sincs tárolva.** A
  `revealSigningKey()` owner-jogot követel (#58).
- **Próbaküldés ma nincs.** A `WebhookSender` csak a `fanOut` és a
  `deliverDue` utat ismeri.
- **A wizard a #101 végpontonkénti `customer_ref`-előtag szűrőjére épül.**

## Döntés

A wizard szerveroldali, folytatható állapotgép, az új `app/Modules/Integrations`
modulban (`integration_setups` aggregátum). Az állapotok:

`draft → named → scoped → client_registered → endpoint_registered → key_revealed → tested → awaiting_ventsso → completed`, mellékágként `abandoned`.

Minden átmenet egy POST kérés, `Idempotency-Key`-jel és `expected_version`-nel.
A sorrendből kieső lépés és a verzióütközés is 409-et ad.

A wizard semmit nem implementál újra a ventSSO-ból (8. tiltás). Ha ki van
kapcsolva, minden útvonala 404-et ad, és a kapcsolót kód nem billenti át (9.
tiltás).

### A lépések

1. **Név és előtag.** Az app neve és a `customer_ref`-előtagja
   (`^[a-z][a-z0-9-]*$`). Az előtag bérlőn belül egyedi, és a wizard packet 1
   review (SHOULD #4) óta KÖTELEZŐ minden új regisztrációnál — `null` csak a
   wizardot megelőző, backfillelt klienseken marad.
2. **Scope-ok.** Zárt Domain-katalógus (`ServiceScope`). Az admin mindegyiket
   kiadhatja, kivéve a `catalog.write`-ot és a `reporting.read`-et, ezeket csak
   owner adhatja.
3. **Plan-engedélylista.** Kliensenként felsorolja, mely planeket (plan ID-k,
   UUID — SOHA nem kulcsok, lásd B1 lent) adhatja el vagy olvashatja az app. A
   `/v1` kikényszeríti; lista nélkül minden publikált plan elérhető. A lista
   minden tagja ellenőrzött: csak e bérlő valódi planjeinek az id-je lehet.
4. **Service client.** Létrejön a `service_clients` sor, `client_id`-vel, a
   választott scope-okkal, előtaggal, plan-listával és
   `credential_status = pending_ventsso` állapottal. A képernyő pontos
   ventSSO-teendőlistát ad. Local/testing környezetben egy kiszámolt, sehol el
   nem tárolt dev-tokenmintát is mutat — ez a minta azonban `pending_ventsso`
   állapotban ÖNMAGÁBAN nem hitelesít (pontosítás, 2026-10-01, PR #97
   review): a `DevServiceTokenVerifier` elutasít minden tokent, amíg a
   `credential_status` nem `active`, tehát a minta csak a 8. lépés owneri
   attesztálása UTÁN működik ténylegesen — előtte a próbaküldés és minden
   más `/v1` hívás is elutasítva marad, nem a dev-token hiányán, hanem ezen.
5. **Webhook-végpont.** `WebhookEndpoints::register(…, customerRefPrefix)`. Az
   előtag szűrő kötelezően a setup előtagja.
6. **Aláírókulcs, egyszer.** Az admin csak az ugyanabban a setupban létrehozott
   végpont első (v1) kulcsát láthatja, egyszer, auditálva. A rotációt és minden
   későbbi olvasást csak owner végezheti.
7. **Próba.** A `WebhookProbe` — `admin`-joggal védve, és minden hívás
   auditálva a végpont id-jével és az eredménnyel — szinkron küld egy
   helyesen és egy szándékosan rontottan aláírt `webhook.test` eseményt,
   AZONOS alakú törzzsel (nincs `"probe"` mező, csak egy korrelációs
   `nonce`), mindkét lábon `X-VentPay-Attempt: 1`-gyel. A helyesre 2xx, a
   rontottra 4xx kell. Ha a rontottra is 2xx jön, az **blokkoló**: a setup
   nem léphet tovább. 3xx/5xx vagy időtúllépés bármelyik lábon `failed`, nem
   `passed`. Rövidebb timeout-tal és bérlőnkénti ráta-korláttal fut, mint a
   valódi kézbesítés.
8. **`awaiting_ventsso` → `completed`.** Az owner attesztálja, hogy a
   ventSSO-kliens létrejött. Addig a setup nem `completed`, hogy egy félkész
   bekötés ne látsszon élesnek.

A megszakítás (`abandon`) kötelező indoklással jár, és ellentételező
lépésekkel zárul: `deactivate(endpoint)` és `ServiceClients::revoke`. Törlés
nincs. Az indoklás a setup saját során áll, az auditban csak hivatkozás marad
rá (#72) — és maga a sor sem örökké: tulajdonosi döntés, 2026-10-01, a
szöveget `ventpay.retention.integration_abandon_reason_days` (730 nap) után a
`ventpay:prune-integration-abandon-reasons` parancs kiüríti. A setup sora,
`abandoned_at`-ja és minden más mezője megmarad — csak az indoklás szövege
törlődik, a visszavonás ténye nem.

### Előtag-védelem

Az ügyfél létrehozásakor (`Customers::create`) a ventPay ellenőrzi, hogy az
`external_ref` előtagja a hívó kliens rögzített előtagja-e. Idegen előtagot
elutasít, így egy app nem hozhat létre ügyfelet egy másik app nevében. A
kliens előtag nélküli régi kliensei kézi backfillt igényelnek.

Tulajdonosi döntés, 2026-10-01 (packet 2 review): egy VISSZAVONT service
client felszabadítja az előtagját —
`service_clients_tenant_customer_ref_prefix_unique` immár `revoked_at is
null` mellett parciális —, így egy megszakított wizard-kísérlet után a
tenant újraindíthatja ugyanazzal az előtaggal. A `start()` ezt előre is
leellenőrzi (`ServiceClients::prefixIsLive()`), mielőtt a setup sora
egyáltalán létrejönne. A `client_id`-t ez NEM szabadítja fel — a visszavont
sor saját `client_id`-je örökre foglalt marad —, ezért a
`registerClient()` automatikusan `{client_id}-2`, `{client_id}-3`, …
alakú friss azonosítót próbál, ha a kért érték ütközik.

## Titkok

- A session flashben nem adjuk át a kulcsot (a session Redis), és az
  idempotencia-tárba sem kerülhet. A reveal válasza közvetlen, és
  `Cache-Control: no-store` fejlécet kap. A második hívás `already_revealed`
  409-et ad.
- A kulcs nem kerülhet logba, auditba, Inertia shared propsba vagy kivétel
  szövegébe.
- Frontenden a kulcs csak komponens-állapotban él.

## Modulhatár

Az `Integrations` modul a többi modulhoz csak Domain-szerződéseken át fér hozzá:

- Identity: `ServiceClients` és `ServiceScope` (új);
- Webhooks: `WebhookEndpoints` (a #101-gyel bővítve) és `WebhookProbe` (új);
- Catalog: `CatalogueBrowse`;
- Platform: a szokásos szerződések.

## Csomagok

0. A #101 előtag-szűrő mergelése.
1. Az Identity és a Webhooks szerződései:
   - `ServiceClients`, `ServiceScope`;
   - a `service_clients` bővítése (előtag, `credential_status`, plan-lista);
   - `WebhookProbe` és a `webhook.test` esemény;
   - az előtag-védelem a `create()`-ben;
   - a plan-engedélylista kikényszerítése a `/v1`-en.
2. Az `Integrations` modul: migrációk, állapotgép, audit, a `WIZARD_ENABLED`
   kapcsoló és útvonalak.
3. A képernyők (en/hu), az e2e teszt, valamint a CLAUDE.md §3/§6 és a spec
   §2.8/§23 frissítése.

## Kockázatok

- **Hamis biztonságérzet.** Ezt az `awaiting_ventsso` végállapot kezeli.
- **Előtag-ütközés régi klienseknél.** Kézi backfill kell.
- **A rontott aláírású próba egy naiv fogyasztónál riasztást válthat ki.** A
  `docs/webhook-consumers.md` kimondja.
