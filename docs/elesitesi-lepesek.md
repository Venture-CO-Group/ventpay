# ventPay — élesítési lépések

> Az időrendi terv felelősökkel, fázisokra bontva: [`docs/plans/elesitesi-utemterv.md`](plans/elesitesi-utemterv.md). Ez a dokumentum a lépéseket kapcsolónként sorolja fel.

*Állapot: 2026-10-28 (a végleges élesítési döntések: 0.2). Korábban: 2026-09-29. A tervezett packet-lista lezárult (PHASE.md). Élesítés előtt még
két fajta munka van hátra: kódtételek (7. szakasz) és emberi döntések vagy műveletek. Ez a
dokumentum mindkettőt kapcsolónként sorolja fel. Minden éles kapcsoló alapértéke `false`
(CLAUDE.md 6. pont), és kódból nem billenthető át (9. tiltás).*

A számok a `HUMAN-QUEUE.md` tételeire hivatkoznak, a részletek ott vannak. Egy kapcsolót
akkor szabad átbillenteni, ha az alatta felsorolt tételek mind lezárultak. Ahol tulajdonosi
döntés hiányzik, azt **Döntés** jelöli.

## 0. Előfeltételek, minden kapcsoló előtt

| Mit | Ki | Hol |
|---|---|---|
| ✅ Az alapág (`master`) védelme a GitHubon (2026-10-28, a tulajdonos kérésére): a CI tíz PR-ellenőrzése kötelezően zöld, adminra is; force push és törlés tiltva. | tulajdonos | repó beállítások |
| Az `NPM_TOKEN` repository secret a `@venture-co-group` csomagokhoz | tulajdonos | `docs/csomag-registry-atadas.md` 6. pont |
| A ventSSO OIDC kliens regisztrálása. Enélkül az admin felületre senki nem lép be. | tulajdonos | #68 |
| Az éles DB role-topológia: ki futtatja a migrációt, és melyik szerep nem superuser | tulajdonos + üzemeltetés | #11 |
| Az éles Caddy/TLS konfiguráció és a mentések (retenció, WAL/PITR, Wasabi). A repóban csak a helyi stack van meg. | üzemeltetés | `docs/pci-saq-a-eljaras.md` 2. szakasz 4. lépés és 5. |
| Hibás jobok kezelése: `ventpay:retry-failed-jobs`, `ventpay:forget-failed-job`, `ventpay:prune-failed-jobs` — a gyári `queue:retry`/`queue:forget`/`queue:flush` nem használható | üzemeltetés | #81 ✅ |
| A törlési út az első valós adat előtt | fejlesztés + tulajdonos | #10 |
| **Döntés:** maradhat-e személyes adat egy szabad szöveges, nyolc évig törölhetetlen indoklásban | tulajdonos | #72, #95 (c) |

### 0.1 Teszt mód a trust boxon (2026-10-12)

A ventPay a `pay.ventureco.app`-on teszt módban fut (`docs/plans/deploy-test-mode.md`): minden kapcsoló
`false`, a számlázó Null driveren (előnézettel), a gateway Null driveren — vagy Stripe-on, **de csak
test kulccsal**: élő kulccsal és `PAYMENTS_LIVE=false` mellett az alkalmazás nem indul el. Kulcsot és
kliens-titkot kizárólag a szerveren, a `deploy/set-secret.sh`-val lehet bevinni (a terminálból olvas,
argv-ben és logban nem jelenik meg). A kapcsolók átbillentésének sorrendje és a műveleti lépések: a
`venture-infra` `docs/RUNBOOK-trust.md` ventPay-fejezete. A `PAYMENTS_LIVE` előtt a trust box 4/16-ra
méretezendő (HUMAN-QUEUE #115).

### 0.2 A Vemoa-előfizetés élesítése — VÉGLEGES döntések (tulajdonos, 2026-10-28, HUMAN-QUEUE #141)

A 2026-10-26-i D1–D8-at felülírja. **D1:** mind a négy kapcsoló élesedik — `INVOICING_LIVE`, `FX_LIVE`,
`LEDGER_AUTHORITATIVE`, `PAYMENTS_LIVE`. **D2:** a főkönyvi hitelesség most; a könyvelő megerősítette: bevétel a
kibocsátáskor elhatárolás nélkül, havi ledger-export + bizonylat-CSV, hó végi zárás, a Stripe-díj fordított ÁFÁ-ja a
havi zárásban. **D3:** riasztás: `VENTPAY_ALERT_EMAIL=director@ventureco.group` (csak a szerver `.env`-jében).
**D4:** kibocsátó a Venture CO Group Kft., egy Számlázz.hu-fiók. **D5:** a ventPay ÁSZF-je + Vemoa-melléklet
(`docs/jog/aszf.md` + `docs/jog/aszf-vemoa-melleklet.md`). **D6:** kártya, határidő = kiállítás napja, magyar.
**D7:** #31, #32, #76 (c) lezárva. **D8:** a Stripe éles kulcs az élesítés napján; számla-PDF a helyi köteten
(elfogadva); a 100 000 Ft feletti admin-visszatérítés a ventSSO step-uppal megépült (#125); az éles
token-értékesítés kész (#82 (a), #87, #88); #6 elfogadva; #9 SAQ-A tervezet aláírásra (`docs/pci-saq-a-kitoltes.md`).

A ventPay-oldali parancsok a `v1.20.0`-tól (a szerveren, `/srv/apps/ventpay`; `ops` = a RUNBOOK 8.1 segédje):

| Lépés | Parancs |
|---|---|
| a deploy-fájlok a kiadásból | `./update-scripts.sh v1.21.0 && ./deploy.sh v1.21.0` (a `v1.20.0` migrációt hozott: `step_up_challenges`; a `v1.21.0` a kitöltött kibocsátót és a nyilvános ÁSZF-oldalakat) |
| a ventMail kulcsa | `./set-secret.sh VENTMAIL_API_KEY` |
| a riasztás címzettje (D3) | `.env`: `VENTPAY_ALERT_EMAIL=director@ventureco.group` (+ ventMail be: `VENTPAY_MAIL_DRIVER=ventmail`, `VENTMAIL_ENABLED=true`, a `ventpay.operator_alert` sablon a ventMailben) |
| a kibocsátó bankszámlaszáma és közösségi adószáma (D4) | ✅ `v1.21.0`: `config/issuers/venture-co-group.php` — bankszámla 12072552-02017439-00100003, közösségi adószám HU32687062; a `verify-deployment` kibocsátói kapuja átmegy. A Számlázz.hu-fiók eladói adatai ezekkel egyezzenek (#110) |
| a Vemoa katalógusa és azonosítói | `ops ventpay:seed-vemoa-catalog` → `VENTPAY_PLAN_VERSION_START/_PRO/_STUDIO=<uuid>` és a `vemoa` bérlő uuid-ja |
| az ÁSZF (D5) | a `v1.21.0` deployjával kerül közzé: https://pay.ventureco.app/aszf (`/aszf/1.0`) és https://pay.ventureco.app/aszf/vemoa (`/aszf/vemoa/1.0`). Utána: `ops ventpay:set-tenant-terms vemoa --url=https://pay.ventureco.app/aszf/vemoa/1.0 --terms-version=1.0`; a Stripe Dashboard → Settings → Public details → Terms of service: `https://pay.ventureco.app/aszf`; a Stripe nyilvános cégneve (Public business name) „Venture CO Group Kft.”. **Előfeltétel:** a https://vemoa.app/aszf/szolgaltatoknak oldal éljen (a melléklet hivatkozik rá; a Vemoa még nem szolgálja ki) |
| főkönyv (D1, D2) | `.env`: `LEDGER_AUTHORITATIVE=true` |
| árfolyam (D1) | `.env`: `FX_LIVE=true`, `FX_PROVIDER=mnb` → `./deploy.sh v1.21.0` → `ops ventpay:load-fx-rates` (egyszer; utána a napi ütemezés) |
| T−1 nap: számlázás (D4, D6) | `./set-secret.sh SZAMLAZZ_AGENT_KEY`; `.env`: `INVOICING_LIVE=true`, `INVOICING_DRIVER=szamlazz`; `ops ventpay:register-invoicer-account vemoa --mode=live`; `./deploy.sh v1.21.0` |
| T nap: fizetés | `.env`: `PAYMENTS_LIVE=true` → `./set-secret.sh STRIPE_LIVE_SECRET` → `./stripe-webhook-endpoint.sh --live` → `./stripe-portal-configuration.sh --live` → `./deploy.sh v1.21.0` → `ops ventpay:register-gateway-account vemoa --mode=live` |
| minden lépés előtt | `ops ventpay:verify-deployment` — `v1.20.0`-tól az `FX_LIVE` (MNB-forrás + friss jegyzés, #38) és az `INVOICING_LIVE` (kibocsátói cégadatok, #111) kapuját is nézi |
| T nap után | az első éles `ventpay:reconcile` kézzel, tulajdonosi jelenléttel (#60 (a)); dead letter esetén `ops ventpay:replay-outbox vemoa --mode=live` (#94 (c)) |

**A step-up (#125) a tulajdonos oldalán:** a ventSSO-fiókján legyen második faktor (hitelesítő alkalmazás vagy passkey) —
enélkül a 100 000 Ft feletti visszatérítésnél a ventSSO `interaction_required`-et ad. A megerősítés új ablakban nyílik
(a böngésző engedje a felugró ablakot a `pay.ventureco.app`-on). Új redirect URI nem kell: a meglévő `/auth/callback`-re jön vissza.

**Ami emberi marad:** a Stripe éles kulcs (D8); a `v1.21.0` deployja, a Vemoa szolgáltatói ÁSZF-oldala (https://vemoa.app/aszf/szolgaltatoknak), a `set-tenant-terms` és a Stripe Public details (#113); a SAQ-A maradék `<TULAJDONOS>` pontjai és
az aláírás (#9); az incidens-terv asztali gyakorlata (#96 (f), forgatókönyv: `docs/pci-incidens-asztali-gyakorlat.md`); a ventMail-sablon és a ventMail bekapcsolása (#26, #99);
az első éles rekonciliáció (#60 (a)); a Számlázz.hu-fiók eladói adatainak egyeztetése (#110); a box 4/16 (#115).

A két Stripe-szkript `--live` nélkül a TESZT világot állítja (a `STRIPE_SECRET`-tel, a `STRIPE_WEBHOOK_SECRET`-be
és a `STRIPE_PORTAL_CONFIGURATION`-be); `--live`-val az élőt (`STRIPE_LIVE_SECRET` → `STRIPE_LIVE_WEBHOOK_SECRET`,
`STRIPE_LIVE_PORTAL_CONFIGURATION`), és csak `PAYMENTS_LIVE=true` mellett. A két világ egymás mellett fut.
A Vemoa-oldal sorrendje: Vemoa `docs/runbooks/ventpay-golive.md`.

### 0.3 Elavon a `vemoa` bérlőnek (`v1.22.0`, tulajdonosi döntés 2026-11-01, HUMAN-QUEUE #142–#144)

> **2026-12-11: a `vemoa` bérlőnél felfüggesztve** — a bérlő visszaáll Stripe-ra (0.4); a lépések akkor érvényesek, ha a tulajdonos az Elavont (a NovoPayment-tárgyalás függvényében) újra bekapcsolja.

A bérlő gatewayje választható; a `vemoa` az Elavonra vált. Telepítés NEM történt — a lépések a tulajdonoséi:

| Lépés | Parancs |
|---|---|
| deploy (migráció: `gateway_accounts.active`, `elavon` a listán) | `./update-scripts.sh v1.22.0 && ./deploy.sh v1.22.0` (a watchdog a `v1.23.0`-val jön) |
| sandbox-kulcsok (a NovoPayment nevén: *Merchant Alias* és *Private Key*; a *Public Key* és a *Processor Id* nem kell) | `./set-secret.sh ELAVON_MERCHANT_ALIAS` · `./set-secret.sh ELAVON_SECRET_KEY` — a sandbox hosztja alapból `https://uat.api.converge.eu.elavonaws.com` (az éles `https://api.eu.convergepay.com`) |
| push (opcionális, a NovoPayment ajánlja; a pull ötpercenként fut) | regisztráció a NovoPaymentnél (HUMAN-QUEUE #145): *Merchant alias* = a Venture CO Group Merchant Aliasa · *Company name* = Venture CO Group Kft. · *E-mail* = a tulajdonos kapcsolattartó címe · *Specific Endpoint Url* = `https://pay.ventureco.app/webhooks/elavon` · a domain (`pay.ventureco.app` / `ventureco.app`) igazolása a NovoPayment által megadott módon; utána `./set-secret.sh ELAVON_WEBHOOK_SIGNER_ID` · `./set-secret.sh ELAVON_WEBHOOK_SECRET` |
| | `./deploy.sh v1.22.0` |
| a fiók felvétele (a szolgáltatótól kérdezi: `GET /merchants` `isDemo`) | `ops ventpay:register-gateway-account vemoa elavon --mode=test` |
| a váltás (tulajdonos, indokkal, auditálva) | `ops ventpay:activate-gateway vemoa elavon --mode=test --reason="A Vemoa-előfizetés az Elavonon megy."` |
| sandbox-ellenőrzés | HUMAN-QUEUE #142 (a)–(j) — tesztkártyák: az Elavon „Testing” oldala. 2026-11-05: (a), (b), (d), (i) és a pénznem-szabály igazolva (részletek a #142-ben); nyitott: (c), (h), a `customReference_eq_` szűrők. **Kötelező:** auto-settle bekapcsolva a back office-ban (sandbox és éles), mert a megújítás `authorized`-ban jön; a 3 nap után sem capture-ölt vagy elveszett megújításra a napi `ventpay:check-captures elavon` riaszt (`payment.mit_uncaptured` / `payment.mit_charge_lost`, e-mailben is — a `VENTPAY_ALERT_EMAIL` legyen beállítva) |
| éles kulcsok (csak `PAYMENTS_LIVE=true` mellett) | `./set-secret.sh ELAVON_LIVE_MERCHANT_ALIAS` · `./set-secret.sh ELAVON_LIVE_SECRET_KEY` (+ `ELAVON_LIVE_WEBHOOK_SIGNER_ID`, `ELAVON_LIVE_WEBHOOK_SECRET`) → `./deploy.sh v1.22.0` |
| éles fiók és váltás | `ops ventpay:register-gateway-account vemoa elavon --mode=live` → `ops ventpay:activate-gateway vemoa elavon --mode=live --reason="…"` |
| ÁSZF 1.1 (tulajdonosi döntés, jogi átnézés után) | `ops ventpay:set-tenant-terms vemoa --url=https://pay.ventureco.app/aszf/vemoa/1.1 --terms-version=1.1` |

**Back office:** `https://portal.eu.convergepay.com` (e-mail + jelszó + e-mailben kapott kód). Itt látszik a
vita (chargeback) és itt állítható a **napi automatikus elszámolás időpontja** (auto-settle) — elszámolás előtt a
ventPay voiddal, utána refunddal ad vissza; a portálon kézzel indított void/refund a ventPay-ben nem jelenik meg.

A váltás után a Stripe-on mentett kártyák megújítása a Stripe-on marad; a Stripe éles kulcsát addig ne vedd le, amíg
van ilyen előfizető. Az Elavon-forgalomra nincs rekonciliáció és nincs vita-követés a ventPay-ben (#142 g).

### 0.4 A `vemoa` bérlő vissza Stripe-ra (`v1.24.0`, tulajdonosi döntés 2026-12-11, HUMAN-QUEUE #146)

A `vemoa` bérlő előfizetés-gatewaye a Stripe; az Elavon adapter, az `ELAVON_*` kulcsrések, a pull-feed és a
`check-captures elavon` watchdog megmaradnak, a `vemoa` bérlőnél csak nem aktívak (a NovoPayment-együttműködés miatt a kód
élő; `ops ventpay:activate-gateway vemoa elavon …`-val visszakapcsolható). A 0.3 élesítése a `vemoa` bérlőnél
**felfüggesztve** (#142–#145). **A tulajdonos szerint (2026-12-11) az Elavon a `vemoa` bérlőnél még nem működött** — az
implementáció a további információkig leállt —, így Elavonon nincs élő kártya, fizetés vagy előfizetés; a 0. lépés ezt
csak megerősíti. Telepítés NEM történt — a lépések a tulajdonoséi:

| Lépés | Parancs |
|---|---|
| 0. állapotfelmérés (csak olvas) | a lent álló **állapotfelmérő parancs**: van-e a `vemoa` bérlőnek Elavon-fiókja, aktív-e, van-e Elavonon mentett kártyája, le nem zárt fizetése vagy visszatérítése, nyitott kártyaoldala, előfizetése — teszt és éles világban. Ettől függ, mi marad Elavonon, és hogy az `ELAVON_*` kulcsok levehetők-e |
| 1. deploy | `./update-scripts.sh v1.24.0 && ./deploy.sh v1.24.0` (nincs migráció) |
| 2. Stripe teszt kulcs megvan? | `grep -c '^STRIPE_SECRET=' .env` → `1`; ha nincs: `./set-secret.sh STRIPE_SECRET` (csak `sk_test_…`/`rk_test_…`). **Kulcs nélkül az aktiválás megáll** („cannot charge in this world”) |
| 3. Stripe webhook és portál (teszt) | `./stripe-webhook-endpoint.sh` (a titkot maga írja a `.env`-be; idempotens — meglévő endpointnál titok nélkül: titok-forgatás a Dashboardon + `./set-secret.sh STRIPE_WEBHOOK_SECRET`), `grep -c '^STRIPE_PORTAL_CONFIGURATION=' .env` → ha `0`: `./stripe-portal-configuration.sh` → `./deploy.sh v1.24.0` |
| 4. Stripe-fiók a bérlőn (teszt) | ha az aktiválás „No stripe account is on record”-ot mond: `ops ventpay:register-gateway-account vemoa stripe --mode=test` |
| 5. váltás (teszt) | `ops ventpay:activate-gateway vemoa stripe --mode=test --reason="A Vemoa-előfizetés vissza Stripe-ra (tulajdonosi döntés, 2026-12-11)."` |
| 6. éles: kulcs, webhook, portál (csak `PAYMENTS_LIVE=true` mellett) | `./set-secret.sh STRIPE_LIVE_SECRET` · `./stripe-webhook-endpoint.sh --live` · `./stripe-portal-configuration.sh --live` → `./deploy.sh v1.24.0` (ha a #141 szerint már megvannak, kihagyható) |
| 7. éles fiók és váltás | ha kell: `ops ventpay:register-gateway-account vemoa stripe --mode=live` → `ops ventpay:activate-gateway vemoa stripe --mode=live --reason="…"` |
| 8. ÁSZF (tulajdonosi döntés, jogi átnézés után) | a Vemoa-melléklet **1.2** (`docs/jog/aszf-vemoa-melleklet-1.2-tervezet.md`) közzététele → `ops ventpay:set-tenant-terms vemoa --url=https://pay.ventureco.app/aszf/vemoa/1.2 --terms-version=1.2`; addig a hatályos az **1.0** (Stripe) — az 1.1 soha nem lett hatályos |

**Az állapotfelmérő parancs** (csak olvas; a szerveren, `/srv/apps/ventpay`-ben, a `deploy.sh` `ops` függvényével —
`ops tinker --execute='…'`; az alkalmazás-szerepkörrel fut, ezért a bérlő- és világ-kontextust maga köti — RLS alatt
kontextus nélkül egy sort sem látna):

```
ops tinker --execute='$t = collect(app(App\Modules\Platform\Domain\Contracts\TenantDirectory::class)->all())->firstWhere("slug", "vemoa"); foreach ([App\Modules\Platform\Domain\Tenancy\Mode::Test, App\Modules\Platform\Domain\Tenancy\Mode::Live] as $m) { echo $m->value, ": ", app(App\Modules\Platform\Domain\Contracts\TenantContext::class)->runFor($t->id, fn () => json_encode([ "accounts" => DB::table("gateway_accounts")->get(["provider", "active"])->map(fn ($a) => $a->provider.($a->active ? " (active)" : ""))->all(), "cards" => DB::table("payment_methods")->whereNull("detached_at")->groupBy("provider")->selectRaw("provider, count(*) n")->pluck("n", "provider")->all(), "elavon_payments" => DB::table("payments as p")->join("payment_methods as pm", "pm.id", "=", "p.payment_method_id")->where("pm.provider", "elavon")->selectRaw("count(*) n, max(p.created_at) last")->first(), "elavon_payments_not_final" => DB::table("payments as p")->join("payment_methods as pm", "pm.id", "=", "p.payment_method_id")->where("pm.provider", "elavon")->whereNotIn("p.state", ["succeeded", "failed", "canceled"])->count(), "elavon_open_refunds" => DB::table("refunds as r")->join("payments as p", "p.id", "=", "r.payment_id")->join("payment_methods as pm", "pm.id", "=", "p.payment_method_id")->where("pm.provider", "elavon")->whereNotIn("r.state", ["succeeded", "failed", "canceled"])->count(), "elavon_open_card_pages" => DB::table("checkout_sessions")->where("provider", "elavon")->where("status", "open")->count(), "subscriptions" => DB::table("subscriptions")->groupBy("state")->selectRaw("state, count(*) n")->pluck("n", "state")->all() ]), $m), PHP_EOL; }'
```

Világonként egy JSON-sor (`test: {…}`, `live: {…}`): `accounts` (a fiókok, `(active)` jelöléssel), `cards` (le nem
választott kártyák szolgáltatónként), `elavon_payments` (darab és az utolsó dátuma), `elavon_payments_not_final`,
`elavon_open_refunds`, `elavon_open_card_pages`, `subscriptions` (állapotonként). Az eredményt a #146 alá kell
bemásolni.

**Mit jelent ez a már Elavonon lévő előfizetőkre** (spec 2.4: a meglévő objektum a saját gatewayén marad):

- A váltás csak az **új** terheléseket és az **új** kártyákat viszi a Stripe-ra. Az Elavonon mentett kártya megújítása
  **az Elavonon marad**, a visszatérítés pedig oda megy, ahol a fizetés készült. Kártyacsere után az új kártya már
  Stripe-on van, és onnantól a megújítás is.
- Amíg van Elavonon le nem választott kártya, le nem zárt Elavon-fizetés vagy -visszatérítés (bármilyen korú), nyitott
  Elavon-kártyaoldal, vagy 180 napon belüli Elavon-fizetés, **az Elavon-kulcsoknak (`ELAVON_MERCHANT_ALIAS`,
  `ELAVON_SECRET_KEY`; élesben `ELAVON_LIVE_*`) fent kell maradniuk**, a pull-feed és a watchdog fut. Ha egyik sincs
  (a 0. lépés szerint), a feed nem hív semmit és nem riaszt (`v1.24.0`; a kimenetben „skipped”), a kulcsok levehetők —
  de a visszakapcsolhatóság miatt nem kötelező.
- Ha valaki Elavonról Stripe-ra „költöztetendő”, az csak kártyacserével megy (a kártyaadat nem vihető át gatewayek
  között) — a Vemoa felületén a kártyacsere a Stripe-oldalt nyitja.

## 1. `PAYMENTS_LIVE`

**Kulcsok és ellenőrzés élő szolgáltató ellen**
- Stripe fiók, éles kulcsok, a HUF-összegkezelés ellenőrzése: #2.
- ✅ A Stripe-fixture-ök újrarögzítése sandboxból: #21 — kész (`v1.16.0`, 2026-10-16; a vita időzítése, #34, és a bukott visszatérítés, #37, mérve).
- A vita pénzmozgásának időzítése éles fiókon: #34.
- A per-tenant gateway-kulcsok (`@venture/kms`): **kód kész (M7.8b, `v1.49.0`, ADR 0014)** — a tulajdonos az adminból adja meg a
  kulcsot, fiókonként, csak írhatóan. Az élő használathoz emberi lépések: a gyűrű (`set-secret.sh --generate k1`, a gyűrű
  offline másolata), a deploy, majd az `ops`-ból `ventpay:secrets:import-env <bérlő> --mode=test` (és élesben `--mode=live`, csak a
  jóváhagyott kapcsoló után), majd a `ventpay:secrets:migrate-merchant-keys`. Az env-kulcsok még egy kiadásig tartalékok, aztán
  kivezetésre kerülnek. **Visszagörgetési megjegyzés:** a migrációk bővítők, a régi image ignorálja őket; de a kiadás UTÁN, gyűrűvel írt merchant-kulcsnak nincs régi formája, ezért a régi image-en az nem nyílik (fail-closed `NotConfigured`, a merchantot újra kell kérni a kulcsra). A `--clear-legacy` után ne görgess vissza. A saját fiókos bérlőhöz kapcsolódó tétel: #27.

**Kód- és folyamatpontok**
- A 3DS `action_url` és a `client_secret` a kimenő webhookban: #25, #90.
- A riasztások címzettje: #26. *(`v1.19.0`: az e-mailes út kész; 2026-10-28: a címzett director@ventureco.group — D3.)*
- A napi rekonciliáció nem nulla kilépő kódja, és hogy ki olvassa: #60, #32.
- A nyers webhook-törzs szűrt tárolása és a spec 12.5: #31.
- Az útban lévő fizetés mellé kiállított helyesbítő: #67.
- A számlázási lánc nyitott szélei: #76.
- Void vagy leírt bizonylatra beérkező pénz: #85, #91.
- `requires_confirmation`-ben ragadt fizetés: #86.
- A visszajött visszatérítés belső jelzése: #93.
- Kártyaszám-szűrés a `SafeReason`-ben, a `PayloadRedaction`-ben és a secret-scanben: #96 (e) ✅.
- A kártyaadat-incidens terve (PCI 12.10.1): jóváhagyva (2026-10-28); a kipróbálás (asztali gyakorlat) ütemezendő: #96 (f),
  `docs/pci-saq-a-eljaras.md` 5.
- **Döntés:** fusson-e tovább a behajtás egy kivezetett bérlőnél: #80.

**Vita és díjak**
- ✅ A vita-képviselet: a gazda a tulajdonos (2026-10-28, #7). Az eljárás a
  `docs/vita-kepviseleti-eljaras.md`.
- A domain `DisputeReason` a szolgáltató okkódja helyett, és a dead letter riasztása: #92 ✅.
- **Döntés:** a `dispute.lost` maradjon-e csak ajánlás a fogyasztó appnak: #96 (b).
- A PSP- és a chargeback-díj a Stripe díjából a főkönyvbe kerül: #96 (c) ✅. Élő fiókon
  ellenőrizendő a #21 fixture-újrarögzítéssel együtt.
- **Döntés:** a nem egész forintos és az eltérő pénznemű díj, valamint a visszaadott díj: #97.

**A gateway-kapcsoló körül (#95)**
- **Döntés:** számít-e a leállított idő a jogosultsági lépcső napjaiba: (e).
- A hosszú leállás utáni első terhelés: (b).
- A `paused` sorok száma hosszú leállásnál: (d).
- Az OpenAPI kimondja, hogy a leállítás alatt újraküldött tokenrendelés csak a visszaengedés
  után teljesül: (f) ✅.

## 2. `INVOICING_LIVE`

- Számlázz.hu agent kulcs, számlaszám-tartomány, mezőnevek és hibakódok: #3.
- A kérés tartalma és a visszajelzett végösszegek elemnevei (`szamlanetto`, `szamlabrutto`,
  `osszegek/totalossz`): #51, #62.
- A szolgáltatói idempotencia igazolása: #49.
- A vevő adószáma a számlán: #78.
- A tételszöveg, az egycélú utalvány: #84.
- **Döntés:** a saját nyilatkozatú, nem uniós cím ma 0% ÁFA-t ad: #46.
- **Döntés:** a számlázófiók-váltás a #22-ig maradjon-e címke: #95 (a). *(A kulcs az M7.8b óta fiókonként él — a címke feloldása a BACKLOG-ban.)*
- **Adótanácsadói megerősítés:** döntési fa, kulcstábla, OSS, fordított adózás: #4, #45, #75.
- A token-lánc könyvelési pontjai: #82 ✅, #87 ✅, #88 ✅ (`v1.20.0`, D8), #89.
- A visszakérdezéssel megtalált okirat jelentett összege: #96 (a).

### 2.1 Megtartott merchant-sztornó (`merchant_invoice.storno_held_over_correction`) — kézi lépés kell

**Mi ez.** A merchant-bizonylat sztornója a SZÜLŐ EGÉSZÉT érvényteleníti. Ha a szülőn függő vagy kiállított
helyesbítő áll (kézi javítás vagy régebbi kiadás útján — a kód maga nem hoz létre ilyet), a sztornó NEM megy ki: a
helyesbítő ugyanazt az összeget másodszor venné le. A sor `pending` marad, `attempts = 0` (nem fogy kísérlet),
a söprés minden futáskor újra ellenőrzi, és bizonylatonként EGYSZER operátori riasztás megy (`merchant_invoice.storno_held_over_correction`,
a bizonylat és a szülő azonosítójával, a `mail_alarms` listán). Magától NEM oldódik meg, amíg a szülőn a helyesbítő áll, és
a `ventpay:reopen-merchant-invoice` nem segít (az csak `failed`/`abandoned` sort vesz vissza).

**Teendő (ember dönt, pénzügyi/könyvelői jóváhagyással).**
1. A riasztás azonosítóiból: a sztornó sora (`merchant_fiscal_documents.id`), a szülője (`parent_document_id`) és a szülő
   `pending`/`issued` helyesbítői (`kind = correction`). Rögzítsd, mi a szülő tényleges állapota a számlázóban
   (Számlázz.hu felület) — ez az igazság, nem a ventPay sora.
2. Döntsd el a könyvelővel, mi a cél: **(a)** a teljes bizonylat érvénytelenítése — ekkor a szülő összegét a sztornó a
   számlázóban a helyesbítővel együtt kell, hogy értelmezze, ezt a könyvelő mondja meg; **(b)** a helyesbítő marad és a
   sztornó fölösleges — ekkor a sztornót nem szabad kiküldeni.
3. A ventPay-ban ma NINCS parancs a megtartott sztornó feloldására vagy elvetésére (nem találtunk ilyet, és nem
   találunk ki kézi SQL-t): a sort a csomag gazdája kezeli — kérj javítást a BACKLOG „megtartott sztornó feloldása”
   tétele szerint. **Addig a sort ne piszkáld az adatbázisban**: a fiskális lánc sorai audit alatt állnak.
4. Amíg nincs döntés, a megtartás a biztonságos állapot: semmi nem kerül ki a számlázóba, a főkönyvet nem érinti.

## 3. `FX_LIVE` — élesítve a D1 szerint (2026-10-28)

- ✅ Az MNB hívási forma (`http`, kiugrás-őrrel), és a szünnap: üres nap, a `FX_MAX_STALE_DAYS` alapértéke 5 (húsvét, karácsony): #5.
- ✅ Konverzió forrás nélkül: a `verify-deployment` `FX_LIVE` mellett MNB-forrást és friss jegyzést követel; az élesítés napján `ventpay:load-fx-rates` egyszer: #38.
- ✅ Az MNB-árfolyamválasztáshoz nem kell bejelentés: #4.

## 4. `LEDGER_AUTHORITATIVE` — élesítve a D1/D2 szerint (2026-10-28)

- ✅ A számlatükör és a könyvelési pontok könyvelői megerősítése: #1, #70 (b), #114, #119.
- ✅ A késői tételek hónapja és a #70 utáni pontok: #94 — a (c) dead letter riasztás + `ventpay:replay-outbox` és az (f)
  `booked_late_from` a `/v1` exportban megépült (`v1.20.0`); a devizás pontok ((d), (h), (j)) az első devizás bizonylat előtt.

## 5. v1 launch

- ✅ Az adatkezelési tájékoztató: elfogadva (2026-10-28, #6).
- A PCI SAQ-A önértékelés: #9 — a kitöltött tervezet aláírásra: `docs/pci-saq-a-kitoltes.md`. Az eljárás a `docs/pci-saq-a-eljaras.md`. Az SAQ-A verzióját
  és a TPSP-kérdést a tulajdonos vagy egy QSA erősíti meg. A kártyamezőt hordozó
  checkout-oldal ebben a repóban nincs megépítve. A script-követelmények az első kártyamezőt
  hordozó fogyasztó app élesítésekor esedékesek: #96 (d).

## 6. Később, eseményhez kötve

Ezek a tételek nem blokkolnak kapcsolót. Akkor esedékesek, amikor az esemény bekövetkezik.

| Esemény | Tétel |
|---|---|
| valós számla archiválása | #12 |
| első törlési kérés | #54, #77 |
| első próbaidős plan | #16 |
| első kulcsforgatás | #59 |
| első MNB-helyesbítés, új vagy cserélt FX forrás | #39, #40, #42 |
| SimplePay bekötése | #61 |
| a `venture-sdk` következő kiadása | #74 |
| egy idempotens kérés paramétereinek változása | #36 |
| a kétszeres terhelés riasztásának olvasója | #30 |
| a rutin owner-karbantartás (retenciós prune-ok) | NAPONTA, a host crontabjából az `ops` konténerben: `20 3 * * * /srv/apps/ventpay/owner-maintenance.sh >>/var/log/ventpay-owner-maintenance.log 2>&1` (`deploy/owner-maintenance.sh`, a `ventpay:run-owner-maintenance`-t futtatja: `prune-kernel`, `prune-gateway-events`, `prune-failed-jobs`, `prune-mail-dispatches`, `prune-onboarding-return-urls`, `prune-invoice-previews`, `prune-document-links`, a hó 3-án `compact-tokens`; lépésenként elszigetelve, hiba esetén riasztás és nem nulla kilépési kód). Az ütemezőből NEM futhat: az owner-jelszó csak az `ops` konténerben van (HUMAN-QUEUE #174). Próbafutás: `owner-maintenance.sh --dry-run`. A fájl az `update-scripts.sh <tag>`-gel kerül a szerverre |
| a nyolc év lejárta (2036-01-01) | #79; `ops ventpay:prune-fiscal --dry-run` (mit törölne) → `ops ventpay:prune-fiscal --force`, havonta kézzel. NINCS ütemezve (`v1.38.1`, tulajdonosi döntés 2026-12-25, HUMAN-QUEUE #174 (a)): owner-kapcsolaton fut, és az owner-jelszó (`owner.env`) csak az `ops` konténerben van, az ütemezőben nem |
| az első merchant-bizonylat tíz éve lejár (`retain_until`, 2036-12-12-től) | `ops ventpay:prune-merchant-fiscal` (próbafutás: mit törölne) → `ops ventpay:prune-merchant-fiscal --force`, havonta kézzel. NINCS ütemezve: az owner-jelszó (`owner.env`) csak az `ops` konténerben van (HUMAN-QUEUE #174 (a), tulajdonosi döntés 2026-12-25: kézi `ops`-futás; a platform `prune-fiscal` ütemezése is kivezetve, `v1.38.1`) |
| a két magyar kedvezményes kulcs (`reduced_5`, `reduced_18`) betöltése — CSAK a `v1.36.0` deploy BEFEJEZÉSE UTÁN | `ops ventpay:load-tax-rates --force --hu-reduced`. Előtte nem: a blue/green váltás alatt a régi szín kódszűrő nélkül olvassa a `kind='reduced'` sorokat, és egy sima `reduced` hivatkozásra a véletlenül elsőként talált kódos sort adná. Ventpay-döntés a #45 szerint, nem adótanácsadói vélemény |
| a `FACILITATOR_LIVE` bekapcsolása | a PCI-besorolás új értékelése (`docs/pci-saq-a-eljaras.md` 4.) |

## 7. Kódtételek

A 2026-09-29-i állapotban nyitott kódtételek (#81, #83, #92 (a), (b), #95 (f), #96 (c), (e), (g))
mind megépültek, egy PR-ban. Nyitott kódtétel az élesítés előtt ma nincs; ami marad, az
döntés, élő szolgáltató elleni ellenőrzés vagy üzemeltetési lépés.
