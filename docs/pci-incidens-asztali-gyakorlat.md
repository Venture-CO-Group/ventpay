# Incidens-asztali gyakorlat (tabletop) — kártyaadat a ventPay-ben

**Cél:** a `docs/pci-saq-a-eljaras.md` 5. pontjában jóváhagyott incidens-válasz terv éves kipróbálása
(PCI DSS 12.10.1, HUMAN-QUEUE #96 (f)). **Időtartam:** 30 perc. **Ki:** a tulajdonos (Vezér Tamás
Dániel) mint incidens-felelős; ha van, egy második ember mint jegyző és „ördögügyvéd”. Egyedül is
lefuttatható: a jegyző szerepét a jegyzőkönyv sablonja veszi át.

**Javasolt időpont:** **2026. november 4. (szerda), 10:00–10:30** — az éles élesítés első hete
után, amikor az éles Stripe-fiók és a ventMail-riasztás már él, de még kevés a forgalom. Ha ez nem
jó: bármely munkanap 30 perce 2026. november 30-ig. Ezután évente, a SAQ A megújításával együtt.

**Mi kell hozzá:** ez a dokumentum, a `docs/pci-saq-a-eljaras.md` 5. pontja, a Stripe Dashboard
(csak megnézni, semmit nem kattintunk), egy óra/stopper, a jegyzőkönyv (lent). **Semmit nem
módosítunk** a szerveren, a Stripe-ban vagy a repóban — ez beszélgetés, nem élesgyakorlat.

**Elavon (2026-11-01-től):** a gateway bérlőnként választható (Stripe vagy Elavon, elsőként a
`vemoa` bérlő Elavonon). A forgatókönyv a Stripe-ot nevezi meg; a 8. és a 12. kérdésnél **mindkét
gatewayre** válaszolunk (16. kérdés). Ha a gyakorlat az Elavon élesítése után fut, a
jegyzőkönyvbe az Elavon incidens-kapcsolattartója is bekerül (lent).

> **Szabály a gyakorlat alatt is:** valódi vagy kitalált kártyaszámot sem írunk le sehova. A
> forgatókönyv csak mezőnevet, sor-azonosítót és időablakot használ (eljárás 5. pont 0. lépés).

---

## A forgatókönyv

### 0:00–0:03 — Indítás

A vezető felolvassa: „Gyakorlat. Semmit nem csinálunk élesben. Minden lépésnél kimondjuk, mit
tennénk, ki teszi, honnan tudja, és mennyi idő alatt.” Elindul a stopper.

### 0:03–0:08 — 1. inject: a jelzés

> **Csütörtök 14:05.** A `scripts/secret-scan.sh` (vagy egy fejlesztő a naplót
> olvasva) jelzi: a `gateway_events` tábla egy sorának `payload` mezőjében, 13:50 és 13:55 UTC
> között érkezett Stripe-webhookban **kártyaszám-alakú, Luhn-érvényes 16 jegyű szám** van. A
> `PayloadRedaction` nem szűrte ki, mert a mező neve új (`card_details_preview`).

**Kérdések (a vezető felteszi, a válaszokat a jegyzőkönyvbe írjuk):**

1. Incidens-e ez? Ki dönti el, és mennyi idő alatt? *(Várt válasz: igen, gyanú szintjén is az; a
   tulajdonos dönt, azonnal.)*
2. Mi a nulladik lépés? *(Az érték nem kerül ticketbe, chatbe, e-mailbe, AI-eszközbe — csak
   `gateway_events.id`, mező, időablak.)*
3. Hol látjuk, hogy egy sor vagy sok? *(Owner-kapcsolaton egy `count` a `payload_digest` és az
   időablak alapján — de csak a bizonyíték-megőrzés döntése után nyúlunk hozzá.)*

### 0:08–0:14 — 2. inject: kontain

> **14:12.** Kiderül: azóta még három webhook érkezett ugyanilyen mezővel. Az új mező minden
> `setup_intent.succeeded` eseményben ott van.

**Kérdések:**

4. Hogyan állítjuk el a további beáramlást? *(Javaslat: a `PayloadRedaction` szűrőlistájának
   bővítése sürgős javítás-kiadásban; addig a Stripe-webhook endpoint ideiglenes letiltása a Stripe
   Dashboardon — mi a következménye? A Stripe 3 napig újrapróbál, a visszakérdezés-alapú
   feldolgozás utána pótol; a ventPay a webhookot csak triggernek tekinti, 4. tiltás.)*
5. Kell-e `PAYMENTS_LIVE`-ot kapcsolni? Ki dönthet róla? *(Csak a tulajdonos, 9. tiltás; a
   kártyaadat beáramlása a fizetést nem érinti, a kapcsoló marad — de mondjuk ki az indokot.)*
6. Mennyi idő alatt van kint a javítás? *(A 6.3.3 folyamat szerint kritikus: aznap; minta
   `v1.17.1`.)*

### 0:14–0:20 — 3. inject: bizonyíték és értesítés

> **15:30.** A javítás kint van, új sor már nem érkezik. Négy sorban áll az adat, plusz a Horizon
> `failed_jobs`-ban egy elbukott job payloadjában.

**Kérdések:**

7. Mit őrzünk meg, hol, ki fér hozzá, és meddig? *(Eljárás 5./2.: csak ha a Stripe/PFI kéri,
   korlátozott helyen, tulajdonosi döntéssel; 30 nap után a tulajdonos dönt a törlésről.)*
8. Kit értesítünk, mikor, milyen csatornán? *(A Stripe-ot késedelem nélkül — Stripe Dashboard →
   Support, illetve a szerződés szerinti cím; ha személyes adat is érintett: NAIH 72 órán belül,
   GDPR 33. cikk; magas kockázatnál az érintettek, 34. cikk.)* **Írjuk le a jegyzőkönyvbe a
   Stripe-értesítés pontos útját — ha nem tudjuk fejből, ez a gyakorlat első javítandója.**
9. Az órát mikor indítja a 72 óra? *(Attól, hogy tudomást szereztünk: 14:05.)*

### 0:20–0:25 — 4. inject: törlés

> **Másnap 10:00.** A Stripe visszaírt: másolatot nem kér.

**Kérdések:**

10. Hol van még az adat? Soroljuk fel: `gateway_events` (owner UPDATE a `payload`-ra, a
    `payload_digest` marad), `failed_jobs`, Redis/Horizon, alkalmazásnapló és Caddy-napló,
    adatbázis-mentések (mi a megőrzési idejük?), `outbox_events` (ha továbbment).
11. Ki végzi az owner-kapcsolatos módosítást, és mi rögzíti, hogy megtörtént? *(Ma nincs
    `pgaudit`: kézi, aláírt jegyzőkönyv kell — eljárás 5./4.)*
12. Kell-e titkot forgatni? *(A bejövő `whsec_…` csak akkor, ha a titok is kiszivárgott; a kimenő
    webhook-kulcs `rotateSecret(overlap: false)`.)*

### 0:25–0:30 — Lezárás és tanulságok

13. Mi volt a gyökérok, és milyen teszt bizonyítja, hogy nem ismétlődik? *(Új mezőnév a
    `PayloadRedaction`-ben + teszt a `tests/Feature/Webhooks/PayloadRedactionTest.php`-ban.)*
14. Kell-e új SAQ A? *(Igen, az incidens után — eljárás 5./7.)*
15. **Három javítandó**, amit a gyakorlat feltárt — felelőssel és határidővel a jegyzőkönyvbe;
    ami kódot érint, az HUMAN-QUEUE- vagy BACKLOG-tétel lesz.
16. **Elavon-változat (2026-11-01-től):** mi más, ha ugyanez egy Elavon-webhookban érkezik?
    *(Várt válasz: a kontain ugyanaz — `PayloadRedaction` bővítése; az Elavon webhook-fogadójának
    ideiglenes leállítása az EPG kereskedői portálon vagy a ventPay oldalán, a pull-alapú
    visszakérdezés utána pótol. Értesítés: az Elavon, a kereskedői szerződés szerinti úton,
    késedelem nélkül — **írjuk le a jegyzőkönyvbe az Elavon incidens-kapcsolattartóját**; ha nem
    tudjuk, ez javítandó. Titok: az EPG titkos kulcsa és a webhook-aláírás megosztott titka az EPG
    portálon forgatandó. Új SAQ A: igen.)*

---

## Jegyzőkönyv (kitöltendő, majd a SAQ A bizonyítékai közé)

| | |
|---|---|
| Dátum, időpont | |
| Résztvevők | |
| Vezető / jegyző | |
| Tényleges időtartam | |

| # | Kérdés | Válasz röviden | Megfelelt a tervnek? (igen / részben / nem) |
|---|---|---|---|
| 1–3 | jelzés | | |
| 4–6 | kontain | | |
| 7–9 | bizonyíték, értesítés | | |
| 10–12 | törlés, titok | | |
| 13–14 | gyökérok, SAQ A | | |
| 16 | Elavon-változat | | |

| Elavon incidens-kapcsolattartó (2026-11-01-től) | |
|---|---|
| Név / szervezeti egység | |
| Telefon | |
| E-mail | |
| A szerződés szerinti értesítési út és határidő | |

| Javítandó | Felelős | Határidő |
|---|---|---|
| 1. | | |
| 2. | | |
| 3. | | |

Aláírás: ______________________ (Vezér Tamás Dániel, ügyvezető)

A kitöltött jegyzőkönyvet a SAQ A aláírt példánya mellett kell megőrizni; a HUMAN-QUEUE #96 (f)
a gyakorlat dátumával zárható.
