# ADR 0012 — Connect-orchestráció a bérlő merchantjainak (sub-merchant), facilitator nélkül

**Állapot:** Elfogadva (2026-12-11, tulajdonos) — #147: full Dashboard + Accounts v1 `controller`; #149: (A) átlátszatlan
`client_bootstrap`; #154: Stripe Checkout (nem beágyazott Payment Element); #155 (a): a (2) út, Laravel `Encrypter` külön kulccsal
**Kapcsolódó:** ADR 0001 (orchestrátor, nem szolgáltató), ADR 0003 (wizard), ADR 0004 (`livemode`), ADR 0005 (step-up),
ADR 0007 (publikus tokenes oldalak); specifikáció 1., 2.3, 2.4, 2.5, 12., 13., 21.1, 23.; terv:
`docs/plans/connect-orchestration.md`; OpenAPI-tervezet: `docs/openapi/drafts/ventpay-v1-connect.yaml`;
HUMAN-QUEUE #140, #147–#156 (a #146 a V1-é)
**Érinti:** Payments, Customers, Invoicing, Ledger (csak negatívan: nem ír), Webhooks, Platform, Admin, SDK

## Kontextus

A Vemoa (bérlő: `vemoa`) foglalási SaaS fodrászoknak, kozmetikusoknak és más szolgáltatóknak. A szolgáltatók
vendégei a foglaláskor előleget vagy teljes árat fizetnek, később a maradékot, és a szolgáltató mentett kártyára
le nem mondott időpont díját is terhelheti. Ez nem a Venture CO bevétele: a szolgáltató a kereskedő, a Venture CO
(és a Vemoa) csak a szoftvert adja.

A tulajdonos 2026-12-11-i döntései (a prompt 0. pontja):

1. A ventPay **technikai proxy marad**, nem lesz fizetési intézmény. A vendég pénze a szolgáltató **saját Stripe
   Connect fiókjába** folyik, **direct charge**-dzsal; a merchant of record a szolgáltató. `FACILITATOR_LIVE`
   marad `false`, a `platform_accounts` / `kyc_profiles` / `payouts` váz érintetlen.
2. KYC-t a ventPay **nem** végez: a Stripe beágyazott onboarding-komponense végzi.
3. A `vemoa` bérlő **saját előfizetése** visszaáll Stripe-ra; az Elavon adapter marad (V1, külön PR).
4. A fogyasztó app PSP-t nem lát (7. tiltás). Ami a böngészőben Stripe-ot igényel, azt az `@venture-co-group/sdk`
   csomagolja.
5. A merchant **kap Stripe Dashboardot**, a **veszteséget a merchant viseli** (a behajthatatlan negatív egyenleget a
   Stripe, nem a Venture CO), a Stripe-díjat a merchant fizeti. Dashboard: alapból Express; ha a full érdemben
   jobb, a V0 indokolja.
6. A vendégnek szóló számlát a ventPay állítja ki a meglévő Számlázz.hu adapterrel, **merchantonként külön
   agent-kulccsal**, a merchant nevében (V7, kötelező).

A specifikáció 1. fejezete eddig is így írta: „A pénz a merchant saját PSP-fiókjába folyik; a ventPay ezt tükrözi és
értelmezi.” Ez az ADR a „merchant” szót kiterjeszti a bérlő ügyfeleire is, akik maguk is kereskedők.

## Döntés

### 1. Fogalom: a merchant

- **Merchant** = a bérlő ügyfele, aki maga is kereskedő (egy fodrászszalon). A bérlőhöz tartozik: `tenant_id` +
  `livemode`, RLS-sel mindkettőre (ADR 0004), a `mode_scoped_tables` listán.
- A fogyasztó app a saját hivatkozásával címzi: `external_ref`, a `customer_ref` mintájára
  (`<app-előtag>:<opak-azonosító>`, a service client előtagjával kikényszerítve, egyedi
  `(tenant_id, livemode, external_ref)`-re).
- A merchant **nem** `customer` (a bérlőnek nem fizet a ventPay-en át), és **nem** `platform_account` (az a
  facilitator mód fogalma, ahol a ventPay tartja a pénzt). Külön tábla: `merchants`.
- Egy merchantnak világonként **egy** PSP-fiókja van (`merchant_gateway_accounts`, a szolgáltató neve és a fiók
  azonosítója kizárólag itt és az adapterben; a `/v1` soha nem adja ki).
- **A vendég** a bérlő `customers` táblájának tagja (platform-szintű ügyfél, a meglévő `customer_ref`-fel); a
  merchant fiókján lévő ügyfél-objektum (connected-account Customer) a `merchant_customers` tükörben él.

### 2. Pénzáram: direct charge a merchant fiókján

- Minden terhelés a merchant fiókján jön létre, a platform titkos kulcsával és a `Stripe-Account` fejléccel
  ([Direct charges](https://docs.stripe.com/connect/direct-charges?platform=web&ui=stripe-hosted),
  [Authentication](https://docs.stripe.com/connect/authentication)). A PaymentIntent, a Charge, a visszatérítés és a
  vita a merchant fiókján él; a platform a `Stripe-Account` fejléccel olvassa őket.
- A Stripe-díjat a Stripe a merchant egyenlegéből vonja le („deducts the Stripe fee from the connected account's
  balance”).
- **Platformdíj** (a `/v1`-ben `platform_fee`, a Stripe-ban `application_fee_amount`): **csak a bérlő
  beállításából** (`percent_bps` + `fixed`), kérésenként és merchantonként nem adható meg; **alapból 0**. A díj =
  `fixed` + az összeg `percent_bps`-e, **egy** kerekítéssel (lefelé), és szigorúan kisebb a terhelésnél (a Stripe
  szerint pozitív és kisebb; részleges befogásnál is a teljes díjat szedi). Nullánál a paramétert nem küldjük. A 6.
  pont szerint a díj addig 0 marad, amíg nincs jóváhagyott számlatükör-sora.
- **Visszatérítés:** `POST /v1/refunds` a merchant fiókján. A ventPay alapból `refund_application_fee=true`-t küld
  (teljes visszatérítésnél a teljes díj, részlegesnél arányos rész megy vissza), így a merchant nem fizet díjat
  egy visszaadott szolgáltatás után. A ventPay a saját tükrében a díj visszatérített részeit **largest remainder**
  módszerrel osztja a részleges visszatérítések között, így a részek összege bitre egyenlő a díjjal; a tükör a
  visszakérdezett `application_fee` visszatérítéseit követi, eltérésnél riaszt (property-based teszt, V2b).
  Tulajdonosi megerősítés: HUMAN-QUEUE #153 (d).
- **Vita:** a Stripe a vitatott összeget a merchant egyenlegéből vonja le, a platformdíjat nem téríti vissza
  automatikusan ([Disputes on Connect](https://docs.stripe.com/connect/disputes)). A ventPay csak tükröz.
- **Mentett kártya és off-session terhelés:** `setup_future_usage=off_session` a merchant fiókján; később
  `off_session=true` + `confirm=true` + `payment_method` + `customer` a `Stripe-Account` fejléccel
  ([Direct charges on multiple accounts](https://docs.stripe.com/connect/direct-charges-multiple-accounts)).
  SCA-igénynél a hibakód `authentication_required` ([Error codes](https://docs.stripe.com/error-codes)): a ventPay
  `requires_action`-t ad a saját `action_url`-jével (`/r/{token}`, 3.0.3 minta), **csendes újrapróbálás nincs**
  (12.3). A visszahozott vendég új, on-session Stripe Checkouton fizet (lásd a 7. pontot: beágyazott
  `confirmPayment` nincs).

### 3. A Stripe-fiók konfigurációja

**3.1 A felelősség-kombináció (eldöntve, prompt 0.5).** Accounts v1 `controller`-rel:

| Tulajdonság | Érték | Jelentés |
|---|---|---|
| `controller.requirement_collection` | `stripe` | a követelményeket (KYC) a Stripe gyűjti és frissíti |
| `controller.losses.payments` | `stripe` | a behajthatatlan negatív egyenleget a Stripe viseli, nem a Venture CO |
| `controller.fees.payer` | `account` | a Stripe a díjat közvetlenül a merchanttól szedi; a platformra Connect-díj nem esik |
| `controller.stripe_dashboard.type` | `full` (javaslat) vagy `express` | lásd 3.3 |

Források: [Migrate to controller properties](https://docs.stripe.com/connect/migrate-to-controller-properties)
(„If you create an account without specifying any controller properties, the default values match the behavior of
a Standard account”), [Design an integration](https://docs.stripe.com/connect/design-an-integration),
[Direct charges fee payer behavior](https://docs.stripe.com/connect/direct-charges-fee-payer-behavior),
[Integration recommendations](https://docs.stripe.com/connect/integration-recommendations) (direct charge:
„Negative Balance Liability: Stripe”). A Stripe-felelősséggel a [Managed Risk](https://docs.stripe.com/connect/risk-management/managed-risk)
automatikusan életbe lép. Listaáras szerződésnél díj nélkül, egyedi árazásnál felárral. A Stripe-felelős platform
**nem** függesztheti fel a merchant fizetéseit vagy kifizetéseit, és Treasuryt, Issuingot nem használhat
([Risk management](https://docs.stripe.com/connect/risk-management)).

A beállítás **utólag nem változtatható** („You can't change the controller.stripe_dashboard.type of an existing
connected account”; a v2 `defaults.responsibilities` sem). A dashboard típusa tehát merchantonként végleges.
Később csak új fiókkal lehet váltani, ezért ezt a döntést a V3 előtt kell meghozni.

**3.2 Accounts v1 `controller`, nem Accounts v2 — javaslat, indoklással.** A Stripe új integrációhoz az Accounts v2-t
ajánlja ([Account creation](https://docs.stripe.com/connect/accounts-v2/account-creation)). Mégis v1-et javaslok, mert:

- (a) a meglévő adapter (`Payments/Infrastructure/Stripe/`) a v1 **snapshot** eseményekre és a
  `Stripe-Signature`-ra épül. A v2 fiók-eseményei **thin** események
  (`v2.core.account[requirements].updated`, …), külön **event destination** kellene hozzájuk, külön titokkal, és az
  eseményt a v2 events API-ból kellene lekérni ([Event destinations](https://docs.stripe.com/event-destinations),
  [Connect webhooks, v2](https://docs.stripe.com/connect/webhooks?accounts-namespace=v2)). Ez egy második
  bejövő csővezeték volna egyetlen eseménycsaládért.
- (b) A v2 fiókot a v1 végpontok elfogadják („You can use Accounts v2 and still pass a v2 Account ID to an Accounts
  v1 API endpoint”), de explicit direct-charge példát `Stripe-Account` + v2-azonosítóval nem találtam.
- (c) A v2 elérhetősége fiókonként tiltható (`accounts_v2_access_blocked: Accounts v2 is not enabled for your
  merchant`), és a GA-státusza a dokumentációból nem állapítható meg.
- (d) A v1 `requirements` tömbjei (`currently_due`, `past_due`, `eventually_due`, `pending_verification`,
  `disabled_reason`) pontosan azt adják, amit a publikus API normalizál
  ([Handle verification, v1](https://docs.stripe.com/connect/handling-api-verification?accounts-namespace=v1)).

A felelősség-kombinációt a v2 is ugyanígy tudja (`dashboard`, `defaults.responsibilities.fees_collector=stripe`,
`losses_collector=stripe`, [Accounts v2 create](https://docs.stripe.com/api/v2/core/accounts/create)). A váltás az
adapteren belül maradna, a domainhez és a `/v1`-hez nem kellene nyúlni. **Döntés: HUMAN-QUEUE #147.**

**3.3 Express vagy full Dashboard — a javaslat: full.** A tulajdonos alapértéke az Express. A doksi alapján a fullt
javaslom — **a tulajdonos döntése (2026-12-11, #147): full Dashboard, Accounts v1 `controller`**:

| Szempont | Express | Full |
|---|---|---|
| API-verzió | Express + `losses.payments=stripe` + `fees.payer=account` **csak a `2026-11-18.endive`-től** megengedett ([v1 changelog](https://docs.stripe.com/changelog/endive/2026-11-18/express-accounts-v1-stripe-owned-pricing-negative-balance-liability), [v2 changelog](https://docs.stripe.com/changelog/endive/2026-11-18/express-accounts-v2-stripe-owned-pricing-negative-balance-liability)). A repó `2025-08-27.basil`-ra van rögzítve; a Connect-hívásoknak külön verzió kellene, és a kombináció három hetes | a Standard-alapértelmezés: a `basil`-on is működik, a meglévő verzió marad |
| Díjviselkedés | „the fee behavior for direct charges on Express accounts varies between Stripe features” ([Integration recommendations](https://docs.stripe.com/connect/integration-recommendations)) | egyértelmű: a Stripe a merchanttól szed |
| Belépés | csak platform-generált egyszeri link (`POST /v1/accounts/:id/login_links`) vagy `connect.stripe.com/express_login` SMS-/e-mail-kóddal; sandboxban csak a platform linkjével | `dashboard.stripe.com`, bármikor, közvetlenül |
| Mit tehet a merchant | egyenleg, tranzakciók, kifizetések, bankszámla-csere; Stripe-felelősségnél a fizetések megtekintése, a visszatérítés és a vitakezelés **nem kapcsolható ki** ([Customize Express](https://docs.stripe.com/connect/customize-express-dashboard)) | mindez, plusz saját Radar-szabályok („can't define their own Radar rules without the full Stripe Dashboard”), API-kulcsok, Stripe Apps |
| Hordozhatóság | a fiók a platformon át él | önálló Stripe-fiók: ha a merchant elhagyja a Vemoát, a fiókja és a története megmarad |
| Kockázat a ventPay-nek | kisebb felület, kevesebb sávon kívüli változás | több sávon kívüli változás (a Dashboardon indított visszatérítés, vita, a fiók leválasztása a platformról: `account.application.deauthorized`). Ezeket a 3.4 kezeli |
| Egyszerűség a fodrásznak | egyszerűbb felület | összetettebb felület |

Mindkettőnél ugyanaz: Stripe-felelősségnél **kötelező** az onboarding-, a fiókkezelő és az értesítő-sáv beágyazott
komponens ([Design an integration](https://docs.stripe.com/connect/design-an-integration)). A Stripe-azonosítás
felugró ablakban történik, nem kapcsolható ki (4. pont).

**Indoklás a full mellett:** a stabil API-verzión működik, a díjviselkedése egyértelmű, a merchant saját, hordozható
Stripe-fiókot kap, és a ventPay a sávon kívüli változásokat úgyis kezeli. Az Express egyszerűbb felülete akkor ér
többet, ha a tulajdonos szerint a fodrászoknak a full Dashboard elriasztó. Ha az Express marad, a Connect-hívások
`Stripe-Version`-je külön konfiguráció lesz (`STRIPE_CONNECT_API_VERSION=2026-11-18.endive`), a meglévő hívásoké
változatlan.

**3.4 Következmények (prompt (a)–(d)).**

- **(a) Mit lát a merchant az onboardingban.** Stripe-felelős követelménygyűjtésnél az azonosítás kötelező:
  „Authentication is required for connected accounts where Stripe is responsible for collecting updated information
  when requirements change.” Formája: „a popup to a Stripe-owned window. The connected account must authenticate
  before they can continue their workflow.” A felugró ablak nem szüntethető meg, a
  `disable_stripe_user_authentication` ennél a konfigurációnál nem lehet `true`
  ([Get started with embedded components](https://docs.stripe.com/connect/get-started-connect-embedded-components?platform=web),
  [Account management](https://docs.stripe.com/connect/supported-embedded-components/account-management)). Az Express
  Dashboard leírása szerint a belépés SMS-ben vagy e-mailben küldött kóddal megy. Hogy a beágyazott ablakban a
  merchant új Stripe-fiókot hoz-e létre, vagy egy meglévővel lép be, azt a doksi nem írja le. **A V3 sandbox-próbája
  rögzíti képernyőképpel** (HUMAN-QUEUE #148). Az ÁSZF-et a Stripe kéri el. A platform nem fogadhatja el a merchant
  nevében: `tos_acceptance_on_behalf_not_allowed`.
- **(b) Sávon kívüli változás.** A merchant a Dashboardon maga is visszatéríthet, vitát kezelhet, adatot módosíthat.
  A ventPay ezt **webhook → visszakérdezés** úton fogadja, és a tükörtáblái a Stripe-ot követik, nem fordítva. A
  ventPay-en kívül indított visszatérítés `merchant_refunds` sorként jelenik meg, `origin = provider`-rel, és ugyanúgy
  kimegy a `merchant_payment.refunded` esemény. A full Dashboarddal a merchant le is választhatja a fiókját a
  platformról (`account.application.deauthorized`): ekkor a merchant `disconnected` állapotú lesz, új terhelés nem
  indítható. Ez additív érték a prompt állapotlistáján.
- **(c) Vita és negatív egyenleg** a merchant fiókján marad, a ventPay csak állapotot tükröz (`merchant_disputes`).
  Főkönyvi tétel és entitlement-döntés nincs.
- **(d) A Stripe-díj** a merchant fiókján terhelődik. A ventPay nem könyveli és nem tükrözi tételesen; a fizetés
  sorában a `provider_fee` mező tájékoztató, a visszakérdezett balance transactionből.

**3.5 Ország és pénznem.** A beágyazott komponens tud magyarul (`hu-HU`). A HUF-ot a Stripe kifizetésnél
nulla tizedesjegyűnek kezeli, terhelni két tizedessel lehet; a minimális terhelés 175,00 HUF
([Currencies](https://docs.stripe.com/currencies)). Ez kizárólag a Stripe adapter dolga (`StripeAmountMapper`),
a domain nem tud róla. **Nem igazolt a dokumentációból**, hogy Magyarország connected-account ország-e, és hogy a
magyar fiók HUF-ban számol-e el: a country-support oldal 404-et adott, a táblák nem jelentek meg. Ez a V3 előtti
kapu (HUMAN-QUEUE #148, a Connect-beállítások ország-listája a Dashboardon).

### 4. Onboarding: Account Session + beágyazott komponensek

- A ventPay a merchant fiókját **előtöltve** hozza létre (`POST /v1/accounts`: `country`, `email`,
  `business_type` (`individual` | `company` | `non_profit`), `company[name]`, `company[tax_id]`, `company[vat_id]`,
  `company[address][…]`, `company[phone]`, `individual[…]`, `business_profile[url]`, `business_profile[mcc]`,
  `business_profile[name]`, `business_profile[product_description]`, `default_currency`, `metadata`, és
  `capabilities[card_payments][requested]=true`; [Create an account](https://docs.stripe.com/api/accounts/create)).
  A tevékenység-kategória ventPay-kód (`hair_salon`, `beauty_salon`, `massage`, `fitness`, `health_practitioner`,
  `other_personal_service`). A Stripe MCC-re az adapter képez le, zárt táblával
  ([Setting MCC](https://docs.stripe.com/connect/setting-mcc)).
- A fogyasztó app rövid életű sessiont kér: `POST /v1/account_sessions` az `account`-tal és a komponensekkel
  (`account_onboarding`, `account_management`, `notification_banner`, mindegyik `enabled=true`;
  [Create an Account Session](https://docs.stripe.com/api/account_sessions/create)). A `client_secret` egyszer
  használható és hamar lejár („A client secret is single-use and expires shortly after you create the
  AccountSession”). A Connect.js lejáratkor maga kér újat a `fetchClientSecret` visszahívással. A ventPay ezért
  sessiont **minden kérésre újat** ad, tárolni nem tárolja (az idempotencia-tárban sem, a `checkout-sessions` `url`
  mintájára).
- Az onboarding komponens `collectionOptions`-szel a `currently_due`-t kéri (alapértelmezés). A V5 eldöntheti, hogy
  előre gyűjti-e az `eventually_due`-t is
  ([Account onboarding](https://docs.stripe.com/connect/supported-embedded-components/account-onboarding?platform=web)).
  Kilépéskor (`onExit`) az SDK a ventPay-től kéri a merchant állapotát. A ventPay a fiókot visszakérdezi, a böngésző
  szavát nem veszi át.
- **Natív app:** „You can't use Connect embedded components in embedded web views inside mobile or desktop
  applications.” A hosztolt onboarding-oldal (`https://onboard.ventureco.app/m/onboarding/{token}` — saját originen, lásd lent)
  ezért **a rendszerböngészőben** nyílik (iOS `ASWebAuthenticationSession`, Android Custom Tabs), nem WebView-ban. A token az
  ADR 0007 szerinti `OpaqueToken`: egyszer használható, 30 percig él, és a visszatérő deep link csak a bérlő
  engedélyezett listájáról jöhet (`tenant_return_urls`). A Stripe natív SDK-ja alternatíva lehetne, de az a Vemoa
  kódjába PSP-t hozna (7. tiltás).
- **Saját origin (tulajdonosi döntés, 2026-12-12):** a hosztolt onboarding (landing, komponens-oldal, a nonce-os
  frissítés, az üzenetoldalak) **kizárólag** a saját hosztján él — élesben `onboard.ventureco.app` (az `init-env.sh` írja; üresen zárva), a
  `pay.ventureco.app` testvére, az admin originjével soha nem közös (`ventpay.connect.hosted_onboarding_url`,
  `VENTPAY_HOSTED_ONBOARDING_URL`). **Indok:** az admin originjén harmadik fél szkriptje soha nem fut. A fő hoszton
  a `/m/onboarding` 404, az onboarding-hoszton minden más 404; az onboarding-hoszt sütit nem állít, a munkamenet-süti
  a fő hoszthoz kötött (`SESSION_DOMAIN` üres). A `ventpay:verify-deployment` megáll, ha a két hoszt egyezik, vagy a
  munkamenet-süti kiterjedne az onboarding-hosztra. Edge: `deploy/onboard.caddy`, HUMAN-QUEUE #167.

### 5. A 7. tiltás és a böngészőoldali Stripe

A Connect.js-nek publikus kulcs és `client_secret` kell. A doksi a „publishable key for your integration”-t kéri;
hogy ez a platformé, abból következik, hogy a `client_secret` jelöli ki a fiókot. A V3 sandboxa igazolja. A meglévő
`/v1` precedense ennél szigorúbb: a `payment.requires_action` óta a szolgáltató címe és a `client_secret` nem jön át
(3.0.3).

**Javaslat (A): egyetlen átlátszatlan mező.** A session-válasz:
`{ mode, components, client_bootstrap: "<base64url>", expires_at }`. A `client_bootstrap` verziózott, átlátszatlan
blob: a **fejléce** mondja meg az SDK-nak, melyik szolgáltató komponensét töltse be, a **teste** a rövid életű
session titkát és a publikus kulcsot hordozza. Csak az SDK bontja ki. A publikus API sémájában, leírásaiban és
értékeiben tehát **semmilyen PSP-név nincs** — sem `publishable_key`, sem `client_secret`, sem
`provider_component`. **Eltérés a prompttól:** a prompt egy `provider_component: "stripe_connect_js"` mezőt írt; a
contract-guard review szerint az a fogyasztó backendjének forgalmába és a generált SDK-típusokba is bejuttatná a
PSP-nevet, és fölösleges, mert a blob fejléce ugyanazt tudja. Ha a tulajdonos mégis a külön mezőt kéri, az
egy semleges érték legyen (pl. `embedded_v1`), ne PSP-név. A fogyasztó backend a blobot nem naplózhatja és nem
tárolhatja (titkot hordoz); ezt a `docs/webhook-consumers.md` mellé írt SDK-útmutató köti ki. **A PSP-szivárgás
szerződéses tesztje ma nincs** (a `ventpay-v1.yaml`-ban egyetlen PSP-név sincs, és nem is teszteli semmi): a V2a
ELŐBB ezt írja meg (a `/v1` OpenAPI-ban és válaszaiban nincs `stripe`, `acct_`, `pk_`, `sk_`, `cs_`, `pi_` minta; a
`client_bootstrap` az egyetlen átlátszatlannak deklarált mező), és csak utána jöhet a mező. A böngésző a blob
kibontása után közvetlenül a szolgáltató domainjeit hívja (szkript, API); ezt a fogyasztó app CSP-jének engedni
kell — a V5 SDK-útmutatója sorolja fel a domaineket a szolgáltató dokumentációjából.

**Alternatíva (B): csak hosztolt oldal.** Weben is a `pay.ventureco.app/m/onboarding/{token}` nyílik új lapon vagy
felugró ablakban. Ekkor a böngészőbe a ventPay-en kívül semmi nem kerül, és az SDK-ban nincs Stripe-kód. Ára: a
merchant elhagyja a Vemoa felületét, és az értesítő-sáv nem lehet a Vemoa admin felületén. Iframe-be ágyazott
ventPay-oldalt **nem** javaslok: a Stripe-azonosítás felugró ablakot nyit, a Payment Elementet a Stripe nem
ajánlja iframe-be („Avoid placing the Payment Element within another iframe”), és a harmadik féltől jövő sütik
tiltása kiszámíthatatlanná tenné.

**Döntés (tulajdonos, 2026-12-11, #149): (A).**

### 6. Könyvvitel: a merchant forgalma nem a Venture CO bevétele

- A merchant-fizetés, -visszatérítés és -vita **nem** ír főkönyvi tételt. Külön, RLS-es tükörtáblákban él
  (`merchant_payments`, `merchant_refunds`, `merchant_disputes`), a `/reporting/ledger`, a `/reporting/revenue` és a
  ventOS pénzügyi nézete nem látja. **Aranyminta rögzíti** (`tests/Golden/`): merchant-fizetés, -visszatérítés és
  elvesztett vita → **nulla** `journal_entries` sor.
- **A platformdíj** a Venture CO Group Kft. platformfiókjába folyik, tehát a Venture CO pénzmozgása. Csak az
  könyvelődik, a számlatükör könyvelő által jóváhagyott sorára (javaslat: 4100 alá egy „platformdíj” bevételi
  alszámla, a Stripe-egyenleg 1100-as tükrével szemben). Amíg nincs jóváhagyott sor, **a díj 0**: a bérlő
  díjbeállítása (`percent_bps`, `fixed`) a `verify-deployment` szerint és írásakor sem lehet 0 fölött (HUMAN-QUEUE
  #153); a `/v1`-ben a díj kérésben nem is adható meg. Ha a sor megvan: aranyminta, hogy egy platformdíjas fizetés **pontosan a díjat** könyveli,
  a visszatérített díj ellentételezéssel fordul.
- **Ki számláz a platformdíjról** a merchantnak (a Venture CO vagy a bérlő, mikor, milyen áfával): adótanácsadói
  kérdés (#153). Amíg nincs válasz, a díj 0, tehát nincs mit számlázni.

### 7. Fizetőfelület és PCI: Stripe Checkout, nem beágyazott Payment Element

A meglévő rend szerint a ventPay és a Vemoa a Stripe Checkoutra irányít át, nem ágyaz be. A SAQ A ezen áll
(`docs/pci-saq-a-kitoltes.md`, spec 21.1). Az ADR 0007 kimondja: beágyazott Elements esetén a ventPay SAQ A-EP
volna. A Stripe biztonsági útmutatója a SAQ-típusokról nem nyilatkozik
([Security guide](https://docs.stripe.com/security/guide#validating-pci-compliance)). A merchant-fizetés ezért
**Stripe Checkout Session a merchant fiókján** (direct charge, `Stripe-Account` fejléc,
`payment_intent_data[application_fee_amount]`, `payment_intent_data[setup_future_usage]`,
[Direct charges, Stripe-hosted](https://docs.stripe.com/connect/direct-charges?platform=web&ui=stripe-hosted)). A
`POST /merchant-payments` a ventPay saját átirányító linkjét adja (`/r/{token}`), nem a Stripe címét.

- A Checkout Session legfeljebb 24 óráig él (`expires_at`: 30 perc – 24 óra,
  [Create a Checkout Session](https://docs.stripe.com/api/checkout/sessions/create)). A **fizetési link**
  (`/merchant-payment-links`) ezért ventPay-link (`/m/pay/{token}`, lejárata bérlőnként konfigurálható, legfeljebb
  14 nap). Linkenként **egy élő** Checkout Session van: egy új megnyitás előbb lejáratja a korábbit
  (`POST /v1/checkout/sessions/{id}/expire` a merchant fiókján — ⚠️ a V4c fixture-rel igazolja), és csak utána nyit
  újat, a link azonosítójából és a nyitás sorszámából származtatott idempotencia-kulccsal. Ha a lejáratás és egy
  fizetés versenyt fut, és mégis két sikeres fizetés jön, a második **automatikusan visszatérül** (V4c elfogadási
  feltétel).
- **Mandátum (12.3).** A kártyamentés hozzájárulását a **vendég** látja és fogadja el a hosztolt oldalon — a
  `/m/pay` oldalon (link) vagy a Checkout oldalán (a Checkout saját hozzájárulás-gyűjtésével vagy egyedi szövegével,
  ⚠️ a pontos paramétert a V4a igazolja a doksiból; **V4a, 2026-12-12:** `custom_text[submit][message]`, ≤ 1200
  karakter, mert a `consent_collection[terms_of_service]` a merchant Dashboardján beállított ÁSZF-URL-t követeli meg —
  PLAN „A V4a eltérései") —, és a ventPay a **visszakérdezett megerősítésből** rögzíti:
  szöveg, verzió, idő, és a vendég kérésének országkódja a ventPay saját oldalán (nem a hívó szerveréé).
  *(Tulajdonosi döntés, 2026-12-12, HUMAN-QUEUE #164: a mandátum országkódot NEM rögzít — az `accepted_country`
  véglegesen `null`; geo-forrás nincs, IP-ből nem képezzük (12. tiltás). A vendéghez a hosztolt oldal visszhangja köti.)*
  A fogyasztó
  backendje csak a szöveget és a verziót adja. Ha a Checkout a szöveget nem tudja megmutatni és visszaigazolni, a
  mentés a `/m/pay` oldalon át megy — a #143 (Elavon) gyengesége itt nem ismétlődhet meg.
  *(Tulajdonosi döntés, 2026-12-12, HUMAN-QUEUE #161: (b) **napi darabszám-korlát** mandátumonként, alapértelmezés
  **1**. Az ajánlat opcionális `max_charges_per_day` mezője (1–10) a mandátumra száll; az off-session terhelés a
  mandátum sorának zárolása alatt megszámolja az aznapi — **budapesti naptári nap** szerinti, mert a vendég és a merchant
  abban él — nem elbukott (nem `failed` / `canceled` / `expired`) terheléseit, és a korlát fölött 422
  `mandate-exceeded`-del utasít el, írás és szolgáltatói hívás előtt. A korlát a vendéget védi (a merchant jogát
  szűkíti): a `/m/pay` oldal és a Checkout helyetti mondat megnevezi; a fogyasztó saját, ≤ 1200 karakteres szövege
  változatlanul visszhangzik, a ventPay nem fűz hozzá. A meglévő mandátumok az oszlop alapértékét, 1-et kapják. `v1.28.1`.)*
  *(Tulajdonosi döntés, 2026-12-12, HUMAN-QUEUE #168: **igen, napi 3 elbukott kísérlet.** Ugyanazon zár alatt, ugyanazon
  budapesti napon a mandátum `failed` állapotú off-session terheléseit is megszámolja; ha elérte a hármat
  (`ventpay.connect.mandate_failed_attempts_per_day`), a következő kísérlet 422 `mandate-exceeded`
  (`reason: failed_attempts`), írás és szolgáltatói hívás előtt — a kártyabirtokos zaklatása és a kibocsátói
  újrapróbálási szabályok ellen. A még folyamatban lévő kísérlet (`processing`, `requires_payment_method`) is számít,
  amíg le nem zárul, így egy egyidejű sorozat sem visz háromnál többet a szolgáltatóhoz (közben ideiglenesen blokkol);
  a nap a kísérlet létrehozásáé. A sikeres terhelések korlátjától független; nem kérésmező. `v1.28.2`.)*
- **A tokenes oldalak (`/m/onboarding/{token}`, `/m/pay/{token}`)** az ADR 0007 szabályai szerint: `OpaqueToken`
  (csak a hash tárolva), `public_link_routes`, a token útvonal-redakcióval a Caddy- és a Laravel-naplóban, `noindex`,
  `Referrer-Policy: no-referrer`, süti és harmadik fél követése nélkül, szigorú CSP. **Egy kimondott CSP-kivétel:**
  a `/m/onboarding` oldal betölti a szolgáltató beágyazott komponensének szkriptjét (kártyaadat nélkül); a pontos
  domainlistát a V5 a szolgáltató dokumentációjából veszi, és csak arra az útvonalra engedi — **és csak a saját
  originjén** (`onboard.ventureco.app`; tulajdonosi döntés, 2026-12-12, 4.): a fizetési és az admin-oldalak originjén
  szolgáltatói szkript nem fut. A `/m/pay` oldalon nincs
  szolgáltatói szkript (a Checkoutra irányít át). A visszatérési cím csak a bérlő engedélyezett listájáról jöhet
  (`tenant_return_urls` — új tábla, V2a; egyedi sémás deep link validálása: V5).
- A Connect beágyazott **onboarding**-komponensei kártyaadatot nem kezelnek: a SAQ A-t nem érintik.
- A beágyazott Payment Element (a prompt „fizetőkomponense”) **csak** a PCI-felelős és a QSA jóváhagyásával jöhet,
  külön döntésként (HUMAN-QUEUE #154). Addig az SDK fizetőkomponense a hosztolt oldalra navigál.
- A merchant a saját PCI-megfelelését a Stripe felé igazolja (direct charge: ő a kereskedő). A Vemoa
  szolgáltatói ÁSZF-jének erről szólnia kell (#156).

### 8. Fiskális számla a vendégnek (eldöntve, prompt 0.6)

- A merchant nevében, a **merchant saját Számlázz.hu-fiókjából**, a meglévő adapterrel, merchantonkénti
  agent-kulccsal. A ventPay továbbra sem oszt sorszámot és nem hív NAV-ot (6. tiltás): azt a Számlázz.hu teszi a
  merchant fiókjában.
- A „tenantonként pontosan egy invoicer” (2.4, 13.1) a bérlő **saját** bizonylataira marad igaz. A merchant-invoicer
  külön fogalom: `merchant_invoicer_accounts` (RLS, `livemode`), saját kapcsolóval: **`INVOICING_MERCHANT_LIVE`**.
- **A kulcs tárolása — saját kriptográfia NINCS.** A telepítésenkénti env-kulcs itt nem működik, mert
  merchantonként más. A kripto gazdája a `@venture/crypto-core` és a `@venture/kms` (egy képesség — egy gazda); a
  repó eddig következetesen nem épített helyettük semmit (HUMAN-QUEUE #22, `config/ventpay.php` connector-titok).
  Két út volt; **a tulajdonos döntése (2026-12-11, #155 (a)): a (2) út.**
  - **(1) Várunk a `@venture/kms`-re.** A V7a sémája és `/v1`-e megépülhet, de a `PUT /invoicer` `api_key`-t nem
    fogad (`409 invoicer-key-storage-unavailable`), és a V7b élesítése a kms-re vár.
  - **(2) Átmeneti, kimondott kivétel a meglévő mintával.** A repóban már használt keretrendszeri titkosító (a
    Laravel `Encrypter`, amivel a `DatabaseActionLinks` a szolgáltatói címet tárolja: `encryptString`) — **új
    primitív, saját AEAD, saját kulcsszármaztatás nélkül** —, de egy **külön** kulccsal (`VENTPAY_MERCHANT_SECRETS_KEY`,
    `set-secret.sh`-val, nem az `APP_KEY`). A rejtjelszöveg a `tenant_id` + `livemode` + `merchant_id` hármast is
    tartalmazza, és visszafejtéskor egyezést követelünk (egy másik sorba másolt titok nem használható). A kms
    megjöttekor egy átkódoló parancs viszi át, és ez az út megszűnik.

  *(Megépült, 2026-12-12, V7a, `v1.30.0`: `MerchantSecretBox` — AES-256-GCM a keretrendszer `Encrypter`-ével, a
  plaintext JSON-boríték a cél + bérlő + világ + merchant négyesével, tárolva `vpms1.<kulcsazonosító>.<payload>`;
  rotáció a `VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS` és a `ventpay:rotate-merchant-secrets` útján; a kms-re
  költözés ugyanez a parancs. A `/v1` mezőneve szolgáltató-semleges: `api_key` (Számlázz.hu-nál az agent-kulcs; a
  review nyomán, kiadás előtt). A kapcsolat-teszt a teszt világban a valódi adapterrel is megy, az élő világban csak
  `INVOICING_MERCHANT_LIVE` mellett. Eltérések: PLAN „A V7a eltérései".)*

  Bármelyik úton: a kulcs **csak írható** (a `/v1` soha nem adja vissza; logba, auditba, hibaüzenetbe nem kerül;
  az audit csak a tényt és az időt rögzíti), és külön scope írja (`merchants.invoicer.write`). Titokkezelés, ezért
  `venture-security` review kötelező.
- **A számla PDF-je** a meglévő `DocumentArchive` szerződésen át archiválódik (ventVault, amíg nem él: helyi disk +
  `TODO: ventVault`), új tárolási út nincs. A vendégnek e-mailt a ventPay nem küld; ha a merchant kéri, a
  Számlázz.hu saját kiküldése megy (`send_email`), egyéb értesítés a fogyasztó app dolga a ventMailen át.
- **(a) Bizonylat-életciklus előleges foglalásnál** — javaslat, a **könyvelő/adótanácsadó jóváhagyásáig kapu**
  (HUMAN-QUEUE #152):
  - előleg befizetésekor **előlegszámla** (Áfa tv. szerinti előleg: a fizetéskor adófizetési kötelezettség);
  - a maradék terhelésekor vagy az időpont után **végszámla**, az előlegszámla levonásával;
  - teljes előre fizetésnél **egy számla**;
  - visszatérítéskor: teljes → **sztornó**, részleges → **helyesbítő** (a meglévő 13.3 szabály);
  - le nem mondott időpont díja (`purpose: pass`): saját számla (adótanácsadói kérdés: kötbér vagy
    szolgáltatás-ellenérték — az áfakezelés ettől függ).
- **(b) Adóprofil.** A merchant adja meg: `vat_status` (`subject_exempt` = alanyi adómentes | `vat_registered`), az
  áfakulcsot pedig a szolgáltatás-kategóriánként a merchant adótábla-bejegyzéséből (a ventPay adókulcs-táblájának
  formátumában, nem kódban; 11. tiltás). A ventPay validálja: alanyi adómentesnél nincs kulcs, áfakörösnél a
  kulcs a hatályos magyar kulcslistán van (a táblából). Az alanyi adómentes számla megjegyzésszövege a
  jóváhagyott forrásból jön (konfiguráció, könyvelői jóváhagyással), nem kódból.
- **(c) Hiányzó fiók vagy hibás kulcs.** A fizetés **nem** blokkolódik: a fiskális és a fizetési életciklus
  külön (13.2). A merchant-bizonylat `failed` állapotba kerül, kimegy a `merchant_invoice.failed` esemény a
  teendőkóddal (`invoicer_not_configured`, `invoicer_key_invalid`, `invoicer_agent_api_not_in_plan`,
  `invoicer_rejected`), és a bizonylat a kulcs javítása után újrapróbálható (a bérlőnél bevált outbox- és
  újrapróbálás-minta).
- A merchant Számlázz.hu-csomagja tartalmazza-e az Agent API-t: könyvelői és tulajdonosi kérdés (#152).

**V7b megvalósítás (2026-12-12, `v1.31.0`; a #152 (a)–(f) tulajdonosi döntései szerint).** A merchant-bizonylat a merchant-esemény
következménye, nem a fizetésé: külön életciklus, saját sor (`merchant_fiscal_documents`), outbox-esemény + újrapróbálás,
kiállítás előtt visszakérdezés. A teszt világ a valódi számlázóval csak az üzemeltető által teszt-fiókként deklarált
kulccsal (SHA-256 ujjlenyomat) állít ki. Főkönyvi tétel nincs; a ventPay nem oszt sorszámot.

### 9. Mit **nem** csinál

- Pénzt nem tart, nem továbbít, payoutot nem ütemez. A merchant kifizetéseit a Stripe automatikusan intézi a merchant
  fiókján. A `payouts` / `platform_accounts` / `kyc_profiles` váz érintetlen, a `FACILITATOR_LIVE` `false`.
- KYC-adatot nem tárol: csak az állapotot, a `charges_enabled` / `payouts_enabled` jelzőt és a hiányzó
  követelmények **normalizált kódjait**. A nyers Stripe-követelménynév csak a redaktált `gateway_events`-ben él.
- Kártyaadatot nem lát. A Checkout hosztolt, SAQ A marad (7. pont).
- A merchant értesítése (e-mail, push) a fogyasztó app dolga az eseményből. A ventPay a ventMailen át csak a saját
  operátori riasztásait küldi.

### 10. Kapcsolók és Null driver

- **`CONNECT_LIVE`** (új, alapból `false`, kódból nem billenthető, 9. tiltás): az éles világban fiók létrehozása,
  session-kiadás, terhelés és visszatérítés csak ezzel — **futásidőben** tiltva (`409 connect-not-live`), **nem
  boot-hibával**. A tiltás a Domain/Application rétegben ül, nem a HTTP-ben: a jobokat, az automatikus
  visszatérítést, az egyeztető jobot és az admin-utat is fedi. A Connect-hívások ugyanazzal a platformkulccsal mennek, mint az előfizetéseké (élesben
  `STRIPE_LIVE_SECRET`, amit a `PAYMENTS_LIVE` enged, #141 D1): ha a Connect kapcsolója boot-hibát adna, az éles
  előfizetéses fizetés állna le hetekig. Boot-hiba csak az **ellentmondó** konfigurációra jár: `CONNECT_LIVE=true`,
  miközben a `PAYMENTS_LIVE=false` vagy nincs élő kulcs (a `StripeKeyGuard` mintájára). A teszt világ test kulccsal
  megy (#109 minta). A `verify-deployment` ismeri, a CLAUDE.md 6. pontja bővül.
- **`INVOICING_MERCHANT_LIVE`** (új, alapból `false`): a merchant-Számlázz.hu éles kiállítása.
- **Null Connect driver**: a teljes merchant-út (fiók, session, állapotváltozás, fizetés, mentett kártya,
  off-session, `requires_action`, visszatérítés, vita) nulla hitelesítővel fut és tesztelhető.
- **Új gateway-képesség: `connect`** (`GatewayCapabilities::NAMES`). A művelet a `HostedCheckoutGateway` mintájára
  egy külön Domain-szerződés: `ConnectGateway` (`createConnectedAccount`, `updateConnectedAccount`, `retrieveConnectedAccount`,
  `createAccountSession`, `createMerchantCheckout`, `chargeMerchantOffSession`, `refundMerchantPayment`,
  `retrieveMerchantPayment`, `retrieveMerchantDispute`). A Stripe és a Null implementálja; az Elavon és a SimplePay
  `UnsupportedCapability`-t ad.

### 11. Bejövő Connect-webhook

- Külön végpont: `POST /webhooks/stripe-connect`, a Stripe-ban egy **„Connected accounts”** hatókörű endpointon
  (API: `connect=true`; [Connect webhooks](https://docs.stripe.com/connect/webhooks?accounts-namespace=v1)). Saját
  titok-rés: `STRIPE_CONNECT_WEBHOOK_SECRET`, élesben `STRIPE_LIVE_CONNECT_WEBHOOK_SECRET` (`set-secret.sh`). A meglévő
  csővezetéket használja: aláírás, `gateway_events` redaktálva, dedup, aszinkron feldolgozás, **visszakérdezés a
  `Stripe-Account` fejléccel**. Sorrend-függetlenség: a Stripe-objektumnak nincs verziója, ezért mindig a visszakérdezett
  állapot ír, és egy régebbi `created`-ű esemény nem írja felül egy újabb feldolgozás eredményét.
- Az esemény felső szintű `account` mezője azonosítja a merchant fiókját („Each event for a connected account contains
  a top-level `account` property”, [Event object](https://docs.stripe.com/api/events/object)). Ismeretlen fiók: tárolás,
  feldolgozás nélkül — a létrehozási versenyhelyzet miatt rövid újrapróbálás (az esemény `created`-jétől 15 percig,
  illetve a feladat próbálkozásaiig), utána figyelmen kívül hagyva, holtlevél és riasztás nélkül (V3b review).
- **Feloldás csak a ventPay saját objektum-azonosítójával (security review B1).** Full Dashboardnál a merchantnak
  saját API-kulcsa van: a saját fiókján tetszőleges `metadata`-val hozhat létre PaymentIntentet, Checkout Sessiont,
  refundot, és ezekről valódi, aláírt esemény jön. Ezért a ventPay-rekordot (merchant-fizetés, link, refund) **csak** a
  ventPay által létrehozott és eltárolt Stripe-azonosítóval (Checkout Session, PaymentIntent, charge id) szabad
  feloldani, és kötelező egyezés: az esemény `account`-ja = a rekord merchant-fiókja, a `livemode` = a rekord világa,
  a visszakérdezett összeg és pénznem = a tárolté. A `metadata` soha nem kulcs. Ami nem a ventPay saját objektumából
  ered, nem kerül a tükörbe — egyetlen kivétel: refund vagy vita egy általunk ismert charge-on (`origin: provider`). A
  napi egyeztető job sem importálja a merchant saját, ventPay-en kívüli fizetéseit. Negatív teszt: egy idegen
  merchant fiókjáról jövő, a mi azonosítónkat `metadata`-ban hordozó esemény nem ír semmit.
- **`account.application.deauthorized` után** a visszakérdezés jogosultsági hibát ad: ez a `disconnected` állapotba
  vált (végleges), nem riadóhurok. Jogosultsági hiba csak a szolgáltató saját szava: `permission_error`, vagy
  `invalid_request_error` `account_invalid` kóddal (V3b security review B1). Nem JSON válasz (proxy/WAF), más
  `invalid_request_error`, a platform kulcsának `authentication_error`-ja vagy átmeneti hiba soha nem `disconnected`.
- **Éles világban `CONNECT_LIVE=false` mellett** a bejövő Connect-esemény tárolódik, de nem dolgozódik fel.
- Feliratkozott események (ez az egyetlen lista; a PLAN 3.4 erre hivatkozik): `account.updated`, `account.application.deauthorized`, `capability.updated`,
  `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`,
  `checkout.session.expired`, `payment_intent.succeeded`, `payment_intent.payment_failed`,
  `payment_intent.requires_action`, `payment_intent.processing`, `charge.refunded`, `charge.refund.updated`, `refund.created`, `refund.updated`, `refund.failed`,
  `charge.dispute.created`, `charge.dispute.updated`, `charge.dispute.closed`, `charge.dispute.funds_withdrawn`,
  `charge.dispute.funds_reinstated`, `application_fee.created`, `application_fee.refunded`.
- A webhook csak trigger. A merchant állapotát mindig a visszakérdezett fiók adja (4. tiltás).
- **Adattakarékosság (V3b review):** a fenti lista a V4 célja. A V3b-ben a végpont csak a három fiók-eseményre
  iratkozik fel (`account.updated`, `account.application.deauthorized`, `capability.updated`); a többit a V4 veszi fel,
  amikor fel is dolgozza.

### 12. Idempotencia

Minden kimenő hívás a belső művelet azonosítójából származtatott kulcsot visz (12.4), a `Stripe-Account`-tal együtt
(a Stripe a kulcsot fiókonként kezeli). Fiók-létrehozás: `merchant:<id>:account`. Checkout:
`merchant-payment:<id>:checkout:<n>`. Off-session: `merchant-payment:<id>:charge`. Visszatérítés:
`merchant-refund:<id>`. A `/v1` erőforrás-létrehozó `POST`-jai `Idempotency-Key`-t követelnek (a meglévő szabály).
*(V4c review, 2026-12-12: a Checkout lejáratása — `POST checkout/sessions/{id}/expire` — **kísérletenként új** kulcsot
visz: `merchant-payment:<id>:checkout-expire:<uuid>`. A lejáratás önmagában idempotens a szolgáltatónál, egy rögzített
kulcs viszont a tárolt hibaválaszt egy napig visszajátszaná, és a link beragadna.)*

### 13. Kimenő események

A webhook v2 aláírással, a publikált mezők listáján (`ventpay.webhooks.published_fields`, csak skalár, **lapos
törzs**: az esemény neve az `X-VentPay-Event`, az azonosítója az `X-VentPay-Event-Id` fejlécben), a végén
`merchant_ref` és — minden vendéghez kötött eseménynél, a `merchant_invoice.*`-ot is beleértve — `customer_ref`.
**Az előtagszűrő (webhook-consumers 3.0.4) kiterjed a `merchant_ref` előtagjára:** egy app csak a saját előtagú
merchantjainak eseményét kapja, a `merchant.updated`-et is (amiben nincs `customer_ref`). A vita oka a ventPay zárt
listája (`reason_code`), nem a szolgáltató kódja (a szabad szöveges `reason` a 3.0.0 szerint úgysem publikálható). Új eseménytípusok, verzióugrással a
`docs/webhook-consumers.md`-ben: `merchant.updated`, `merchant_payment.succeeded`, `merchant_payment.requires_action`
(`action_url`), `merchant_payment.failed`, `merchant_payment.refunded`, `merchant_payment.disputed`,
`merchant_dispute.closed`, `merchant_invoice.issued`, `merchant_invoice.failed`, `merchant.off_platform_charge_detected` (V6b). A követelménylista tömb, ezért nem
publikálható: a `merchant.updated` jelzi a változást, a fogyasztó `GET /v1/merchants/{id}`-vel kérdez vissza.

### 14. Biztonsági követelmények (a V0 `venture-security` review-ja, 2026-12-11)

A packetek elfogadási feltételei ezeket tartalmazzák (a PLAN 5. pontja hivatkozik rájuk):

- **(a) Mandátum merchantonként, plafonnal (B2, S6).** A vendég hozzájárulása (12.3) **egy adott merchantnak** szól.
  Off-session terhelés csak olyan kártyára mehet, amelynek mandátuma **erre a merchantra** szól (422
  `mandate-required`). A V6 platform-szintű kártyája (`scope: platform`) egy merchantnál csak on-session használható,
  vagy ahhoz a merchanthoz kötött saját mandátummal; MIT/off-session klónozott kártyán mandátum nélkül soha.
  **Tulajdonosi döntés (2026-12-13, #169 (b)):** a platform-kártya a merchant fiókjára klónozható és a vendég ottani
  ügyfeléhez csatolható — kizárólag a merchantra szóló mandátum elfogadása után, a ventPay hosztolt oldalán. **Az ár:** a
  csatolt kártyát a merchant a Dashboardról a mandátumon kívül is terhelheti (technikailag nem akadályozható). **Az
  enyhítés (V6b, kötelező):** a ventPay által klónozott kártyán, ventPayen kívül tett terhelést a Connect-eseményből
  (visszakérdezve) észleljük — `merchant_off_platform_charges`, admin-jelzés, `merchant.off_platform_charge_detected` —
  pénztükör és főkönyv nélkül. **A kártya csak az első, sikeres vendég-jelenlétes terhelés után csatolódik** (a szolgáltató `setup_future_usage`-szal), a mandátum addig függő; sikertelen vagy félbehagyott első terhelésnél a klón leválik. A klón a mandátum visszavonásakor, a platform-kártya leválasztásakor, az ügyfél elfelejtésekor és a merchant lekapcsolásakor is leválasztódik. A mandátum
  rögzíti a célt vagy célokat (`deposit`, `balance`, `pass` …) és egy felső összeget; a ventPay kikényszeríti (422
  `mandate-exceeded`). Negatív tesztek mindháromra. A visszatérítés külön scope-ot kap (`merchant_refunds.write`).
- **(b) Előtag-szűrés olvasáskor is (S1).** A Customers mintáján (`externalRefVisibleToCaller`): egy előtaggal
  rendelkező service client minden merchant-végponton (`/merchants*`, `/merchant-payments*`, PDF,
  `/merchants/{m}/customers/{c}/…`) csak a saját előtagú merchantját és vendégét látja; idegen előtagra ugyanaz a
  404 / 422 `unknown-reference`. Íráskor a `merchant`, a `customer_ref` és a `{customer}` előtagja is ellenőrzött.
- **(c) A session-titok bearer-jog a merchant fiókjára (S2, S3).** A fiókkezelő komponens bankszámla-cserét is
  enged. Ezért: az SDK-útmutató előírja, hogy a fogyasztó backend sessiont csak a merchant hitelesített adminjának
  kérjen; a `features[external_account_collection]` kifejezett döntés a V3a-ban (**döntve, V3a, 2026-12-12:** mindhárom komponensnél `external_account_collection=true` és `disable_stripe_user_authentication=false`, kifejezetten küldve — `requirement_collection=stripe` (#147) mellett a bankszámlát a Stripe gyűjti, egyik sem kapcsolható ki, és a bankszámla-cseréje elé a Stripe saját felhasználó-hitelesítése áll, így a session-titok magában nem viszi el a merchant pénzét); a session kiadása auditba kerül
  (titok nélkül). A hosztolt `/m/onboarding` oldalon a titok frissítését (`fetchClientSecret`) egy oldalhoz kötött,
  rövid életű, csak erre a merchantra szóló nonce hitelesíti — a token egyszer használatos marad.
- **(d) A `/m/pay/{token}` eltérés az ADR 0007 egyszer-használatos mintájától (S4):** legfeljebb 14 napig él és
  többször megnyitható, az első sikeres fizetésig. Ezért vendég-PII (név, e-mail) nem jelenik meg rajta, csak a
  merchant neve, az összeg és a cél.
- **(e) A fizetési link szerializációja (S5):** a megnyitás sorzárral (`SELECT … FOR UPDATE` a linken) fut; ha a
  korábbi session lejáratása azért bukik, mert az már `complete`, új nem nyílik; a `paid` állapot ugyanazon zár alatt
  áll be. A második fizetés automatikus visszatérítéséhez szükség szerint sztornó-bizonylat is tartozik (V7b).
- **(f) A V7a (2) útja, ha a tulajdonos azt választja (S7):** a rejtjelszöveg-formátumra, a sorhoz és célhoz
  (`merchant_invoicer:agent_key`) kötésre és az elutasításra KAT-szerű rögzített vektorok; kulcsrotáció
  (verziófejléc, a régi kulccsal olvasás); a cipher kifejezett választása (AES-256-GCM, vagy a meglévő CBC+HMAC); a
  „törlés” pontosan: a mentésekben a rejtjelszöveg megmarad, közös kulccsal kripto-shred nincs, ezért megőrzési
  szabály kell. Az (1) útnál ezek nem kellenek.
- **(g) PII (S8).** Az `account.updated` pillanatképe `individual.*`, `company.*`, `external_accounts` és
  `requirements.errors` mezőket hordoz: a `gateway_events` redakciós listája ezekkel bővül, teszttel. Egyéni
  vállalkozó merchant `legal_name` / `email` / `phone` / `tax_number` adata személyes adat: GDPR-törlési út és
  megőrzés a merchantra és a `merchant_customers`-re (#156 (b)–(c)). Az idempotencia-tár és a kérésnapló a
  `representative` blokkot nem tárolja.
- **(h) CSP:** a `/m/onboarding` és a `/m/pay` oldal `frame-ancestors 'none'`-t kap.

## Következmények

- A ventPay egy új üzleti fogalmat kap (merchant), de a pénzügyi szerepe nem változik: orchestrátor, nem fizetési
  intézmény. A 23.2 „merchant portál külső ügyfeleknek” nem-cél érintetlen: a merchant felülete a Vemoáé, a
  ventPay csak API-t és hosztolt oldalt ad.
- A specifikáció új fejezetet kap (12.7 Connect-orchestráció, 13.5 merchant-számlázás), a 2.4 kiegészül a
  merchant-invoicerrel, a CLAUDE.md 6. pontja a két új kapcsolóval. Mindez a megfelelő packettel, nem most.
- A Stripe-ban a Venture CO platformfiókján a Connectet aktiválni kell (HUMAN-QUEUE #150). A platform-profil
  üzleti modellje: piactér / szolgáltatás-foglalás.
- A tükörtáblák a Stripe-ot követik. Egy, a ventPay-től független Dashboard-művelet (full Dashboardnál több ilyen
  lesz) csak a webhookkal és a visszakérdezéssel ér be. Ha a webhook kimarad, a napi egyeztető job (V4) a
  merchant-fiókok utolsó 72 órájának PaymentIntent-listáját visszaolvassa.
- A merchant-fiók konfigurációja (dashboard, felelősség) fiókonként végleges, ezért a #147 döntése a V3 előtt kell.

## Nyitott kérdések (HUMAN-QUEUE)

#147 Express vagy full, v1 vagy v2 · #148 Magyarország mint Connect-ország és HUF-elszámolás, a beágyazott
azonosítás képernyői · #149 a 7. tiltás: átlátszatlan bootstrap vagy csak hosztolt oldal · #150 Stripe Dashboard: Connect
aktiválása és beállításai · #151 `CONNECT_LIVE` · #152 a merchant-számlák életciklusa és szövegei (könyvelő,
adótanácsadó) · #153 a platformdíj (számlatükör, számlázás, visszatérítés) · #154 beágyazott Payment Element (PCI) ·
#155 `INVOICING_MERCHANT_LIVE` · #156 jogi szövegek · #140 kiegészül: a Vemoa M2M kliens `tenant_id` claimje és a
négy új scope.
