# ADR 0007 — Publikus tokenes oldalak (kártyafrissítő link, bizonylatoldal)

**Állapot:** Elfogadva (2026-10-14) — megvalósítás: M7 BACKLOG (U11)
**Kapcsolódó:** `docs/plans/ui-v2.md` D1, D7, D10; prompt §2.5; HUMAN-QUEUE #119, #130; ADR 0004
**Érinti:** Platform, Payments, Billing, Invoicing, Dunning, Admin

## Kontextus

Két ügyféloldali felületre van szükség, bejelentkezés nélkül, e-mailből elérhetően: a
lejárt vagy elutasított kártya cseréje (P3) és a bizonylat megtekintése (P5). A meglévő
`/v1/billing-portal-sessions` (Stripe Customer Portal) ehhez nem elég: a fogyasztó app
sessionjéből indul, rövid életű, és nem a merchant arculatát viseli. A D7 a helyet eldöntötte:
a `pay.ventureco.app` aloldalai, `/p/card/{token}` és `/p/invoice/{token}` (HUMAN-QUEUE #130).
Ez felülírja a prompt „csak `ventpay.app`" megfogalmazását.

## Döntés

**Token** (`Platform\Domain\OpaqueToken`):
- 32 bájt CSPRNG-ből (256 bit, ≥ 128 bit), base64url; semmilyen azonosítóból nem
  származtatható;
- az adatbázisban csak a SHA-256 hash-e él; a nyers token **egyszer**, a létrehozáskor látható;
- visszavonható;
- következmény: egy meglévő link nem mutatható meg újra — új linket kell kérni, ami a régit
  visszavonja.

**Feloldás tenant nélkül.** A publikus kéréshez nincs kötött tenant, az RLS tehát mindent
elrejtene. Ezért kell egy nem tenant-scoped útvonal-index, `public_link_routes`
(`token_hash` PK, `kind`, `tenant_id`, `livemode`). Grant: `select` és `insert`. A
szerződéses teszt kifejezett kivételként kezeli, ahogy a `gateway_events`-et. A feloldás után
a kérés `TenantContext`-tel (tenant és mód) fut tovább, és a modul saját, RLS alatti táblája
dönt az állapotról.

**Kártyafrissítő link** (`/p/card/{token}`):
- ügyfélhez és előfizetéshez kötött; 72 óra után lejár; egyszer használható — az első sikeres
  kártyacserével elhasználódik;
- előfizetésenként egy aktív link lehet; új link a régit visszavonja;
- az oldalon a merchant neve, az érintett előfizetés és — dunning esetén — az esedékes
  összeg látszik;
- a gomb Stripe Checkout **setup módú** sessiont nyit (a #119-ben megépült képesség;
  átirányítás, beágyazott Elements nem — az SAQ A-EP volna). Az idempotencia-kulcs a link
  azonosítójából származik, nem véletlenszám;
- **a megerősítés a laphoz kötött:** a setup session azonosítója a linken tárolódik
  (`setup_session_id`); a visszakérdezett objektum customere és módja egyeznie kell a link
  `gateway_customer`-ével és módjával — különben semmi nem kapcsolódik, a link marad;
- **a nyers token harmadik félhez vagy böngészőállapotba nem kerül:** nincs a Checkout
  `success_url` / `cancel_url` címben, nincs Inertia page propként (`history.state`), nincs
  e-mail tárgyában;
- **a kártyaadat kizárólag a PSP oldalán van, a ventPay oldalán nincs Stripe.js — a SAQ-A
  változatlan**;
- a megerősítés: webhook triggerként, majd visszakérdezés (4. tiltás) → fizetési mód és
  mandátum, a link elhasználva, a Dunning újrapróbálhat. A kártya márkája, utolsó négy
  számjegye és lejárata (D1) a PSP **visszakérdezett objektumából** tárolható — a bejövő
  `gateway_events` payloadból redaktált, a ventPay saját kimenő webhook-eseményeibe
  (`webhook_deliveries`) nem kerül; a `/v1` válasz additív mezőként tartalmazhatja.

**Bizonylatoldal** (`/p/invoice/{token}`):
- 90 napig érvényes a link kiadásától (D13, a nyitott kérdések 1. pontja), visszavonható; a lejárt link 404, mint a visszavont;
- minimális adat: kiállító, bizonylatszám, kiállítás és esedékesség dátuma, tételek nettó /
  adó / bruttó bontásban, státusz, és a fiskális PDF letöltése;
- e-mail-cím, fizetési mód és cím nem jelenik meg az oldalon (ami a jogi bizonylaton
  szerepel, az a PDF-ben van);
- teszt módban „TESZT" sáv.

**Mindkét oldalra érvényes:**
- fejlécek: `X-Robots-Tag: noindex, nofollow` és meta robots; `Referrer-Policy: no-referrer`
  (a token az útvonalban van); `Cache-Control: no-store`; szigorú CSP, harmadik féltől
  származó szkript nincs;
- **naplóredakció:** a Caddy access log, a Laravel kérésnapló és a fejlesztői napló (U12) a
  `/p/{kind}/{token}` útvonalat `/p/{kind}/[redacted]`-ként írja — a minta az al-útvonalakat
  is lefedi (például `/p/invoice/{token}/pdf`);
- rate limit tokenenként és kliensenként; a Redis-kulcs az IP HMAC-je, TTL-lel — nyers IP
  nincs (12. tiltás);
- ismeretlen **vagy visszavont** token → 404 (a kettő nem különböztethető meg); lejárt vagy elhasznált → 410 barátságos „kérj új linket" oldallal;
- arculat: kizárólag `@venture-co-group/design` tokenek és `@venture-co-group/ui`
  komponensek; a merchant logója a ventVaultból jön (`TODO: ventVault`, addig név).

**Audit:** létrehozás, visszavonás és felhasználás auditálódik; a megnyitás csak számláló.

## Modulhatárok

- **Platform:** `OpaqueToken` (Domain), `PublicLinkRoutes` szerződés és tábla.
- **Payments:** `card_update_links`, a `/p/card` Http-rétege, setup-session a meglévő
  adapteren át.
- **Billing:** `document_links`, a `/p/invoice` Http-rétege; a fiskális PDF az `Invoicing`
  Domain Query-jén át jön.
- **Dunning és Admin:** linket a Domain-szerződésen át kérnek.

## Adatmodell

- **`public_link_routes`:** lásd fent; nem tenant-scoped.
- **`card_update_links`** (mód-scoped):
  - `id`, `tenant_id`, `livemode`, `customer_id`, `subscription_id`, `token_hash` (unique);
  - `expires_at`, `used_at`, `revoked_at`, `revoked_by_sub`, `created_by`, `open_count`,
    `last_opened_at`, `setup_session_id`, `gateway_customer_id`;
  - az elhasználás atomikus: `update … set used_at = now() where id = ? and used_at is null`
    (egy sor érintett = nyertél);
  - részleges unique az aktív linkre: `(subscription_id) where used_at is null and revoked_at is null`;
  - összetett FK `(tenant_id, livemode, …)` az ADR 0004 szerint.
- **`document_links`** (mód-scoped): `billing_document_id`, `customer_id` (a GDPR-visszavonáshoz),
  `token_hash`, `expires_at` (**nem** nullable: 90 nap a link kiadásától, D13), `revoked_at`, `revoked_by_sub`,
  `revoke_reason` (kód, nem szabad szöveg), `open_count`, `last_opened_at`; részleges unique a nem visszavont linkre
  `(billing_document_id) where revoked_at is null` (az új kiadás a régit — a lejártat is — visszavonja).
  *(M7.7, `v1.39.0`: megépült; a 90 napot a link kiadásától számoljuk — HUMAN-QUEUE #177.)*

## Integrációk

- **ventMail:** a link kiküldése `log + TODO: ventMail`, a sablonkulcsokra várva
  (HUMAN-QUEUE #127). Addig az admin a létrehozáskor kimásolhatja a linket.
- **ventVault:** a PDF és a logó helyi diszken, `TODO: ventVault`.
- **Stripe:** csak a meglévő Checkout setup-képesség; PSP-specifikus mező nem kerül a
  publikus API-ba (7. tiltás).

## Következmények

- A D1 (a lejárat tárolható) később proaktív, lejárat előtti linket tesz lehetővé — ez
  backlog, nem része ennek az ADR-nek.
- Az e-mail egyszer kapja meg a nyers tokent; elvesztése új linket jelent.
- **GDPR:** az ügyfél törlése (`forget-customer`) és a tenant offboarding visszavonja az
  ügyfél `card_update_links` és `document_links` sorait.

## Kockázatok

- **Továbbított e-mail:** a bizonylatoldal adatminimalizálása és a visszavonhatóság kezeli.
- **Token a böngészőelőzményben és a logokban:** a redakció és a `no-referrer` kezeli; a
  Caddy-konfiguráció külön review-t kap.
- **Más kártyája kerül a linkkel az előfizetésre:** alacsony kár (ő fizet), és a felhasználás
  auditált.

## Nyitott kérdések (a tulajdonos dönti el)

1. ~~Legyen-e alapértelmezett lejárat a bizonylatlinkre?~~ **Eldőlt (tulajdonos, 2026-10-14):
   igen, 90 nap** a kiállítástól; utána a link 404 (mint a visszavont), és új link kérhető.
2. Legyen-e `/v1`-végpont kártyafrissítő link kérésére a fogyasztó appoknak?
3. A publikus oldal nyelve: a számlázási profil nyelvéből, vagy választható?

## Mérlegelt alternatívák

- **Aláírt URL (HMAC az azonosítókból és a lejáratból):** állapot nélkül nem vonható vissza,
  és azonosítókból származik. Elvetve.
- **Csak a Stripe Customer Portal:** Stripe-arculatú, session-függő, e-mailből nem használható.
  Kiegészítő marad.
- **Beágyazott Stripe Elements a saját oldalon:** a SAQ-A-t SAQ A-EP felé tolná. Elvetve.
- **ventHub-hosztolás:** a D7 lezárta.
