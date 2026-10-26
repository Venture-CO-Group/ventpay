# ventPay — élesítési lépések

> Az időrendi terv felelősökkel, fázisokra bontva: [`docs/plans/elesitesi-utemterv.md`](plans/elesitesi-utemterv.md). Ez a dokumentum a lépéseket kapcsolónként sorolja fel.

*Állapot: 2026-09-29. A tervezett packet-lista lezárult (PHASE.md). Élesítés előtt még
két fajta munka van hátra: kódtételek (7. szakasz) és emberi döntések vagy műveletek. Ez a
dokumentum mindkettőt kapcsolónként sorolja fel. Minden éles kapcsoló alapértéke `false`
(CLAUDE.md 6. pont), és kódból nem billenthető át (9. tiltás).*

A számok a `HUMAN-QUEUE.md` tételeire hivatkoznak, a részletek ott vannak. Egy kapcsolót
akkor szabad átbillenteni, ha az alatta felsorolt tételek mind lezárultak. Ahol tulajdonosi
döntés hiányzik, azt **Döntés** jelöli.

## 0. Előfeltételek, minden kapcsoló előtt

| Mit | Ki | Hol |
|---|---|---|
| Az alapág védelme a GitHubon: kötelező zöld CI, a közvetlen push tiltva. Ma nincs bekapcsolva, ezért minden merge előtt kézzel ellenőrizzük a CI-t. | tulajdonos | repó beállítások |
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

### 0.2 A Vemoa-előfizetés élesítése (tulajdonosi döntések, 2026-10-26, HUMAN-QUEUE #141)

**D1** módosítja a #116 sorrendet: csak az `INVOICING_LIVE` és a `PAYMENTS_LIVE` billen, a számlázás **egy
nappal** a fizetés előtt; az `FX_LIVE` és a `LEDGER_AUTHORITATIVE` `false` marad (csak HUF); a
`LEDGER_AUTHORITATIVE` az első éles hó végi zárás után, a könyvelővel (**D2**). A **D8** kimondottan elfogadja,
ami addig hiányzik (egy Stripe-kulcs telepítésenként, PDF a helyi köteten, nincs 100 000 Ft feletti admin
visszatérítés, nincs éles token-értékesítés, #6 és #9 később); az ÁSZF (#113) nem halasztható.

A ventPay-oldali parancsok a `v1.19.0`-tól (a szerveren, `/srv/apps/ventpay`; `ops` = a RUNBOOK 8.1 segédje):

| Lépés | Parancs |
|---|---|
| a deploy-fájlok a kiadásból (a `deploy.sh` nem frissíti magát) | `./update-scripts.sh v1.19.0 && ./deploy.sh v1.19.0` |
| a ventMail kulcsa | `./set-secret.sh VENTMAIL_API_KEY` (terminálból rejtve, vagy csőből stdin-ről) |
| a riasztás címzettje (D3; amíg nincs eldöntve, üres → csak napló) | `.env`: `VENTPAY_ALERT_EMAIL=<cím>` |
| a Vemoa katalógusa és azonosítói | `ops ventpay:seed-vemoa-catalog` → `VENTPAY_PLAN_VERSION_START/_PRO/_STUDIO=<uuid>` és a `vemoa` bérlő uuid-ja |
| a Vemoa ÁSZF-je (D5) | `ops ventpay:set-tenant-terms vemoa --url=https://… --terms-version=<v>` (a címet a Stripe Dashboard → Public details → Terms of service mezőbe is) |
| T−1 nap: számlázás (D4, D6) | `./set-secret.sh SZAMLAZZ_AGENT_KEY`; `.env`: `INVOICING_LIVE=true`, `INVOICING_DRIVER=szamlazz`; `ops ventpay:register-invoicer-account vemoa --mode=live`; `./deploy.sh v1.19.0` |
| T nap: fizetés | `.env`: `PAYMENTS_LIVE=true` → `./set-secret.sh STRIPE_LIVE_SECRET` → `./stripe-webhook-endpoint.sh --live` → `./stripe-portal-configuration.sh --live` → `./deploy.sh v1.19.0` → `ops ventpay:register-gateway-account vemoa --mode=live` |

A két Stripe-szkript `--live` nélkül a TESZT világot állítja (a `STRIPE_SECRET`-tel, a `STRIPE_WEBHOOK_SECRET`-be
és a `STRIPE_PORTAL_CONFIGURATION`-be); `--live`-val az élőt (`STRIPE_LIVE_SECRET` → `STRIPE_LIVE_WEBHOOK_SECRET`,
`STRIPE_LIVE_PORTAL_CONFIGURATION`), és csak `PAYMENTS_LIVE=true` mellett. A két világ egymás mellett fut.
A Vemoa-oldal sorrendje: Vemoa `docs/runbooks/ventpay-golive.md`.

## 1. `PAYMENTS_LIVE`

**Kulcsok és ellenőrzés élő szolgáltató ellen**
- Stripe fiók, éles kulcsok, a HUF-összegkezelés ellenőrzése: #2.
- ✅ A Stripe-fixture-ök újrarögzítése sandboxból: #21 — kész (`v1.16.0`, 2026-10-16; a vita időzítése, #34, és a bukott visszatérítés, #37, mérve).
- A vita pénzmozgásának időzítése éles fiókon: #34.
- A per-tenant gateway-kulcsok (`@venture/kms`), vagy kimondott elfogadás, hogy addig egy
  telepítési kulcs marad: #22. A saját fiókos bérlőhöz kapcsolódó tétel: #27.

**Kód- és folyamatpontok**
- A 3DS `action_url` és a `client_secret` a kimenő webhookban: #25, #90.
- A riasztások címzettje a ventMail élesítéséig: #26. *(`v1.19.0`: az e-mailes út kész, a címzett `VENTPAY_ALERT_EMAIL` — D3.)*
- A napi rekonciliáció nem nulla kilépő kódja, és hogy ki olvassa: #60, #32.
- A nyers webhook-törzs szűrt tárolása és a spec 12.5: #31.
- Az útban lévő fizetés mellé kiállított helyesbítő: #67.
- A számlázási lánc nyitott szélei: #76.
- Void vagy leírt bizonylatra beérkező pénz: #85, #91.
- `requires_confirmation`-ben ragadt fizetés: #86.
- A visszajött visszatérítés belső jelzése: #93.
- Kártyaszám-szűrés a `SafeReason`-ben, a `PayloadRedaction`-ben és a secret-scanben: #96 (e) ✅.
- A kártyaadat-incidens terve (PCI 12.10.1) jóváhagyva és kipróbálva: #96 (f),
  `docs/pci-saq-a-eljaras.md` 5.
- **Döntés:** fusson-e tovább a behajtás egy kivezetett bérlőnél: #80.

**Vita és díjak**
- A vita-képviselet: szerepek, határidő, emlékeztető: #7. Az eljárás a
  `docs/vita-kepviseleti-eljaras.md`. Szerepek nélkül az első chargeback határideje gazda
  nélkül telik le.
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
- **Döntés:** a számlázófiók-váltás a #22-ig maradjon-e címke: #95 (a).
- **Adótanácsadói megerősítés:** döntési fa, kulcstábla, OSS, fordított adózás: #4, #45, #75.
- A token-lánc könyvelési pontjai: #82, #87, #88, #89.
- A visszakérdezéssel megtalált okirat jelentett összege: #96 (a).

## 3. `FX_LIVE`

- Az MNB hívási forma, és mit ad a szolgáltatás egy szünnapra: #5.
- Konverzió forrás nélkül, az első devizás számla előtt: #38.
- Az MNB-árfolyamválasztás bejelentése: #4.

## 4. `LEDGER_AUTHORITATIVE`

- A számlatükör könyvelői átnézése: #1, #70 (b). Az átnézés alapja a `docs/szamlatukor.md`.
- A késői tételek hónapja és a #70 utáni pontok, **tulajdonosi megerősítéssel**: #94.

## 5. v1 launch

- Az adatkezelési tájékoztató a spec 21.4 alapján: #6.
- A PCI SAQ-A önértékelés: #9. Az eljárás a `docs/pci-saq-a-eljaras.md`. Az SAQ-A verzióját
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
| a nyolc év lejárta (2036-01-01) | #79 |
| a `FACILITATOR_LIVE` bekapcsolása | a PCI-besorolás új értékelése (`docs/pci-saq-a-eljaras.md` 4.) |

## 7. Kódtételek

A 2026-09-29-i állapotban nyitott kódtételek (#81, #83, #92 (a), (b), #95 (f), #96 (c), (e), (g))
mind megépültek, egy PR-ban. Nyitott kódtétel az élesítés előtt ma nincs; ami marad, az
döntés, élő szolgáltató elleni ellenőrzés vagy üzemeltetési lépés.
