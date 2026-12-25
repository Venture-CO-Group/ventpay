# PLAN — Connect-orchestráció a Vemoa szolgáltatóinak + a `vemoa` bérlő vissza Stripe-ra

**Állapot:** V0, jóváhagyásra vár (2026-12-11) · **Döntés-dokumentum:** `docs/adr/0012-connect-orchestracio.md` ·
**Szerződés-tervezet:** `docs/openapi/drafts/ventpay-v1-connect.yaml` · **Kiindulás:** `v1.23.1` (`origin/master`
`a52722ff`) · **Ágak:** `feat/m6-connect-<packet>`

## 1. Cél egy mondatban

A Vemoa szolgáltatói (fodrász, kozmetikus) a saját Stripe-fiókjukba kapják a vendégeik pénzét, direct charge-dzsal.
A ventPay a fiókot, az onboarding-sessiont, a terhelést, a webhookot, az állapotot és a vendégnek szóló számlát
orchestrálja, pénz nélkül, KYC nélkül és kártyaadat nélkül. Mellette a `vemoa` bérlő saját előfizetése visszatér
Stripe-ra (V1).

## 2. Döntési tábla

| # | Kérdés | Állás | Hol |
|---|---|---|---|
| D1 | Proxy vagy fizetési intézmény | **eldöntve:** proxy, direct charge, `FACILITATOR_LIVE` marad `false` | prompt 0.1, ADR 0012 2. |
| D2 | KYC | **eldöntve:** a Stripe embedded onboardingja végzi | prompt 0.2, ADR 0012 4. |
| D3 | `vemoa` előfizetés-gateway | **eldöntve:** vissza Stripe-ra, az Elavon kód marad | prompt 0.3, V1 |
| D4 | Felelősség | **eldöntve:** `requirement_collection=stripe`, `losses.payments=stripe`, `fees.payer=account` | prompt 0.5, ADR 0012 3.1 |
| D5 | Express vagy full Dashboard | **eldöntve (2026-12-11): full** | ADR 0012 3.3, **HUMAN-QUEUE #147** |
| D6 | Accounts v1 `controller` vagy v2 | **eldöntve (2026-12-11): v1** (a meglévő csővezeték, snapshot események) | ADR 0012 3.2, **#147** |
| D7 | A 7. tiltás: Connect.js a böngészőben | **eldöntve (2026-12-11): (A)** átlátszatlan `client_bootstrap` (a szolgáltató a blob fejlécében, PSP-név a `/v1`-ben sehol — eltérés a prompt `provider_component` mezőjétől, contract-guard); alternatíva (B): csak hosztolt oldal | ADR 0012 5., **#149** |
| D8 | Fizetőfelület | **eldöntve (2026-12-11):** Stripe Checkout a merchant fiókján (SAQ A marad); beágyazott Payment Element csak QSA-döntéssel | ADR 0012 7., **#154** |
| D9 | Könyvvitel | **eldöntve (prompt):** a merchant forgalma nincs a főkönyvben; csak a platformdíj, jóváhagyott soron, addig 0 | ADR 0012 6., **#153** |
| D10 | Vendégszámla | **eldöntve:** merchantonkénti Számlázz.hu-kulcs, `INVOICING_MERCHANT_LIVE`; életciklus a könyvelőig kapu | ADR 0012 8., **#152**, **#155** |
| D11 | Kulcstárolás (V7) | **eldöntve (2026-12-11): (2), Laravel `Encrypter` külön kulccsal** — **saját kripto nincs** (gazda: `@venture/crypto-core`/`@venture/kms`). (1) várunk a kms-re, vagy (2) átmeneti kivétel: a repóban már használt Laravel `Encrypter` külön kulccsal (`VENTPAY_MERCHANT_SECRETS_KEY`) | ADR 0012 8., **#155 (a)** |
| D12 | `refund_application_fee` | **javaslat:** `true` (a díj arányosan visszamegy) | ADR 0012 2., **#153 (d)** |
| D13 | Új merchant-állapot | **javaslat:** `disconnected` (a full Dashboarddal a merchant leválaszthatja a fiókot) | ADR 0012 3.4 (b) |

## 3. Stripe-ellenőrzés — minden állítás forrása

A tények a hivatalos dokumentációból valók (lekérve 2026-12-11). A ✅ szó szerinti forrást jelent, a ⚠️ nem igazoltat:
ezt a V3 sandbox-próbája rögzíti.

### 3.1 Fiók-konfiguráció

| Állítás | | Forrás |
|---|---|---|
| v1 `controller`: `requirement_collection`, `losses.payments`, `fees.payer`, `stripe_dashboard.type`; controller nélkül a default = Standard (full, stripe, stripe, account) | ✅ | [migrate-to-controller-properties](https://docs.stripe.com/connect/migrate-to-controller-properties), [api/accounts/create](https://docs.stripe.com/api/accounts/create) |
| A `stripe_dashboard.type` utólag nem változtatható; a v2 `defaults.responsibilities` sem | ✅ | [migrate-to-controller-properties](https://docs.stripe.com/connect/migrate-to-controller-properties), [api/v2/core/accounts/create](https://docs.stripe.com/api/v2/core/accounts/create) |
| Express + `losses.payments=stripe` + `fees.payer=account` csak a `2026-11-18.endive`-től | ✅ | [changelog v1](https://docs.stripe.com/changelog/endive/2026-11-18/express-accounts-v1-stripe-owned-pricing-negative-balance-liability), [changelog v2](https://docs.stripe.com/changelog/endive/2026-11-18/express-accounts-v2-stripe-owned-pricing-negative-balance-liability) |
| A díjbeállítás csak direct charge-ra vonatkozik | ✅ | ugyanott |
| Direct charge: Dashboard „Full, Custom/Embedded, Express”, negatív egyenleg: Stripe | ✅ | [integration-recommendations](https://docs.stripe.com/connect/integration-recommendations) |
| Express + direct charge: „the fee behavior … varies between Stripe features”; full Dashboard nélkül nincs saját Radar-szabály | ✅ | ugyanott |
| Managed Risk automatikus Stripe-felelősségnél; listaárnál díjmentes, egyedi árnál felár | ✅ | [managed-risk](https://docs.stripe.com/connect/risk-management/managed-risk) |
| Stripe-felelős platform nem függesztheti fel a fizetést vagy a kifizetést; nincs Treasury és Issuing | ✅ | [risk-management](https://docs.stripe.com/connect/risk-management) |
| Stripe-felelősségnél kötelező az onboarding-, a fiókkezelő és az értesítő-sáv komponens | ✅ | [design-an-integration](https://docs.stripe.com/connect/design-an-integration) |
| Express: belépés platform-linkkel (`POST /v1/accounts/:id/login_links`) vagy `connect.stripe.com/express_login` SMS-/e-mail-kóddal; full: `dashboard.stripe.com` közvetlenül | ✅ | [express-dashboard](https://docs.stripe.com/connect/express-dashboard), [api/accounts/login_link](https://docs.stripe.com/api/accounts/login_link), [design-an-integration](https://docs.stripe.com/connect/design-an-integration) |
| Express + Stripe-felelősség: a fizetések megtekintése, a visszatérítés és a vitakezelés nem kapcsolható ki | ✅ | [customize-express-dashboard](https://docs.stripe.com/connect/customize-express-dashboard) |
| Accounts v2: `dashboard`, `defaults.responsibilities.fees_collector` / `losses_collector`, `configuration.merchant` | ✅ | [accounts-v2](https://docs.stripe.com/connect/accounts-v2), [connected-account-configuration](https://docs.stripe.com/connect/accounts-v2/connected-account-configuration) |
| A v2 fiók-azonosító v1 végponton is használható | ✅ (általános állítás) / ⚠️ direct charge-példa nincs | [accounts-v2](https://docs.stripe.com/connect/accounts-v2) |
| Accounts v2 GA-státusz; `accounts_v2_access_blocked` | ⚠️ státusz nem megállapítható | [account-creation](https://docs.stripe.com/connect/accounts-v2/account-creation), [api/v2/core/accounts/create](https://docs.stripe.com/api/v2/core/accounts/create) |
| v1 előtöltő mezők: `country`, `email`, `business_type` (`company`, `individual`, `non_profit`, `government_entity`), `company[name/tax_id/vat_id/phone/address]`, `individual[…]`, `business_profile[url/mcc/name/product_description]`, `default_currency`, `capabilities[card_payments][requested]`, `metadata` | ✅ | [api/accounts/create](https://docs.stripe.com/api/accounts/create) |
| A `transfers` képesség kell-e a `card_payments` mellé | ⚠️ a doksi nem követeli; sandbox dönt | ugyanott |
| Magyarország mint connected-account ország, HUF-elszámolás | ⚠️ (a country-support 404) | [currencies](https://docs.stripe.com/currencies): HUF kifizetésnél nulla tizedes, minimum 175,00 HUF |

### 3.2 Onboarding és beágyazott komponensek

| Állítás | | Forrás |
|---|---|---|
| `POST /v1/account_sessions`: `account`, `components[account_onboarding\|account_management\|notification_banner][enabled]`, `features[external_account_collection]`, `features[disable_stripe_user_authentication]` | ✅ | [api/account_sessions/create](https://docs.stripe.com/api/account_sessions/create) |
| A `client_secret` egyszer használható, hamar lejár; a Connect.js lejáratkor `fetchClientSecret`-tel kér újat | ✅ | [get-started-connect-embedded-components](https://docs.stripe.com/connect/get-started-connect-embedded-components?platform=web) |
| `@stripe/connect-js`, `loadConnectAndInitialize({ publishableKey, fetchClientSecret, appearance, locale })`, `hu-HU` locale | ✅ | ugyanott |
| Platformkulcs a `publishableKey`-ben | ⚠️ következtetés (a fiókot a `client_secret` jelöli ki) | ugyanott |
| Az azonosítás kötelező Stripe-felelős követelménygyűjtésnél, a Stripe saját ablakában, nem szüntethető meg | ✅ | ugyanott, [account-management](https://docs.stripe.com/connect/supported-embedded-components/account-management) |
| `disable_stripe_user_authentication` csak `requirement_collection=application`-nél lehet `true` | ✅ | [account-management](https://docs.stripe.com/connect/supported-embedded-components/account-management), [notification-banner](https://docs.stripe.com/connect/supported-embedded-components/notification-banner) |
| Beágyazott komponens natív app WebView-jában nem használható | ✅ | [get-started-connect-embedded-components](https://docs.stripe.com/connect/get-started-connect-embedded-components?platform=web) |
| Onboarding: `onExit`, `collectionOptions` (`currently_due` \| `eventually_due`, `futureRequirements`) | ✅ | [account-onboarding](https://docs.stripe.com/connect/supported-embedded-components/account-onboarding?platform=web) |
| Van „Payments” beágyazott komponens (lista, visszatérítés, vita) | ✅ — nem része a tervnek, lehetséges V8 | [supported-embedded-components](https://docs.stripe.com/connect/supported-embedded-components?platform=web) |
| Mit lát a merchant a felugró ablakban (új fiók vagy belépés, SMS-/e-mail-kód) | ⚠️ | sandbox-képernyőképek (#148) |
| A platform nem fogadhatja el az ÁSZF-et a merchant nevében (`tos_acceptance_on_behalf_not_allowed`) | ✅ | [api/v2/core/accounts/create](https://docs.stripe.com/api/v2/core/accounts/create) |

### 3.3 Terhelés, mentett kártya, visszatérítés, vita

| Állítás | | Forrás |
|---|---|---|
| Direct charge: `Stripe-Account` fejléc, `application_fee_amount` (pozitív, a terhelésnél kisebb; részleges befogásnál is teljes) | ✅ | [direct-charges (elements)](https://docs.stripe.com/connect/direct-charges?platform=web&ui=elements), [authentication](https://docs.stripe.com/connect/authentication) |
| Checkout Session a merchant fiókján: `Stripe-Account` + `payment_intent_data[application_fee_amount]`; `checkout.session.completed` / `async_payment_succeeded` / `async_payment_failed` | ✅ | [direct-charges (stripe-hosted)](https://docs.stripe.com/connect/direct-charges?platform=web&ui=stripe-hosted) |
| Checkout `expires_at`: 30 perc – 24 óra | ✅ | [api/checkout/sessions/create](https://docs.stripe.com/api/checkout/sessions/create) |
| Mentés: `setup_future_usage=off_session` (Checkoutban `payment_intent_data[setup_future_usage]`) | ✅ | [payment-intents](https://docs.stripe.com/payments/payment-intents) |
| Off-session: `off_session=true`, `confirm=true`, `payment_method`, `customer` + `Stripe-Account` | ✅ | [direct-charges-multiple-accounts](https://docs.stripe.com/connect/direct-charges-multiple-accounts) |
| `authentication_required`: „notify your customer to return to your application” | ✅ | [error-codes](https://docs.stripe.com/error-codes) |
| A visszahozás `confirmPayment`-tel a régi PaymentIntenten; 402 válaszkód | ⚠️ csak összefoglalóból — a terv úgysem ezt használja (új Checkout) | [save-and-reuse](https://docs.stripe.com/payments/save-and-reuse?platform=web&ui=elements) |
| PaymentMethod-klónozás: `POST /v1/payment_methods` + `Stripe-Account`, `customer` (platform-ügyfél) + `payment_method`; csak `card` és `us_bank_account`; csatolás nélkül egyszer használható; rendszeres terheléshez connected-account Customer kell; országhatáron át `on_behalf_of` | ✅ | [direct-charges-multiple-accounts](https://docs.stripe.com/connect/direct-charges-multiple-accounts) |
| Visszatérítés: `POST /v1/refunds` + `Stripe-Account`, `refund_application_fee` (teljes → teljes díj, részleges → arányos) | ✅ | [direct-charges (elements)](https://docs.stripe.com/connect/direct-charges?platform=web&ui=elements) |
| Vita: a Stripe a merchant egyenlegéből vonja le; a platformdíjat nem téríti vissza automatikusan | ✅ | [connect/disputes](https://docs.stripe.com/connect/disputes) |
| A vitadíj `fees.payer=account`-nál a merchanté | ✅ | [direct-charges-fee-payer-behavior](https://docs.stripe.com/connect/direct-charges-fee-payer-behavior) |
| Payment Link a merchant fiókján direct charge-ként | ⚠️ nem dokumentált — a terv ventPay-linket + Checkoutot használ | [api/payment-link/create](https://docs.stripe.com/api/payment-link/create) |
| SAQ-típus a beágyazott Payment Elementhez | ⚠️ a Stripe útmutatója nem nyilatkozik — #154 | [security/guide](https://docs.stripe.com/security/guide#validating-pci-compliance) |

### 3.4 Webhook és követelmények

| Állítás | | Forrás |
|---|---|---|
| „Connected accounts” hatókörű endpoint (`connect=true`); az esemény felső szintű `account` mezője | ✅ | [connect/webhooks v1](https://docs.stripe.com/connect/webhooks?accounts-namespace=v1), [api/events/object](https://docs.stripe.com/api/events/object) |
| Eseménynevek: `account.updated`, `account.application.deauthorized`, `capability.updated`, `payment_intent.succeeded` / `.payment_failed` / `.requires_action` / `.processing`, `charge.refunded`, `charge.refund.updated`, `refund.created` / `.updated` / `.failed`, `charge.dispute.created` / `.updated` / `.closed` / `.funds_withdrawn` / `.funds_reinstated`, `application_fee.created` / `.refunded` | ✅ | [connect/webhooks](https://docs.stripe.com/connect/webhooks?accounts-namespace=v2), [api/v2/core/events/event-types](https://docs.stripe.com/api/v2/core/events/event-types) |
| A v2 thin eseményekhez külön event destination kell, külön titokkal, a teljes esemény a v2 events API-ból | ✅ | [event-destinations](https://docs.stripe.com/event-destinations) |
| Az események sorrendje nem garantált; élesben 3 napig újrapróbál | ✅ | ugyanott |
| v1 `requirements`: `currently_due`, `eventually_due`, `past_due`, `pending_verification`, `errors[]`, `current_deadline`, `disabled_reason`; `disabled_reason` értékei: `action_required.requested_capabilities`, `listed`, `rejected.fraud`, `rejected.incomplete_verification`, `rejected.listed`, `rejected.other`, `rejected.terms_of_service`, `requirements.past_due`, `requirements.pending_verification`, `under_review` | ✅ | [handling-api-verification v1](https://docs.stripe.com/connect/handling-api-verification?accounts-namespace=v1) |

## 4. PR-bontás

A packetek sorrendje kötött: V2 → V3 → V4 → (V5 ∥ V6) → V7. A V1 bármikor mehet. Minden PR: `make check` →
venture-reviewer → pénzügyi modulnál pr-review-toolkit + **venture-security**. A `/v1`-et érintő PR-ban
**venture-contract-guard** is. A PR végén frissül a `PHASE.md`, a `BACKLOG.md`, a `HUMAN-QUEUE.md` és a
`CHANGELOG.md`.

| PR | Tartalom | Kapu előtte | Verzió |
|---|---|---|---|
| **V0** | ez: ADR 0012, OpenAPI-tervezet, PLAN, HUMAN-QUEUE #147–#156 | — | nincs (csak dokumentum) |
| **V1** | `vemoa` → Stripe: az Elavon-poller csak aktív vagy élő objektummal rendelkező fióknál fut, `docs/elesitesi-lepesek.md` 0.4, Vemoa-melléklet 1.2 tervezet, #142–#145 megjelölve, #146 | — | `v1.24.0` |
| **V2a** | `merchants`, `merchant_gateway_accounts` (RLS, `livemode`, összetett FK-k), állapotgép, **ELŐSZÖR a PSP-szivárgás szerződéses tesztje** (ma nincs), `CONNECT_LIVE` + `verify-deployment`, `connect` képesség, `ConnectGateway` szerződés, Null Connect driver; `POST/GET /merchants`, `/onboarding-sessions` (Null, csak `embedded`) — **kész**; a `tenant_return_urls` a V5-be került (hívója a hosztolt mód) | V0 jóváhagyva | `v1.25.0` |
| **V2b** | `merchant_payments`, `merchant_refunds`, `merchant_disputes`, `merchant_customers`, `merchant_payment_methods`, `merchant_mandates`; property-based tesztek (összeg, platformdíj-allokáció largest remainder, egy kerekítés), **aranyminta: nulla főkönyvi tétel** — **kész** (`MerchantPayments` tükör-szerződés; a díj-visszatérítés a még vissza nem térített díjat osztja a mostani visszatérítés és a maradék között, így egy rögzített rész soha nem változik) | V2a | `v1.25.2` |
| **V3a** | Stripe Connect adapter: fiók létrehozása/frissítése előtöltéssel, Account Session, követelmény- és állapotleképzés saját kódlistára, MCC-tábla; rögzített sandbox-fixture-ök (A4 minta) | #147, #148, #150 (teszt) | `v1.26.0` |
| **V3b** | `POST /webhooks/stripe-connect`, `STRIPE_CONNECT_WEBHOOK_SECRET` (+ `_LIVE_`) a `set-secret.sh`-ban, visszakérdezés `Stripe-Account`-tal, visszakérdezett állapot szerinti sorrend-függetlenség, `merchant.updated`; Elavon/SimplePay Connect-végpontja 404 (az útvonal csak `stripe`-ot enged); feliratkozás csak a három fiók-eseményre (a többi a V4-gyel) | V3a | `v1.26.x` |
| **V4a** | Checkout a merchant fiókján (direct charge), kártyamentés + mandátum (12.3), `/r/{token}`, `merchant_payment.succeeded/failed` | V3b | `v1.27.0` |
| **V4b** | off-session terhelés, `requires_action` + `action_url`, refund (`origin: api/provider`), `merchant_payment.refunded`, napi egyeztető job | V4a | `v1.27.x` |
| **V4c** | fizetési link (`/m/pay/{token}`; linkenként egy élő Checkout Session, a korábbi lejáratva; a második sikeres fizetés automatikus visszatérítése), vita-életciklus (12.6, főkönyvi tétel nélkül), `merchant_payment.disputed`, `merchant_dispute.closed` | V4b | `v1.27.x` |
| **V5a** | a ventPay oldala: `tenant_return_urls` (világonként, üres = 422), hosztolt `/m/onboarding/{token}` (egyszeri token, nonce-os frissítés, a szolgáltató CSP-kivétele csak ott), session `locale`, `docs/connect-embedded-csp.md` — **kész** | #149 | `v1.28.0` |
| **V5b** | `@venture-co-group/sdk`: onboarding-, kezelő-, értesítő- és fizetőkomponens (a `client_bootstrap` fejléce alapján; CSP-domainlista a fogyasztóknak), Vue-wrapper a `venture-ui` repóban; hosztolt `/m/onboarding/{token}` és fizetőoldal (süti és követés nélkül, a bérlő tokenjeivel); `make sdk-types` | **#149** | `v1.28.0` + SDK + venture-ui |
| **V6** | platform-szintű mentett kártya, klónozás a merchantra terheléskor; admin-nézet (lista, állapot, követelmények, fizetések; csak olvasható, `livemode`-szűrő); 100 000 Ft feletti admin-visszatérítés step-uppal; CSV | V4c | `v1.29.0` |
| **V7a** | `merchant_invoicer_accounts`, kulcstárolás a #155 (a) döntése szerint (saját kripto nélkül), `PUT/DELETE /merchants/{id}/invoicer`, `/invoicer/test`, `invoicing` a merchant-válaszban, `INVOICING_MERCHANT_LIVE` | V2a | `v1.30.0` |
| **V7b** | kiállítás a merchant-eseményekből (outbox + újrapróbálás), előleg-/végszámla, sztornó/helyesbítő, `DocumentArchive`, `/fiscal-documents`, PDF, `merchant_invoice.*`; aranyminták | ~~#152~~ ✅ | `v1.31.0` ✅ |

A V7a a V2a után párhuzamosan mehet a V3–V4-gyel. A V7b az életciklus jóváhagyására vár.

## 5. Elfogadási feltételek (packetenként a lényeg)

- **V2:** nulla hitelesítővel végigmegy a teljes merchant-út a Null driveren. Idegen bérlő merchantjára 404. Test
  sor nem hivatkozhat éles szülőre (összetett FK). `CONNECT_LIVE=false` mellett éles világban 409. Az aranyminta
  szerint merchant-fizetés, -visszatérítés és elvesztett vita után a `journal_entries` változatlan. A
  platformdíj-allokáció property-tesztje szerint a részek összege bitre egyenlő az egésszel.
- **V3:** a fiók konfigurációja a rögzített fixture-ben pontosan a #147 döntése. Ismeretlen Stripe-követelménykód
  → `other`, és riasztás a leképzés bővítéséért. Duplikált webhook: 200, feldolgozás nélkül. Fordított sorrendű
  `account.updated`: a régebbi nem ír felül. A Connect-esemény a merchant fiókjából kérdez vissza. Éles világban
  `CONNECT_LIVE=false` mellett minden Connect-művelet **futásidőben** 409 `connect-not-live` — **nem boot-hiba**: a
  platform élő kulcsa az éles előfizetéseké is, a boot-hiba azokat állítaná le. Boot-hiba csak ellentmondó
  konfigurációra (`CONNECT_LIVE=true`, de `PAYMENTS_LIVE=false` vagy élő kulcs nélkül).
- **V4 (a V2b review-jából):** a `MerchantPayments::record()` maga nem idempotens — a `/v1` `POST /merchant-payments`
  `Idempotency-Key`-je fedi, és a kimenő Checkout-kulcs a rekord azonosítójából jön; a platformdíj-ütemezést a bérlő
  beállításából a V4 oldja fel (a #153-ig kötelezően 0), nem a hívó adja; a szolgáltatói hivatkozás csak a
  szolgáltató válaszából vagy visszakérdezéséből jöhet, soha bérlőtől, `/v1`-törzsből vagy metadatából, és a Null
  driver sem fogad el hívó által választottat; az API-eredetű visszatérítés `openRefund` → szolgáltatói hívás
  (`merchant-refund:<id>`) → `attachRefundReference` (a hivatkozás nélkül ragadt nyitott sort a visszakérdezés átveszi; a V4b kell egy söprögető is, amely a
  régóta nyitott sort ugyanazzal a `merchant-refund:<id>` kulccsal újrahívja vagy riaszt); a mandátum szövegébe és az `external_ref`-be vendég-PII (név,
  e-mail) nem kerülhet.
- **V4:** az off-session `authentication_required` → `requires_action`, egyetlen hívás, csendes újrapróbálás
  nincs. Mandátum nélkül nincs mentés (422). Az idempotencia-kulcs a belső műveletből jön (megismételt job, egy
  terhelés). A Dashboardon indított visszatérítés `origin: provider`-rel jelenik meg. A mandátumot a vendég a hosztolt oldalon
  fogadja el, a ventPay a visszakérdezett megerősítésből rögzíti. Idegen `payment_method` vagy másik vendég kártyája
  → 422 `unknown-reference` (ugyanaz, mint a nem létezőé). Fizetési link: új megnyitás a korábbi Checkout Sessiont
  lejáratja; két sikeres fizetésből a második automatikusan visszatérül. Platformdíj-visszatérítés több részleges
  refundnál: a részek összege bitre a díj (property-teszt). Lista-végpontok: `meta.next_cursor`, rossz cursor 422.
- **V5:** a fogyasztó app kódjában nincs `stripe` szó (szerződéses teszt az SDK példáin). Az `SdkTypesInSyncTest`
  zöld. A hosztolt oldalon nincs süti és nincs harmadik fél követése. WebView-ban az oldal a rendszerböngészőt
  kéri.
- **V7:** a kulcs nincs a válaszban, a logban, az auditban és a hibaüzenetben (szerződéses teszt). Másik sorba
  másolt rejtjelszöveg nem fejthető vissza (a sor azonosítóihoz kötve). A PDF a `DocumentArchive`-on át. A Számlázz.hu kimaradása nem blokkolja a fizetést. Aranyminták: előleg + maradék →
  előlegszámla + végszámla; refund → helyesbítő vagy sztornó; alanyi adómentes merchant → adó nélküli számla a
  jóváhagyott szöveggel.

**Minden packetre:** az ADR 0012 14. pontjának biztonsági követelményei (a `venture-security` V0-review-ja):
feloldás csak a ventPay saját Stripe-azonosítójával, `account` + `livemode` + összeg egyezéssel, `metadata` soha
kulcs (V3b/V4); mandátum merchantonként, céllal és plafonnal, platform-kártya off-session csak saját mandátummal
(V4b, V6); előtag-szűrés olvasáskor is (V2a); session-kiadás audit, nonce a hosztolt frissítéshez (V3a, V5);
`/m/pay` PII nélkül, sorzáras megnyitás (V4c); `gateway_events` redakció a fiók-pillanatképre (V3b); a
`CONNECT_LIVE` tiltása a Domain/Application rétegben (V2a).

### 5.1 A V0 review-k nyomán (2026-12-11)

A V0 dokumentumait a `venture-contract-guard` és a `venture-reviewer` átnézte; a javítások beépültek: a PSP-név
kikerült a tervezetből (`provider_component` helyett a blob fejléce; `application_fee` → `platform_fee`; zárt
ventPay-listák: kártyamárka, vita oka/állapota, hibakód, `DisabledReason`), `oneOf` helyett `allOf` + `nullable`, a
webhook-törzs lapos (`X-VentPay-Event`), lapozás `meta`-val, IDOR a törzsbeli hivatkozásra is, a mandátum a vendég
oldalán, a tokenes oldalak ADR 0007 szerint (egy kimondott CSP-kivétellel), `merchant_ref` előtagszűrés, külön
`merchants.invoicer.write` scope, a PDF a `DocumentArchive`-on át, saját kripto helyett döntés (#155 (a)), és a
`CONNECT_LIVE` futásidejű 409, nem boot-hiba. A `venture-security` második review-ja két blokkolót (metadata-alapú
feloldás; platform-kártya mandátuma) és kilenc SHOULD-ot adott — mind beépült az ADR 0012 14. pontjába.

## 6. Tesztstratégia

Pest, teszt előbb. Szerződéses tesztek: modulhatár; float-tilalom; **PSP-szivárgás a `/v1`-ben** (ma nincs ilyen teszt —
a V2a első lépése; a `client_bootstrap` az egyetlen átlátszatlannak deklarált mező, PSP-név és -azonosító-minta
sehol); az onboarding-session idempotens ismétlése titok nélkül tér vissza; OpenAPI ↔ SDK
szinkron; a merchant-táblák a `mode_scoped_tables` listán. Stripe-fixture-ök a teszt sandboxból rögzítve,
`Http::preventStrayRequests`. A `Payments` modul fedettsége ≥ 95% marad.

## 7. Kockázatok

1. **Magyarország Connect-támogatása nem igazolt** (#148). Ha a HU nem connected-account ország, a terv V3-tól
   áll. A V2 ettől függetlenül értelmes.
2. **A dashboard-típus fiókonként végleges.** Rossz döntés után csak új fiókkal lehet váltani: a merchantnak
   újra végig kell mennie az onboardingon, és új mentett kártyák kellenek.
3. **Az Express kombináció három hetes** (endive). Ha mégis Express lesz, a sandbox-fixture-öket a `endive`
   verzióval kell rögzíteni, és a Connect-hívások verziója külön konfiguráció lesz.
4. **Sávon kívüli változás** a full Dashboardon. A webhook kimaradását a napi egyeztető job fedezi (V4b).
5. **Adóügyi bizonytalanság** az előleg/végszámla és a „pass” díj körül (#152). A V7b addig nem épül.
6. **PCI:** a beágyazott fizetőkomponens SAQ A-EP-be vinné a ventPay-t (ADR 0007). Ezért marad a Checkout (#154).

## 8. Emberi kapuk

HUMAN-QUEUE #146 (V1), #147–#156, és a #140 kiegészítése (a Vemoa M2M kliens `tenant_id` claimje és a négy új scope).

## 6. A V2a eltérései a jóváhagyott tervezettől (2026-12-12)

A review-k nyomán, mind szigorítás vagy szűkítés egy még nem kiadott végponton:

1. `mode` csak `embedded`; a `hosted`, a `return_url`, a `hosted_url` és a `tenant_return_urls` a V5-ben.
2. `external_ref` legfeljebb 140 karakter, a `customer_ref` mintájával.
3. `display_name` kötelező: egyéni vállalkozónál a jogi név egy személy neve, és a ventPay nem tárolja a helyén.
4. `client_bootstrap` mindig jelen van, az idempotens ismétlésen `null`; ugyanaz a kulcs más `components`-szel 422
   `idempotency-key-reused` (a route `no-store`, ezért a művelet maga hasonlít).
5. A session-kérés `locale` mezője kimaradt (nem volt hova továbbadni); a V3a teheti vissza, a blobban.
6. Hibatípusok: `invalid-tax-number`, `unknown-business-category` (422), `merchant-not-found` (404).
7. Komponensnevek: `MerchantDisabledReason`, `MerchantAddress`; a válaszok inline `Problem`-ek.
8. A kapcsolattartási adat szolgáltatói idempotencia-kulcsa a hívó kulcsából képződik (A→B→A három frissítés).

### A V4a eltérései (2026-12-12)

1. **A mandátum szövege a Checkout fizetőgombja mellett** (`custom_text[submit][message]`, legfeljebb 1200 karakter),
   nem a `consent_collection[terms_of_service]` jelölőnégyzet: az utóbbi a **merchant** fiókjának Dashboardján beállított
   ÁSZF-URL-t követeli meg, amit a ventPay nem állít és nem ígérhet. A `/v1` `mandate.text` ezért ≤ 1200 karakter
   (a tervezet 4000-et írt); hosszabb szöveg a V4c `/m/pay` oldalán át mehet. A megerősítés a visszakérdezett
   Checkout: `setup_future_usage = off_session`, a kártya a session ügyfeléhez csatolva, és ha a Stripe visszaadja,
   ugyanaz a szöveg. A visszhang a dokumentációból nem biztos — a #150 utáni rögzítés dönti el.
2. **`accepted_country` = `null`** a Checkout-úton: a vendég kérésének országa a ventPay saját oldalán nem ismert
   (nincs geo-forrás, és IP-ből nem képezzük). **Lezárva — tulajdonosi döntés, 2026-12-12, HUMAN-QUEUE #164: véglegesen
   `null`.**
3. A `success_url`/`cancel_url` ma bármely `https` cím; a `tenant_return_urls` listája a V5-tel jön (a V2a-ból tolva).
4. Az off-session mezők (`off_session`, `payment_method`) a V4a OpenAPI-jából kimaradtak (422); a V4b teszi hozzá —
   bővítés, nem változás. A mentett kártyák végpontjai is a V4b-é.
5. Új vendég (`customer_ref` ismeretlen) a hivatkozásával mint névvel jön létre: a `/v1` törzsében nincs vendégnév,
   és vendég-PII nem kell hozzá.
6. Sikertelen szolgáltatói hívás → a fizetés `canceled`, a válasz 500 (a V2a merchant-útjával egyezően).
7. Hibatípusok: `merchant-cannot-charge` (409), `merchant-payment-not-found` (404).
8. A `/r/{token}` link a létrehozó válasz része, ezért az idempotencia-tár (`idempotency_keys.response_body`) 24 órán át
   őrzi — szándékosan, a `payment.requires_action` `action_url`-jéhez hasonlóan: az ugyanazzal a kulccsal megismételt
   kérés ugyanazt a linket kapja, és nem nyit második Checkoutot.
9. **Visszhang nélkül nincs mandátum (review, 2026-12-12):** ha a Checkout visszakérdezése nem adja vissza a
   `custom_text.submit.message`-et, a fizetés sikeres, de mandátum és kártya nem rögzül — az ADR 0012 7. szerint a
   mentés ilyenkor a V4c `/m/pay` oldalán át megy. A #160 sandbox-rögzítése dönti el, melyik út él.
10. A fizetés a nyitáskori merchant-fiókot is tárolja (`merchant_payments.account_reference`); az esemény ehhez mérődik,
    így a merchant fiókcseréje után a régi fiókon nyitott fizetések is rendeződnek.
11. A lista `customer_ref` szűrője ismeretlen vagy idegen előtagú hivatkozásra 422 `unknown-reference` (mint a
    létrehozás), nem üres lista.

### A V6 terve (2026-12-12)

A V6 két részre vált, mert a platform-kártya klónozásának hozzájárulási modellje tulajdonosi döntés (#169):

- **V6a (`v1.29.0`, ez): admin-nézet és admin-visszatérítés.**
  1. **Merchant-lista** (`/admin/merchants`, `finance`): állapot, fizetési és kifizetési képesség, a követelmények
     darabszáma (esedékes / lejárt / később / ellenőrzés alatt), létrehozás; állapotszűrő; a megosztott lista-keret
     (U5: mentett nézet, oldalfiók, export). A `livemode`-szűrő az admin meglévő világválasztója (ADR 0004 7., RLS) —
     külön szűrő nincs, mert az RLS a rossz világ sorát meg sem mutatja.
  2. **Merchant-adatlap** (`/admin/merchants/{id}`): állapot, követelménykódok a ventPay zárt listájával
     (`RequirementCode`), a letiltás oka, határidő, és a merchant fizetései (lap, kurzorral).
  3. **Merchant-fizetés adatlapja** (`/admin/merchant-payments/{id}`): összeg, visszatérített rész, platformdíj, cél,
     off-session jelző, vita, a kártya márkája és utolsó négy számjegye (D1), a visszatérítések.
  4. **CSV:** a merchant-lista és a merchant-fizetések listája (`ListKind::Merchants`, `ListKind::MerchantPayments`) a
     meglévő exportkereten át — auditált kérés, aláírt rövid életű link, pénz két oszlopban (formázott + minor), PSP-név
     és -azonosító nélkül, vendég-PII nélkül (a vendég azonosítója igen, a neve nem: a merchant-fizetések képernyője sem
     mutat nevet).
  5. **Admin-visszatérítés** merchant-fizetésre (`POST /admin/merchant-payments/{id}/refund`, `finance`): a meglévő
     `AuthorizeSensitiveOperation` ajtaján — szerep, limit, és **a 100 000 Ft-os referenciaösszeg fölött step-up**
     (`ventpay.identity.step_up.threshold_minor`; nem HUF pénznemnél az Fx modul MNB-átváltásával, egy kerekítéssel,
     árfolyam nélkül fail-closed — ugyanaz a szabály, mint a platform-fizetések admin-visszatérítésénél, ez a
     legkevésbé meglepő). A végrehajtás a V4b `MerchantRefunds::refund()` — szolgáltatói kulcs a rekordból
     (`merchant-refund:<id>`), az admin `Idempotency-Key`-je a kérés-kulcs (`request_key`), audit a kód és az ok
     hivatkozása (a szöveg a `reasons`-ben). `CONNECT_LIVE=false` mellett az élő világban 409 (a meglévő szabály).
- **V6b — platform-szintű mentett kártya, klónozás a merchantra (`v1.32.0`; a #169 (b) döntése szerint).**
  A platform-kártya a meglévő `payment_methods` sora (a bérlő platform-ügyfele, a platform fiókján). A klónozás
  (`POST /v1/payment_methods` + `Stripe-Account`) a merchant fiókján új PaymentMethodot ad, amelyet csatolás nélkül
  csak egyszer lehet használni; ismételt off-session terheléshez a merchant fiókján lévő ügyfélhez csatoljuk — onnan a
  merchant a saját Dashboardjáról mandátum nélkül is terhelhetné. **A tulajdonos döntése (2026-12-13, #169): (b)** —
  klón + csatolás, de csak a merchantra szóló mandátum elfogadása után, a ventPay hosztolt oldalán; a kötelező enyhítés a
  ventPayen kívüli terhelések észlelése. Lásd lent: „A V6b terve és eltérései”.

### A V7a terve (2026-12-12)

A merchant saját Számlázz.hu-kapcsolata — kiállítás nélkül (az a V7b, #152 után). A #155 (a) döntés (2) útja:

1. **Séma (`merchant_invoicer_accounts`, expand-only):** bérlő + világ RLS FORCE, merchantonként egy sor
   (`(tenant_id, livemode, merchant_id)` egyedi, azonos világú FK a merchantra), `provider` (`szamlazz`, zárt lista),
   `key_ciphertext`, `key_id` (melyik titkosító kulccsal készült — a rotáció ebből tudja, mit kell átkódolni),
   `key_hint` (a kulcs utolsó négy karaktere, `••••abcd`; a kulcs maga sehol), `key_set_at`, a beállítások
   (`language`, `send_email`, `invoice_prefix`, `block_name`) és az adóprofil (`vat_status`,
   `default_vat_rate_code`), `last_tested_at` / `last_success_at` / `last_error_code`.
2. **Titkosítás — új primitív nélkül:** a Laravel `Encrypter`, **AES-256-GCM** (a keretrendszer AEAD-ja; az ADR 14.
   (f) kifejezett választása), **külön** `VENTPAY_MERCHANT_SECRETS_KEY` kulccsal (`base64:` + 32 bájt, nem az
   `APP_KEY`). A titkosított tartalom egy JSON-boríték: cél (`merchant_invoicer:agent_key`), `tenant_id`,
   `livemode`, `merchant_id` és a kulcs; visszafejtéskor mind a négy egyezése kötelező, eltérésnél elutasítás.
   Tárolt forma: `vpms1.<key_id>.<payload>` (verziófejléc + kulcsazonosító). Rotáció: a régi kulcs a
   `VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS`-ben olvasható marad, a `ventpay:rotate-merchant-secrets` minden bérlőn és
   világon átkódol a jelenlegire (a kms megjöttekor ugyanez a parancs viszi át). KAT-szerű rögzített vektorok.
   Kulcs nélkül (`VENTPAY_MERCHANT_SECRETS_KEY` üres) a `PUT` kulcsot nem fogad: `409 invoicer-key-storage-unavailable`.
3. **`PUT /v1/merchants/{id}/invoicer`** (`merchants.invoicer.write`, `Idempotency-Key`): `api_key` (első
   beállításkor kötelező; nélküle a meglévő kulcs marad), `settings`, `tax_profile` — az OpenAPI-tervezet szerint. Az
   adóprofil: alanyi adómentesnél nincs kulcskód, áfakörösnél a kód (`kind`) a merchant országában ma hatályos sor a
   ventPay adókulcs-táblájában (11. tiltás). A válasz a `MerchantInvoicing` blokk; a kulcs soha. Audit: a tény
   (`key_changed`), a beállítás-mezők neve, a kulcs nem. A kérésnapló a törzset nem rögzíti. Lezárt merchantra 409.
4. **`DELETE /v1/merchants/{id}/invoicer`:** a sor és vele a rejtjelszöveg törlése, audit. (A mentésekben a
   rejtjelszöveg a mentés megőrzéséig él; közös kulccsal kripto-shred nincs — ADR 14. (f), megőrzési szabály: #155.)
5. **`POST /v1/merchants/{id}/invoicer/test`:** a meglévő `InvoicerConnectionTest` mintája, egy azonosító-lekérdezés
   a merchant kulcsával, bizonylat nélkül. Driver: `ventpay.invoicing.merchant.driver` (`null` alapból: mindig
   rendben, nulla hitelesítővel). A valódi adapter a teszt világban megy; az élő világban csak
   `INVOICING_MERCHANT_LIVE=true` mellett — nélküle `409 invoicing-merchant-not-live` (futásidőben, nem boot-hiba,
   a `CONNECT_LIVE` mintájára). Az eredmény frissíti az állapotot: `verified` / `failing` + `last_error_code`.
6. **`invoicing` a merchant-válaszban:** a meglévő négy mező valós értékkel (`not_configured` / `configured` /
   `verified` / `failing`), bővítve a `key_hint`-tel és a `last_tested_at`-tel (a `/v1` csak bővül).
7. **`INVOICING_MERCHANT_LIVE`:** config, `.env.example`, `phpunit.xml`, `init-env.sh`, `production.env.example`,
   admin kapcsolólista, CLAUDE.md 6., `verify-deployment`: a titkosító kulcs megvan, 32 bájt és nem az `APP_KEY`;
   a kapcsoló csak `CONNECT_LIVE` mellett. Az `init-env.sh` generálja a kulcsot; a meglévő szerverre
   `set-secret.sh VENTPAY_MERCHANT_SECRETS_KEY` (csőből, és csak ha üres vagy a régi már a `PREVIOUS_KEYS`-ben van).
8. **Offboarding:** a merchant végső állapotba lépésekor (elutasítva / leválasztva) a számlázó-kulcs ugyanabban a
   tranzakcióban törlődik; bérlőtörléskor kaszkád.

### A V7b terve és eltérései (2026-12-12)

A #152 (a)–(f) döntései szerint (lásd HUMAN-QUEUE #152). Ami eltér a tervtől vagy új döntés:

1. **A sor a kimenő postaláda.** `merchant_fiscal_documents` (`pending` → `issued` / `failed` / `abandoned`), egy elsődleges
   bizonylat fizetésenként, egy sztornó/helyesbítő visszatérítésenként, egy végszámla előlegenként (egyedi részleges
   indexek). Hivatkozás = idempotencia-kulcs = a bizonylat azonosítója. A nettó/ÁFA bontás kiállításkor számolódik (a
   teljesítés napján hatályos kulcs), kiállítás után a séma (trigger) védi; törlési jog az alkalmazás-szerepnek nincs.
2. **A teszt világ őre (a V7a blokkoló).** Nincs szolgáltatói teszt-mód próba, a fogyasztói jelző pedig öntanúsítás —
   ezért az üzemeltető által deklarált SHA-256 ujjlenyomat-lista (`INVOICING_MERCHANT_TEST_KEY_FINGERPRINTS`): a teszt
   világ valódi adaptere csak listás kulccsal indul, különben `invoicer_key_not_test_account` és hívás nélkül. Az élő
   világ valódi adaptere `INVOICING_MERCHANT_LIVE` nélkül nem épül (a bizonylat vár, kísérlet nélkül). A Null driver
   mindkét világban Null.
3. **Végszámla.** A maradék terhelésekor áll ki, ha a foglaláshoz (azonos merchant + vendég + `external_ref`)
   pontosan egy nyitott előlegszámla tartozik; több: `advance_invoice_ambiguous`. A végszámla a TELJES összeget
   (előleg + maradék) mondja és hivatkozik az előlegszámlára. Az „időpont után" kiváltó (csak előleget fizetett
   foglalás): `POST /v1/merchant-payments/{id}/final-invoice` (`v1.35.0`) — a foglaló a teljes ár, a végszámla a
   foglaló fizetéséhez tartozik (`settles_deposit`), és nem a fizetés saját bizonylata. Az elveszett eseményeket az
   egyeztető söprés (`ventpay:reconcile-merchant-invoices`, `v1.35.0`) pótolja.
4. **Sztornó/helyesbítő.** A szülő a fizetés elsődleges bizonylata; a sztornó a szülő adatait állítja, a helyesbítő a
   visszatérített bruttót a szülő kulcsán; a szülő kiállására vár (kísérlet nélkül), ha az elbukott, a gyerek örökli a
   hibakódját. A végszámla sztornója a maradék visszatérítésekor: a szülő a fizetés saját bizonylata — pontosítás a
   szolgáltatói sandboxban (#3).
   **`v1.38.1` (tulajdonosi döntés 2026-12-25, #155 (6)):** a lezáró (`settles_deposit`) végszámla után a hátralék-fizetés
   a végszámla növelő helyesbítője (`merchant_refund_id` nélkül, pozitív tétel), a foglaló vagy az ilyen hátralék
   visszatérítése a végszámla csökkentő helyesbítője, teljesnél (helyesbítő nélkül) a sztornója; az előlegszámlához nem nyúl.
5. **Vevőadat:** `PUT …/customers/{id}/billing` (külön scope nélkül a `merchant_payments.write`), a bizonylat a
   kiállításkor pillanatképet vesz.
6. **Kimaradt / nem a terv szerint:** az `reduced` kulcsfajta két magyar kulcsot jelent, a tábla országonként egyet
   enged — ma a merchant `reduced` kódja az éppen hatályos egyetlen sort kapja (BACKLOG); a két hibakód-lista üres
   a #3 megerősítéséig; a merchant PDF-jei a `PendingVaultArchive`-ban várnak a ventVaultra.
7. **Aranyminták:** négy új, kézzel írt Számlázz.hu-törzs (előleg, vég, alanyi mentes, előleg-helyesbítő) — külön review
   kell; a meglévőkhöz nem nyúltunk.

### A V7a eltérései (2026-12-12)

- **A `/v1` sémája kiegészült** (csak bővítés): a `MerchantInvoicing` blokk két új mezőt kapott, `key_hint`
  (`••••` + utolsó négy karakter) és `last_tested_at`; a `last_error_code` enumja kimondja a `null`-t. Az
  OpenAPI-tervezet `settings`/`tax_profile` törzse változatlanul került át; a `MerchantTaxProfile` a fő sémába költözött.
- **A `DELETE` beállítás nélkül is 204** (idempotens törlés), és lezárt merchanton is megy — a tervezet csak a 404-et
  nevezte. A `PUT` és a teszt lezárt merchanton 409 (`merchant-disconnected` / `merchant-rejected`).
- **A kapcsolat-teszt nem a meglévő lekérdezést hívja**, hanem az adapter új `checkByExternalKey()`-ét: a lekérdezés
  minden „nincs ilyen"-től eltérő elutasítást kiesésnek olvas (nehogy második valódi számla legyen), egy tesztnek
  viszont pont azt kell megmondania, hogy a szolgáltató elutasította-e a kulcsot. Bizonylatot ez sem állít ki.
- **Nem nyitható kulcs** (nincs titkosító kulcs, másik sor rejtjelszövege, rotációval elvesztett kulcs) a teszten
  `failing` + `invoicer_not_configured` — a merchant teendője ugyanaz: a kulcs újra megadása. Szolgáltatói hívás nincs.
- **`invoicer_agent_api_not_in_plan`** még nem keletkezik: a Számlázz.hu hibakódja erre sandboxban nincs megerősítve
  (#3); a V7b-ben, a kiállításnál. A `reduced` adókulcs-fajta két magyar kulcsot jelent (5% és 18%) — a V7b-ben a
  kódnak finomodnia kell; a V7a csak a fajta hatályosságát nézi.
- **A teszt világ a valódi adapterrel** (`INVOICING_MERCHANT_DRIVER=szamlazz`) a merchant által megadott kulccsal
  kérdez — a V7a-ban csak lekérdez, de a V7b-nek a teszt világban élő kulccsal kiállított számlát meg kell akadályoznia
  (BACKLOG).
- **A review nyomán (2026-12-12), kiadás előtt:** a törzs mezője `api_key` (szolgáltató-semleges; a már kiadott
  `invoicer_agent_api_not_in_plan` hibakód marad), a hiánya `api-key-required`; a teszt eredménye feltételesen íródik
  (csak a tesztelt rejtjelszövegre — közben érkezett új kulcs `configured` marad, `tested` audit nélkül); az élő
  világban a Null driver `not_checked`-et ad (új, additív állapot); a rotáció név szerint (azonosítóval) jelenti a
  nem nyitható kulcsokat; `ventpay:merchant-secrets-status` kulcsazonosítónként számol (jelenlegi / korábbi /
  ismeretlen); a `verify-deployment` megáll, ha egy kulcs se nem jelenlegi, se nem korábbi kulccsal zárt; a
  `VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS` csak bővíthető, üríteni csak `set-secret.sh --clear …`-ral lehet, és az is
  csak akkor, ha a telepített kiadás ops-konténere `previous_rows=0`-t jelent.
- **A mentésekben a rejtjelszöveg a mentés megőrzéséig él**: közös kulccsal kripto-shred nincs (ADR 14. (f)); a törlés
  a sor törlése. A kms-re költözéskor a kulcsonkénti megsemmisítés megoldja.

### A V6a eltérései (2026-12-12)

- **Külön lista a merchant-fizetésekre** (`/admin/merchant-payments`, `ListKind::MerchantPayments`) — a terv csak az
  adatlapot és a CSV-t nevezte; a U5-keret (mentett nézet, oldalfiók, export) lista-útvonalat kér, és a pénzügynek
  egy helyen kell látnia a merchant-pénzt. Állapotszűrő nincs rajta: a Domain `MerchantPayments::page()` nem szűr
  állapotra, és ezért nem bővítettük a Payments szerződését (BACKLOG).
- **A merchant-adatlap a legrégebbi 50 fizetést mutatja**, kurzor helyett egy mutatóval a teljes listára — a
  „lap, kurzorral" helyett. A Domain-olvasás (`page()`) a legrégebbit adja előre; mindkét új lista így rendez.
- **A CSV-ben a követelmények darabszámként** állnak (négy oszlop); a kódok az adatlapon. A merchant-fizetés CSV-je a
  visszatérített részt és a platformdíjat minor egészként adja (a pénznem a sor `currency` oszlopa).
- **Az indokkódok a `/v1` zárt listája** (`MerchantRefundReason`: `customer_request`, `duplicate`, `suspected_fraud`,
  `appointment_canceled_by_merchant`) — nem a platform-visszatérítés kódjai, mert a szolgáltatónak ez megy át.
- **A kérés-kulcs** `sha256("member:<sub>|<Idempotency-Key>")` — a `/v1` sémája (#157) az admin mint szereplő
  mellett; szolgáltatói kliens kulcsa nem nevezheti meg.
- **A 409 a lookup ELŐTT** áll: az élő világban `CONNECT_LIVE=false` mellett nem kérünk step-upot olyan
  visszatérítésre, ami nem történhet meg. (Az élő világ admin-írása a `PAYMENTS_LIVE` nélkül már előtte 409
  `live-mode-unavailable` — ADR 0004 10.)

### A V5a eltérései (2026-12-12)

A V5 két részre vált: **V5a** a ventPay oldala (`v1.28.0`, ez), **V5b** az `@venture-co-group/sdk` böngészős
komponensei és a `venture-ui` Vue-wrappere (külön repók). Amit a V5b a ventPaytől kap: `docs/connect-embedded-csp.md`.

1. **`tenant_return_urls` világonként, üres lista = elutasítás a tesztvilágban is.** Az ADR 0012 7. kivétel nélkül
   mondja, hogy a visszatérési cím csak a listáról jöhet; a tesztvilág sem kap „bármely https” tartalékot, mert a
   tesztvilág a valódi Vemoa-integráció próbaterepe — ami ott átmegy, az élesben is át kell menjen. Ára: a `v1.28.0`
   deploya előtt a `vemoa` tesztvilágának listáját fel kell tölteni (#165), különben a merchant-fizetés 422. A lista
   origineket tárol (séma, hoszt, port), útvonalat nem; az egyedi séma (natív deep link) fordított DNS-alakban (ponttal) megengedett, a böngésző- és áruház-trambulinok nem; a böngésző által
   futtatott vagy más appnak átadott sémák (`javascript`, `data`, `intent` …) és a sima `http` nem.
2. **A lista kezelése: artisan parancs** (`ventpay:set-tenant-return-urls`), a bérlői ÁSZF (`ventpay:set-tenant-terms`)
   mintájára — nincs admin-képernyő. Ha a tulajdonos admin-felületet kér, az a Connectors képernyő bővítése (BACKLOG).
3. **A fizetési linkre nincs mit kényszeríteni:** a `/m/pay` link a ventPay saját `/m/pay/done|canceled` oldalára tér
   vissza, hívói címet nem fogad.
4. **A hosztolt onboarding GET-je csak mutat, a POST költi el a tokent** — a `/m/pay` mintájára, hogy egy előnézet,
   előtöltés vagy egy WebView-ban megnyitott link ne égesse el. Ára egy kattintás („Beállítás indítása”). A POST
   eredményének újratöltése 410 (a token elköltve): a merchant az appból indul újra.
5. **WebView-felismerés a szerveren (User-Agent):** Android `wv`, iOS WebKit `Safari` token nélkül, a gyakori in-app
   böngészők. Ilyenkor a landing a rendszerböngészőt kéri, a POST 400, a token megmarad. Heurisztika: egy fel nem
   ismert WebView-ban a szolgáltató komponense maga utasít el.
6. **A komponens oldala Vue + `@venture-co-group/ui`** (CLAUDE.md 11. kivétel nélkül), a #163 Blade-kivétele csak a
   JS-mentes landingre és üzenetoldalakra vonatkozik. A szolgáltató-specifikus ragasztó egyetlen fájl
   (`resources/js/onboarding/providers/stripeConnect.ts`), a blob `c` fejléce választja; a betöltő URL-jét és a CSP
   originjeit az adapter mondja (`EmbeddedComponentSources`), a JS nem égeti be. Hivatalos `@stripe/connect-js`
   csomag nincs a függőségek között: a betöltő ugyanazt a címet tölti, amit a csomag injektál.
7. **COOP és Referrer-Policy a web-tier Caddy-ben alapértelmezés (`?`).** A Stripe szerint a `same-origin` COOP megtöri
   a komponens bejelentkezését, ezért az oldal `unsafe-none`-t mond; a halasztott (`defer`) fejlécblokk eddig a
   tokenes oldalak `no-referrer`-ét is felülírta (a `<meta name="referrer">` védte) — mindkettő javítva, élő kéréssel
   ellenőrizve. A `Permissions-Policy` (`camera=()`) változatlan: ha a szolgáltató személyazonosító lépése kamerát kér a
   saját keretében, a #150 utáni sandbox-körben mérendő (BACKLOG).
8. **A session `locale`-ja megjött** (a V3a 2. eltérését zárja): opcionális, a hét termék-nyelv egyike; a hosztolt
   oldal nyelve és a blob `l` mezője (v1-en belüli bővítés). A szolgáltató felé a ragasztó fordít (`hu` → `hu-HU`).
9. **A hosztolt session nem hív szolgáltatót a kiadáskor**, csak az oldal frissítése (`refresh`); a szolgáltatói kulcs a
   rekordból képződik (`merchant:<id>:hosted:<session>:<n>`), a számláló a hívás előtt nő — egy bukott hívás a
   20-as keretből fogy, megkerülni nem lehet. Az `embedded` mód idempotencia-kulcsa változatlan (`merchant:<id>:session:<sha256(kulcs)>`;
   a merchant a hívó appé, így a kulcs gyakorlatilag hívóhoz kötött).
10. **A `/v1/merchant-payments` szigorítása tulajdonos által jóváhagyott kivétel (2026-12-12, #166).** A
   `success_url`/`cancel_url` allow-listje egy kiadott végpont szigorítása; a „/v1: bővíteni szabad, változtatni nem”
   alól kivétel, mert a Connect a `CONNECT_LIVE=false` mögött van, élő fogyasztója nincs, és a V2a óta jelezve volt.
11. **A hosztolt onboarding saját originen (tulajdonosi döntés, 2026-12-12; ADR 0012 4., 7.):** `onboard.ventureco.app`
   (`VENTPAY_HOSTED_ONBOARDING_URL`), mert az admin originjén harmadik fél szkriptje nem futhat. Egy globális
   middleware (`SeparateHostedOnboardingOrigin`) mindkét irányban 404-et ad a routing és a munkamenet előtt —
   route-domain helyett, mert az a boot-kori konfigurációt rögzítené. Edge: `deploy/onboard.caddy`, #167.

### A V4c eltérései (2026-12-12)

1. **Minden megnyitás saját merchant-fizetés**, a Checkout-kulcs a fizetésé (`merchant-payment:<id>:checkout:1`), nem
   `<link>:<n>`: egy megismételt nyitás a link sorszámával a Stripe-nál más paraméterű kérés volna ugyanazzal a kulccsal.
   A lejáratás kulcsa kísérletenként új: `merchant-payment:<id>:checkout-expire:<uuid>` (review SHOULD 1 — egy tárolt
   hibaválasz különben egy napig beragasztaná a linket). A Checkout lejárata `max(most+32 perc, min(most+24 óra, a link
   lejárata))` — a szolgáltató 30 perces alsó határa fölött két perc tartalékkal (óraeltérés, átvitel); egy link legfeljebb `payment_link_max_openings` (20) Checkoutot nyit.
2. A lejáratott fizetést a ventPay **nem** állítja helyben `expired`-re: a `checkout.session.expired` esemény teszi,
   visszakérdezve (4. tiltás) — így egy mégis kifizetett oldal fizetése is rögzül, és a második automatikusan visszatérül.
3. A link-létrehozás válasza `idempotency:no-store` (a token az idempotencia-tárba sem kerül); ugyanazzal a kulccsal a
   megismételt kérés ugyanazt a linket adja `url: null`-lal; más törzzsel 422 `idempotency-key-reused` (a törzs hash-e a
   linken). Elveszett cím helyett: visszavonás és új link.
4. A lejárat alapértéke 7 nap a `ventpay.connect.payment_link_default_days`-ből — **bérlőnkénti beállítás nincs még**
   (BACKLOG „V4c-utó").
5. **Az `/m/pay` oldal szerveroldali Blade, script nélkül** (CSP `default-src 'none'`), csak `@venture-co-group/design`
   tokenekkel; `@venture-co-group/ui` (Vue) komponens nincs rajta, mert a tokenes oldalon JS-t nem futtatunk. Hiányzó
   token: tartalomszélesség (`max-width`) — egyetlen `rem` literál. **Tulajdonosi döntés, 2026-12-12, HUMAN-QUEUE #163:
   a §11-kivétel jóváhagyva (CLAUDE.md 11.), két literállal: `32rem` tartalomszélesség és `1px` keret; a CSS-only `ui`-változatok kérése: BACKLOG „V4c-utó”.** A CSP `form-action` a szolgáltató hosztolt
   oldalának originjét nevezi (`ventpay.connect.pay_page_form_action`), mert a böngésző az átirányításra is alkalmazza.
6. Mandátumos linken a vendég elfogadás nélkül is fizethet; akkor kártya nem mentődik. **A kártyát a hosztolt oldal
   visszhangja köti a vendéghez (review B1):** 1200 karakterig a teljes szöveg, fölötte egy verziózott, a merchantot nevező
   mondat áll a Checkout gombja mellett — a célokkal és a terhelésenkénti plafonnal, a megnyitó kérés nyelvén
   (`Accept-Language`; linkhez vagy merchanthoz a ventPay nem tárol nyelvet) —, és pontosan annak kell visszajönnie; a mandátumos megnyitás `/r/` linkje egyszer
   használható. Az `accepted_country` véglegesen `null` (tulajdonosi döntés, 2026-12-12, HUMAN-QUEUE #164).
7. Idegen előtagú vendégre a válasz — a `/merchant-payments`-szel egyezően — 422 `external-ref-prefix-mismatch`, ha az
   előtag nem a hívóé.
8. **Vita:** a `merchant_payment.disputed` `status` mezője a FIZETÉS állapota (mint minden `merchant_payment.*`
   eseményen); a vitáé `dispute_status`, összege `dispute_amount_minor`. Csak az első értesülés és a lezárás megy ki,
   köztes állapotváltozás nem — kivéve a **megkeresés → chargeback eszkalációt** (`is_inquiry`), amit egy második
   `disputed` (`inquiry: false`) jelez. Az ismeretlen Stripe-vitaállapot (pl. `prevented`) a szolgáltató szava: `failed`
   + egy riasztás, nincs újrapróbálás; visszafelé lépés (chargeback → megkeresés, lezárt → nyitott) ugyanígy.
9. Az `application_fee.*` események továbbra sincsenek feliratkozva (a díj 0, #153).
10. Az app saját Caddyje (`Caddyfile.web`) a `/m/pay/{token}` és `/r/{token}` tokent `[redacted]`-ként naplózza (a
    százalék-kódolt és `/index.php`-előtagú alakot is), a `Referer` és a válasz `Location` fejlécét törli; az app csak a
    kanonikus alakra válaszol; az edge
    ugyanezt a `venture-infra`-ban kapja (HUMAN-QUEUE #162).
11. A `public_link_routes` a Platformé (`PublicLinkRoutes`, `OpaqueToken`, ADR 0007): olvasás token-hash szerint bárhonnan,
    beszúrás csak a kötött bérlőre (RLS), frissítés és törlés nincs. Visszavont token 404 (mint az ismeretlen), lejárt és
    kifizetett 410.
12. GDPR: a `description` és az `external_ref` nem tarthat vendégnevet (OpenAPI); az ügyfél elfelejtése a linkjei szabad
    szövegét üríti. A lejárt linkek és útvonalak megőrzési takarítása: BACKLOG „V4c-utó” (#151 után).

### A V4b eltérései (2026-12-12)

1. **A bizonytalan kimenetelű off-session terhelés 201 `processing`, nem hiba.** Az idempotencia-tár a 4xx/5xx választ
   elengedi, így egy hibaválasz után ugyanazzal a kulccsal ismételt kérés ÚJ fizetést és második terhelést nyitna. Ezért
   ha a szolgáltató nem válaszol (vagy a válasza után a rögzítés bukik el), a fizetés `processing`, a válasz 201 (a kulcs
   megjegyezve), és a 15 percenkénti söprögető (`ventpay:sweep-merchant-payments`) a rekord saját kulcsával
   (`merchant-payment:<id>:charge`) kérdez újra — 23 órán belül; utána nem terhel újra, hanem `critical` naplót ír és a
   futás elbukik: hogy megtörtént-e, egy ember dönti el a merchant Dashboardján (BACKLOG).
2. Az elutasított kártya a `/v1`-en **402 `payment-declined`** (`failure_code`, `instance` a fizetésre), és a fizetés
   `failed` (`merchant_payment.failed` is kimegy). A nem kártyás, végleges elutasítás (`failure_code: other`) is 402.
3. **`authentication_required` → új hosztolt Checkout a merchant fiókján** (`merchant-payment:<id>:checkout:1`, mentés
   nélkül), a ventPay `/r/{token}` linkjével; a `next_action` `{type: authenticate, action_url, expires_at}`, és
   `merchant_payment.requires_action` megy ki. Ha az oldal nem nyílik meg, a söprögető nyitja meg.
4. Off-session terheléshez is kötelező a `success_url`/`cancel_url`: a hitelesítő oldal ezekre tér vissza.
5. **A visszatérítés:** `POST /v1/merchant-payments/{id}/refunds` (`merchant_refunds.write`), összeg nélkül a teljes
   hátralévő összeg, `reason` a ventPay zárt listájából (a Stripe-ra képezve; az `appointment_canceled_by_merchant` →
   `requested_by_customer`). Válasz nélkül 201 `pending`; elutasítva 409 `merchant-refund-refused`, a sor `canceled`.
   A `refund_application_fee` csak nem nulla díjnál megy ki (a díj 0). A söprögető a hivatkozás nélküli nyitott sort
   23 órán belül ugyanazzal a kulccsal hívja újra, utána a terhelés teljes visszatérítés-listája dönt (nincs benne →
   `canceled`).
6. **Az esemény-feloldás:** a fizetési szándék- és visszatérítés-események a merchant FIÓKJÁN át találják meg a bérlőt
   (nincs `PaymentIntent`/`Refund` owner-claim), azon belül csak a ventPay tárolt szándék- vagy terhelés-azonosítóján
   át oldódnak fel, a tárolt fiókkal, világgal és összeggel egyeztetve. Ami nem a miénk: `ignored`, nem riasztás. A
   hosztolt Checkout saját szándékának eseménye is `ignored` (azt a Checkout-esemény rendezi).
7. A napi egyeztetés (`ventpay:reconcile-merchant-payments`, `ventpay.connect.reconcile_days` = 30) a saját fizetéseinket
   olvassa vissza tárolt azonosító szerint; a merchant fiókját nem listázza, így annak saját forgalma nem kerülhet be.
8. A mentett kártya törlése a mandátumot ITT vonja vissza előbb, aztán választja le a szolgáltatónál
   (`merchant-payment-method:<id>:detach`); a szolgáltatói hiba naplózott, a törlés nem vonódik vissza.
9. A Refund objektumnak nincs `livemode` mezője: a visszakérdezett világ a kérdező kulcs világa (#160 erősíti meg).
10. A `MerchantPayment` válaszban nincs `refunds` tömb (a tervezet sem kéri); a visszatérítéseket a
    `merchant_payment.refunded` webhook, az `amount_refunded` és — a review után — a
    `GET /v1/merchant-payments/{id}/refunds` mutatja (minden állapot, az elutasított is).

#### A V4b review utáni javítások (2026-12-12)

11. **A rekord a hívás ELŐTT véglegesített.** Az off-session fizetés `processing`-ként, a fiókjával születik és
    commitolódik, mielőtt a szolgáltatói hívás elindul; a `/v1` `Idempotency-Key` a hívóval együtt hash-elve (mint a
    #157 ujjlenyomata) a rekordhoz kötődik (`request_key`, bérlő + világ szerint egyedi), a visszatérítésnél is. A kötés
    túléli a 24 órás idempotencia-ablakot. A hívás közben elhaló folyamat után a
    megismételt kérés ugyanazt a rekordot és ugyanazt a szolgáltatói kulcsot kapja; a söprögető a hívás nélkül maradt
    sort is ugyanazzal a kulccsal rendezi. A 3. pontbeli `canceled` csak a **ki sem ment** kérésé
    (`GatewayRequestNotSent`: rossz azonosító, kifejezhetetlen összeg) — ilyenkor a kulcs felszabadul. Minden más, a
    kérés elindulása utáni saját hiba `processing`/`pending` + `critical`.
12. **Ellopott vagy csalárd kártya:** nulla újrapróbálás, a mandátum visszavonva és a kártya leválasztva egy
    tranzakcióban, aztán a szolgáltatónál is; a publikus `failure_code` marad `card_declined`.
13. **Idempotencia-ütközés nem elutasítás:** a Stripe `idempotency_error` / `idempotency_key_in_use` válasza „nincs
    válasz”, nem `failed`. A söprögető ismétlésére jövő nem kártyás elutasítás, a már nem érvényes mandátum, a leválasztott
    kártya vagy a terhelni már nem tudó merchant: **emberre vár** (`needs_attention_at`, egy `critical`), a söprögető
    kihagyja. A 23 órán túli kimenetel nélküli terhelés és a nap óta meg nem nyíló helyreállító oldal is így. **A 23 órán túl
    `processing`-ben ragadt vendég-jelenlétes első terhelésnél a függő klón és mandátum sorsa (megtartás, vagy leválasztás és
    visszavonás) is emberi döntés** — a `critical` szövege ezt kimondja; a `ventpay:reopen`-nel újranyitott fizetés
    döntésénél ezt kell mérlegelni. A soha nem csatolt klón leválasztásának szolgáltatói elutasítása csak `warning`
    (nincs mit leválasztani); a csatolté marad `critical`. Az ismétlés
    a fizetéssel tárolt fiókot használja, nem a merchant mostani kapcsolatát.
14. Az SCA-helyreállító Checkout előtt a declined PaymentIntent lemondva (`merchant-payment:<id>:cancel-intent`): egyszerre
    egy terhelni képes objektum él. A Checkout, a link és az esemény egy tranzakcióban rögzül.
15. A leválasztás szolgáltatói hibáját (nincs válasz) a söprögető ugyanazzal a kulccsal pótolja (`provider_detached_at`);
    a szolgáltató végleges elutasítása (pl. már leválasztott kártya) egy `critical` után lezárt, nem ismétlődik; a ki
    sem küldhető leválasztás és az elutasított visszatérítés-ismétlés emberre vár (`needs_attention_at`, egy riasztás).
16. A mentett kártyák listája lapozott (`limit`, `cursor`, `meta.next_cursor`); a `payment_method` uuid.
17. A napi egyeztetés (terhelés és visszatérítés) futásonként legfeljebb `ventpay.connect.reconcile_ceiling` (500) terhelést olvas, a
    legújabbtól; a szolgáltató korlátozása (429) vagy hallgatása a futást megállítja, semmit nem jelöl hibásnak.
18. Az `appointment_canceled_by_merchant` ok a Stripe felé nem megy ki (egyik Stripe-ok sem igaz rá). A Dashboardon adott
    visszatérítés csak olyan nyitott sorunkat veheti át összeg szerint, amelynek a hívása ténylegesen elment; a
    plafont csak egy nyitott sorunk miatt túllépő szolgáltatói visszatérítés auditba kerül + `critical`, nem kivétel.
    A még rögzítés alatt álló off-session hívás szándékának friss eseménye újrapróbálásra vár, nem vész el.
19. A Connect pénz-események tárolt törzséből a `receipt_url`, a `description` és a `metadata` kimarad.
20. **A mandátum plafonja terhelésenként értendő, darabszám- vagy gyakoriság-korlát nélkül** — termékdöntés,
    HUMAN-QUEUE #161.

### A V3a eltérései (2026-12-12)

1. **A fixture-ök dokumentációból valók, nem rögzítettek** (`tests/Fixtures/stripe/connect/README.md`): a platformfiók
   sandboxa a fióklétrehozást elutasította, mert a Connect nincs bekapcsolva (#150, a tulajdonos lépése). Az 5. pont V3-feltétele
   („a fiók konfigurációja a **rögzített** fixture-ben pontosan a #147 döntése”) addig csak a **kimenő kérésen** mért
   (`StripeConnectTest`), a válaszon nem. A #150 után a fixture-ök újrarögzítése kötelező, és egy eltérés az adaptert javítja.
2. A session `locale` mezője nem került vissza (6.5): a komponens a böngésző nyelvét használja; az SDK-val (V5) dől el.
3. A szolgáltató `invalid_request_error`-ja (pl. rossz adószám-formátum) ma 500 a `/v1`-en, szolgáltatói szöveg nélkül;
   saját kódos 422 a BACKLOG-ban. Az idempotencia-kulcs 24 órás élete utáni újrapróbálás második Stripe-fiókot nyithat
   (árva fiók PII-vel): az árvafiók-egyeztető és a Stripe-oldali törlés a #156 GDPR-útjában a BACKLOG-ban.

### A V6b terve és eltérései (2026-12-13)

**A döntés (#169 (b), Tamás, 2026-12-13):** a vendég platform-szintű mentett kártyája a merchant fiókjára klónozódik és
a vendég ottani ügyfeléhez csatolódik — de csak azután, hogy a vendég a merchantra szóló mandátumot a ventPay hosztolt
oldalán elfogadta (ugyanaz a szöveg és ugyanaz a visszhang-rögzítés, mint a V4a-ban). **Az ár, amit a tulajdonos vállalt:**
a csatolt kártyát a merchant a Stripe Dashboardról a ventPay mandátumán kívül is terhelheti (a merchant ÁSZF-je tiltja,
technikailag nem). **Kötelező enyhítés:** a ventPayen kívüli terhelés észlelése.

**Eltérések és megvalósítási döntések** (a tervhez képest, a #169 szövegén túl):
1. **A felkínálás a linken kérhető: `offer_saved_cards` (additív `/v1` mező, alapértelmezés `false`).** Csak
   `save_payment_method_for: off_session` + mandátum mellett (különben 422) — a kártya mandátum nélkül sosem megy a
   merchantra. Nélküle a `/m/pay` oldal a V4c-vel azonos.
2. **A vendég a `/m/pay/{token}` oldalon látja a SAJÁT platform-kártyáit** (márka, utolsó négy számjegy, lejárat —
   UI v2 D1; a szolgáltatói visszakérdezésből tárolt adat), a link vendégének kártyáit, nem mást: a kártya a link
   `customer_id`-jához tartozik, platform-mandátummal, nem leválasztva, a merchant szolgáltatójánál. Se vendégnév, se
   token az oldalon (a link továbbítható). Az űrlap: `POST /m/pay/{token}/card` (`payment_method`, `accept_mandate`,
   `mandate_digest`, `attempt`).
3. **A visszhang a megjelenített szöveg lenyomata** (`sha256(text_version "\n" text)`), amelyet a szerver a link
   mandátum-ajánlatából újraszámol; eltérő, hiányzó vagy „nem fogadom el” → 422, nincs szolgáltatói hívás.
4. **A kérés-kulcs az oldal kísérletéből** (`attempt`, oldalmegjelenítésenként egy): `sha256(merchant-payment-link:<link>:saved-card:<attempt>)`;
   dupla küldés = ugyanaz a fizetés, ugyanaz a kimenet; ugyanaz a kísérlet másik kártyával 409. A klón szolgáltatói
   kulcsa ebből (`merchant-pm-clone:…`), a csatolásé és a leválasztásé a kártya rekordjából.
5. **Sorrend, részleges állapot nélkül, és a ventPay maga SOSEM csatol (a security és a venture-reviewer BLOCKING
   észrevétele után):** (olvasás-ellenőrzés) → a vendég kliense a merchant fiókján (ha még nincs) → **klón** (az első
   írás előtti hívás: elutasított vagy válasz nélküli klón után nincs mandátum, kártya, fizetés) → egy tranzakció (a link
   sorzárja, élő hosztolt oldal lejáratása, **függő** mandátum (`merchant_mandates.pending_since`) + `merchant_payment_methods`
   sor `scope=platform`, `provider_attached_at` nélkül, a `processing` fizetés) → **vendég-jelenlétes terhelés** a
   merchant-ügyféllel és `setup_future_usage=off_session`-nal: a szolgáltató csatolja a kártyát, ha a terhelés sikerül.
   **Siker** → a mandátum életbe lép (`pending_since` törölve, `provider_attached_at` kitöltve, audit
   `merchant_mandate.activated`). **Bukott / canceled / expired** → a klón leválasztva (helyben azonnal, a szolgáltatónál a saját
   kulcsával, a söprögető befejezi), a mandátum visszavont, auditálva. **Félbehagyott `requires_action`** (vagy bármi, ami a
   határidőig — `ventpay.connect.pending_clone_minutes`, 120 — függő marad, és nincs folyamatban lévő pénz) → a söprögető
   (`sweepPending`) ugyanígy leválasztja. A függő mandátumú kártya nem listázott, és off-session nem terhelhető; a söprögető
   a vendég-jelenlétes első terhelést a csatolatlan klónon is megismétli (az az, ami csatol), minden mást emberre bíz.
6. **Az első terhelés vendég-jelenlétes és 3DS-t kér** (`setup_future_usage=off_session`,
   `payment_method_options[card][request_three_d_secure]=any`, nem `off_session=true`): a vendég az oldalon van; ha a kibocsátó
   a vendéget kéri (3DS — a `any` mellett a jellemző út), a ventPay saját `/r/` linkje **ugyanannak a PaymentIntentnek a saját
   kihívás-oldalára** (`next_action.redirect_to_url`, https-re és a Stripe-adapter `ventpay.connect.challenge_hosts`
   listájára — alapértelmezés `hooks.stripe.com` — korlátozva; más host nem következő lépés) visz, `return_url`-lel a ventPay
   `/m/pay/done` oldalára. **A `POST /m/pay/{token}/card` nem irányít át** (a CSP `form-action` a POST átirányítási láncát is
   köti, és a lánc a bank oldalán végződne): 200-as ventPay-közbenső oldalt ad, egyetlen sima linkkel a `/r/`-re (új
   legfelső szintű navigáció, a `form-action` nem érvényes rá, a bank további átirányításai szabadok); a `/r/` link a függő
   klón határidejéig (`pending_clone_minutes`) él, és egy élő linkje mellett a söprögető ismétlése nem ad ki másikat. Az
   `/m/pay/done` és `/canceled` a Stripe `payment_intent_client_secret`-et hordó lekérdezésével 303-mal a lekérdezés nélküli
   címre vált (`no-referrer`, `no-store`), a Caddy web-tier naplója e két oldal teljes lekérdezését kitakarja (HUMAN-QUEUE #170 az edge-re).
   **A 3DS-út élő böngészős igazolásra vár a #150 sandboxban — addig nem „megoldott”.** A szándékot **nem** mondjuk le és **nincs** mentés nélküli helyreállító Checkout (V4b ezen az úton nem fut): a
   mentés a szándékon él (`setup_future_usage`), a siker eseménye (visszakérdezve) a megszokott `afterGuestPresent` úton
   aktivál és csatol; a kudarc leválaszt, a félbehagyott kihívást a söprögető a határidő után (a nyitott szándék
   lemondásával együtt) zárja. Az ismételt esemény nem ad ki új linket. A későbbi off-session terhelések
   a mandátum szerint mennek. A `merchant_payments.guest_present` oszlop mondja ki: a `/v1`-en `off_session: false`, és
   **nem számít a mandátum napi korlátjába és a #168 elbukott kísérletei közé sem** (a vendég jelen volt).
7. **A mandátum plafonja és napi korlátja (#161/#168) a klónra ugyanúgy él** — az off-session terhelések a megszokott
   `context()`-en és `withinDailyLimit()`-en át. A korábbi, ugyanarra a kártyára szóló aktív klón újrafelhasználódik
   (nincs második klón; **a régi mandátum érvényben marad**, az újabb függő (`merchant_payment_methods.pending_mandate_id`),
   és csak a sikeres első terhelés `activate()`-je cseréli: a régit ugyanabban a tranzakcióban vonja vissza, auditálva
   (`merchant_mandate.revoked`). Bukásnál vagy elhagyott kihíváson csak az ÚJ, függő mandátum vonódik vissza — a kártya
   csatolt és a régi mandátum él: egy továbbított link birtokosa nem ölheti meg a vendég meglévő mandátumát). Ha a kártyával már van folyamatban lévő kísérlet, a második nem klónoz és nem vág el
   semmit (409-szerű „folyamatban” oldal).
8. **A visszavonás** a vendég kártya-törlésével (`DELETE …/payment-methods/{id}`) a megszokott úton megy; **a platform-kártya
   leválasztása (a platform-mandátum visszavonása) és az ügyfél elfelejtése (`ForgetCustomer`) minden belőle klónozott
   merchant-klónt leválaszt és a mandátumukat visszavonja** (`cloned_from_payment_method_id` szerint, auditálva); és a **merchant
   lekapcsolásakor** (`rejected` / `disconnected`) a `scope=platform` kártyák mandátuma helyben azonnal visszavont; a
   szolgáltatónál a söprögető választja le (a `disconnected` fiókon nincs mit hívni: ott a `provider_detached_at`
   azonnal kitöltődik). A merchant saját mentett kártyái (V4a) érintetlenek.
9. **Az észlelés (a kötelező enyhítés):** a Connect `payment_intent.*` esemény csak trigger. Ha nincs ventPay-fizetés az
   intentre, és a merchantnak van klónozott kártyája, a PaymentIntentet visszakérdezzük (fiók, világ ellenőrizve); ha a
   kártyája egy ventPay-klón → `merchant_off_platform_charges` megfigyelés (egyedi: szolgáltató + világ + intent), auditálva
   és kimenő `merchant.off_platform_charge_detected` eseménnyel (egyszer). **Nincs pénztükör, nincs főkönyvi tétel.** Ha
   a merchantnak nincs klónozott kártyája, **semmit nem kérdezünk vissza** (a saját forgalma nem terheli a szolgáltató
   limitjét). A saját, a válasz rögzítése előtt megszakadt terhelést a visszakérdezett szándék **címkéje** (`metadata`: a ventPay
   saját fizetés-azonosítója) különbözteti meg: csak ha a címke egy, a klónon folyamatban lévő (`processing`, szándék nélküli,
   23 óránál fiatalabb) ventPay-fizetést nevez, `NotYet`; a címke csak címke — a Dashboardon bárki írhat ilyet, ezért minden
   más (ismeretlen, elavult, más kártyás) címke megfigyelés lesz.
   A szolgáltatói hallgatás újrapróbálást jelent. **Korlát (nyíltan):** csak a ventPay által klónozott kártyára; a
   merchant más kártyáin tett terhelés a merchant ügye. A jelzés a Stripe Connect-eseményére épül: amíg az esemény
   nem érkezik meg, a terhelés nem látszik (a reconcile csak saját rekordokat kérdez vissza).
10. **Admin:** a merchant adatlapja (`finance`, csak olvasható) jelzést és listát mutat (ventPay-azonosítók, összeg, állapot,
    a kártya márkája és utolsó négy számjegye; szolgáltatói hivatkozás nincs). A merchantok listájának sorai változatlanok.
11. **Dokumentáció-alapú a #150-ig:** a Stripe klónozási/csatolási kérések és válaszok alakja
    (`tests/Fixtures/stripe/connect/README.md`, „Connect V6b”) a dokumentációból származik; a sandbox-futás után
    frissítendő. A `CONNECT_LIVE` kapcsoló érintetlen (kikapcsolva az éles világ 409-cel utasít el, a klónozás is).
