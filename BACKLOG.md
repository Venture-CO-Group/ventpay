# BACKLOG.md — ventPay packetek

Állapotjelölés: ⬜ nyitott · 🟡 folyamatban · ✅ kész · 🔒 emberi kapun blokkolva

## Connector-titkok az adminból (M7.8b, `v1.49.0`, ADR 0014)

- ✅ Stripe- és Számlázz.hu-kulcs fiókonként az adminból, KMS-pecséttel; `import-env`; a merchant-kulcsok átvezetése.
- ⬜ **Az env-kulcsok eltávolítása** (a `ventpay.payments.stripe.*` / `szamlazz.*` kulcsok és a feloldók env-ága) — **egy kiadással az `import-env` után**, külön kiadásban; előtte minden éles fiókon `credential_source=kms`.
- ⬜ **A `MerchantSecretBox` kivezetése:** a `--clear-legacy` futás, majd az olvasó, a `VENTPAY_MERCHANT_SECRETS_KEY`, a `key_ciphertext`/`key_id` oszlop és a `ventpay:rotate-merchant-secrets` / `merchant-secrets-status` törlése.
- ⬜ **A merchant `key_hint` (az agent-kulcs utolsó négy karaktere) elhagyása:** a válasz mutatja (`••••WXYZ`); a KMS-es forma mellett nincs rá szükség, de a `/v1` mező elhagyása törés — új verzió vagy kivezetési ablak kell.
- ⬜ **A webhook-titkok és az Elavon-kulcsok tenantonkénti bevitele** (nem része az M7.8b-nek; a #23 routing miatt: a bejövő webhook fiókhoz kötése a titok előtt kell).
- ⬜ **A számlázófiók-váltás tiltásának feloldása** (`invoicer_switch_forbidden`): a kulcs már fiókonként él, így a tiltás oka (egy kulcs minden fiókra) megszűnt — külön döntés és csomag.

## A `vemoa` bérlő vissza Stripe-ra (`v1.24.0`, 2026-12-11)

- ✅ A pull-feed csak aktív vagy élő objektummal rendelkező Elavon-fiókra fut (`ElavonStandbyTest`).
- ⬜ Az állapotfelmérés, a deploy és a váltás teszt, majd éles világban — a tulajdonos lépései (#146, `docs/elesitesi-lepesek.md` 0.4).
- ⬜ A Vemoa-melléklet 1.2 jogi átnézése és közzététele, `set-tenant-terms` (#146).
- ⏸ Az Elavon élesítése a `vemoa` bérlőnél (#142–#145) — felfüggesztve a NovoPayment-tárgyalásig; a kód él.

## Connect-orchestráció (ADR 0012, terv: `docs/plans/connect-orchestration.md`) — V0 jóváhagyásra vár (2026-12-11)

- ✅ **V2a** merchant-domain, `merchant_gateway_accounts`, állapotgép, `CONNECT_LIVE`, `connect` képesség, Null Connect driver, `/merchants` (`v1.25.0`; a hosztolt mód és a `tenant_return_urls` a V5-ben).
- ✅ **#158** a `Problem` a modulokon kívül (`App\Http\Problem`), a modulhatár-teszt a `Http` réteget is méri (`v1.25.3`).
- ✅ **#157** az idempotencia-kulcs a hívóé: a hívó a fingerprintben (`v1.25.1`, a V2a security review-jából).
- ✅ **V2b** a merchant-pénz tükre (hat tábla), platformdíj és díj-visszatérítés property-tesztekkel, `MerchantPayments` szerződés, aranyminta 38: nulla főkönyvi tétel (`v1.25.2`; a `/v1`-végpontok és a kimenő események a V4-ben).
- 🟡 **V3a** Stripe Connect adapter (fiók, Account Session, követelmény-leképzés) — kész a dokumentáció alapján (`v1.26.0`); a fixture-ök sandbox-rögzítése a #150 (Connect bekapcsolása) után.
- ⬜ **V3a-utó** (security review): a szolgáltató `invalid_request_error`-ja saját kódos 422 legyen 500 helyett (szolgáltatói szöveg nélkül; pl. rossz formátumú telefonszám a `support_phone`-ban vagy adószám); árvafiók-egyeztető (24 órán túli újrapróbálás második Stripe-fiókot nyithat) és a Stripe-oldali fiók a GDPR-törlési útban. **A `CONNECT_LIVE` bekapcsolása előtt lezárandó.**
- 🟡 **V3b** Connect-webhook (`/webhooks/stripe-connect`, külön titok-rés), visszakérdezés, `merchant.updated` — kész a dokumentáció alapján (`v1.26.2`); az eseménytestek és a leválasztás utáni visszakérdezési hiba alakja a #150 után igazolandó, a végpont a #160 szerint.
- 🟡 **V4a** Checkout direct charge a merchant fiókján, kártyamentés + mandátum (12.3), `/r/{token}`, `merchant_payment.succeeded/failed`, `/v1/merchant-payments` — kész a dokumentáció alapján (`v1.27.0`); a Checkout-fixture-ök a #150 után rögzítendők, a `--connect` végpont a #160 szerint (most már a négy Checkout-eseménnyel).
- ⬜ **V4a-utó:** ~~a mandátum `accepted_country`-ja~~ (lezárva: tulajdonosi döntés, 2026-12-12, HUMAN-QUEUE #164 — véglegesen `null`); ~~a `success_url`/`cancel_url` a bérlő engedélyezett listájáról~~ (kész, V5a); ~~a mentett kártyák listája és törlése~~ (kész, V4b).
- ⬜ **V4c-utó:** a fizetési link lejáratának bérlőnkénti alapértéke; **megőrzés:** a lejárt/kifizetett linkek szabad szövegének (`description`, `external_ref`) és a lejárt `public_link_routes`/`payment_action_links` sorainak takarítása egy ütemezett paranccsal (a `public_link_routes`-on ma szándékosan nincs törlési jog — a takarítás az `ops` szerepben futna; előfeltétel: a #151 megőrzési döntése); `merchant_payment_link.*` kimenő események, ha a fogyasztó kéri; tartalomszélesség-token a `@venture-co-group/design`-ban; **issue a `@venture-co-group/ui`-ba: CSS-only Button, Card, Banner és Checkbox változat** a JS nélküli tokenes oldalakhoz (HUMAN-QUEUE #163; nem blokkoló — addig a `resources/css/pay.css` a tokenekből rakja össze).
- ⬜ **V4b-utó:** (a) az emberre váró merchant-fizetés (`needs_attention_at`: 23 órán túl kimenetel nélkül, a mandátum
  vagy a merchant már nem fedi az ismétlést, vagy a helyreállító oldal egy napja nem nyílik) ma egyetlen `critical` napló
  + egy bukó söprögető-futás — admin-felület vagy outbox-riasztás kell, amelyen egy ember a merchant Dashboardja alapján
  rendezi, és a jelzőt leveszi; ~~(b) visszatérítés-listázó végpont~~ (kész: `GET /v1/merchant-payments/{id}/refunds`;
  `refunds` tömb a `MerchantPayment` válaszban továbbra sincs); (c) nincs `merchant_refund.failed` kimenő esemény (a
  fogyasztó a listázó végpontból látja); ~~(d) újrapróbáló leválasztás~~ (kész, `provider_detached_at`); (e) a napi
  egyeztetés ma futásonként plafonnal (`reconcile_ceiling`, a legújabbtól) olvas, és 429-nél megáll: a plafonon túli
  régebbi terhelések csak eseményből frissülnek — körbejáró cursor (tenantonként tárolt „hol tartok”) kell, hogy a
  30 napos ablak minden terhelése sorra kerüljön; (f) a szolgáltatói visszatérítés, ami csak egy nyitott sorunk miatt
  lépné túl a plafont, auditba és `critical` naplóba kerül, minden egyeztetéskor újra — a nyitott sor rendeződése után
  tükröződik; (g) a mandátum-plafon gyakoriság-korlátja: HUMAN-QUEUE #161; (h) a `needs_attention` jelzésű függő
  visszatérítésre 23 óra után is fusson le a lista-döntés (ma emberig `pending`, és addig a visszatéríthető maradékba
  számít — a runbookba is); (i) a middleware a lejárt, befejezetlen claimet a fingerprint nélkül veszi át: egy
  összeomlás utáni ismétlés MÁS service clienttel (új `clientId`) új rekordot nyitna — átvétel csak azonos
  fingerprint mellett (a #157 rése is).
- 🟡 **V4b–c** off-session + `requires_action`, refund, napi egyeztető, fizetési link, vita (`v1.27.1`, `v1.27.2`) — kód kész; a sandbox-fixture-ök a #160 után.
- ✅ **V5a** `tenant_return_urls`, hosztolt `/m/onboarding/{token}`, session `locale` (`v1.28.0`; a lista feltöltése #165).
- ⬜ **V5b** `@venture-co-group/sdk` böngészős komponensei (a `client_bootstrap` v1 + `docs/connect-embedded-csp.md` szerint) és a `venture-ui` Vue-wrapper — külön repók.
- ⬜ **V5a-utó:** a `tenant_return_urls` admin-felülete (a Connectors képernyőn), ha kell; a `Permissions-Policy` `camera=()` mérése a szolgáltató személyazonosító lépésével a #150 utáni sandbox-körben (ha a lépés kamerát kér: szűkített lazítás csak a `/m/onboarding` komponens-oldalán, `camera=(self "https://connect-js.stripe.com" "https://js.stripe.com")` alakban, a szolgáltató forrásaiból — `EmbeddedComponentSources` —, sehol máshol; V5a review); a lejárt `merchant_onboarding`/`_refresh` útvonalak takarítása a V4c-utó takarítójával együtt.
- ✅ **V6a** admin-nézet (merchantok, merchant-fizetések, adatlapok, oldalfiók), CSV, admin-visszatérítés step-uppal (`v1.29.0`).
- ✅ **V6b** platform-szintű mentett kártya a merchanton: klón + csatolás a mandátum elfogadása után (#169 (b)), ventPayen kívüli terhelések észlelése (`v1.32.0`; a Stripe klón/csatolás/ügyfél kérés- és válaszalakjai és fixture-jei dokumentáció-alapúak: a #150 sandbox után újra rögzítendők).
- ⬜ **V6b-utó:** (1) a `merchant_off_platform_charges` kezelése: „megnéztem” jelölés / a merchant értesítése — csak ha a tulajdonos kéri; (2) kártya-frissítés (lejárt platform-kártya cseréje a klónon) — a klón a merchantnál nem frissül magától; (3) **3DS a vendég-jelenlétes első terhelésnél — ÉLŐ BÖNGÉSZŐS IGAZOLÁSRA VÁR (#150 sandbox, nem „megoldott”):** a kihívás a szándék saját oldalán fut (a mentés a szándékon él), nincs mentés nélküli helyreállító Checkout; a `/card` POST egy ventPay-közbenső oldalt ad (sima link a `/r/`-re, mert a CSP `form-action` a POST átirányítási láncát is köti), a `/r/` 302-je a `hooks.stripe.com`-ra mutat. A #150 sandboxban böngészőben kell megerősíteni: (a) a kihívás-oldal tényleg `hooks.stripe.com`-on nyílik (a `ventpay.connect.challenge_hosts` listája; más hosztot a Stripe-adapter eldob), (b) a kihívás után a `return_url` (`/m/pay/done?payment_intent=…`) 303-mal a lekérdezés nélküli címre vált, (c) a siker eseménye aktivál és csatol. A nem-vendég-jelenlétes (off-session) terhelés helyreállító Checkoutja (V4b) változatlan.
- ⬜ **V6a-utó:** állapotszűrő a merchant-fizetések listáján (a `MerchantPayments::page()` bővítése additív `?status`-szal) és lapozás a merchant-adatlap fizetésein.
- ✅ **V7a** `merchant_invoicer_accounts` (kulcstárolás a #155 (a) szerint, saját kripto nélkül), `/merchants/{id}/invoicer`, kapcsolat-teszt, `INVOICING_MERCHANT_LIVE`, rotáció (`v1.30.0`); a kérésnapló a törzset nem tárolja.
- ✅ **V7b BLOKKOLÓ FELOLDVA (`v1.31.0`):** a teszt világnak a kiállítás ELŐTT el kell utasítania az éles számlázó-kulcsot — különben a merchant megadott kulcsával a teszt világ valódi, NAV-hoz menő számlát állíthatna ki az éles fiókon. Megoldás: a teszt világ a valódi számlázóval csak olyan kulccsal állít ki, amelynek SHA-256 ujjlenyomata az üzemeltető által deklarált teszt-fiók listán van (`INVOICING_MERCHANT_TEST_KEY_FINGERPRINTS`); különben `invoicer_key_not_test_account`, hívás nélkül. Teszt a teljes úton (`MerchantInvoicerAdaptersTest`).
- ⬜ **V7a-utó (a V7b-vel):** ~~a `reduced` adókulcs-fajta két magyar kulcsot jelent (5%, 18%) — a kulcskód finomítása;~~ ✅ `v1.36.0` (`tax_rates.code`: `reduced_5`, `reduced_18`); az `invoicer_agent_api_not_in_plan` kód a Számlázz.hu hibakódjából (#3); a kulcs kms-re költözése (`ventpay:rotate-merchant-secrets` kms-dobozzal).
- ✅ **V7b** merchant-számlák kiállítása (`v1.31.0`, #152 ✅): outbox-eseményből, előleg-/végszámla, sztornó/helyesbítő, `DocumentArchive`, `/v1 …/fiscal-documents`, PDF, `merchant_invoice.*`.
- ✅ **V7b-utó: a lezáró végszámla utáni hátralék és visszatérítés (`v1.38.1`, #155 (6)):** növelő / csökkentő helyesbítő, teljesnél sztornó a végszámlán. **Nyitva:** (a) a `/v1` `MerchantFiscalDocument` a növelő és a csökkentő helyesbítőt nem jelöli (csak a fizetés, amihez tartozik, különbözteti meg) — additív `direction` mező az SDK-val együtt; (b) a végszámla sztornója után az előlegszámla helyesbítő nélkül áll — könyvelői/sandbox kérdés (#3); (c) az új `merchant-final-increase-correction.xml` aranyminta külön review-ja és sandbox-ellenőrzése (pozitív helyesbítő tétel).
- ✅ **V7b-utó (megőrzés lejárta) (`v1.36.0`):** `ventpay:prune-merchant-fiscal` (havonta kézzel, owner kapcsolat, alapból próbafutás): a `retain_until` után a vevő-pillanatkép és a PDF megy, a váz marad; a `merchant_fiscal_buyers` sor tíz év érintetlenség és bizonylat-igény hiányában megy. A soha ki nem állt (`failed`/`abandoned`) bizonylat pillanatképe a létrehozástól számított 10 év után megy (konzervatív, lásd (6)). Nincs ütemezve: kézi `ops`-futás (#174).
- ✅ **V7b-utó (1) és (9) (`v1.35.0`):** az „időpont után" végszámla (`POST /v1/merchant-payments/{id}/final-invoice`) és az egyeztető söprés (`ventpay:reconcile-merchant-invoices`). **Nyitva (a söprés mellől):** egy elveszett `merchant_payment.refunded` esemény után a visszatérítésnek nincs sztornója/helyesbítője, ha a szülő bizonylat már korábban kiállt — a söprés ma csak fizetéseket néz.
- ⬜ **V7b-utó:** ~~(1) **„az időpont után" végszámla** a csak előleget fizetett foglalásnál: nincs fogyasztói végpont — javaslat `POST /v1/merchant-payments/{id}/final-invoice`; ma a végszámla a maradék terhelésekor áll ki.~~ ✅ `v1.35.0`. ~~(2) A `reduced` kulcsfajta két magyar kulcsot jelent (5% és 18%), a `tax_rates` kizárási megkötése országonként egy `reduced` sort enged — a kulcskód finomítása/tábla-változtatás (a V7a-utóval együtt).~~ ✅ `v1.36.0`. (3) **Sandbox-ellenőrzés (#3):** az előleg-/végszámla mezői (`elolegszamla`, `vegszamla`, `elolegSzamlaszam`), az ELŐLEGSZÁMLA helyesbítője a szolgáltatónál, az `AAM` kód, az Agent API nélküli csomag hibakódja és a kulcs-hiba kódja (a két kódlista üres, amíg meg nem erősített). (4) **A merchant PDF-jei** a `PendingVaultArchive`-ban ülnek; az `ventpay:archive-pending-to-vault` és a `prune-fiscal` csak a platform tábláját ismeri — a ventVault bekötésekor a merchant-bizonylatokat is. (5) **A fiók „Disable order number repetition" kapcsolóját** a merchant fiókján a ventPay nem állíthatja: csak a visszakérdezés véd a kettős kiállítás ellen. (6) **A vendég személyes adata** (`merchant_fiscal_buyers`, a bizonylat `buyer` pillanatképe) vs. a 10 éves megőrzés: törlési/felejtési szabály kell (jogi). **Az `abandoned` bizonylat vevő-pillanatképe megmarad** (az elfelejtés nem blokkol rajta, csak a pending/failed-en) — jogi kérdés, hogy ez a megőrzés alá esik-e. **`v1.36.0`: konzervatív szabály** — a `failed`/`abandoned` bizonylat pillanatképét a `ventpay:prune-merchant-fiscal` a létrehozástól számított 10 év után nullázza (a megőrzéssel egyező, a hosszabb oldal); jogi megerősítésre vár. (7) A kiállítási szöveg (`INVOICING_MERCHANT_LINE_*`) és a kötelező adómentes szöveg szóhasználatát könyvelő hagyja jóvá. (8) A `block_name` beállításnak nincs XSD-eleme: nem használt. ~~(9) Egy elveszett esemény (outbox) esetén a fizetéshez nincs bizonylat — egy egyeztető söprés (sikeres merchant-fizetés bizonylat nélkül) még nincs.~~ ✅ `v1.35.0`.

## Élesítés után — nyitva a végleges élesítési döntések után (2026-10-28, `v1.20.0`)

Nem blokkolnak kapcsolót (a Vemoa csak HUF):
- **Az első devizás bizonylat előtt (#94):** (d) kumulatív átváltás devizás részhelyesbítésnél aranymintával; (h) a leírás
  árfolyamkülönbözete; (j) utólag eltérő árfolyam-olvasat — átváltás a véglegesítés `fx_rate_id`-ján.
- **#94 (b)(e):** listenerenkénti kézbesítési állapot a várakozó helyesbítőhöz; a `payment.succeeded` várjon a véglegesítés
  lekönyvelésére.
- **#76 (b)(d):** a csak `canceled` fizetésű bizonylat újraterhelése; a kör kötegelt lekérdezése.
- **#119 (3):** a ki nem számlázható utolsó jóváírás riasztása (outbox).
- **#87 teszt a valódi úton:** a vita lezárása a null gatewayen át → relay → `TakeBackTokensOfLostDispute` → helyesbítő
  `receivable_relief`-fel (ma a lépések külön tesztelve; a Payments a vita elvesztésekor a bizonylat státuszát nem
  váltja, a `Paid` marad — ezt a teszt rögzítené). Élesítés után, első token-eladás előtt.
- **#87 maradék:** a vita alatt (megnyitás és elvesztés között) a tokenek még elkölthetők — a tétel befagyasztása a
  `dispute.opened`-re, ha a tulajdonos kéri.
- **Step-up:** a limitek módosítása kérjen-e step-upot (ADR 0005 nyitott kérdés 5); admin-képernyő a dead letterekhez (ma
  `ventpay:replay-outbox`).

## Eldöntve 2026-10-15 — építendő (a tulajdonos két körben válaszolt)

Ami megépült, a `v1.11.0` (A12) hozta: MNB `http` (#5), kártyaország csak megerősítő belföldön és az
Unión kívül (#107), teljesítési dátum = kiállítás napja előre számlázásnál (#119 d), token-számla tételneve
és utalvány-megjegyzése (#84, #82 c), a #108 régi oszlopainak „release A”-ja. A riport alapértelmezett
világa (a hitelesítőé) megerősítve; #86 marad riasztás.

**A13 — ✅ `v1.12.0`:** #85 (visszajáró, determinisztikus azonosítóval), #114 (c) (bizonylat-export),
#108 „release A” javítása (a connector-képernyő még név szerint kérte a régi oszlopot).

**A13b — ✅ `v1.13.0`:** #108 — a két régi szöveges oszlop törölve (deploy: előbb `v1.12.0`, utána `v1.13.0`).

**A13c — ✅ `v1.15.0`:** realizált árfolyam-különbözet (FIFO, 4800/5400), #70 (b), #91, fordulónapi átértékelés.
Nyitva maradt mellette:
- **Kettős terhelés (attempt-szintű `money_after_close`):** a már kifizetett bizonylatra egy másik intenten
  befutó pénz ma csak riaszt; ugyanaz a visszajáró-leképzés illene rá — döntés nélkül nem bővítettem.
- **A teljesítési nap tárolása (A12 review-k):** a `fiscal_documents` rögzítse a kiírt `fulfilment_date`-et, és a
  helyesbítő azt olvassa, ne számolja újra — így egy szabályváltás (mint a #119 d) után sem írhat más napot, mint
  az eredeti számla. Ma nincs kockázat: `INVOICING_LIVE=false`, fiskális számla még nincs; a `v1.11.0` előtt
  felmért, előre számlázott draftok (teszt mód) a kiállítás napját írják ki.

**A14 — ✅ `v1.15.0`:** #136 (b) (éles események várakoztatása), #67 (úton lévő pénz mellett áll a létra), #105 (a)(b)(c).

**A15 — ✅ `v1.15.0`:** #93 (b) (jóváírás a következő bizonylaton), #25/#90 (a) (saját 3DS-átirányító).

**Nyitva az A4 újrarögzítés után (#21, 2026-10-15):**
- **A kártya lejárata (UI v2 D1) még nincs olvasva:** a `findSetup()` a márkát, az utolsó négy számjegyet és az
  országot adja; az `exp_month`/`exp_year` a rögzített `setup_intent_expanded.json`-ban ott van, de a
  `ConfirmedSetup`, a `PaymentMethodRef` és a `payment_methods` tábla még nem viszi. Építendő, a D1 szerint.
- **A díj nincs valódi charge-balance-transactionnel mérve:** a `payment_intent_succeeded_expanded.json`
  `latest_charge.balance_transaction` mezője `null` (a felvétel közvetlenül a megerősítés után készült,
  `capture_method: automatic_async`). A `fee`/`fee_details`/`exchange_rate` alakját a dokumentáció adja; újrarögzítés
  néhány másodperces késleltetéssel.
- **A vitadíj (`fee`) olvasott és eseményben jelentett (`dispute.fee_charged`)**, tehát nem marad figyelmen kívül —
  a sandbox-vitán 7 000 Ft (a vitás 31 000 Ft-tól külön tétel).

**Nyitva a v1.15.0 review-k után (pénzügyi, nem blokkoló):**
- **Részleges jóváírás-felhasználás (#93 b):** ma a vevői jóváírás csak EGÉSZ bizonylatot egyenlít ki; a részleges
  kiegyenlítéshez a helyesbítőnek, a voidnak, a leírásnak és az ÁFA-visszafordításnak is tudnia kellene róla.
- **Megtérült fizetés visszatérítése (#91 e):** ma hibanapló + kézi ellentételezés; az ellentételező leképzés
  (4900 T, 1200 vagy 2100 T, 2400 K) és a `billing_document_recoveries`-alapú felosztás hiányzik.
- **Helyesbítő saját árfolyamon, majd void/leírás (#70 b):** a 2100/4100 forintja a helyesbítő napjáé, a későbbi
  void az eredeti jegyzésen vált — forint-maradvány a 2100/4100-on; ADR 0011 nyitott könyvelői kérdés 3.
- **Devizás megtérülés visszaállított ÁFÁ-ja (#91):** a rendezés napján vált, a visszafordítás a véglegesítésén —
  2100 forint-maradvány; ADR 0011 nyitott kérdés 1.
- **Jóváírással fizetett bizonylat helyesbítése (#93 b):** a `paid_minor = total` miatt teljes visszajáró (2400 K)
  keletkezik, de nincs kártyás fizetés, amit visszatéríteni lehetne — ilyenkor újra vevői jóváírást kellene nyitni.
- **Devizás vevői jóváírás forint-maradéka (#93 b):** a jóváírás 2400-as pozíciója nem lotos, így a felhasználásakor
  a két árfolyam közti forint a 2400-on marad; külön pozíció (lot a jóváírásra kulcsolva) kellene.
- **`ledger_balances` view:** nem hagyja ki az árfolyam-igazító (`realises_currency`) tételeket, a riport (1100, HUF)
  sora így eltér a `balance()`-tól.
- **`/r/{token}` a Caddy access logban:** a token 24 órás képesség; a naplóból redaktálni (venture-infra).
- **28-as aranyminta forrásszövege** a felváltott #70 b szabályt írja le (zöld, mert a payload a régi
  `ledger_fx_as_of`-ot hordozza); frissítése külön review-val (14. tiltás).

**Hátravan (UI):**
- **#105 (b) admin gomb:** a visszaállítás az admin felületen (UI v2 packet; ma konzolparancs).

**Műveleti:**
- **A8:** a Számlázz.hu teszt kulcs fent van; a konténerek újraindítása (redeploy), a
  `ventpay:register-invoicer-account <tenant> --mode=test`, és egy próbaszámla — a redeploy emberi lépés.
- **A4:** jóváhagyva — Stripe **teszt** fixture-ök újrarögzítése a szerveren (vita, visszatérítés, decline).
- **Deploy-szkriptek:** a `deploy.sh` nem frissíti önmagát és társait (`set-secret.sh`, `init-env.sh`);
  a release image-ből kell telepíteni őket.

**Még nyitott:**
- **#82 (a)**, **#97 (c)**, **#107 (b)(c)**, **#108 (c)**, **#76 (b)**.
- **Régi VIES-cache név nélkül:** a `v1.9.0` előtti cache-sorokban nincs `trader_name` — átmeneti, a
  `VIES_CACHE_DAYS` után elfogy.
- **#76 (a) olvasója:** a `billing_document.awaiting_payment_method` értesítése (TODO ventMail) és admin-lista.

## M0 — Alap (blokkoló, track nélkül)

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M0.1 | Repo, konténerek, csontváz | `feat/m0-skeleton` | ✅ mergelve |
| M0.2 | Tenancy + RLS + ventSSO identitás | `feat/m0-identity` | ✅ mergelve |
| M0.3 | Money kernel | `feat/m0-money` | ✅ mergelve |
| M0.4 | Idempotencia, audit, outbox | `feat/m0-kernel` | ✅ mergelve |
| M0.5 | Ledger csontváz | `feat/m0-ledger` | ✅ mergelve |
| M0.6 | Null driverek, konfiguráció, CI kapuk | `feat/m0-null-drivers` | ✅ mergelve |

## M1 — Katalógus és előfizetés-motor (Track A)

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M1.1 | Katalógus | `feat/m1-catalog` | ✅ mergelve |
| M1.2 | Ügyfél és előfizetés | `feat/m1-subscriptions` | ✅ mergelve |
| M1.3 | Arányosítás és preview | `feat/m1-proration` | ✅ mergelve (12 review-kör) |
| M1.4 | Számlázási futás és billing_document | `feat/m1-billing-run` | ✅ mergelve (7 review-kör) |
| M1.5 | Tulajdonosi döntések: sztornó-újraszámlázás, indoklás-enum | `feat/m1-owner-decisions` | ✅ mergelve (2 review-kör) |
| M1.6 | Szüneteltetés: a periódus órája megáll | `feat/m1-pause-clock` | ✅ mergelve (6 review-kör) |
| M1.7 | A lezárult periódus tárolva, nem a horgonyból levezetve | `feat/m1-closed-window` | ✅ mergelve (2 review-kör) |

## M2 — Stripe (Track B)

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M2.1 | Gateway absztrakció és Stripe adapter | `feat/m2-stripe-adapter` | ✅ mergelve (4 review-kör) |
| M2.2 | Payment intent, SCA, MIT | `feat/m2-payment-flow` | ✅ mergelve (6 review-kör) |
| M2.3 | Webhook fogadás | `feat/m2-webhook-ingest` | ✅ mergelve (5 review-kör) |
| M2.4 | Rekonciliáció | `feat/m2-reconciliation` | ✅ mergelve (7 review-kör) |

## M3 — Adó, FX, fiskális számlázás (Track C)

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M3.1 | MNB FX | `feat/m3-fx` | ✅ mergelve (`m3`) |
| M3.2 | Adómeghatározás | `feat/m3-tax` | ✅ mergelve (`m3`) |
| M3.3 | Számlázz.hu invoicer | `feat/m3-invoicing` | ✅ mergelve (`m3`) |

## M4 — Összefutás

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M4.1 | Ledger leképzések + aranyminta | `feat/m4-ledger-mapping` | ✅ mergelve (`m4`) |
| M4.2 | Dunning | `feat/m4-dunning` | ✅ mergelve (`m4`) |
| M4.3 | Entitlement | `feat/m4-entitlements` | ✅ mergelve (`m4`) |
| M4.4 | Token | `feat/m4-tokens` | ✅ mergelve (`m4`) |

## M5 — Admin, reporting, SDK

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M5.1 | Admin SPA + money rail | `feat/m5-admin` | ✅ mergelve (11 képernyő, Playwright; `m5`) |
| M5.2 | ventOS reporting API + SDK | `feat/m5-reporting` | ✅ mergelve (`SdkTypesInSyncTest`; `m5`) |
| M5.3 | Kimenő webhook-kézbesítés | `feat/m5-webhooks-out` | ✅ mergelve |
| M5.4 | Használatmérés | — | ✅ mergelve |

## M6 — Család-integráció és v2 előkészítés

A számozás a `PHASE.md` tényleges packetjeit követi (az eredeti terv táblájától eltér). Állapot: `PHASE.md` (2026-10-14).

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M6.0 | Gateway-képességlista teherhordóvá tétele | — | ✅ mergelve (#32) |
| M6.1 | Második gateway adapter (SimplePay) | `feat/m6-second-gateway` | ✅ mergelve (#33); a drótformátum emberi ellenőrzése: HUMAN-QUEUE #61 |
| M6.2 | v2 csontváz: KYC, payout, `platform_accounts` | `feat/m6-v2-stubs` | ✅ mergelve (séma + Null driver) |
| M6.3 / b / c | Helyesbítő ág, tulajdonosi döntések, Számlázz.hu séma | — | ✅ mergelve |
| M6.4 / M6.4b | Zárás visszanyitása; token-ÁFA lánc | — | ✅ mergelve |
| M6.5 | Rövidített ablak arányosítása (#20) | — | ✅ mergelve (#78) |
| M6.6a–d | Elfelejtés, megőrzés, bérlő-megszűnés, token-tömörítés | — | ✅ mergelve |
| M6.7 | ventMail élesítés, a ventPay oldala | `feat/m6-ventmail` | ✅ mergelve (#93); az éles küldés emberi lépés: HUMAN-QUEUE #99 |
| M6.8 | ventVault archiválás, a ventPay oldala | `feat/m6-ventvault` | ✅ mergelve (#94); a `ventvault` driver a ventVault API-ra vár: HUMAN-QUEUE #100 |
| M6.9 | `customer_ref` az eseményekben (ventCookie-szerződés) | — | ✅ mergelve (#95) |
| M6.10 | Integrációs wizard (`WIZARD_ENABLED=false`) | `feat/m6-wizard` | ✅ mergelve (Wizard 1–3, #97–#99; ADR 0003) |
| M6.11 | ventSign token-integráció | `feat/m6-token-catalog` | ✅ a ventPay oldala (#213); az app oldala: `docs/handoff/ventstudio-ventsign-tokens.md` |
| M6.12 | ventCookie előfizetés | `feat/m6-ventcookie` | ✅ a ventPay oldala kész (M6.9), a fogadó a ventcookie repóban megvan; az élesítés emberi lépés |
| M6.13 | ventStudio / ventURL / ventDocs | `feat/m6-token-catalog` | ✅ a ventPay oldala (#213); az appok bekötése a saját repójukban |
| M6.14 | Eurós token-csomag | `feat/m6-eur-token-packages` | ✅ #209 |
| M6.15 | Termékhez kötött fogyasztó-kliens | `feat/m6-token-consumer` | ✅ #212 |
| M6.16 | Árfolyam a devizás fiskális bizonylaton | `feat/m6-fiscal-fx` | ✅ #211 |
| M6.16-utó | `ventpay:check-fiscal`: a számla és a könyvelés árfolyamának összevetése; determinisztikus id a `billing_document.credited` eseménynek | — | ⬜ az `INVOICING_LIVE` előtt |
| M6.17 | Token-tétel értéke apró fogyasztásnál | `feat/m6-lot-value` | ✅ #210 |

## UI v2 — M5/M6-bővítés (2026-10-14)

Terv: `docs/plans/ui-v2.md` (D1–D10). Packetenként saját ág, megállás és jelentés, merge csak jóváhagyás után.
Sorrend: U0 → **U2** (D3, közvetlenül U0 után) → U1 → U3 → … (az U2 UI-kapcsolója a v1.4.0 shell mód-jelvényét használja, az U1-től `VtModeBanner` váltja). Részletes TESZT ELŐBB / IMPLEMENTÁCIÓ / TILOS: `docs/ventpay-fejlesztesi-terv.md`, „UI v2".

| # | Packet | Ág | Állapot |
|---|---|---|---|
| U0 | Spec-sync (spec, terv, BACKLOG, HUMAN-QUEUE, ADR 0004–0010, mockup) | `feat/ui2-spec-sync` | ✅ |
| U1 | `venture-ui` 0.4.0 komponensek | `feat/ui-v2-rest` | ✅ v1.15.0 |
| U2 | Teszt/éles mód (`livemode`) | `feat/ui2-livemode-*` | ✅ v1.5.0–v1.7.0 |
| U3 | Shell, Cmd+K (Postgres), értesítési központ | `feat/ui2-u3` | ✅ v1.16.0 |
| U4 | Dashboard | `feat/ui2-u4` | ✅ v1.16.0 (platform-szűrő, MRR bővülés/szűkülés: M7) |
| U5 | Listák: szűrők, nézetek, CSV export, drawer | `feat/ui2-u5` | ✅ v1.16.0 (XLSX: BACKLOG) |
| U6 | Ügyfél- és fizetés-képernyők, D1 kártyalejárat | `feat/ui2-u6` | ✅ v1.16.0 |
| U7 | Katalógus-varázslók | `feat/ui2-u7` | ✅ v1.16.0 |
| U8 | Connector-panelek (olvasható) + kapcsolat-teszt | `feat/ui2-u8` | ✅ v1.16.0 |
| U9 | Step-up (fail-closed), szerepkör-limitek, tagok (olvasható), admin visszatérítés/jóváírás | `feat/ui2-u9` | ✅ v1.16.0 |
| U10 | Ügyfél-értesítési mátrix, sablonkontraktus | `feat/ui2-u10` | ✅ v1.16.0 |
| U11 | — teljes egészében M7 (M7.5, M7.6, M7.7) | — | M7 |
| U12 | Kompakt audit, fejlesztői napló | `feat/ui2-u12` | ✅ v1.16.0 |

### Nyitva a v1.16.0 után (UI v2 review-k és jelentések, 2026-10-16)

- **M7 (tulajdonosi döntés, 2026-10-16):** dashboard platform-szűrő (az előfizetésen nincs platform-attribútum — javaslat: a létrehozó service client rögzítése); MRR bővülés/szűkülés (csomag- és mennyiségváltás összegtörténete kell).
- **XLSX export** (tulajdonos, 2026-10-16: most elég a CSV) — `openspout/openspout` függőség, jóváhagyással.
- **Metaadat:** a listás erőforrások egyikének sincs metaadat-oszlopa; a drawer `VtMetadataEditor`-a csak olvas. Írási út és tárolás kell.
- **Ügyfél-idővonal:** nincs ügyféltörténet-lekérdezés, a drawer csak a létrehozást mutatja.
- **Számlázz.hu kapcsolat-teszt:** az adapter minden elutasítást `InvoicerUnavailable`-be fordít, `auth_failed` nem jön elő — a hitelesítési hiba megkülönböztetése (tulajdonos, 2026-10-16: oké).
- **ventMail / ventVault kapcsolat-teszt:** a gazda oldalán kell egy lekérdezhető állapot-képesség (tulajdonos, 2026-10-16: BACKLOG).
- **ventMail sablon-deep-link útvonala** (`VENTMAIL_TEMPLATES_URL` + `/templates/{key}` helykitöltő) — M7, a ventMail-lel egyeztetve. — kész: #127, `v1.26.1` (`/stored-templates?template=<kulcs>&workspace=<uuid>`).
- **Ügyfél-értesítések:** ma egy valódi értesítés van (`dunning.customer_action_required`); a mockup többi kulcsa M7, mind új `NotificationSource`.
- **Kérésnapló `country`:** üres, mert nincs IP→ország feloldó a repóban; ha lesz, a `LogApiRequest`-be kötendő.
- **Admin értesítések `read_at`:** tenantonként közös, nem adminonkénti; megőrzési szabály nincs rá.
- **Export:** a worker helyi lemezére ír (`TODO ventVault`); több konténernél a web 410-et adhat. A stream-link URL-je hordozza a szűrőt (Caddy access log).
- **Keresés:** nincs `pg_trgm`, csak prefix-illesztés; a `billing_documents`-nek nincs `number` oszlopa (a `fiscal_documents.number` keres); egy elhasalt `CREATE INDEX CONCURRENTLY` érvénytelen indexét az `IF NOT EXISTS` csendben átugorja.
- **Step-up:** a ventSSO-oldali step-up (`ventsso/docs/handoff/ventpay-step-up.md`) megépültéig 100 000 Ft felett nincs admin-visszatérítés (D11); a `step_up_challenges` és az OIDC-folyamat akkor épül.
- **Tagok:** a `workspace_members`-nek csak tenant-kivezetéskor van törlési útja; kilépett tag adatára megőrzési szabály kell (GDPR). A tagkezelés írása M7.9.
- **A restore gomb** csak a fizetés oldalán van, a dunning oldalon nincs.
- **Modulhatár (NIT):** az admin `Concerns/AnswersMoneyActions` a `Platform\Http\Problem`-et használja (`Http` réteg) — a minta hat korábbi modulban is megvan; ADR vagy HUMAN-QUEUE tétel kell róla.
- **`-co-group/ui` hiányzó komponensek (jelentve):** kulcs–érték panel, `VtSwitch`, link-gomb (`VtButton` `href`), kód-/JSON-blokk, `VtBarChart` oszloponkénti tónus, `VtQuickActions` `href`, `VtFilterField` `options`/típus, `VtDrawer` betöltés-állapot, `VtTabs`, kurzoros lapozó, `VtWizard` aszinkron kapu (`beforeNext`), mód-szimbólum a paletta fejlécéhez.
- **Előnézet és fizetés FX:** a fizetés napi árfolyama nem érhető el (nincs determinisztikus esemény-azonosító a fizetés főkönyvi tételére); a money rail outbox-időpontjai az outbox lejárta után „ismeretlenek".
- **Várható payout-dátum:** ~~v2 (payout-motor)~~ **KÉSZ (`v1.51.0`, 2026-12-26; M7.12):** csak a gateway-adapter `payout_reporting` képességéből (Stripe), csak az admin UI-n; a payout-motor (v2) továbbra sincs megépítve. A mező csak a fizetés részletoldalán él, a lista-drawerben szándékosan nincs (fizetésenként egy Stripe-hívás, N+1); csak `pending` tranzakcióra és mai vagy jövőbeli napra jelenik meg.
- **E2E:** a Playwright-specek megírva (`shell`, `lists`, `detail-pages`), a közös `ventpay_e2e` adatbázis és port miatt párhuzamosan nem futottak — a CI futtatja.

## M7 — UI v2 folytatás

Állapot 2027-01-01-jén: az M7.9 maradéka kivételével kész (`docs/zaras-m6-m7.md`). Az eredeti indoklás, történetként:

Ezek nem implementálódnak most: el nem ért fázis backendjét, külső emberi döntést (D9: adótanácsadói
megerősítés; D10: ventSSO/ventMail; HUMAN-QUEUE) vagy v2-es motort igényelnek. A jóváhagyott irányok
rögzítettek, a packetek teljes értékűek.

| # | Packet | Ág | Állapot |
|---|---|---|---|
| M7.1 | Meilisearch kereső-index | `feat/m7-meilisearch` | ✅ `v1.42.0` (2026-12-25; ADR 0013; bekapcsolás: HUMAN-QUEUE #180); `v1.42.1`: az újraindexelés megvárja az írás-taskokat |
| M7.2 | Reverb valós idejű értesítések | `feat/m7-reverb` | ✅ `v1.43.0` (2026-12-26; opcionális, bekapcsolás: #181) |
| M7.3 | P4 országszintű ár-felülírás | `feat/m7-country-overrides` | ✅ `v1.40.0` (2026-12-25; döntések: #178) |
| M7.4 | P6 `tax_behavior` bruttó/nettó | `feat/m7-tax-behavior` | ✅ `v1.41.0` (2026-12-25; döntések és nyitott kérdések: #179) |
| M7.5 | P2 lemondási flow | `feat/m7-cancellation-flow` | ✅ `v1.37.0` (2026-12-24; szöveg: Claude, #129; döntések: #175) |
| M7.6 | P3 kártyafrissítő link | `feat/m7-card-update-link` | ✅ `v1.38.0` (2026-12-25; döntések: #176) |
| M7.7 | P5 publikus bizonylatoldal | `feat/m77-public-document-page` | ✅ `v1.39.0` (2026-12-25; döntések: #177) |
| M7.8 | Connector-titok bevitel (`venture/kms`) | `feat/m7-connector-secrets` | ✅ M7.8a `v1.45.0`, M7.8b `v1.49.0` (2026-12-26; ADR 0014, #183). Az env-kulcsok eltávolítása későbbi kiadás. |
| M7.9 | Admin tagkezelés írása (ventSSO API) | `feat/m7-member-writes` | 🟡 `v1.34.0`: az üzemeltetői szervezet csapata kész (`/admin/team`, `VentSsoMembershipAdmin`; bekötés: HUMAN-QUEUE #173). Tulajdonosi döntés (2026-12-13): az `/admin/team` írásaihoz nincs step-up, ez a rész lezárva. Nyitott: a `workspace_members` tükör (bérlői lista) frissítése a ventSSO-választ követve |
| M7.10 | Könyvelési riport | `feat/m7-accounting-report` | ✅ teljes változat (`v1.52.0`, 2026-12-26; a spec 23.2a feszültség megválaszolva: HUMAN-QUEUE #186) |
| M7.11 | W5 devizánkénti kimutatások | `feat/m7-currency-statements` | ✅ `v1.53.0` (2026-12-26; devizánként a könyvelés devizájában, a forintegyenérték nélkül; döntések és nyitott kérdések: HUMAN-QUEUE #187) |
| M7.12 | Várható payout-dátum | `feat/m7-expected-payout` | ✅ `v1.51.0` (2026-12-26; a 🔒 payout-motor (v2) kapu feloldva a tulajdonos 2026-12-26-i döntésével, csak a Stripe-ütemezésből, csak admin UI, `/v1` nélkül; döntések: #185) |

### M7.1 — Meilisearch kereső-index

**Ág:** `feat/m7-meilisearch`

```
Olvasd el: spec 20.4, ADR 0010, docs/plans/ui-v2.md (D4, D8). Előfeltétel: U3 (Postgres kereső), U2 (livemode).

TESZT ELŐBB:
- kereső: idegen tenant és másik mód találata sosem jelenik meg (index-szinten sem)
- az index tenant és mód szerint szűrt; a szűrő a szerveren kényszerített, nem kliens-paraméter
- egy törölt/anonimizált ügyfél kikerül az indexből
- Meilisearch nélkül (Null driver) a Postgres-kereső válaszol, a teljes készlet nulla hitelesítő adattal fut
- a találat nem tartalmaz PAN-t; kártyára csak utolsó 4 számjegy kereshető

IMPLEMENTÁCIÓ:
1. Indexelő job (outbox esemény alapján), tenantonként és módonként szűrt dokumentumok
2. A kereső végpont driver-választó: Postgres (alap) / Meilisearch
3. Újraindexelő parancs, idempotens

TILOS:
- RLS megkerülése az indexen át (szűrés nélküli index, kliensoldali szűrés)
- PAN vagy bármilyen kártyaadat az indexben
- kapcsolót kódból billenteni; titok a repóban
```

### M7.2 — Reverb valós idejű értesítések

**Ág:** `feat/m7-reverb`

```
Olvasd el: spec 20.4, 22 (Realtime). Előfeltétel: U3 (értesítési központ DB-ből), D8 (szerver-átméretezés).

TESZT ELŐBB:
- privát csatorna tenantonként: idegen tenant csatornájára feliratkozás elutasítva
- a csatorna-hitelesítés ventSSO session-nel történik; session nélkül 403
- teszt módban keletkezett esemény éles módú csatornára nem megy (és fordítva)
- a toast tartalma nem hordoz PAN-t, titkot, e-mail címet
- Reverb nélkül az értesítési központ lekérdezéssel működik (graceful degradation)

IMPLEMENTÁCIÓ:
1. Reverb privát csatornák, broadcasting auth ventSSO session-re
2. Toast-sor és olvasatlan számláló élő frissítése a meglévő értesítési központban
3. Dashboard élő frissítése (dunning, rekonciliációs riasztás)

TILOS:
- saját session- vagy token-kezelés a csatornához
- pénz számolása a frontenden az élő frissítésnél
- nyers esemény-payload broadcastolása (csak azonosító + formázott szöveg)
```

### M7.3 — P4 országszintű ár-felülírás

**Ág:** `feat/m7-country-overrides`

```
Olvasd el: ADR 0008, spec 7.4, 8.3, 11. Előfeltétel: adótanácsadói megerősítés (D9).

TESZT ELŐBB:
- ár-feloldás sorrendje: ország-felülírás → deviza ár → MNB fallback (csak ha fx_fallback_enabled)
- a futó előfizetés ára a megújításig nem változik (spec 7.4)
- az ország a számlázási címből jön, ugyanabból a bizonyítéklogikából, mint az adó
- price_country_overrides: unique (price_id, country); tenant- és livemode-scoped RLS
- property-based: az amount_minor int, HUF kitevő 0, EUR 2; float sehol
- a katalógus-varázsló lépése backend-validált, a mentés idempotens

IMPLEMENTÁCIÓ:
1. Migráció (zero-downtime): price_country_overrides (price_id, country, amount_minor, livemode)
2. Ár-feloldó bővítése a három lépcsővel
3. Varázsló-lépés a plan-wizardban (U7)

TILOS:
- külön ár-feloldó logika a preview-nak (egy kalkulátor)
- adókulcs kódba égetése
- futó előfizetés árának visszamenőleges változtatása
- fázis átugrása: adótanácsadói megerősítés nélkül nem indul
```

**Állapot:** ✅ `v1.40.0` (2026-12-25). Nyitva (M7.3-utó, HUMAN-QUEUE #178):
- ⬜ A riportok (MRR, bevétel) a felülírt összeget olvassák (ma a listaárat — `pricesByIds`); pénzügyi riport, a tulajdonos dönt a sorrendről.
- ⬜ Sima megújításkori újrarögzítés (új fázis a megújítási határon), ha a tulajdonos kéri (#178 (b)).
- ✅ MNB-fallback a 3. lépcsőn: `fx_fallback_enabled` tenant-beállítás + származtatott ár — megépült (`v1.48.0`, #178 (e)).
- ⬜ Publikus `/v1` végpont a felülírásokra (additív, OpenAPI + SDK), ha egy fogyasztó app kéri.

### M7.4 — P6 `tax_behavior` (bruttó/nettó)

**Ág:** `feat/m7-tax-behavior`

**Állapot:** ✅ `v1.41.0` (2026-12-25). Nyitva (M7.4-utó, HUMAN-QUEUE #179):
- ⬜ Fordított adózásnál a másik olvasat (az ár a nettóra csökken), ha a tulajdonos kéri (#179 (c)).
- ⬜ Token-csomag és merchant-szintű (Connect) bruttó ár — ma mindkettő nettó.
- ⬜ A riportok (MRR, bevétel) bruttó árú előfizetésnél a bruttót olvassák (`pricesByIds`), nem a nettót.

```
Olvasd el: ADR 0008, spec 6.3, 11. Előfeltétel: adótanácsadói megerősítés (D9); M7.3-mal együtt tervezendő.

TESZT ELŐBB:
- property-based: inclusive árból kivont adó + nettó = bruttó bitre, HUF (kitevő 0) és EUR esetén is
- egy kerekítés, largest remainder, a részek összege bitre egyenlő az egésszel
- a bizonylaton mindig mindhárom érték szerepel: nettó, adó, bruttó
- arany-fixture a bruttó árazású bizonylatra (külön review nélkül nem módosítható)
- exclusive (alap) viselkedés nem változik: a meglévő aranyminták érintetlenek

IMPLEMENTÁCIÓ:
1. price.tax_behavior: exclusive (alap) | inclusive — migráció nullable → backfill exclusive → NOT NULL
2. TaxEngine: inclusive ágon az adó kivonása a bruttóból
3. Checkout/hosztolt oldal és varázsló: bruttó/nettó megjelenítés országonként (backendtől formázva)

TILOS:
- float pénzen, bárhol
- második kerekítés egy összeg életében
- adókulcs kódba égetése
- aranyminta-fixture módosítása a kódhoz igazítva
- pénz számolása a frontenden
```

### M7.5 — P2 lemondási flow mentőajánlattal

**Ág:** `feat/m7-cancellation-flow`

```
Olvasd el: ADR 0009, spec 9.4, 20.13. Előfeltétel: U6, M7.6 (token-infrastruktúra, ADR 0007); a jogi szöveg átnézése (HUMAN-QUEUE).

TESZT ELŐBB:
- Playwright: az ajánlat EGY kattintással átugorható, a lemondás végigmegy
- a lemondás nem igényel több lépést, mint a feliratkozás
- lemondási ok: rövid lista + szabad szöveg; a szabad szöveg megőrzési szabállyal
- az ajánlat (kedvezmény vagy szüneteltetés) adminban konfigurált; a kedvezmény a meglévő kupon-motoron át megy
- az elfogadás és a lemondás idempotens (Idempotency-Key), auditált
- admin: lemondási okok statisztikája tenant- és mód-scoped

IMPLEMENTÁCIÓ:
1. API a fogyasztó appoknak + hosztolt oldal
2. Admin: ajánlatok konfigurálása, okok statisztikája
3. Állapotgép-átmenetek a spec 9.4 szerint (nem új állapot)

TILOS:
- rejtett, félrevezető vagy kétértelmű gomb (dark pattern)
- mentőajánlat, ami nem ugorható át egy kattintással
- PSP-specifikus mező a publikus API-ban
```

### M7.6 — P3 hosztolt kártyafrissítő link

**Ág:** `feat/m7-card-update-link`

```
Olvasd el: ADR 0007, spec 15.1, 20.13, 21.1. Előfeltétel: U9 (step-up minta), D7.

TESZT ELŐBB:
- a token kitalálhatatlan (≥ 128 bit), ID-ből nem származtatható; a DB-ben csak hash
- egyszer használható; 72 óra után lejár; visszavonás után 404; rate limit él
- ügyfélhez és előfizetéshez kötött; idegen tenant/mód tokenje 404
- az oldal Stripe Checkout setup módú sessiont nyit; a ventPay oldalán nincs Stripe.js (ADR 0007); a válaszban és a naplóban PAN/CVV nincs (titok-szkenner is)
- a megerősítés a laphoz kötött: a setup session id a linken tárolódik; a visszakérdezett objektum customere és módja egyezik a link gateway_customerével és módjával, különben semmi nem kapcsolódik (negatív teszt: idegen customer, idegen mód)
- a nyers token nincs a Checkout success_url/cancel_url címben, nincs Inertia page propként (history.state), nincs e-mail tárgyában (NullMailer-teszt)
- az elhasználás atomikus (`... where used_at is null`, két párhuzamos kérés közül egy nyer); visszavont token → 404, mint az ismeretlen; a naplóredakció az al-útvonalakat is lefedi
- forget-customer és tenant offboarding visszavonja a card_update_links és document_links sorokat
- csak a pay.ventureco.app aloldalán él (/p/card/{token}), merchant brandinggel
- a dunning e-mail a linket tartalmazza; küldés log + TODO: ventMail, amíg nem él

IMPLEMENTÁCIÓ:
1. Token-kibocsátás és -ellenőrzés (hash, lejárat, visszavonás)
2. Stripe Checkout setup módú átirányítás, a ventPay oldalán nincs PSP-szkript (SAQ-A; beágyazott Elements nem — az SAQ A-EP volna); sikeres frissítés után dunning újrapróbálás ütemezése
3. Dunning e-mail változó (sablonváltozó-kontraktus)

TILOS:
- PAN, CVV, teljes kártyaszám bárhol
- nyersen tárolt vagy ID-ből származtatott token
- a ventPay saját kártyaűrlapja (csak PSP hosztolt elem)
- webhook payload igazságként kezelése — a PSP-t vissza kell kérdezni
```

### M7.7 — P5 publikus bizonylatoldal

**Ág:** `feat/m7-public-invoice`

```
Olvasd el: ADR 0007, spec 13, 20.13. Előfeltétel: D7.

TESZT ELŐBB:
- a token ≥ 128 bit, ID-ből nem származtatható, DB-ben csak hash; visszavonás után 404
- a link a kiállítástól 90 nap után lejár (D13): utána 404, és új link kérhető
- noindex (fejléc és meta); az oldal csak a bizonylathoz szükséges minimális adatot mutatja
- a PDF-letöltés a fiskális bizonylatot adja; ha nincs kiállítva, státusz, nem 500
- idegen tenant/mód tokenje 404; rate limit él
- nyers IP nem tárolódik (csak országkód)

IMPLEMENTÁCIÓ:
1. Token-kibocsátás a kiállított bizonylatra; admin visszavonás
2. /p/invoice/{token} oldal a pay.ventureco.app-on
3. Link a bizonylat-értesítésben (sablonváltozó)

TILOS:
- fiskális sorszám generálása a ventPay-ben vagy közvetlen NAV-hívás
- nyers IP tárolása
- több adat kiadása a bizonylatnál szükségesnél
```

### M7.8 — Connector-titok bevitel a UI-ból (`venture/kms`)

**Ág:** `feat/m7-connector-secrets`

> **Két packet (ADR 0014, tulajdonosi jóváhagyás: HUMAN-QUEUE #183).** **M7.8a — kész (`v1.45.0`, 2026-12-26):** a KMS infrastruktúrája felület nélkül —
> Composer-függőségek (`venture/kms` — ideiglenesen a PR #6 commitjára pinnelve, `v*` kiadás előtt `^0.3.0`-ra váltandó —, `venture/crypto-core`), `ext-ffi` és a pinelt natív
> könyvtár az image-ben, `ventpay.kms.*`, `set-secret.sh --generate`, a Platform `Secret` / `SecretSealer` / Null-sealer / `SealedColumns`, `ventpay:secrets:rewrap` és
> `ventpay:secrets:kek-status`. **M7.8b — hátravan:** a lenti lista: táblák, credentials-szerződések és resolverek, bemeneti ellenőrzések (422 `live_key_in_test_mode`,
> `account_mismatch`, 503 `provider_unverifiable`), admin csak írható mezők, kapcsolat-teszt, audit, `import-env`; doksik (spec 21.2, PCI 3.4, `elesitesi-lepesek` #22, ADR 0005,
> ez a szöveg); a `MerchantSecretBox` átvezetése (HUMAN-QUEUE #183 (e)); `venture-security` második reviewer.
> A „csere step-upot kér" sor a tulajdonosi döntés szerint **törölve**: a titkot csak az `owner` cserélheti, auditálva, érték nélkül.

```
Olvasd el: spec 21.2, HUMAN-QUEUE #22, ADR 0014 (és 0005). Előfeltétel: U8, `venture/kms` + `venture/crypto-core` (M7.8a, kész).

TESZT ELŐBB:
- a titokmezők a Laravel dontFlash listáján vannak (tesztelve)
- a titok csak írható: semmilyen végpont, napló, audit, hibaüzenet nem adja vissza
- envelope encryption, per-tenant KEK (KAT vektorok a kriptó-részre)
- teszt módban csak test kulcs fogadható el: élő kulcs bevitelekor 422 a bemeneten (nem boot-leállás — az admin által kiváltható DoS volna); a StripeKeyGuard nem lazul
- titkot csak `owner` szerepkör cserélhet
- az env és a DB-titok precedenciája kimondott és tesztelt: a DB-ben tárolt (UI-ból bevitt) titok érvényes, ha van; env csak tartalék (bootstrap). **Tulajdonosi döntés (2026-10-14).**
- az audit rögzíti, hogy ki cserélt titkot — a titok értéke nélkül

IMPLEMENTÁCIÓ:
1. Írható titok-mezők a connector-paneleken
2. Titkosított tárolás @venture/kms-szel
3. Kapcsolat-teszt a csere után

TILOS:
- saját kriptó
- titok az argv-ben, logban, repóban
- éles kapcsoló billentése a UI-ból
```

### M7.9 — Admin tagkezelés írása a ventSSO API-n

**Ág:** `feat/m7-member-writes`

```
Olvasd el: spec 4.1, 20.10, docs/plans/ui-v2.md (D10). Előfeltétel: a ventSSO tagkezelő API él (HUMAN-QUEUE).

TESZT ELŐBB:
- meghívás és szerepkör-változás a ventSSO API-ját hívja, majd a workspace_members tükör frissül
- az utolsó owner nem távolítható el és nem fokozható le
- a szerepkör-írás step-up-hoz kötött, auditált
- a ventSSO nem elérhető: a UI read-only marad, hiba nem csendes
- a mátrix: super_admin=owner, billing_admin=admin+finance, billing_viewer=support+readonly

IMPLEMENTÁCIÓ:
1. ventSSO API kliens (ventPay kezdeményez, ventSSO materializál)
2. Meghívás, szerepkör-hozzárendelés, deaktiválás a Rendszergazdai beállításokban

TILOS:
- saját user tábla, jelszókezelés, token-kibocsátás
- a tükör közvetlen írása az API megkerülésével
- a ventSSO funkció újraimplementálása
```

### M7.10 — Könyvelési riport

**Ág:** `feat/m7-accounting-report`

```
Olvasd el: spec 11, 14, 20.12, 23.2. Előfeltétel: U2 (livemode), U12. A 23.2 nem-cél feszültséget a tulajdonos 2026-12-26-án megválaszolta: a TELJES változat készül (CSV/XLSX/PDF, PSP-díj és payout egyeztetés, időszakzárás) — HUMAN-QUEUE #186.

TESZT ELŐBB:
- LEDGER_AUTHORITATIVE=false mellett minden kimenet (CSV/XLSX/PDF) "IDEIGLENES" vízjelet kap
- alapból csak éles adat (livemode = true)
- ÁFA-analitika: kulcs, ország, OSS, fordított adózás bontás; a részek összege bitre egyenlő a főkönyvi összeggel (property-based)
- főkönyvi kivonat a ledgerből; fiskális bizonylatlista az invoicer sorszámaival
- PSP-díj és payout egyeztetés; időszakos zárás
- aranyminta-fixture a kivonatra

IMPLEMENTÁCIÓ:
1. Riport-lekérdezések a Reporting modulban (csak olvasás)
2. Képernyő: "Riportok"; export CSV/XLSX/PDF, aszinkron
3. Időszakos zárás a rekonciliációs lefedettségre épülve

TILOS:
- írás a riport-sorból bárhová; ledger sor módosítása
- fiskális sorszám generálása
- float pénzen
- a riport futtatása a `payments` queue-n (a riport nem terhelheti a fizetési sort)
```

**Utólagos teendők (M7.10 review, 2026-12-26):**
- **Nagy bérlők riportjai külön queue-kapcsolaton.** A riport-job időkorlátja `retry_after − 15` (jelenleg 75 s), mert a Redis-sor 90 s után újraküldi a még futó jobot. Egy nagy bérlő havi riportja ennél tovább tarthat: külön queue-kapcsolat (pl. `redis-reports`) nagyobb `retry_after`-rel és saját Horizon-felügyelővel, a job `$timeout`-ja ehhez igazodva.
- **`source_event_type` oszlop a `journal_entries`-en** — a hosszú távú helyettesítője a leírás szerinti szabály-felismerésnek. A riport ma a bejegyzés `description`-jéből ismeri fel a szabályát (az ÁFA-alap, a visszaírás, az ismeretlen ÁFA-mozgás jelölése); a leírások egyediségét és az ÁFA-t mozgató szabályok listáját `tests/Contract/LedgerMappingDescriptionsTest` őrzi, de egy oszlop (a forrásesemény típusa) kiváltaná az átnevezési kockázatot. Migráció: a meglévő bejegyzések visszatöltése a leírásból.

### M7.11 — W5 devizánkénti kimutatások

**Ág:** `feat/m7-currency-statements`

```
Olvasd el: spec 6, 7, 14, 20.12. Előfeltétel: M7.10; ventVault (amíg nem él: lokális disk + TODO: ventVault).

TESZT ELŐBB:
- bankszámlakivonat-szerű: nyitó + mozgások = záró, minden devizában, bitre (property-based; HUF kitevő 0)
- időszakhatár: az egyik kimutatás záró egyenlege a következő nyitója
- aszinkron generálás; PDF és CSV; a mentés idempotens
- alapból csak éles adat; LEDGER_AUTHORITATIVE=false esetén "IDEIGLENES"
- tenant- és mód-scoped

IMPLEMENTÁCIÓ:
1. Kimutatás-generátor devizánként és időszakonként a ledger egyenlegeiből
2. Aszinkron job; fájl a ventVaultba (addig lokális + TODO: ventVault)

TILOS:
- float pénzen; második kerekítés
- ventVault funkció újraimplementálása
- pénz számolása a frontenden
```

### M7.12 — Várható payout-dátum

**Ág:** `feat/m7-expected-payout`

```
Olvasd el: spec 20.2, 20.7, 23.3. Előfeltétel: ~~a payout-motor (v2) és~~ gateway adapter payout_reporting képesség. **A tulajdonos 2026-12-26-án megválaszolta: a kapu (🔒 payout-motor v2) feloldva — MOST épül, kizárólag a Stripe-fiók kifizetési ütemezéséből (gateway-adapter `payout_reporting`), csak az admin UI-n, `/v1`-változtatás nélkül. A ventPay saját payout-motorja (v2) továbbra sincs megépítve, és nem is érintett.**

TESZT ELŐBB:
- a mező csak payout_reporting képességet deklaráló adapternél jelenik meg; különben rejtett, nem becsült
- a dátum az adapter payout-ütemezéséből jön, nem a ventPay-ben hardcode-olt késleltetésből
- a money rail a settled → paid out lépés várható idejét mutatja, múlt idejű lépésnél tényleges időbélyeggel
- hazug képesség-deklaráció esetén a teszt bukik (a képesség olvasója él)

IMPLEMENTÁCIÓ:
1. A várható dátum lekérdezése az adapter képességén át
2. Money rail és fizetés-drawer mező

TILOS:
- becsült vagy kitalált payout-dátum
- PSP-specifikus mező a publikus API-ban
- a payout-motor (v2) felé nyúlás a fázis előtt
```

## M1.4-be átvitt tételek (M1.3 review)

- **`proration_behavior`** (`immediate` vs `next_invoice`, spec 9.2): a kapcsoló azt dönti el,
  hogy az arányosításból **azonnal** bizonylat lesz-e, vagy a következő számlára kerül. Bizonylat
  az M1.4-ben van; a kapcsoló ott kap értelmet, addig minden arányosítás a következő számlára megy.
- ~~**Mennyiség-váltás arányosítása** (ugyanaz a plan verzió, más darabszám)~~ **KÉSZ (`v1.33.0`):**
  `PATCH /v1/subscriptions/{id}` `{quantity}`, a `/change` és a `/preview` is elfogadja az azonos verziót más
  darabszámmal; ugyanaz az arányosítás.
- **`past_due` arányosítása**: a számla létezik, csak nincs kifizetve, tehát a fel nem használt
  rész elvileg jóváírandó. Az állapotgép szerint viszont nem `billable`. Döntés kell hozzá, addig
  a jóváírás elmarad (a biztonságos irány).

## M1.3-ba átvitt review-tételek

A reviewerek jóváhagyták az M1.2-t, de ezeket odébb tettük, mert az API-réteg ott épül:

- a sweep tenant-izolációjának **mérése** (ma állítás: RLS + `with check`, de teszt nem járja)
- hosszú (a periódusnál hosszabb) próbaidő viselkedése — nincs rá teszt
- `find()` 404-et adjon idegen tenant azonosítójára (spec 21.3), ne 400-at
- `scheduleChange()` tranzakcióban, és a második függő ütemezés 409 legyen, ne nyers 500
- a `subscriptions_state_change_recorded` trigger óraeltolódás-érzékenysége
  (`occurred_at >= old.updated_at`, mindkettő PHP-óra)

## Átvitt tételek

- **M1.4-ben ellenőrizendő:** a `prorates` ma a `SubscriptionState::hasDocumentForPeriod()`
  allow-listjéből jön, ami *állítás* a bizonylatokról, nem lekérdezés. Amint a
  `billing_documents` létezik, a szabálynak a tényleges bizonylatra kell kérdeznie, és
  az allow-list minden ágát szembe kell állítani a valósággal. A reviewer joggal
  jelezte: amíg az Invoicing nem él, ez a döntés nem verifikálható, csak elhihető.
- **M1.4 szerződése:** az alapsor a periódus ELEJI fázis planjéé (lásd a
  `ProrationPreviewTest` „az M1.4 szerződése" tesztjét, 31 000 − 16 000 + 32 000 = 47 000).
  Ha az alapsor a mai planből jönne, minden arányosítási összeg duplán számolna.
- **A `ProrationCalculator` jóváírása katalógusárból számol**, nem abból, amit ténylegesen
  kiszámláztunk. Amint a `billing_document_lines` létezik, a jóváírásnak az ellentételezett
  sorból kell jönnie (a kalkulátor saját TODO-ja is ezt mondja az adópontról).
- **M1.4-ben ellenőrizendő:** a számlázási futás a *záruló* periódusra hívja a
  `forRecordedChange($id, $period)`-ot, és a periódusvalidáció ezt engedi. Ha a futás
  egy annál régebbi periódust számlázna utólag, a validáció elutasítja — ez szándékos,
  de a futás sorrendjét ehhez kell igazítani.
- **A preview idempotencia-kulcsra memoizált.** Egy újrahasznált kulcs a korábbi,
  időfüggő árat adja vissza (24 óráig). Az OpenAPI kimondja, de tisztább volna egy
  `GET`-szerű, nem memoizált útvonal. Az SDK generálása (M5) előtt eldöntendő.
- **M1.4: a kedvezmény és az arányosítás összefésülése.** Az arányosítási sorok listaáron
  jönnek (spec 10.3: a kedvezmény külön dokumentumsor). A számlázási futásnak a periódusra
  eső kedvezménysort a váltás utáni összegekre kell számolnia, különben egy 50%-os kupon
  mellett a `period_net` kétszerese a valóban fizetendőnek. Az API ezt ma `amount_basis`
  és `discounts_apply` mezőkkel mondja ki, de a *kiszámolása* az M1.4 dolga.
- **M1.4: az arányosítási sorok nem a lezárt bizonylatba kerülnek.** A 47 000-es
  szerződés-teszt a periódusra vetített összeg, nem egy dokumentum végösszege — a spec 9.2
  szerint az arányosítás a KÖVETKEZŐ számlán jelenik meg sorként, a 10.2 szerint pedig
  `open` dokumentumon sor már nem módosítható.
- **Teljesítmény:** a `withTrialResolved()` lejárt próbaidő esetén a tenant időzónáját
  kérdezi (egy lekérdezés). Ma `toRef()` csak egysoros utakon hívódik; egy listázó
  végpontnál ez N+1 lenne. A `Tenants::timezone()` kérésenkénti gyorsítótárazása az M1.4
  teljesítménytesztjével együtt nézendő.
- **Az `assertRealPeriod()` két ablakot enged: az aktuálisat és a horgonyból levezetett
  zárulót.** Egy szünetelésben töltött hónapra kérdezve ez utóbbi „valódinak" számít, és
  nulla sort ad. Ez nem termel hibás összeget — az összegek fázispárokból jönnek, és egy
  át nem élt hónapban nincs pár —, **de a szünet ELŐTTI periódus arányosítása a hosszú
  szünet utáni újrahorgonyzás után lekérdezhetetlenné válik**: sem a `forRecordedChange()`
  aktuálisra, sem a zárulóra, sem a `forLastRecordedChange()` nem adja vissza, a régi
  ablakra pedig `PeriodNotOnBoundary` jön. Ha az M1.4 futása a szünet előtt nem számlázta
  ki, az a pénz semmilyen hívóval nem hozható elő. Az M1.4-nek ki kell mondania, mely
  periódusokra állít ki bizonylatot, és a szünet előttieket le kell zárnia, MIELŐTT a
  visszatérés újrahorgonyoz.
- ~~**Férőhely-váltás (quantity-only change) külön packet.**~~ **KÉSZ (`v1.33.0`)** — az alábbi leírás a régi állapotról szól. Ma sem a `/preview`, sem a
  `/change` nem fogadja: mindkettő ugyanazzal a szabállyal utasít el („már ezen a
  verzión van"). A valódi termékigény az, hogy a darabszám önmagában is változhasson,
  arányosítással — ez az M1.7-be tartozik, és a `/v1`-en additív bővítés. A **határra
  ütemezett** férőhely-váltás viszont már ma megengedett (teljes periódus az új
  darabszámon), mert arányosítást nem igényel.
- **Használatalapú plan-váltás (`metered`, `package`, sávos).** Ma mindhárom végpont
  elutasítja (`NotProratableByDay`, 422), mert a jóváírás alapja egy egységár volna, nem
  periódusdíj — naponta felosztva ez egy teljes havi flat díj jóváírását adta huszonhat
  forint terhelés ellenében. Helyesen ehhez a mérés (metering) kell: a használatalapú
  rész arányosítása nem naptári napokkal, hanem a tényleges fogyasztással történik.
  M4-es packet; a `per_unit` viszont periodikus férőhelydíj, azt arányosítjuk. A
  **határra ütemezett** váltás mindkét irányban megengedett, mert ott nincs mit
  arányosítani — ez ma az egyetlen út egy használatalapú csomagra vagy arról elfelé.

## M1.4-ből átvitt tételek

- **A sztornózott periódus soha nem számlázható újra** — a `UNIQUE (subscription_id,
  period_start)` és a `void` végállapota együtt. Jóváíró bizonylat még nincs; a döntést
  az M2 (fizetés) előtt ki kell mondani.
- **A `paid` és `uncollectible` átmenetekre nincs út** — a fizetés az M2, a leírás az M4
  (dunning). A státuszgráf DB-ben kész, a hívók hiányoznak.
- **A `BillingRun::execute()`-nak nincs hívója** — sem route, sem ütemezett parancs. Ez
  tudatos: az ütemezés bekötése az M2-vel jár, amikor a futásnak fizetési kísérletet is
  kell indítania. Addig a futás tesztből hívható, éles ütemezésből nem.
- **Jogosultsági kapu a `finalize`/`void` hívásokon** — ma nincs rájuk publikus út, de az
  M5 admin UI-ban kötelező kapu lesz.
- **Az arányosítási sor férőhelyszáma** ma nem jelenik meg a soron (`quantity = 1`), mert
  az összeg már fel van szorozva. Hogy egy fiskális bizonylaton hogyan kell ezt
  megjeleníteni, a Számlázz.hu adapter formátumkérdése (M3).
- **Megőrzés és törlés:** a `billing_documents.customer_id` `restrictOnDelete`, tehát amíg
  bizonylat van, az ügyfél nem törölhető. Számviteli megőrzési alapon védhető, de a
  törlési út anonimizálás, és ez sehol nincs leírva — ugyanaz a jogi kör, mint a
  HUMAN-QUEUE #10 és #15.
- **Több periódussal elmaradt előfizetés** futásonként egy periódust hoz be. Óránkénti
  ütemezéssel ez rendben van, de ki kell mondani az M2 ütemezés-bekötésénél.
- **A periódus közben szüneteltetett, majd a periódus vége ELŐTT visszatérő előfizetés a
  teljes havi díjat fizeti** — a szünetelés napjait nem vonjuk le. A helyes válasz a
  szünetelés-tudatos arányosítás; a `paused` állapot és a számlázható napok viszonya
  külön packet.
- **A periódus közben véget ért ÉS közben plan-t is váltó előfizetést a futás nem tudja
  beárazni** — hangos hibát ad. A ciklikus díjat a leszolgált napokra kellene vágni ÉS a
  váltást ezen a rövidített ablakon belül arányosítani, amit az arányosítás (egész
  periódusokra épült) ma elutasítana.
- **`claimRun()` másodperc-pontosságú**: 00:05:00 és 00:05:30 két külön futás. Ma nincs
  hívó (az ütemezés bekötése az M2), de az „ugyanarra az órára két futás ugyanaz a futás"
  csak akkor áll, ha a hívó órára csonkol — vagy a `claimRun` teszi.
- **A kedvezménysor és a `subtotal` viszonya**: a `finalize()` invariánsa
  `sum(lines) == subtotal_minor`, a spec 10.3 viszont a kedvezményt külön negatív SORNAK
  írja, a fej meg külön `discount_minor` oszlopot visz. Az M3 előtt ki kell mondani, hogy
  a kedvezménysor a subtotal része-e.
- **A futás hibái némák**: `failed` elem, `failed_count` és egy `Log::warning`, de nincs
  kapu. Kell egy „n. sikertelen kísérlet után emberi kapu" tétel, ahogy a
  `subscription_schedules` megkapta.
- **A `billing_runs` metszése bekötve** (`ventpay:prune-kernel`), de az ütemezéséről az M2
  ütemezés-bekötésnél kell dönteni — ma a parancsot semmi nem hívja rendszeresen.
- **A `paused` / `unpaid` alatt leszolgált napok árazása** a HUMAN-QUEUE #18-ba került:
  termékdöntés kell hozzá, nem kódjavítás.
- **A futás belépési pontja hiányzik, és ez tudatos.** Sem `Schedule`, sem console parancs
  nem hívja a `BillingRun::execute()`-ot — ma csak tesztből fut. Aki beköti (M2), kötelezően
  tenantonkénti `runFor` ciklusban tegye, ahogy a `routes/console.php` életciklus-seprése:
  RLS alatt egy scope nélküli futás némán semmit nem csinál. Ugyanide tartozik a
  `failed_count`-ra szóló riasztás — a „hangos hiba" ágak minden órában újra elbuknak, és
  ma semmi nem öregíti ki őket. (A `ventpay:prune-kernel` **ütemezve van** a
  `routes/console.php`-ban, naponta 03:20-kor — ezt korábban tévesen írtam ide.)

## Tulajdonosi döntésekből következő munka (2026-09-13)

**M1.5 — a két azonnali tétel:**

- **Sztornózott periódus újraszámlázható.** A `billing_documents_one_per_period` egyediség
  részleges indexszé válik: `where status <> 'void'`. Enélkül egy elrontott bizonylatú
  hónap véglegesen számlázhatatlan marad — ami az első üzemi hibánál kiderül. A futás
  `documentExists()` őrének is a nem sztornózott bizonylatot kell néznie.
- **Az indoklás kódolt enum + megjegyzés.** A `/v1` `reason` mezője zárt listát vesz fel
  (`upgrade`, `downgrade`, `quantity_change`, `customer_request`, `correction`,
  `migration`), és mellé opcionális `note` jön, saját megőrzési szabállyal. A `/v1` befagy,
  tehát ez most kell — a mai szabad szöveg nyolc évig őrzött, append-only táblába megy.

**M1.6 — a szüneteltetés órája:**

- A `paused` állapot **megállítja a periódus óráját**: a `current_period_end` a
  szüneteltetés hosszával kitolódik a visszatéréskor. Nincs szüneteltetés-arányosítás, és
  nem kell nyilvántartani a leszolgált intervallumokat — ez volt a döntés lényege.
- Ehhez a `PeriodCalculator` nem elég: kell egy „mennyi ideig állt" adat. A
  `subscription_events` tartalmazza a szünet kezdetét és végét, de a periódus
  meghosszabbítása írás, tehát a visszatéréskor kell megtörténnie, egy tranzakcióban az
  állapotváltással.
- **Amíg ez nincs kész, a kód a régi szabályt követi** (a fordulónapi állapot dönt), tehát
  a szüneteltetés élesítése ELŐTT a packetnek meg kell lennie. A HUMAN-QUEUE #18 ezt
  kimondja.
- **A `transition()` kontraktusmetódus szabad szövege** a megőrzés nélküli
  `subscription_events.reason` oszlopba megy. Ma minden hívója a rendszer saját literálját
  adja (seprések), tehát a `system` kód igaz — de a Payments modul ezt fogja hívni az első
  fizetéskor. A `ChangeReason` mintáját ide is át kell hozni, mielőtt bekötjük.
- **A `void()` indoklása még szabad szöveg**, és az `audit_logs.changes`-be megy, aminek
  nincs megőrzési szabálya. Az M5 „javított bizonylat" folyamata épp ezt a metódust fogja
  hívni, emberi kézzel gépelt indoklással. A `ChangeReason` mintáját ide is át kell hozni,
  legkésőbb az M5 admin felülettel egy packetben.
- **Kérésre-törlési út a megjegyzésekre.** Ma csak időalapú ürítés van (730 nap). Egy
  konkrét előfizetésre/ügyfélre szóló GDPR-kérésre nincs mechanizmus — kell egy
  `ventpay:forget-subscription-notes {subscription}` az owner connectionön, vagy egy admin
  végpont. HUMAN-QUEUE #15 nevesíti.
- **Az M5 pótbizonylat szerkezeti kényszere.** A részleges egyediség „egy élő bizonylat
  PONTOSAN azonos `period_start`-ra" garanciát ad. Egy kézzel összeállított pótbizonylatot
  ma semmi nem kényszerít az eredeti `period_start` újrahasználatára vagy a
  `voids_document_id` kitöltésére — két élő bizonylat, egy másodperccel eltérő kezdettel,
  ugyanarra a hónapra szerkezetileg lehetséges. A helye egy exclusion constraint a
  periódus-tartományra; az M5-tel egy packetben.

## M1.7 — A lezárult periódus tárolva (nyitott)

A `PhaseProrationPlanner::closingPeriod()` a *horgonyból vezeti le*, melyik ablak
zárult éppen (`PeriodCalculator::preceding()`). Ez csak addig igaz, amíg a periódusok
egyenletesek. Amint egy szünet megnyújt egy periódust — vagy egy próbaidő vége
újrahorgonyoz —, a levezetett ablak olyan, amilyen az előfizetésnek soha nem volt,
és az `assertRealPeriod()` elfogadja, mert a levezetéshez méri magát.

Mért eset (biztonsági review, 2026-09-13): valós zárult ablak
`2026-02-28 → 2026-04-30` (61 nap), a levezetett `2026-03-31 → 2026-04-30` (30 nap).
A `POST /v1/subscriptions/{id}/change` visszaolvasása a periódusgörgetés
versenyablakában **net 11 366 Ft**-ot mond, a bizonylat a valós ablakkal kb.
**5 590 Ft**-ot visz. A számlázási futás nem érintett: az a tárolt oszlopokból
dolgozik, nem levezetésből.

**Nem az M1.6 regressziója** — a napokban tolt horgonnyal még rosszabb volt, és a
próbaidő-újrahorgonyzás ugyanezt a fikciót termeli az M1.3 óta (az
`assertRealPeriod()` kommentje ki is mondja). Külön packet, mert a javítás a
lezárult ablak **tárolása**: oszlop a `subscriptions`-ön, írás az
`advancePeriod()`-ban, mező a `SubscriptionRef`-en, és a planner onnan olvas —
Subscriptions-séma, kontraktus-DTO és Billing egyszerre.

## M2.3-ba átvitt kötelezettségek (az M2.2-ből) — állapot

**A `pending` visszatérítés ✅ feloldva.** A `refund.updated` / `charge.refund.updated`
esemény a `RoutingEventProcessor`-on át `Payments::syncFromProvider(..., Refund)`-ot
hív, az pedig az `askAgain()` visszakérdezésével dönti el a kimenetet — a
`processing` sor onnantól vagy `succeeded`, vagy `failed`, eseménnyel együtt.
Teszt: `tests/Feature/Webhooks/GatewayEventProcessorTest.php`.

**A KÉSZ ELLENTMONDOTT visszatérítés ⬜ még mindig nem oldódott fel.** Az M2.4
rekonciliációja a szolgáltató könyveit a mi rögzítéseinkhez méri, tehát egy
`processing`-ben ragadt, hivatkozás nélküli visszatérítés `unknown_transaction`
tételként **megjelenik** — ami több a semminél, de nem feloldás: a sort egy
embernek kell megmagyaráznia. A `findRefund()`-ra épülő söprés, ami hivatkozás
nélkül is megtalálja, továbbra is hátravan. Eredeti szöveg:

**A KÉSZ ELLENTMONDOTT visszatérítés ⬜ nem oldódott fel, és ezt ki kell mondani.**
Amikor a szolgáltató más összeget válaszol, a `GatewayContradiction` az adapterben
száll, **mielőtt** a `re_…` hivatkozás eljutna hozzánk — a sor `processing`-ben
marad, `gateway_reference` nélkül. Egy erről szóló webhook `re_…`-t nevez meg,
amire nálunk nincs találat: `UnknownGatewayObject` → holtlevél. Az út, ami ezt
lezárja, nem esemény-alapú: a `findRefund()` a **saját** metaadat-azonosítónkra
keres, tehát egy periodikus söprés a `processing` visszatérítéseken megtalálja
őket hivatkozás nélkül is. Ez az **M2.4 (rekonciliáció)** dolga, és ott a helye.

**A `payment.refund_contradicted` riadónak ⬜ továbbra sincs fogyasztója.** Az
outbox-relay maga sincs bekötve (M4/M5), tehát ma egyetlen `payment.*` esemény
sem jut el senkihez. A riadó attól még megvan és dedupolt; a fogyasztó kérdése
az outbox-továbbítással együtt dől el.

**A Horizon-sor ✅ bekötve, de `gateway-events` néven.** A fázisterv M2.3-as
szövege ezt a nevet mondja (`ProcessGatewayEvent job, Horizon gateway-events
soron`), az M2.2-es szakasz `payments`-et; a fázisterv saját M2.3-as brief-je a
későbbi és a konkrétabb, azt követtem. A `config/horizon.php` két supervisort
tart: `ventpay-gateway-events` (saját workerek, a pénz útja) és `ventpay-default`.

## M3-ba / a SEPA-ACH packetbe átvitt kötelezettség

**A `PayloadRedaction`-t felül kell vizsgálni, amikor bankszámlás fizetés
bekerül.** Ma a `us_bank_account.routing_number`, az `iban` és az
`account_holder_name` átmegy a szűrőn: egyik sem esik a tizennégy tiltás alá, és
a SEPA/ACH út egyáltalán nincs bekötve, tehát ilyen mező ma nem is érkezik. Az a
packet viszont, ami bekötni fogja, **ezeket a mezőket hozza először** — és attól
kezdve „nem érinti a tiltásokat" már nem lesz igaz válasz. A felülvizsgálat
annak a packetnek a része, nem külön emberi kapu.

## M2.2-be átvitt kötelezettségek (az M2.1 review-jaiból)

**A leválasztás a `mustDetach()`-ra.** A `GatewayFailure::mustDetach()` igaz
értékére (`card_stolen`, `fraudulent`) a tárolt fizetési módot **azonnal le kell
választani**, nem csak az újrapróbálást kihagyni — a `.claude/rules/payments.md`
mindkettőt kéri. Nulla retry önmagában kevés: a token bent maradva a következő
megújításnál újra próbálkozik, ami ugyanaz a retry, csak egy hónappal később.

**A leválasztás útja nem mehet a megszűnő bérlő kontextusán.** A
`gateway_accounts.tenant_id` `cascadeOnDelete`, és minden kimenő hívás
ellenőrzi, hogy a bérlőnek van-e fiókja. Egy bérlő törlése után sorban álló
detach-job tehát elbukik — fail-closed, pénz nem mozdul, de **a lopott kártya
tokenje bent marad a szolgáltatónál**. Vagy a leválasztás fut le a törlés előtt,
vagy a takarító út nem a bérlői kontextuson megy. Ugyanez áll minden
tenant-kontextus nélkül induló queue-jobra.

---

## M5.4 — a nyolcadik review-kör után maradt tételek

A packet nyolc biztonsági kört futott, és a nyolcadik **nulla blokkolóval**
zárt. Ami maradt, azt itt sorolom, hogy ne szóbeli tudás legyen.

- **Az identitás-sor létezését nem az adatbázis garantálja.** Az egyediség a
  `usage_reference_digests` táblába költözött, a `usage_records`-on viszont
  semmilyen kényszer nem követeli meg, hogy a sorhoz tartozzon identitás —
  mérve: két sor ugyanarra a referenciára, egy identitással, kétszáz
  kiszámlázandó egység egy batch-re. Ma egyetlen tranzakció tartja, és egy
  szerződéses teszt mondja ki, hogy egyetlen írója van. A halasztott constraint
  trigger nem járható: a `select`-je maga is a FORCE-olt RLS alá esne, tehát
  bérlő nélküli tulajdonosi beszúrásnál hamisan bukna. A valódi megoldás egy
  `security definer` függvény, ami EGY utasításban írja a fogyasztás-sort és az
  identitásait, és az app-szereptől elvenni az `insert`-et — ez új tulajdonosi
  felület, tehát tulajdonosi döntés.
- **A bérlőnkénti árva-kulcs olvasás N+1.** `1 + bérlőszám` kör; tízezer
  bérlőnél egy telepítés előtti ellenőrzés percekig futhat. Lock nincs és séma
  nem mozdul — ez volt a lényeg —, de egy `--limit-tenants` kapcsoló vagy egy
  összegző tábla kellhet, mire ekkora lesz.
- **A migráció a nyers driver-üzenetet beleteszi a saját kivételébe**, miközben
  a `verify-deployment` politikája épp ezt szűri ki (kapcsolatnév, host, port,
  adatbázis). Migrációs kontextusban védhetőbb — operátor futtatja —, de a két
  fájl két ellentétes szabályt követ ugyanarra a kockázatra. El kell dönteni,
  melyik a szabály.
- **A konzolparancsok kívül esnek a modul-tulajdonosi térképen.** A
  `ModuleTableAccessTest` csak `app/Modules/*`-ot pásztáz, tehát a
  `VentpayVerifyDeploymentCommand` nyers SQL-je a `usage_reference_digests`-en
  nem látszik neki. Precedens van rá (`tax_rates`, `tenants`), de a kivételt ki
  kellene mondani, nem csak megörökölni.
- **Két részleges-állapot tűrés csak kézzel van mérve**: hogy a `down()`
  túléli a hiányzó táblát, és hogy a kényszert `if exists`-szel teszi vissza.
  Mindkettő egy félbeszakadt `up()` utáni állapotra szól, amit olcsón és hűen
  nem lehet előállítani; a migráció docblockja kimondja, hogy így van.
- **Az identitás-táblának nincs megőrzési szabálya.** A prune a referenciát
  kitakarja, a sort meghagyja, tehát a digest-sor határozatlan ideig él. Erős
  titokkal kulcsolt HMAC — pszeudonim, nem nyers PII, és az idempotencia miatt
  szándékos —, de egy sor kell róla az adatkezelési nyilvántartásba. A
  HUMAN-QUEUE #59 érinti, de nem a tábla megőrzési szabályaként.

## M6.0 — a képességlistából egy teherhordó, hat még nem

A `payout_reporting` mostantól éles kódból kérdezett, tehát nem tud csendben
elcsúszni. A maradék hatnak **továbbra is nulla olvasója van** — mérve: a Null
driver listájába beírva egy hazug `delayed_capture`-t, kétszázharminc teszt zöld
maradt. Ugyanaz az elcsúszás, amit ez a packet a `payout_reporting`-on
megtalált, a többi néven változatlanul megtörténhet; az új `toEqualCanonicalizing`
halmazállítás a mai két adaptert rögzíti, de egy HARMADIK adapter hazug
deklarációját nem fogja meg, amíg nincs, aki megkérdezze.

A hívási helyek, ahol a `require()` értelmet nyerne — a második adapter packetje
előtt érdemes bekötni, mert ott fognak először különbözni:

- `DatabasePayments::attempt()` off-session ága → `mit`
- `DatabasePayments::refund()` részleges összeggel → `partial_refund`
- a devizaváltó út → `multi_currency`

És egy **halott név a zárt listában**: a `delayed_capture`-höz a `PaymentGateway`
kontraktusban nincs művelet, tehát ezt a képességet ma egyetlen adapter sem
tudná behívhatóan állítani. Vagy kerüljön be a capture művelet, vagy a név
kerüljön ki a `GatewayCapabilities::NAMES`-ből.

**Üzemeltetési kérdés, amit a repó nem dönt el:** a napi `ventpay:reconcile`
mostantól `->skip()`-el, ha nincs éles fizetés — de hogy egy *éles* szolgáltató
melletti nem nulla exitkódból lesz-e riasztás, az a scheduler környezetén múlik.
A `docker-compose.yml`-ben nincs scheduler szolgáltatás, és sehol nincs
`onFailure` vagy `ScheduledTaskFailed` figyelő.

### M6.0 — amit a második review-kör hagyott nyitva

- **A ciklusbeli „öv" fedetlen.** A `VentpayReconcileCommand` `catch (UnsupportedCapability)` ága — ami egy bérlőnként ELTÉRŐ képességű adapterre szól — teljes
  egészében törölhető úgy, hogy a TELJES készlet zöld marad (ma 2461 teszt, bitre azonos állításszámmal). Ma csak kommentben létezik, és pont az a kód, ami éles előtt egyszer sem futott le. A második adapter
  packetjében lesz mit mérni rajta: egy bérlőnként más `capabilities()`-t adó dupla három sor.
- **A `catch (Throwable) { return null; }` egy globális tényt bérlőnkénti zajjá enged vissza.** Mérve: `driver=stripe` + `PAYMENTS_LIVE=false` mellett a parancs
  exit 1-gyel és „3 reconciliation run(s) failed; see the log."-gal áll meg, DB-sor nélkül — tehát nem nyel el semmit csendben, de a `LiveDriverDisabled` és a
  „nincs ilyen adapter" ugyanolyan szolgáltató-globális tény, mint a `payout_reporting` hiánya, és pont azt a kimenetet adja, amit ez a packet megszüntetni jött.
- **Az `->skip()` a háznak van egy jobb, meglévő mintája.** A `ventpay:load-fx-rates` ugyanezt a problémát oldja meg — lefut, megmondja, miért nem csinált semmit,
  és nullával tér vissza. Annak marad nyoma a scheduler naplójában, a `->skip()`-nek nincs; és a kézi meg az ütemezett hívás így két külön viselkedés, amit
  semmi nem tesztel. Az ütemezett bejegyzésekre a készletben **egyetlen teszt sincs**, tehát a predikátumból egy eltűnő `!`-ot semmi nem venne észre.
- **Scope-olt táblán, kötetlen kontextusban futó `count() === 0` állítás tautológia.** Ez a kör egy ilyenen bukott meg (`reconciliation_runs`). Egy szerződéses
  őr, ami a `tests/` alatt megkeresi a scope-olt táblanevekre futó `count()`-okat és megköveteli a bekötést, több ilyet is elkapna.
- **Nem jelentő szolgáltatónál a hónap ma egyáltalán nem zárható, és ez sehol nincs feljegyezve.** A `DatabaseReconciliation::assertCovered()` `completed` állapotú
  futásokból kér hézagmentes lefedettséget; egy `payout_reporting` nélküli adapternél **nulla** ilyen futás lesz. Nem regresszió — korábban a nyitott
  `unknown_transaction` tételek miatt sem zárult —, de a második adapter packetjének kell rá út: vagy más bizonyíték (payout-fájl import), vagy egy kimondott
  „nincs szolgáltatói főkönyv" zárási út emberi aláírással.
- **Húsz tesztfájl hív `forget()`-et, és egyik sincs átnézve további kötetlen `count() === 0` tautológiákra.** A fenti szerződéses őr pont ezt mérné meg; a minta
  mérete alapján érdemes előre venni.

## M6.1 — mérési adósság a SimplePay adapter körül

A packet négy biztonsági kört futott. Ami maradt, az **nem hibás kód** — minden
vizsgált ág helyesen viselkedik —, hanem olyan viselkedés, amit ma semmi nem
őriz. A #61 a DRÓTFORMÁT tartja és a `PAYMENTS_DRIVER` kapun lóg; az alábbiak
akkor is igazak maradnak, ha a sandbox-menet sosem történik meg.

- **A végponttól a feldolgozásig vezető út fele meg van írva.** A meglévő teszt
  addig megy, hogy az értesítés nem esik a „nem érdekel" ágra, és ott megáll: a
  tulajdonos feloldása előbb dob, mert nincs mögötte fizetés és attempt. A
  hiányzó fél pontosan az a hely, ahol a B6 (rossz névtérben kérdezés) egy
  körrel korábban kiderült volna. Egy teljes fixture — fizetés, attempt,
  szolgáltatói fiók — és a `/query` kimenő törzsének állítása zárná.
- **A `Carbon::ISO8601` formátumbejegyzés fedetlen.** A dátumteszt minden
  bemenetét a `Y-m-d\TH:i:sP` is elolvassa; a kettő között a kettőspont nélküli
  eltolás (`+0200`) a különbség, és arra nincs eset.
- **A `simplepay.refund` és `simplepay.reversed` lekerült a router listájáról**,
  mert két nem igazolt státuszszóra állt két nem mért bejegyzés. A #61 (g)
  válasza után kerülnek vissza, teszttel. Amíg nincsenek ott, egy ilyen
  értesítés **hangosan** bukik: a listán kívüli `simplepay.*` típus kivételt
  dob, nem a csendes „tárolva, feldolgozatlan" ágra esik. A csend a Stripe-nál
  helyes — az sok típust küld, amire senki nem iratkozott fel —, itt viszont a
  típus a szolgáltató saját státuszszavából képződik, az IPN az egyetlen
  értesítés, és rekonciliáció sincs mögötte.
- **Instabil `FxConversionPropertyTest`.** Három teljes készlet-futásból egy 23
  bukással zárt, mind ebből a fájlból (kerekítés, monotonitás, jóváírás-tükör);
  a fájl önmagában ötször egymás után zöld. Auto-merge mellett egy flaky
  property-teszt megér egy ránézést — nem ebben a packetben, de nem is
  felejtendő.
- **A hetedik tiltás őre csak az ELSŐ szolgáltatóra van felhúzva.** A
  `GatewayIsolationTest` a „Stripe-szó csak a Stripe adapterben" szabályt méri;
  ugyanolyan alakú `simplepay` szivárgást a `Payments/Domain`-be **zölden
  átenged** (mérve). Ma nincs valódi szivárgás — a szolgáltatónév a factoryban,
  a routerben, a telepítés-ellenőrzőben, a webhook-útvonalban és a configban
  fordul elő, Domainben és `Http/Resources`-ban sehol —, de az M6 egész
  premisszája az, hogy a második szolgáltató **adapter marad, nem projekt**, és
  ezt ma csak az elsőre méri bárki. Az őr általánosítása
  (szolgáltatónév + engedélyezett adapter-könyvtár párokra) a következő adapter
  előtt esedékes.

## M6.2 — a v2 csontváz mérési adóssága

A packet biztonsági review-ja blokkoló nélkül zárt. Amit merge előtt megcsináltam:
az engedélyező oszloplista a `kyc_profiles`-ra (a tiltó lista egy átnevezést
átengedett — `tax_id`, `iban`, `birth_date` mérve átment rajta), a `payouts`
kényszereinek mérése, és két séma-kényszer, amit **most ingyen** meg lehetett
tenni és utólag élő pénzen migrálna: a kifizetés csak azonos devizájú
platform-egyenlegről mehet (kompozit idegen kulcs), és ami úton van vagy
megérkezett, annak meg kell mondania, melyikről.

Ami maradt:

- **A `kyc_profiles`-nak nincs törlési útja és megőrzési szabálya.** Az
  alkalmazás-szerepnek nincs `DELETE` grantje sem rajta, sem a `tenants`-on,
  tehát a `cascadeOnDelete` soha nem sül el. Egy identitás-táblára, aminek van
  `expires_at`-je, kell egy kimondott válasz: mi törli, mikor. Üres táblán ez
  hátralék; a `FACILITATOR_LIVE` billentése előtt kapu. Ugyanaz a jogi kör, mint
  a #15, #47, #50, #53.
- **A `platform_accounts` fail-closed volta nincs kimondva és nincs mérve.** Az
  app-szerepnek egyetlen grantje sincs rajta (mérve), ami helyes — de a
  migráció hosszan indokolja a bérlő-oszlop hiányát, és erről hallgat. Egy
  mondat és egy `has_table_privilege` állítás megőrizné a v2-ig.
- **A `Payouts::schedule()` összege a ledgerből jönne, és nincs megvalósítás.**
  A szerződés szándékosan nem vesz át összeget — egy kifizetés, aminek az
  összegét egy hívó mondja meg, olyan kifizetés, ami ellentmondhat a könyveknek.
  A leképzés a `2500 Merchant tartozás` számlára a v2 tartalma.

## Az E2E-ből (2026-10-14)

### Rekonciliáció elszámolási pénznemben

**Ág:** `fix/reconcile-settlement-currency`

```
TESZT ELŐBB:
- EUR-ban terhelt, HUF-ban elszámolt fizetés a napi rekonciliációban NEM unknown_transaction:
  a provider oldala a balance transaction (elszámolási pénznem és összeg), a ventPay oldala a
  fizetés + a hozzá tartozó elszámolási összeg
- azonos pénznemű terhelés viselkedése változatlan (regresszió)
- a PSP-díj (fee) a balance transactionből, nem becsülve

IMPLEMENTÁCIÓ:
1. Payments/Infrastructure: a rekonciliáció a balance transaction elszámolási pénznemét és
   összegét veti össze; a terhelés pénzneme (presentment) csak azonosításra szolgál
2. a futás pénznem-kulcsa az elszámolási pénznem

TILOS:
- float pénzen; becsült árfolyam a PSP által jelentett helyett
- a webhook payload igazságként kezelése
```

## v1.33.0-ból (2026-12-13)

- **Fogyasztók: álljanak át a `hosted_url`-re.** A checkout- és portál-válasz új `hosted_url` mezője a ventPay `/r/{token}`
  címe; ha a ventCookie (`VENTPAY_HOSTED_ORIGINS`) és a ventTask ezt használja, az átirányítás-engedélylistájukon elég a
  ventPay origin, és a `checkout.stripe.com` / `billing.stripe.com` kivehető. Az `url` elavult, de változatlan; az
  elhagyása tulajdonosi döntés (HUMAN-QUEUE #171).
- **Idempotencia-tár és a link:** mindkét útvonal `idempotency:no-store` — a sikeres válasz nincs tárolva, így a link
  (és a szolgáltatói cím) nincs az `idempotency_keys.response_body`-ban; teszt őrzi. Ha egy későbbi útvonal a linket
  tárolt válaszban adná, redaktált tárolás + újrajátszáskor új link kiadása kell.
- **A flat ár × darabszám a `/change` úton** pénzügyi hiba, nem backlog-tétel: lásd HUMAN-QUEUE #172.
- **A kártyacsere-link 5 perce** (`PAYMENTS_PORTAL_LINK_MINUTES`) a Stripe portal-munkamenet rövid élettartamára épít;
  a #150 sandbox ellenében újra kell mérni (a tényleges lejárat, és hogy az 5 perc nem túl rövid egy lassú vevőnek).
- **A férőhelyváltás határra ütemezése a `/v1`-en** nincs (a `scheduleChange()` a Domainben él, arányosítás nélküli
  teljes periódussal); ha a fogyasztó app „a következő periódustól" váltást kér, új, additív végpont.
- **A sávos / `package` ár férőhelyváltása** ma 422 `not-proratable-by-day` (a jóváírás alapja nem periódusdíj); a
  checkoutnál a kezdő mennyiség viszont megadható. Metering-packet kérdése.
- **A mail_dispatches.subject `''`-t tárol** „a sablon tárgya" jelzésére (a oszlop NOT NULL). Egy későbbi migrációval
  nullable lehet; addig a küldő job az üres tárgyat nem küldi.

### Admin munkamenetek visszavonása ventSSO-alany szerint

A ventPay admin munkamenete a session-tárban (Redis) él, session-azonosító szerint; a ventSSO-alany (`SsoIdentity::$subject`)
szerint nem kereshető. Az `/admin/team` deaktiválás/lefokozás után ezért csak jelzi, hogy a személy jelenlegi munkamenete
legfeljebb `ventpay.identity.oidc.max_session_hours` (10) óráig él. Megoldás-irányok: (1) visszavont-alanyok lista a cache-ben
(`sub` → visszavonás ideje, TTL = `max_session_hours`), amit a `RequireAdminSession` a `SIGNED_IN_AT`-hoz mér; (2) alany →
session-id index a bejelentkezéskor; (3) ventSSO-oldali back-channel logout / tokenvisszavonás. Az (1) a legolcsóbb, de a
`RequireAdminSession`-t érinti (biztonsági reviewer kell), és a cache elvesztése nyitva hagyná az ablakot.

## M7.1.1 — maradékok (`v1.42.1`)

- ⬜ **Megtartott merchant-sztornó feloldása:** a `merchant_invoice.storno_held_over_correction` után ma nincs parancs
  (a `ventpay:reopen-merchant-invoice` csak `failed`/`abandoned` sort vesz vissza): kell egy auditált, névvel és indokkal
  járó „elvetés" vagy „feloldás" (runbook: `docs/elesitesi-lepesek.md` 2.1).

## M7.7 — maradékok (`v1.44.1`)

- ✅ **Admin gomb a nyilvános bizonylatlink visszavonására** (`Document.vue`, HUMAN-QUEUE #177 (h)): megerősítő párbeszéd,
  idempotencia-kulcs, toast, csak élő linknél (`publicLink.live`), `en` + `hu` szövegek.
