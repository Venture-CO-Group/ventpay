# Handoff — ventSSO: `VentPayEntitlementProvider`

**Ki írta:** a ventPay deploy-test-mode köre (2026-10-12) · **Kinek:** a ventSSO repó következő köre
**Állapot:** csak handoff. A ventSSO alapágában (`master`) még nincs `EntitlementProvider`: a v1.3 a
`feat/v1.3` ágon fejlődik (`app/Entitlements/EntitlementProvider.php`, `StaticEntitlementProvider`,
`organization_entitlements`, `/oauth/entitlements`, `organization.entitlements.changed`). A ventSSO
repóhoz ez a kör nem nyúlt.

## Mit ad a ventPay (élő, teszt módban: `https://pay.ventureco.app`)

| | |
|---|---|
| Pull | `GET /v1/entitlements?customer_ref=<ref>` — service token, scope `entitlements.read`. Válasz: `plan` (kulcs vagy null), `status`, `features` (kulcs → korlát; **`null` = korlátlan, `0` = nincs a csomagban**), `access` (`full` / `read_only` / `revoked`), `valid_until`, `etag`; `If-None-Match` → 304. |
| Push | Aláírt webhook (`X-VentPay-Signature: t=…,v1=hex(hmac_sha256(t.'.'.body))`, `X-VentPay-Event-Id`): `entitlement.changed`, `subscription.created/changed/canceled`, a végén `customer_ref`-fel. Fogyasztói leírás: `docs/webhook-consumers.md` (3.0.3, 3.0.6). |
| Ügyfél-hivatkozás | A ventPay `customers.external_ref`-je a fogyasztó app saját azonosítója, app-előtaggal. Javasolt a ventSSO-nak: `ventsso:org_<organization_id>`. |

## Egy valódi akadály — a pull ma nem működik élesben

A ventPay szolgáltatás-token ellenőrzője még fejlesztői (aláírás nélküli, éles környezetben megtagad),
és a ventSSO `grant_types_supported` listájában nincs `client_credentials` (ventPay F4b, HUMAN-QUEUE #100
környéke). Amíg ez nincs meg, **a ventSSO nem tud hitelesen kérdezni a ventPay-től**.

Ezért két lépcső:

1. **Most (push):** a ventSSO fogad egy ventPay-webhookot (`POST /webhooks/ventpay`), ellenőrzi az
   aláírást (HMAC, 300 s időbélyeg-tolerancia, `X-VentPay-Event-Id` deduplikáció), és az
   `entitlement.changed` alapján **ugyanabba** az `organization_entitlements` táblába ír, amiből a
   `StaticEntitlementProvider` olvas — `source = ventpay` jelöléssel, hogy a konzol kézi szerkesztése
   ne írja felül csendben (vagy fordítva: a kézi felülírás nyerjen, auditálva). A payload itt
   kivételesen adatforrás, mert a ventPay a saját, aláírt állítását küldi, és visszakérdezni nincs mivel;
   ezt a kódban és a tesztben ki kell mondani.
2. **Később (pull):** amikor a ventSSO ad `client_credentials`-t és a ventPay ellenőrzi az RS256
   szolgáltatás-tokent, a `VentPayEntitlementProvider::forOrganization()` a `/v1/entitlements`-et
   kérdezi (ETag-cache, `valid_until`-ig), és a webhook csak érvénytelenítő trigger.

## Leképezés

| ventPay `/v1/entitlements` | ventSSO `forOrganization()` |
|---|---|
| `plan` | `plan` (null → nincs entitlement → `null` visszatérés) |
| `features` ahol a korlát `null` vagy > 0 | `features` (lista) |
| `features` számmal (> 0) | `limits` (kulcs → szám) |
| `features` `0`-val | se nem feature, se nem limit |
| `access = read_only` | `features` üres marad, `plan` megmarad — a ventSSO ne vegye el a belépést, csak a funkciókat |
| `access = revoked` | `null` |

A `client_id` → ventPay-bérlő megfeleltetés: a ventMail a ventPay `ventmail` bérlője (teszt módban a
`TEST · Free / Pro / Business` csomagokkal).

---

## Kész prompt a ventSSO repóhoz

```
Feladat: ventSSO — VentPayEntitlementProvider (v1.3 utáni kör). Olvasd el a ventPay repó
docs/handoff/ventsso-entitlements.md fájlját; az a forrás.

Előfeltétel: a v1.3 (EntitlementProvider, organization_entitlements, /oauth/entitlements,
organization.entitlements.changed) bent van a master-ben. Ha nincs, állj meg és jelezd.

1. Push-ág (most): POST /webhooks/ventpay — HMAC-SHA256 aláírás-ellenőrzés a ventPay
   X-VentPay-Signature formátuma szerint (t=…,v1=…), 300 s tolerancia, X-VentPay-Event-Id
   deduplikáció (unique index), csak az entitlement.changed és subscription.* típusok.
   A customer_ref `ventsso:org_<id>` alakú; más előtagot eldobsz (200, nem feldolgozva).
   Az entitlementet az organization_entitlements-be írod source=ventpay jelöléssel, auditálva,
   és kiváltod az organization.entitlements.changed webhookot. A webhook-titok csak env-ből.
2. VentPayEntitlementProvider implements EntitlementProvider: ma a táblából olvas (mint a
   Static), a ventpay-forrású sorokat preferálva; a kötés config-kapcsolóval
   (ENTITLEMENTS_PROVIDER=static|ventpay), alapértelmezés static.
3. Pull-ág előkészítése: interfész a ventPay /v1/entitlements kliensre (ETag, 304,
   valid_until), Null és fake implementációval; élesben csak client_credentials után.
4. Tesztek: aláírás (jó, rossz, lejárt, ismételt event id), leképezés (null korlát = feature,
   szám = limit, 0 = semmi, read_only, revoked), a kézi konzol-felülírás és a ventPay-forrás
   ütközése, a kapcsoló.
Branch: feat/ventpay-entitlements, PR draft-ként, merge nélkül. Más repóhoz nem nyúlsz.
```
