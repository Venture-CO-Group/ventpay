# ventPay — élesítési lépések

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
| A törlési út az első valós adat előtt | fejlesztés + tulajdonos | #10 |
| **Döntés:** maradhat-e személyes adat egy szabad szöveges, nyolc évig törölhetetlen indoklásban | tulajdonos | #72, #95 (c) |

## 1. `PAYMENTS_LIVE`

**Kulcsok és ellenőrzés élő szolgáltató ellen**
- Stripe fiók, éles kulcsok, a HUF-összegkezelés ellenőrzése: #2.
- A Stripe-fixture-ök újrarögzítése sandboxból: #21.
- A vita pénzmozgásának időzítése éles fiókon: #34.
- A per-tenant gateway-kulcsok (`@venture/kms`), vagy kimondott elfogadás, hogy addig egy
  telepítési kulcs marad: #22. A saját fiókos bérlőhöz kapcsolódó tétel: #27.

**Kód- és folyamatpontok**
- A 3DS `action_url` és a `client_secret` a kimenő webhookban: #25, #90.
- A riasztások címzettje a ventMail élesítéséig: #26.
- A napi rekonciliáció nem nulla kilépő kódja, és hogy ki olvassa: #60, #32.
- A nyers webhook-törzs szűrt tárolása és a spec 12.5: #31.
- Az útban lévő fizetés mellé kiállított helyesbítő: #67.
- A számlázási lánc nyitott szélei: #76.
- Void vagy leírt bizonylatra beérkező pénz: #85, #91.
- `requires_confirmation`-ben ragadt fizetés: #86.
- A visszajött visszatérítés belső jelzése: #93.
- Kártyaszám-szűrés a `SafeReason`-ben, a `PayloadRedaction`-ben és a secret-scanben: #96 (e).
- A kártyaadat-incidens terve (PCI 12.10.1) jóváhagyva és kipróbálva: #96 (f),
  `docs/pci-saq-a-eljaras.md` 5.
- **Döntés:** fusson-e tovább a behajtás egy kivezetett bérlőnél: #80.

**Vita és díjak**
- A vita-képviselet: szerepek, határidő, emlékeztető: #7. Az eljárás a
  `docs/vita-kepviseleti-eljaras.md`. Szerepek nélkül az első chargeback határideje gazda
  nélkül telik le.
- A domain `DisputeReason` a szolgáltató okkódja helyett, és a dead letter riasztása: #92 (a), (b).
- **Döntés:** a `dispute.lost` maradjon-e csak ajánlás a fogyasztó appnak: #96 (b).
- A PSP- és a chargeback-díj eseményének nincs termelője, ezért ma nem kerül a főkönyvbe: #96 (c).

**A gateway-kapcsoló körül (#95)**
- **Döntés:** számít-e a leállított idő a jogosultsági lépcső napjaiba: (e).
- A hosszú leállás utáni első terhelés: (b).
- A `paused` sorok száma hosszú leállásnál: (d).
- Az OpenAPI mondja ki, hogy a leállítás alatt újraküldött tokenrendelés csak a visszaengedés
  után teljesül: (f).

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

## 7. Nyitott kódtételek

Ezek fejlesztési munkák, nem döntések. A kapujuk a HUMAN-QUEUE-ban áll.

| Tétel | Kapu |
|---|---|
| #81: személyes adat a hibatárakban (`failed_jobs`, queue) | élesítés előtt |
| #83: a plan-verziók fagyasztó triggere bérlőszűrés nélkül | M6 lezárás előtt |
| #92 (a): domain `DisputeReason` enum | `PAYMENTS_LIVE` |
| #96 (c): a PSP- és a chargeback-díj eseményének termelője | `PAYMENTS_LIVE` |
| #96 (e): kártyaszám-szűrés a `SafeReason`-ben, a `PayloadRedaction`-ben és a secret-scanben | `PAYMENTS_LIVE` |
| #96 (g): `reopened_at` CHECK | NIT, bármikor |
| #95 (f): OpenAPI-mondat a leállítás alatti tokenrendelésről | `PAYMENTS_LIVE` |
