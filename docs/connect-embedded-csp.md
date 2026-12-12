# Connect beágyazott komponensek — a `client_bootstrap` és a CSP

Connect V5a (`v1.28.0`), ADR 0012 4., 5., 7., 14. (c)(h). Ez a dokumentum az, amit az
`@venture-co-group/sdk` böngészős komponensei (V5b) és a fogyasztó appok (Vemoa) a ventPaytől kapnak.
A `/v1` szolgáltatót nem nevez meg (7. tiltás); ami itt szolgáltató-specifikus, az az SDK belügye és a
fogyasztó app CSP-je — a fogyasztó app **kódjában** szolgáltató neve nincs.

## 1. A `client_bootstrap` blob (v1)

Base64url (padding nélkül) kódolt JSON. A `/v1` `format: opaque`-ként adja; csak az SDK bontja ki.

| Kulcs | Típus | Jelentés |
|---|---|---|
| `v` | `1` | Formátumverzió. Ismeretlen verziót az SDK elutasít, nem találgat. |
| `c` | string | Melyik komponens-glue töltse be: `stripe-connect` (Stripe Connect embedded components), `null` (Null driver: nincs komponens). |
| `s` | string | A rövid életű session titka. Bearer-jog: nem naplózható, nem tárolható, hibakövetőbe nem kerülhet. |
| `k` | string \| null | A szolgáltató publikus kulcsa (a `stripe-connect`-nek kell). |
| `e` | int | Lejárat, unix másodperc. |
| `l` | string, **opcionális** (V5a) | A komponens nyelve, kétbetűs kód (`en`, `hu`, `de`, `fr`, `it`, `es`, `ru`). Hiánya: a böngésző nyelve. |

Az `l` a v1-en belüli bővítés: a régi SDK figyelmen kívül hagyja. A ventPay saját dekódere:
`resources/js/onboarding/bootstrap.ts` (a szerveroldali párja: `App\Modules\Payments\Infrastructure\ClientBootstrap`).

**A titok frissítése.** Az embedded komponens lejáratkor új titkot kér (`fetchClientSecret`).
- *Beágyazott mód (`mode: embedded`)*: a fogyasztó app backendje új sessiont kér a
  `POST /v1/merchants/{merchant}/onboarding-sessions`-szel (új `Idempotency-Key`); a ventPay nem ad
  böngészőből hívható frissítő végpontot a beágyazott módhoz.
- *Hosztolt mód (`mode: hosted`)*: a ventPay oldala maga frissít (`POST /m/onboarding/session`,
  törzs `{"nonce": "…"}` → `{"client_bootstrap": "…"}`); a nonce oldalhoz kötött, 60 percig él, legfeljebb
  20 titkot ad, és a merchanthoz kötött (ADR 0012 14. (c)). Ez a ventPay belső végpontja, nem `/v1`.

**Komponensnevek** (`components`): `onboarding`, `management`, `notifications` — a glue fordítja a
szolgáltató saját elemeire (`stripe-connect`: `account-onboarding`, `account-management`,
`notification-banner`).

## 2. A CSP, amit a komponens megkövetel

A szolgáltató adaptere mondja meg (`ConnectGateway::embeddedComponentSources()`); a ventPay hosztolt
oldala (`/m/onboarding`, a POST után) **pontosan ezt** küldi, és csak ott (ADR 0012 7. kivétele) — **a saját
originjén**, `https://onboard.ventureco.app` (`VENTPAY_HOSTED_ONBOARDING_URL`; tulajdonosi döntés, 2026-12-12):
a `pay.ventureco.app` (admin, `/m/pay`, `/v1`) a `/m/onboarding`-ra 404-et ad, az onboarding-hoszt minden másra
404-et, és sütit nem állít. A CSP `'self'`-je így az onboarding-hoszt, nem a fizetési oldalaké.

### `stripe-connect`

Forrás: Stripe, „Get started with Connect embedded components — CSP and HTTP header requirements”
(docs.stripe.com/connect/get-started-connect-embedded-components, olvasva 2026-12-12).

| Direktíva | Érték |
|---|---|
| `script-src` | `https://connect-js.stripe.com` `https://js.stripe.com` |
| `frame-src` | `https://connect-js.stripe.com` `https://js.stripe.com` |
| `img-src` | `https://*.stripe.com` |
| `style-src` | `'sha256-0hAheEzaMe6uXIKV4EehS9pu1am1lj/KnnzrOYqckXk='` (az üres `<style>` elem hash-e; `'unsafe-inline'` mellett nem kell — és ha hash áll a direktívában, a böngésző az `'unsafe-inline'`-t figyelmen kívül hagyja) |
| betöltő | `https://connect-js.stripe.com/v1.0/connect.js` — mindig a szolgáltató originjéről, soha önhosztolva |

**HTTP-fejléc:** `Cross-Origin-Opener-Policy` legyen `unsafe-none` (vagy hiányozzon) azon az oldalon,
ahol a komponens fut: a `same-origin` megtöri a szolgáltató felugró ablakos bejelentkezését. A ventPay
web-tier Caddy-je ezért a COOP-ot csak alapértelmezésként (`?`) adja, és a `/m/onboarding` oldal
`unsafe-none`-t mond.

**WebView-ban nem fut** (a szolgáltató nem támogatja). Natív app: `mode: hosted`, és a `hosted_url`
rendszerböngészőben nyílik (iOS `ASWebAuthenticationSession`, Android Custom Tabs). A ventPay oldala
WebView-t felismerve a tokent nem költi el, és a rendszerböngészőt kéri.

### `null`

Nincs komponens és nincs külső origin: az oldal közli, hogy a teszt-driver nem jelenít meg űrlapot.

## 3. A ventPay hosztolt oldalának teljes CSP-je

A landing (GET, a token el nem költve): `default-src 'none'; style-src 'self'; font-src 'self';
img-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'` — szkript nincs.

A komponens oldala (POST, a token elköltve), `stripe-connect`-tel:

```
default-src 'none'; script-src 'self' https://connect-js.stripe.com https://js.stripe.com;
style-src 'self' 'sha256-0hAheEzaMe6uXIKV4EehS9pu1am1lj/KnnzrOYqckXk='; font-src 'self';
img-src 'self' https://*.stripe.com; frame-src https://connect-js.stripe.com https://js.stripe.com;
connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'
```

Mindkettőn: `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow`, `Cache-Control: no-store`,
süti és munkamenet nincs, harmadik feles követés nincs.
