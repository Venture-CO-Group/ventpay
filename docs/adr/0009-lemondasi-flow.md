# ADR 0009 — Lemondási flow

**Állapot:** Elfogadva (2026-10-14) — megvalósítva: M7.5, `v1.37.0` (2026-12-24). Eltérések és a builder konzervatív döntései: HUMAN-QUEUE #175 (csak kedvezmény-ajánlat; a hosztolt oldal csak `at_period_end`; `save_offers` soronként egy csomag a `plan_ids` helyett; `reason_code` nem kerül a webhookba)
**Kapcsolódó:** `docs/plans/ui-v2.md` U11; prompt §2.7; spec 9.4; HUMAN-QUEUE #113, #129; ADR 0004, ADR 0007
**Érinti:** Subscriptions, Catalog, Reporting, Platform, Admin

## Kontextus

A spec 9.4 két lemondási módot ismer: `at_period_end` (alap) és `immediate`, a periódus
végéig visszaállítással (`resume`). A P2 mentőajánlatot és indokstatisztikát kér. A
fogyasztóvédelmi korlát nem alku tárgya, és ugyanaz a dark-pattern elv érvényes rá, mint a
ventCookie-ra. Tagállami szabályok is vonatkoznak rá (például a német „Kündigungsbutton"); a
jogi szöveget jogász nézi át (HUMAN-QUEUE #129). Ez az ADR nem jogi tanács.

## Döntés

**Kötelező, tesztelhető szabályok:**
1. **A lemondás soha nem több lépés, mint a feliratkozás.** A hostolt flow legfeljebb két
   képernyő: (1) lemondás — opcionális indok, legfeljebb egy ajánlat, megerősítő gomb;
   (2) visszaigazolás. API-n egy hívás.
2. **A mentőajánlat egy kattintással átugorható.** A megerősítő gomb ugyanazon a képernyőn
   van, ugyanakkora vizuális súllyal (ugyanaz a `@venture-co-group/ui` gombvariáns és méret).
   Nincs előre kijelölt ajánlat, visszaszámlálás, szégyenkeztető szöveg, és linknek álcázott
   lemondás.
3. **Az indok opcionális**, soha nem kötelező mező.
4. **Flow-nként legfeljebb egy ajánlat**, láncolt ajánlat nincs.
5. **A visszaigazolás** kiírja a hatálybalépés dátumát és a visszaállítás lehetőségét. Az
   e-mail: `log + TODO: ventMail`.
6. **Alap mód** az `at_period_end`; az `immediate` tenant-beállítás szerint.

**API:**
- a meglévő lemondó végpont additívan bővül: opcionális `reason_code` és `reason_text`;
- új: `POST /v1/subscriptions/{id}/cancellation-sessions` (`Idempotency-Key`) → hostolt URL
  tokennel, az ADR 0007 mechanizmusával (`kind = cancellation`, rövid lejárat, egyszer
  használható). A fogyasztó app hitelesíti a személyt, a ventPay a service clientben bízik;
- új: `GET /v1/subscriptions/{id}/save-offer`, hogy a saját UI-t építő appok ugyanazt az
  ajánlatot mutathassák. A szabályokat a `docs/webhook-consumers.md` mellett dokumentáljuk.

**Hostolt oldal:** `/p/cancel/{token}` a `pay.ventureco.app` alatt (a D7 mintája).

**Mentőajánlat:** tenantonkénti konfiguráció, amely a Catalog egy kuponjára hivatkozik.
Elfogadáskor a meglévő kedvezmény-mechanizmus alkalmazza, előfizetésenként legfeljebb
egyszer.

**Statisztika:** okonkénti darabszám, ajánlat-elfogadási arány, planenként és hónaponként, az
ADR 0004 szerint alapból éles adattal. A szabad szöveg nem kerül exportba és a ventOS-ba.

## Modulhatárok

- **Subscriptions:** a lemondás és a `cancellation_requests` gazdája; a Http-ben a hostolt
  oldal.
- **Catalog:** kupon (Domain-szerződés). **Platform:** token és útvonal-index (ADR 0007).
- **Reporting:** aggregált statisztika Domain Query-n át.
- **Admin:** konfiguráció és statisztika-képernyő.

## Adatmodell

- **`save_offers`** (tenant-scoped, módfüggetlen konfiguráció): `id`, `tenant_id`,
  `coupon_id`, `plan_ids jsonb` (validált), `active`, időbélyegek; planenként legfeljebb egy
  aktív.
- **`cancellation_requests`** (mód-scoped):
  - `id`, `tenant_id`, `livemode`, `subscription_id`, `channel` (`api` / `hosted` / `admin`);
  - `reason_code`, zárt lista CHECK-kel: `too_expensive`, `not_using`, `missing_features`,
    `switching_service`, `technical_issues`, `temporary_pause`, `other`;
  - `reason_ref` → `reasons`, `save_offer_id`, `outcome` (`cancelled` / `offer_accepted` /
    `abandoned`), `cancel_mode`, `created_at`, `completed_at`;
  - unique `(subscription_id) where outcome = 'offer_accepted'`.
- **Szabad szöveg:** a meglévő `reasons` táblába kerül (`subject_type = subscription`,
  `action = subscription.cancellation_feedback`), 730 napos megőrzéssel, prune-olva. Auditba
  és a webhookba nem kerül.

## Integrációk

- **ventMail:** visszaigazoló e-mail, `log + TODO: ventMail`.
- **Webhook:** a meglévő előfizetés-esemény; a `reason_code` additív mező lehet (nyitott
  kérdés).

## Következmények

- **Szerződéses és e2e teszt:**
  - a lemondás lépésszáma ≤ a checkout lépésszáma;
  - az átugró vezérlő ott van az első képernyőn, a megerősítő gombbal azonos variánssal;
  - az indok nélküli lemondás sikerül;
  - az ajánlat legfeljebb egyszer fogadható el.
- A saját UI-t építő fogyasztó appokat a ventPay csak dokumentációval és a hostolt oldallal
  tudja terelni.

## Kockázatok

- **Saját lemondó felületet építő appok** megszeghetik a szabályt, és a ventPay ezt nem látja.
- **Kupon-kihasználás ismételt lemondással:** az előfizetésenkénti egyszeri elfogadás kezeli.
- **Tagállamonként eltérő jogi követelmények.**

## Nyitott kérdések (a tulajdonos dönti el)

1. Jogi átnézés a szövegre és a gombokra (#129), az ÁSZF-fel (#113) együtt.
2. Elérhető legyen-e az `immediate` lemondás a fogyasztóknak, és ha igen, arányos
   visszatérítéssel?
3. Kerüljön-e a `reason_code` a kimenő webhookba?
4. A szabad szöveg megőrzése: elég-e 730 nap?

## Mérlegelt alternatívák

- **Csak fogyasztói app-oldali flow:** nincs egységes kikényszerítés és statisztika. Elvetve.
- **Többlépcsős „megtartó tölcsér":** dark pattern. Elvetve.
- **Kötelező indok:** súrlódás, amely a lemondást nehezíti. Elvetve.
