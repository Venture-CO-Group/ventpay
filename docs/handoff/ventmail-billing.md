# Handoff — ventMail: előfizetés-kezelés a ventPay-jel

**Ki írta:** a ventPay deploy-test-mode köre (2026-10-12) · **Kinek:** a ventMail repó következő köre
**Állapot:** csak handoff — a ventMail v1.1 párhuzamosan fejlődik (`feat/v1.1`), ez a kör nem nyúlt hozzá.

## Ami a ventMail-ben már megvan

- `App\Modules\Billing\Contracts\VentPayClient` (`remainingSendQuota`, `hasEntitlement`,
  `isPeriodSettled`) és a `FakeVentPayClient`, ami mindent engedélyez és mindent rendezettnek lát.
- `Billing\Enums\Feature`: `journeys`, `custom_domain`, `dedicated_ip`, `inbound_routes`,
  `validation_bulk`; `UsageDimension`: `sends_counter`, `contacts_peak`, … ; `EnsureEntitlement`
  middleware (402); a PreSendGate 4. kapuja.

## Amit a ventPay ad (teszt módban él: `https://pay.ventureco.app`)

- **Katalógus:** a `ventmail` bérlőn `TEST · Free`, `TEST · Pro`, `TEST · Business`
  (plan kulcsok: `test-free`, `test-pro`, `test-business`), havi ár devizánként külön (HUF / EUR / USD,
  átváltás nélkül), a ventMail saját kulcsaival: `sends_counter` (1 000 / 50 000 / 250 000),
  `journeys`, `custom_domain`, `inbound_routes`, `validation_bulk` (Pro-tól, korlátlan), `dedicated_ip`
  (csak Business). **Korlát `null` = korlátlan, `0` = nincs a csomagban.** A valódi árak: ventPay
  HUMAN-QUEUE #112.
- **Jogosultság:** `GET /v1/entitlements?customer_ref=ventmail:ws_<workspace_id>` (service token,
  `entitlements.read`), ETag/304, `valid_until`; és az aláírt `entitlement.changed` webhook.
- **Események:** `subscription.created/changed/canceled`, `payment.succeeded/failed`,
  `entitlement.changed`, `billing_document.finalized`; a nevek leképezése a ventPay
  `docs/webhook-consumers.md` 3.0.6 szerint.

## Checkout (v1.2.0 óta él)

- `POST /v1/checkout-sessions` (scope `checkout.write`, `Idempotency-Key` kötelező): `customer_ref`
  (`ventmail:ws_<id>`), `plan_version_id`, `currency`, `success_url`, `cancel_url` (https), új vevőnél
  `customer.name` (+ `customer.email`), és a `billing.billing_address` a ventSSO `venture:billing`
  claimjéből, ha a felhasználó megosztotta. Céges vevőnél (v1.3.0 óta) a `venture:company` claimekből
  `billing.company_name`, `billing.tax_number`, `billing.eu_vat_number` — a vevő ekkor a cég nevén jön
  létre, és a számla a cég adószámára szól; cégnév adószám nélkül → `billing_missing: ["tax_number"]`. Válasz: `url` (ide irányítsd a felhasználót — csak egyszer
  jön vissza), `subscription_id`, `subscription_state: incomplete`, `billing_missing`. A Stripe oldal a
  kártyát menti; a megerősítéskor az előfizetés `active` lesz, és jön a
  `subscription.changed` + `entitlement.changed` webhook. **Előre fizetés (v1.3.0):** az első hónap díját
  a ventPay rögtön az aktiválás után terheli, a továbbiakat minden hónap első napján; sikertelen
  terhelésnél `payment.failed` / `dunning.started` jön — ezt a felhasználónak jelezni kell. Futó előfizetés mellé 409
  `subscription-already-held` — csomagváltás: `/v1/subscriptions/{id}/change`.
- `POST /v1/billing-portal-sessions` (`customer_ref`, `return_url`): a Stripe kártyacsere-oldala.

## Ami még NINCS a ventPay-ben — és mi következik belőle

1. ~~B2B számlázási adatok a checkout kérésben~~ — v1.3.0 óta átmennek (lásd fent).
2. **Szolgáltatás-token** (client_credentials): a ventPay ellenőrzője még fejlesztői, a ventSSO nem ad
   `client_credentials`-t. A `/v1/entitlements` pull ezért élesben ma nem hitelesíthető; a push
   (aláírt webhook) igen.

## Lépcsők

1. **Most:** `VentPayHttpClient implements VentPayClient` config-kapcsoló mögött
   (`VENTPAY_DRIVER=fake|http`, alapértelmezés fake). Webhook-fogadó a ventPay eseményeire
   (aláírás, deduplikáció), ami egy helyi `workspace_entitlements` pillanatképet frissít; a
   `hasEntitlement` / `remainingSendQuota` ebből olvas. A `remainingSendQuota` = a csomag
   `sends_counter` korlátja − a periódus fogyása (a ventMail saját mérése); `null` korlát = nincs
   kvótakapu.
2. **Checkout után:** csomagválasztó oldal (a ventPay katalógusából, a ventPay által formázott
   árakkal — a ventMail pénzt nem számol), "Előfizetek" → a ventPay checkout-session URL-jére irányít,
   vissza a ventMail-be; Customer Portal link a kártyacseréhez.
3. **Client_credentials után:** pull a `/v1/entitlements`-ről, a webhook csak érvénytelenít.

Az `isPeriodSettled` a ventPay `subscription.status`-ából és a `billing_document` állapotából jön; amíg
a ventPay nem szolgáltatja (pull nélkül), a fake viselkedése marad (rendezett) — senkit nem
függesztünk fel olyan tartozásért, amiről nem tudunk.

---

## Kész prompt a ventMail repóhoz

```
Feladat: ventMail — előfizetés-kezelés a ventPay-jel, 1. lépcső. Olvasd el a ventPay repó
docs/handoff/ventmail-billing.md fájlját; az a forrás. A v1.1 munkát ne zavard: külön branch
(feat/ventpay-billing) a v1.1 merge-e után, vagy a tulajdonos döntése szerint.

1. VentPayHttpClient implements Billing\Contracts\VentPayClient, VENTPAY_DRIVER=fake|http
   kapcsolóval (alapértelmezés fake). Kártyaadat, árszámítás nincs.
2. Webhook-fogadó a ventPay eseményeire: X-VentPay-Signature (t=…,v1=hmac_sha256) ellenőrzés,
   300 s tolerancia, X-VentPay-Event-Id deduplikáció; customer_ref `ventmail:ws_<id>`; más
   előtag eldobva. entitlement.changed → workspace_entitlements pillanatkép (plan, features,
   access, valid_until, etag), auditálva.
3. hasEntitlement: a Feature enum kulcsai; korlát null = korlátlan, 0 = nincs; access=read_only
   → csak olvasás (a PreSendGate a marketing-küldést tiltja, a tranzakciósat nem).
   remainingSendQuota: sends_counter − a periódus fogyása; null = nincs kvótakapu.
4. A csomag-képernyő: a jelenlegi csomag és jogosultság; "Előfizetek" → POST /v1/checkout-sessions,
   majd átirányítás a visszakapott url-re; "Kártyacsere" → POST /v1/billing-portal-sessions.
5. Tesztek: aláírás, deduplikáció, leképezés (null/0/szám), read_only, a kapcsoló, a fake
   változatlan viselkedése.
Más repóhoz nem nyúlsz. PR, a ventMail kapuival.
```
