# ventPay — éles deploy TESZT MÓDBAN a trust boxra (pay.ventureco.app)

**Dátum:** 2026-10-12 · **Branch:** `feat/deploy-test-mode` · **Infra branch:** `venture-infra` `feat/trust-ventpay`
**Feladat:** `docs/prompts/deploy-test-mode.md` (helyi, nem verziózott — Stripe teszt-kártyaszámokat tartalmaz, amit a titokszkenner megfog)

Teszt mód: a gép, a domain, a belépés, a főkönyv és a webhookok élesben futnak; az előfizetés-életciklus
terhelés nélkül (a megújító terhelés és így a dunning a `PAYMENTS_LIVE`-hoz kötött, D3b); valódi pénz nem mozog (`PAYMENTS_LIVE=false`, Stripe csak test kulccsal), valódi számla nem
készül (Null invoicer, előnézettel).

---

## 0. Felmérés (2026-10-12)

**A repó:** M0–M5 kész (`m5` tag), M6 folyamatban. 310 Pest-tesztfájl, a teljes készlet ~4400 teszt.

| Terület | Állapot a munka előtt |
|---|---|
| Driverek | Gateway: Stripe, SimplePay, Null (**Barion nincs**). Invoicer: Számlázz.hu, Null (**Billingo nincs**). VIES: EuVies/Null. FX: MNB/Null. |
| Ledger | Kettős könyvelés DB-szinten kikényszerítve, append-only, 31 aranyminta-forgatókönyv, véletlen tétel-sorozatos property-teszt (`LedgerBalanceTest`), KAT-vektorok (`tests/Golden/vectors`). |
| Idempotencia | `RequireIdempotencyKey` + `idempotency_keys` (24 h); ledgerben `journal_entries_one_per_source_event`. |
| Dunning, token-árazás | Megvan (Dunning, Metering modulok). |
| OIDC | **Csak fejlesztői, aláírás nélküli verifier.** Nem volt login/callback/logout, nem volt JWT-könyvtár, nem volt kliens-titok config. |
| Webhookok be | Stripe aláírás + 300 s tolerancia, event-id idempotencia, sorrend-tűrés, PSP-visszakérdezés — mind kész és tesztelt. |
| Események ki | HMAC-aláírt, outboxból, újrapróbálással — kész. A nevek eltérnek a prompttól (lásd D7). |
| `/health` | Csak `/up`, kapcsolók nélkül. |
| Kibocsátó | Nem volt modell; a Számlázz.hu az agent-kulcs mögötti fiók eladói adataiból dolgozik. |
| Katalógus | termék → csomag → verzió → ár devizánként; hiányzó devizára nincs ár (teszt volt rá). Stripe Price-szinkron nincs. |
| Checkout | v1.0.0-ban nem volt; **v1.2.0 óta van** (Stripe Checkout setup mód, kártyacsere-oldal, `/v1/checkout-sessions`) — D15. |
| Production csomagolás | **Nincs** (csak dev image, nincs deploy.sh, nincs GHCR release). |

**Trust box** (`ssh trust`, trust-fra-01): 2 vCPU, 7,7 GiB, ~910 MiB használt, 6,9 GiB szabad; a
ventSSO blue/green fut (app 51 MiB, worker 102 MiB, web 13 MiB, Redis 15 MiB), Postgres 90 MiB, edge 14 MiB.
A `pg-backup.timer` 02:30 UTC-kor fut.

**DNS (S1):** a `pay.ventureco.app` A `95.179.166.142`, AAAA `2001:19f0:6c01:1690:5400:6ff:fed7:d8a`
egyezik az 1.1.1.1, 8.8.8.8 és 9.9.9.9 resolveren is — **az S1 nem állított meg**.

**ventSSO:** az alapág (`master`) nem tartalmaz `EntitlementProvider`-t (a v1.3 a `feat/v1.3` ágon,
helyi, commitolatlan módosításokkal fejlődik) → csak handoff készül (4. pont).

---

## Döntések, indoklással

**D1 — OIDC: valódi kódfolyamat, a JWT-könyvtár a prompt felhatalmazásával.**
A `firebase/php-jwt` (v7.2.1, 2026-09-28) bekerült: a prompt kifejezetten kéri az issuer-, audience- és
lejárat-ellenőrzést, ami aláírás-ellenőrzés nélkül értelmetlen, és a PHASE.md ezt tulajdonosi
függőségi döntésként tartotta nyilván. HUMAN-QUEUE #123 utólagos jóváhagyásra. Az ellenőrzés: RS256 a
kibocsátó JWKS-e ellen (az `alg` a kulcsból jön, nem a tokenből — `none` és HS256-kulcszavarás
kizárva), `iss` pontos egyezés, `aud` = kliens-azonosító, több közönségnél `azp`, `exp` 60 s
türelemmel, `nonce`, és a hozzáférési token alanya = az ID token alanya. Discovery és JWKS cache-elve,
ismeretlen `kid` egyszeri újratöltést vált ki (kulcsrotáció). A ventSSO valódi végpontjai
(`/oauth/authorize`, `/oauth/logout`) a discovery-ből jönnek — a korábbi kód Keycloak-útvonalakat égetett be.

**D2 — Szerepkörök: a ventSSO-nevek aliasok, a ventPay rangsora marad.**
A prompt `superadmin` / `finance` / `viewer` neveit konfigurációs alias képezi le: `superadmin → owner`,
`viewer → readonly`, `finance` változatlan. A meglévő öt szintű rangsor (owner, admin, finance, support,
readonly) és a képernyőnkénti szerepkör-követelmény (tulajdonosi döntés, 2026-09-21) nem változik. A
szerepkörök a **hozzáférési tokenből** jönnek, mert a ventSSO a `resource_access`-t csak oda teszi.

**D3 — Teszt mód = Stripe test kulccsal futhat a kapcsoló nélkül; élő kulccsal nem bootol.**
Eddig a `PAYMENTS_LIVE=false` minden nem-null gatewayt tiltott, tehát "Stripe teszt módban" nem létezett.
Új szabály: egy `TestModeCapable` adapter (ma: Stripe) kapcsoló nélkül is felépülhet, **de csak** ha a
kulcsa bizonyítja a teszt módot (`sk_test_`/`rk_test_`). Élő kulccsal és kikapcsolt kapcsolóval a
`PaymentsServiceProvider` a boot-ban megáll — a deploy preflight-ja (`config:cache`) bukik, a futó szín
szolgál tovább. Valódi `artisan` folyamattal bizonyítva (`StripeTestModeTest`). A Stripe-kulcs prefixe
kizárólag a Stripe adapterben él (`GatewayIsolationTest`).

**D3b — Teszt módban terhelés, test kulccsal (tulajdonosi döntés 2026-10-12, megépült 2026-10-13).** *Eredetileg:* teszt módban nem volt automatikus terhelés. A számlázási futás a bizonylatot véglegesíti, de a
megújító terhelést (és így a dunninget, a `past_due`-t) csak `PAYMENTS_LIVE=true` mellett indítja
(`RunBillingCycle`, `TokenPackageOrders`). A kör ezt szándékosan nem lazította: a prompt E2E-jének 7.
lépéséhez (sikertelen megújítás → dunning) egy Payments Domain predikátum kell ("terhelhet-e": élő
kapcsoló VAGY teszt-módú gateway test kulccsal), pénzügyi review-val — HUMAN-QUEUE #109 (b).

**D4 — Checkout, Stripe Billing, Customer Portal: NEM épült meg ebben a körben.**
A ventPay architektúrája szerint az előfizetés-motor a ventPay (spec, CLAUDE.md: "nem Stripe-klón"); a
Stripe csak terhel (PaymentIntent/SetupIntent). A Stripe Billing subscriptionre építés ezzel ellentétes,
ezért nem az lesz az irány. A kártyabevitel SAQ-A-kompatibilis útja a **Stripe Checkout `setup` módban**
és a **Customer Portal** a kártyacseréhez — ez egy új publikus végpont (`/v1/checkout-sessions`), OpenAPI-
és SDK-változás, `venture:billing`/`venture:company` előtöltéssel. Test kulcs nélkül egyik sem
mérhető végig, és a pénzügyi review-kapuk nélkül nem mergelhető. **HUMAN-QUEUE #119** — külön packet.
Ebből a körből megvan hozzá: a `BillingProfile` (a hozzájárult claimekből, hiányzó mezők listája).

**D5 — Stripe Price-szinkron: nincs, és nem is kell.**
A ventPay a saját katalógusából számol és PaymentIntentet indít; a Stripe Price objektumok csak a Stripe
Billinghez kellenének (D4). Devizánként fix ár a ventPay katalógusában él.

**D6 — Kibocsátó: konfigurációból, többcéges.**
`config/issuers/<kulcs>.php` (Laravel `issuers.<kulcs>`-ként tölti), alapértelmezés
`venture-co-scribers`, bérlőnként felülírható (`ventpay.invoicing.tenant_issuers`, bérlő-id szerint). A
`<KITÖLTENDŐ>` mezőket az `Issuer::missing()` nevezi meg. A Számlázz.hu adapter ezt a fájlt NEM olvassa (az eladói blokk az agent-kulcs mögötti fiókból jön), az egyezést élesítés előtt ember ellenőrzi. Nincs migráció: céges tényadat, nem tranzakciós
adat. **HUMAN-QUEUE #111.**

**D7 — Eseménynevek: a `/v1` élő nevei maradnak.**
A prompt `subscription.updated`, `entitlements.changed`, `invoice.issued` neveket sorol; a `/v1`-ben
`subscription.changed`, `entitlement.changed` és `billing_document.finalized` él. A `/v1` szabálya:
"bővíteni szabad, változtatni nem" — átnevezés tilos, duplikált esemény pedig minden fogyasztónak kettős
feldolgozás. A leképezés a `docs/webhook-consumers.md`-ben; a hiányzó `invoice.issued` (a fiskális
bizonylat kiállítása mint fogyasztói esemény) additív bővítés lehet — **HUMAN-QUEUE #120**.

**D8 — Null invoicer előnézet: tárolt, de személyes adat nélkül.**
`invoice_previews` (RLS, append-only grant): kibocsátó (a hiányzó mezőkkel), áfakezelés (belföldi /
területen kívüli / nulla kulcsú kód), összegek minor egységben, dátumok. A vevőből csak az ország és
"van-e adószám". A hivatkozás, az összegek és a dátumok a `fiscal_documents`-en át mégis ügyfélhez
köthetők (pszeudonim adat — a biztonsági review jelezte), ezért 90 nap után törlődnek
(`ventpay:prune-invoice-previews`).

**D9 — Production csomagolás a ventSSO mintájára, két eltéréssel.**
(1) **Két adatbázis-szerep:** a kiszolgáló konténerek csak az RLS-kötött `ventpay_app` szereppel
csatlakoznak (`.env`); a séma-tulajdonos jelszava (`owner.env`) csak az egyszeri `ops` konténerbe jut, a
migrációhoz. A táblák `FORCE ROW LEVEL SECURITY`-vel futnak, de a tulajdonos ezt ki tudja kapcsolni (`ALTER TABLE … NO FORCE`), ezért a jelszava nem lehet a kiszolgáló konténerekben. Ehhez új infra-szkript: `new-app-role.sh`.
(2) **Két worker-konténer:** mérés szerint egy Horizon az összes supervisorral üresjáratban ~430 MiB (13
PHP-folyamat × ~33 MiB) — az 512 MiB-os keretben nem maradt hely skálázni. `HORIZON_SUPERVISORS`
szétosztja: `worker` (gateway-events, invoicing, dunning) és `worker-io` (default, webhooks-out, mail),
mindkettő 512 MiB, mérve ~230 MiB üresjáratban. A sorok saját supervisora, timeoutja és tries-a nem
változik. A production `maxProcesses` a 2/8-as gépre méretezve (env-ből emelhető a 4/16-os
átméretezéskor). Meilisearch és Reverb nem fut élesben: az alkalmazás egyiket sem használja.

**D10 — Konténerkeretek:** app 1 GB, worker 512 MB (×2), scheduler 256 MB, Redis 256 MB, web 128 MB,
ops 512 MB — szerződéses teszttel őrizve (`DeployComposeTest`).

**D11 — Mentés: a meglévő megoldás alkalmas, új kulcs nem kell (S2 nem állított meg).**
A `backup-pg.sh` már minden app-adatbázist ment: `pg_dump -Fc`, `pg_restore --list` ellenőrzés, 7 nap
lokális retenció, `age`-titkosítás feltöltés előtt, objektumonkénti **COMPLIANCE** Object Lock 90 napra.
A ventPay adatbázisa az első futáskor automatikusan bekerül, a `trust-fra-01/pg/ventpay/` prefix alá.
Eltérés a prompttól: a kért `trust/ventpay/` helyett a meglévő `<host>/pg/<db>/` séma — egy második
séma a ventSSO mellett két helyet adna ugyanannak. Külön, csak-a-prefixre író kulcs **nem ad izolációt**:
ugyanaz a folyamat, ugyanaz a felhasználó, ugyanaz a fájl tartaná. Kiegészítések:
- **feltöltés-ellenőrzés:** `Content-MD5` a kérésen (a tároló elutasítja a sérült törzset) + a tárolt
  ETag visszaolvasása és összevetése a helyi MD5-tel; eltérésnél a futás bukik;
- **visszaállítási teszt** ventPay-invariánsokkal (`restore-checks/ventpay.sql`): minden tétel és minden
  bérlő/deviza-könyv egyensúlyban, sorszámok; és a szerepek (globals) visszatöltése a restore előtt —
  enélkül a ventPay dumpja (RLS-policyk `TO ventpay_app`) **nem állt vissza** (valódi hiba, a smoke-teszt
  találta meg).
- A meglévő retenciót nem módosítottam. A 8 éves számviteli megőrzés: **HUMAN-QUEUE #114**.

**D12 — Merge-mód: PR + squash, nem `--no-ff` és nem közvetlen push.**
A prompt `main`-be `--no-ff` merge-et és pusht kér; a repó alapága `master`, a CLAUDE.md tiltja a
közvetlen pusht az alapágra, és a PR squash-merge-ét engedi zöld CI mellett (tulajdonosi döntés,
2026-09-10). A CLAUDE.md az erősebb. A memória szerint a `master` nem védett, ezért a merge előtt a
CI-t magam ellenőrzöm.

**D13 — Gate-ek.** Az `aikido` és a `nightvision` a CLAUDE.md szerint 2026-09-10 óta kivezetve — nem
futnak. A pr-review-toolkit CLI-ből nem hívható; helyette a `venture-reviewer` és a kötelező
`venture-security` második reviewer fut (pénzügyi és auth-kód). Coderabbit és aikido: a tulajdonos 2026-10-12-i döntése szerint nem kell. **HUMAN-QUEUE #122.**

**D14 — Az `aud` a kliens-azonosító, a szerepkör-kulcs a kliens NEVE.** A ventSSO a tokenek `aud`-jába az
OAuth kliens azonosítóját teszi, a `resource_access`-be a kliens nevét. Új env: `VENTSSO_CLIENT_NAME`
(alapértelmezés `ventpay`); a `VENTSSO_CLIENT_ID` innentől csak az azonosító.

**D15 — Checkout: setup mód, az aktiválás a kártya megerősítése (HUMAN-QUEUE #119, 2026-10-13).**
A checkout NEM terhel: a Stripe Checkout `setup` módban menti a kártyát és a hozzájárulást, a ventPay az
előfizetést `incomplete`-ként hozza létre, és `active`-ra a kártya visszakérdezett megerősítésekor
billenti (`checkout.completed` → Billing). Az első terhelés a meglévő számlázási ciklusé, a periódus
VÉGÉN — a ventPay számlázása utólagos (`dueForBilling`), és ezt a csomag nem írta át. Következmény,
kimondva: az első hónap a hónap végén terhelődik; ha az a kártya elbukik, a dunning viszi `past_due`-ba.
Ha a tulajdonos előre fizetést akar (első periódus a checkoutkor), az külön packet: a számlázási ciklus
modelljét érinti. **A felfedezett hiba:** a terhelés a ventPay saját ügyfél-UUID-jét küldte a Stripe
`customer` mezőjébe — élesben minden terhelés elbukott volna. A `gateway_customers` (bérlő, ügyfél,
szolgáltató, mód) kapcsolja a Stripe-ügyfélhez; teszt módú ügyfelet élő kulccsal soha nem idéz. A MIT a
saját mandátum-azonosítónkat sem küldi többé `mandate`-ként.

**E2E — Stripe teszt mód, két nap (2026-10-13/14, HUMAN-QUEUE #109 (b)).** A `ventmail` bérlőn:
checkout HUF, EUR és napi TEST tervvel (4242 és 4000…0341 kártya) → kártya, mandátum, `active`,
`entitlement.changed`; az előre fizetés bekapcsolásakor (`v1.3.0`) az első periódusok terhelve; a
napi 4242-es előfizetés 10-14 07:26-kor magától megújult (előre számlázva, terhelve, a főkönyv
kiegyensúlyozott, jogosultság `full`); a 0341-es kártya elutasítva → dunning → `past_due`, az 1.
napi újrapróbálás lefutott; a sikeres megújulás visszatérítve (`e2e-refund-1`), a Stripe webhookja
visszakérdezve feldolgozva, `payment.refunded` kiment; mindkét napi előfizetés lemondva. Két hiba
került elő: a `dunning.started` minden újrapróbálásnál újra kimegy (javítás külön PR), és a
rekonciliáció az EUR-terhelést `unknown_transaction`-nek veszi, mert a Stripe HUF-ban számol el
(BACKLOG). A Pro HUF és EUR előfizetés tovább fut, havi megújulással.

**D16 — Előre fizetés, céges vevő, ÁSZF (tulajdonosi döntés, HUMAN-QUEUE #119 (a)(b), #113, 2026-10-13, `v1.3.0`).**
A periódus díja a periódus ELEJÉN számlázódik (`VENTPAY_BILLING_TIMING=advance`, a telepítés beállítása;
a kód alapértelmezése `arrears` marad, mert minden eddigi bizonylat így készült). A számlázási motor
lényege nem változott: periódusonként egy bizonylat (`(subscription_id, period_start)` egyedi), csak az
időpontja más. A periódus vége továbbra is görget — megtalálja az előre kiállított bizonylatot, rendezi a
frontiert és lép. A félidei csomagváltás arányosítása a KÖVETKEZŐ periódus bizonylatára kerül; hogy
pontosan egyszer, azt a bizonylatok döntik el ("van-e már arányosítási sor erre az időszakra"), nem a mód
— így a két mód közti váltás sem számláz kétszer. Property-teszt: bármely napi váltásnál két periódusra
előre és utólag ugyanannyi. A mért díj utólagos marad. Kimondott korlát: ha a váltás utáni periódust
semmi nem követi (lemondás), az arányosítás nem kerül bizonylatra — hangos log, kézi rendezés (ÁSZF 7.4).
Az azonnali lemondás nem ír jóvá (ÁSZF 7.1). Váltáskor a meglévő, futó előfizetések aktuális periódusa a
következő órás futáskor kiszámlázódik — teszt módban ez a négy E2E előfizetés.

---

## Leszállított elemek

| Elem | Hol | Teszt |
|---|---|---|
| ventSSO OIDC (login, callback, logout, JWKS) | `Identity/Infrastructure/Sso/VentSsoOidc.php`, `Admin/Http/Controllers/SignInController.php` | `VentSsoOidcTest` (22), `SignInTest` (28, benne a szerepkör-mátrix) |
| Szerepkör-aliasok | `RoleMapper`, `config ventpay.identity.role_aliases` | `RoleMapperTest` |
| Számlázási profil a claimekből | `Identity/Domain/Oidc/BillingProfile.php` | `VentSsoOidcTest` |
| Teszt-mód őr | `Payments/Infrastructure/TestModeCapable.php`, `Stripe/StripeKeyGuard.php` | `StripeTestModeTest` (16) |
| `/health` a kapcsolókkal | `Admin/Http/Controllers/HealthController.php` | `HealthTest` |
| Kibocsátó, Null-előnézet | `config/issuers/`, `Invoicing/.../ConfigIssuers.php`, `DatabaseInvoicePreviews.php` | `IssuerAndPreviewTest` (9) |
| TEST ventMail-katalógus | `ventpay:seed-test-catalog` | `TestCatalogSeedTest` (6) |
| Számlázz.hu kérés-snapshot | `tests/Golden/szamlazz/*.xml` | `SzamlazzRequestSnapshotTest` |
| Edge-proxy bizalom, https-kényszer | `app/Http/Middleware/TrustEdgeProxies.php` | `EdgeProxyTest` |
| Production image, deploy | `Dockerfile`, `docker/prod/`, `deploy/` | `deploy/tests/deploy_test.sh` (50), `DeployComposeTest` |
| Stripe webhook-végpont létrehozása | `deploy/stripe-webhook-endpoint.sh` | `deploy_test.sh`, `StripeWebhookEventsTest` |
| Checkout + kártyacsere-oldal, Stripe-ügyfél-kapcsolás (v1.2.0) | `Billing/Application/SubscriptionCheckouts.php`, `Payments/Infrastructure/DatabaseCheckouts.php`, `GatewayCustomerReferences.php`, `Stripe/StripeGateway.php` | `SubscriptionCheckoutTest`, `StripeHostedCheckoutTest`, `ScaAndMitTest` |
| CI: audit, licenc, frontend, prod image; release → GHCR | `.github/workflows/ci.yml`, `release.yml`, `scripts/license-check.php` | CI |
| Infra: futásidejű szerep, ellenőrzött feltöltés, restore-invariánsok | `venture-infra` `feat/trust-ventpay` | `tests/run.sh` |

**Smoke-teszt (lokálisan, valódi image-dzsel):** eldobható Postgres 17.11 a trust box szkriptjeivel
(`new-app-db.sh`, `new-app-role.sh`), `init-env.sh`, majd `deploy.sh` három egymást követő release-szel:
owner-migráció, `verify-deployment`, egészséges szín, blue→green váltás drainnel, és egy szándékosan
egészségtelen release automatikus eldobása, miközben a régi szín végig szolgált. `/health`
`"mode":"test"`, minden kapcsoló `false`, `database: true`.

---

## Élesítés sorrendje (összefoglaló; a részletek a `docs/elesitesi-lepesek.md`-ben és a RUNBOOK-ban)

1. Teszt mód stabil (ez a kör), Stripe test kulcs + E2E (HUMAN-QUEUE #109).
2. Trust box 4/16 (HUMAN-QUEUE #115), Horizon `maxProcesses` emelése.
3. `LEDGER_AUTHORITATIVE` (könyvelői jóváhagyás után).
4. `INVOICING_LIVE` (Számlázz.hu agent kulcs, kibocsátói adatok, `INVOICING_DRIVER=szamlazz`).
5. `FX_LIVE`.
6. `PAYMENTS_LIVE` utoljára (Stripe élő kulcs a `set-secret.sh`-val; addig a boot elutasítja).
