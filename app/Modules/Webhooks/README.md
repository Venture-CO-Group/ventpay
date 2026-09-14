# Webhooks modul

**Felelősség:** lásd `docs/ventpay-specifikacio.md` 5. fejezet.

## Határok

- Kifelé csak `Domain/Contracts` interfészen, domain eventen vagy Query objektumon keresztül.
- Más modul `Application` vagy `Infrastructure` névtere **nem importálható**.
- A `Domain` réteg semmit nem importál kifelé.

## Rétegek

```
Http → Application → Domain ← Infrastructure
```

## Amit ez a modul soha nem tesz

- e-mailt küld (ventMail) · fájlt tárol (ventVault) · identitást kezel (ventSSO)
- floattal számol pénzt
- idempotencia-kulcs nélkül állapotot ír

## Bejövő események (spec 12.5)

A négy lépés sorrendje maga a szabály, és mindegyik azért van ott, ahol:

```
aláírás  →  nyers tárolás  →  azonnali 200  →  aszinkron feldolgozás
   │             │                 │                    │
   │             │                 │                    └─ VISSZAKÉRDEZÉS a
   │             │                 │                       szolgáltatóhoz; a
   │             │                 │                       válasz az igaz
   │             │                 └─ lassú kezelő = a szolgáltató újrapróbál,
   │             │                    majd letiltja a végpontot
   │             └─ az aláírás EZEKRE a bájtokra szól; egy újraszerializált
   │                másolat már nem ellenőrizhető
   └─ hitelesítetlen hívó ne tudjon velünk tároltatni semmit
```

**A payload sosem adatforrás.** A `RoutingEventProcessor` három dolgot dönt el —
miről szól az esemény, kié az objektum, és nem alkalmaztunk-e már újabbat —,
aztán átadja. Hogy mi IGAZ az objektumról, azt a `Payments` kérdezi meg a
szolgáltatótól.

| Tábla | Mi | Jog |
|---|---|---|
| `gateway_events` | a szolgáltató szó szerinti üzenete | `select, insert` — append-only |
| `gateway_event_processing` | a munkaállapot mellette | `select, insert, update` |

Egyik sem bérlőre szűrt: egy webhook nem tudja megmondani, kié — a bérlőt a
`gateway_object_owners` (Payments) adja vissza a hivatkozásból.

## Holtlevél

Kimerült újrapróbálkozás után az esemény `failed`, a nyers törzzsel együtt.
Újrajátszás: `php artisan ventpay:replay-gateway-events [--event=<id>]`. Az
újrajátszás nem az eseményt hiszi el, hanem újra kérdez — ezért nem számít,
mennyi idő telt el.
