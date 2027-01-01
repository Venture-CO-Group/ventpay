# Handoff — ventStudio és ventSign: tokenek a ventHub ügyfeleinél

**Ki írta:** a ventPay M6 zárási köre (2027-01-01) · **Kinek:** a ventStudio, a ventSign és a ventHub repó következő köre
**Állapot:** a ventPay oldala kész és tesztelt (`tests/Feature/Family/FamilyAppsAcceptanceTest.php`); az appok bekötése nem ebben a repóban van.

## Ki mit csinál

| Lépés | Ki | Hívás |
|---|---|---|
| Csomagok listája | ventHub | `GET /v1/token-packages?product_key=ventstudio` |
| Rendelés a mentett kártyára | ventHub | `POST /v1/token-orders` (`customer_ref`, `package_id`) |
| Egyenleg | az app | `GET /v1/tokens/balance?customer_ref=venthub:<org>&product=ventstudio` |
| Felhasználás | az app | `POST /v1/tokens/consume` |

A token a pénz beérkezésekor kerül a tárcába, nem a rendeléskor. Az árakat a ventPay adja, formázva is: az app ne számoljon.

## Felhasználás

```json
POST /v1/tokens/consume
Idempotency-Key: <kérésenként új>
{ "customer_ref": "venthub:org_1", "product": "ventstudio", "tokens": 20, "consumption_key": "ventstudio:generation_9f3a" }
```

- **A `consumption_key` az esemény neve, nem a kérésé.** Ugyanarra a generálásra vagy aláírásra minden újrapróbálás ugyanazt küldi; így nem fogy kétszer. Az app termékével kell kezdődnie, különben 422.
- **ventSign:** 1 elkészült aláírás = 1 token, aláírásonként egy hívás, aláírásonként külön kulccsal: `ventsign:<envelope>:<signer>`. Csak a borítékkal elnevezve a második aláíró nem fogyna.
- **ventStudio:** hogy egy generálás hány kredit, az app dönti el, és a `tokens` mezőben küldi.

| Válasz | `type` | Jelentés |
|---|---|---|
| 200 | | levonva; `balance_after` a maradék |
| 400 | `idempotency-key-required` | hiányzik az `Idempotency-Key` |
| 404 | `customer-not-found` | ismeretlen vevő |
| 404 | `token-wallet-not-found` | a vevő ehhez a termékhez még nem vett csomagot |
| 409 | `insufficient-tokens` | nincs elég token |
| 409 | `consumption-key-reused` | a kulcs már más fogyasztásé, vagy más `tokens` értékkel ment |
| 409 | `operation-in-progress` | ugyanez a kérés még fut: **próbáld újra**, nem elutasítás |
| 422 | `validation-failed`, `idempotency-key-reused` | hibás törzs, nem a termékkel kezdődő kulcs, vagy más törzs ugyanazzal a fejléccel |

A rendelés 201-et ad, vagy 202-t, ha adó-felülvizsgálatra vár.

A levonás ellenőrzi az egyenleget, ezért ne az egyenleg-lekérdezésre építs döntést.

## Jogosultság

A ventStudio a csomag korlátait a `GET /v1/entitlements?customer_ref=…` végponton olvassa. Ha egy vevőnek több appja van, a termékre szűkített lekérdezés (`&product=`) kell hozzá: az a #206 PR-ban van, és a beolvasztása előtt a több-appos vevőt ne kösd be.

## Bekötés

A kliens felvétele: HUMAN-QUEUE #192. A csomagok létrehozása: #193.
