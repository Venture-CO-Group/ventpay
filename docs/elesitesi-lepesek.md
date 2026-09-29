# ventPay — élesítési lépések

*Állapot: 2026-09-29. A fejlesztési lista lezárult (PHASE.md). Ez a dokumentum azt sorolja
fel, ami az élesítésig **emberi** döntés vagy művelet. A kód minden éles kapcsolót `false`-on
tart, és egyik kapcsolót sem billenti át magától (6. és 9. tiltás).*

A tételek a `HUMAN-QUEUE.md` sorszámaira hivatkoznak, a részletek ott vannak. Egy kapcsolót
akkor szabad átbillenteni, ha az alatta felsorolt tételek mind lezárultak. Ahol csak egy
tulajdonosi döntés hiányzik, azt **Döntés** jelöli.

## 0. Előfeltételek, minden kapcsoló előtt

| Mit | Ki | Hol |
|---|---|---|
| Az alapág védelme a GitHubon (kötelező zöld CI, közvetlen push tiltva). Ma nincs bekapcsolva, ezért a merge előtt minden PR-nál kézzel ellenőrizzük a CI-t. | tulajdonos | repó beállítások |
| `NPM_TOKEN` repository secret a `@venture-co-group` csomagokhoz | tulajdonos | `docs/csomag-registry-atadas.md` 6. pont |
| A ventSSO OIDC kliens regisztrálása, e nélkül az admin felületre senki nem lép be | tulajdonos | #68 |
| Az éles DB role-topológia: ki futtatja a migrációt, ki nem superuser | tulajdonos + üzemeltetés | #11 |
| Az éles Caddy/TLS konfiguráció és a mentések (retenció, WAL/PITR, Wasabi). A repóban csak a helyi stack van. | üzemeltetés | `docs/pci-saq-a-eljaras.md` 1.3 és 5. |
| Személyes adat a hibatárakban (`failed_jobs`, queue) | fejlesztés | #81 |
| A plan-verziók fagyasztó triggere | fejlesztés | #83 |

## 1. `PAYMENTS_LIVE`

**Kulcsok és ellenőrzés élő szolgáltató ellen**
- Stripe fiók, éles kulcsok, a HUF-összegkezelés ellenőrzése: #2.
- A Stripe-fixture-ök újrarögzítése sandboxból: #21.
- A vita pénzmozgásának időzítése éles fiókon: #34.
- A per-tenant gateway-kulcsok (`@venture/kms`), ha saját fiókos bérlő jön: #22, #27.

**Kód- és folyamatpontok**
- A 3DS `action_url` és a `client_secret` a kimenő webhookban: #25, #90.
- A riasztások címzettje a ventMail-ig: #26, #92 (b).
- A napi rekonciliáció nem nulla kilépő kódja, és hogy ki olvassa: #60, #32.
- A nyers webhook-törzs szűrt tárolása és a spec 12.5: #31.
- Az útban lévő fizetés mellé kiállított helyesbítő: #67.
- A számlázási lánc nyitott szélei: #76.
- Void vagy leírt bizonylatra beérkező pénz: #85, #91.
- `requires_confirmation`-ben ragadt fizetés: #86.
- A visszajött visszatérítés belső jelzése: #93.
- **Döntés:** kivezetett bérlő behajtása: #80.

**A gateway-kapcsoló körül (#95)**
- **Döntés:** számít-e a leállított idő a jogosultsági lépcső napjaiba (e).
- A számlázófiók-váltás addig csak címke-e (a).
- A hosszú leállás utáni első terhelés (b).

**Vita és díjak (#96)**
- **Döntés:** a `dispute.lost` csak ajánlás maradjon-e a fogyasztó appnak (b).
- A PSP- és a chargeback-díj eseményének nincs termelője, ezért ma nem kerül a főkönyvbe (c).

## 2. `INVOICING_LIVE`

- Számlázz.hu agent kulcs, számlaszám-tartomány, mezőnevek és hibakódok: #3.
- A kérés tartalma, benne a visszajelzett végösszegek elemnevei (`szamlanetto`, `szamlabrutto`,
  `osszegek/totalossz`): #51, #62.
- A szolgáltatói idempotencia igazolása: #49.
- A vevő adószáma a számlán: #78.
- A tételszöveg, az egycélú utalvány: #84.
- **Adótanácsadói megerősítés:** döntési fa, kulcstábla, OSS, fordított adózás: #4, #45, #75.
- A token-lánc könyvelési pontjai: #82, #87, #88, #89.
- A visszakérdezéssel megtalált okirat jelentett összege: #96 (a).

## 3. `FX_LIVE`

- Az MNB hívási forma, és mit ad a szolgáltatás egy szünnapra: #5.
- Konverzió forrás nélkül; az első devizás számla előtt: #38.
- Az MNB-helyesbítések és a forrásváltás: #39, #40, #42.

## 4. `LEDGER_AUTHORITATIVE`

- **A számlatükör könyvelői átnézése:** #1. Az átnézés alapja a `docs/szamlatukor.md`.
- A késői tételek hónapja és a #70 utáni pontok, **tulajdonosi megerősítéssel**: #94.

## 5. v1 launch

- Az adatkezelési tájékoztató a spec 21.4 alapján: #6.
- A PCI SAQ-A önértékelés: #9. Az eljárás a `docs/pci-saq-a-eljaras.md`; az SAQ-A verzióját
  és a TPSP-kérdést a tulajdonos vagy QSA erősíti meg. A kártyamezőt hordozó checkout-oldal
  ebben a repóban nincs megépítve: #96 (d), (e), (f).
- A vita-képviselet szerepei és határideje: #7. Az eljárás a `docs/vita-kepviseleti-eljaras.md`.
- A törlési út az első valós adat előtt: #10, #12, #54, #77.
- A `venture-sdk` `pay` kliense a generált típusokra: #74.

## 6. Később, eseményhez kötve

A következő tételek egy esemény bekövetkeztekor esedékesek:

| Esemény | Tétel |
|---|---|
| első próbaidős plan | #16 |
| első kulcsforgatás | #59 |
| SimplePay bekötése | #61 |
| minden idempotens kérés paraméterének változása | #36 |
| a nyolc év lejárta (2036-01-01) | #79 |
| a dunning-felülbírálás indoklása (szabad szöveg) | #72 |
| a kétszeres terhelés riasztásának olvasója | #30 |
| a `FACILITATOR_LIVE` bekapcsolása | a PCI-besorolás új értékelése (`docs/pci-saq-a-eljaras.md` 4.) |
