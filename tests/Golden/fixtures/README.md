# Aranyminta (golden ledger) fixture-ök

Minden fájl egy teljes forgatókönyv: bemenő domain események sorozata → az elvárt
`journal_lines` halmaz, **bitre**.

## Szabály

Ezeket a fájlokat **soha nem igazítjuk a kódhoz**. Ha a teszt piros, alapértelmezésben a kód
hibás. Ha valóban a fixture téves, az **külön commit, külön review, indoklással**.

## Kötelező forgatókönyvek (M4.1)

1. `01-subscription-huf.json` — előfizetés indul, fizet, számla kiállítva (HUF)
2. `02-subscription-eur.json` — ugyanez EUR-ban, HUF normalizálással
3. `03-reverse-charge.json` — B2B fordított adózás, 0% ÁFA
4. `04-plan-change-proration.json` — plan-váltás arányosítással
5. `05-partial-refund.json` — részleges refund + helyesbítő
6. `06-full-refund.json` — teljes refund + sztornó
7. `07-dispute-lost.json` — chargeback elveszítve, díjjal
8. `08-token-purchase-consume.json` — token-csomag vásárlás, majd fogyasztás
9. `09-token-expiry.json` — token lejárat
10. `10-uncollectible.json` — dunning kimerül, leírás

## Amit a review-kör tett hozzá

11. `11-discounted-invoice.json` — kedvezményes bizonylat, ahol a `subtotal_minor`
    eltér a `total_minor − tax_minor` értéktől. Enélkül a leképzés a listaárat
    könyvelhette volna bevételként, és a tíz kötelező forgatókönyv közül egy sem
    szólt volna: egyik sem visz kedvezményt.

12. `12-credit-note-unpaid.json` — helyesbítő kifizetetlen bizonylaton: a követelés
    vezetődik ki, nem keletkezik visszajáró
13. `13-credit-note-part-paid.json` — helyesbítő részben fizetett bizonylaton, ahol
    a két ellenszámla EGYSZERRE kap sort. Ezt a listából kifelejtettük, amikor
    hozzákerült; a darabszám-állítás fogta meg
14. `14-vat-reversed.json` — leírás, majd ÁFA-visszafordítás (HUMAN-QUEUE #1/b,
    tulajdonosi döntés 2026-09-19)
15. `15-credit-then-write-off.json` — részleges helyesbítő, majd leírás és
    visszafordítás EGY bizonylaton. A második reviewer hiányolta: nem volt
    forgatókönyv, ami a két utat találkoztatta volna, és pont ott volt két
    blokkoló — a leírás a teljes bruttót, a visszafordítás a teljes adót vitte

## A 10-es fixture változása — a szabály külön commitban (2026-09-20)

A `10-uncollectible.json` elvárása megváltozott: a leírás ma a BRUTTÓT viszi
ráfordításba, és nem tartalmaz `2100 tartozik` sort. **Ez nem a kódhoz igazítás.**
A tulajdonos 2026-09-19-én döntött úgy (HUMAN-QUEUE #1/b), hogy az ÁFA nem
fordul vissza automatikusan a leírás pillanatában — az Áfa tv. 77. § (7)
feltételeit ember állapítja meg. A fixture a megváltozott ÜZLETI SZABÁLYT
követi, a kód utána megy, és a változás külön commitban, ezzel az indoklással
áll. A tizennegyedik tiltás pont erre az esetre kér külön review-t.

A 02-es fixture árfolyama (`387.505`) szintén szándékos: kerek árfolyammal a
soronkénti és a tételszintű konverzió UGYANAZT adja, tehát az aranyminta nem
bizonyítja azt, amit a saját leírása állít.

## Amit az érvénytelenítés tett hozzá (PR #46)

16. `16-void-open.json` — nyitott bizonylat érvénytelenítése
17. `17-credit-then-void.json` — helyesbítő, majd érvénytelenítés: csak a még
    álló rész fordul vissza
18. `18-void-eur-rate-moved.json` — ugyanez devizában, elmozdult árfolyammal

## A 08-as és 09-es változása — a token-lánc ÁFÁ-ja (M6.4b, 2026-09-27)

A `08-token-purchase-consume.json` és a `09-token-expiry.json` vásárlása ma
HÁROMSOROS: 1200 tartozik a bruttó (63 500), 2300 követel a nettó (50 000),
2100 követel az ÁFA (13 500); a fizetés 63 500. **Ez nem a kódhoz igazítás.**
Az üzleti szabály változott: a tulajdonos 2026-09-26-án jóváhagyta az M6.4b
tervet (`docs/m6-4b-token-afa-terv.md`), és a token-csomagot **egycélú
utalványnak** minősítette — a teljesítés helye és az adókulcs a kibocsátáskor
ismert, tehát az ÁFA a vásárláskor (a fiskális számlával) keletkezik. A régi
elvárás a bruttót vette kötelezettségnek, azaz a fizetendő ÁFÁ-t a vevő
pénzeként tartotta volna nyilván, és a fogyasztáskor bevételként ismerte volna
el. A fogyasztás és a lejárat sorai nem változtak: a felszabadított érték a
tétel NETTÓ értékéből jön, ÁFA nélkül.

A fixture-ök a megváltozott szabályt követik, a leképzés utána megy. A commit
gate (`make check`) piros teszttel nem enged commitot, ezért a fixture és a
leképzés egy PR-ban érkezik (#71).

**A külön review (tizennegyedik tiltás), 2026-09-27:** a PR #71-et két, a
kódot nem író kontextus nézte át — a `venture-reviewer` (a szabály-, nem
kódkövetés kérdése) és a `venture-security` könyvelői szemmel (minden sor
számtana, oldala, számlája, a `net_zero` állítások). Egyik sem talált
blokkolót. Könyvelő nem nézte: az adódöntést a tulajdonos ventPay-re
delegálta, szakmai vélemény nélkül (`PHASE.md`, 2026-09-26); a számlatükör
könyvelői felülvizsgálata a HUMAN-QUEUE #1-ben marad nyitva. A 20-as és 24-es
forgatókönyv a leképzést dokumentálja; az overdraft és a „felszabadítások
összege = N” szabályt a Metering tesztjei bizonyítják (M6.4b PR 5).

Új forgatókönyvek ugyanebből:

19. `19-token-reverse-charge.json` — fordított adózású csomag: nincs ÁFA-sor
20. `20-token-overdraft-settled.json` — overdraft rendezése a következő fizetett
    tétellel; a tétel nélküli fogyasztás nem könyvel
21. `21-token-credited.json` — kifizetett csomag jóváírása és visszatérítése:
    a kötelezettség fordul vissza, nem a bevétel
22. `22-token-voided.json` — fizetetlen token-bizonylat érvénytelenítése
23. `23-token-finalized-not-booked.json` — a `ledger_scope: token_package`
    jelzésű `billing_document.finalized` nem könyvel, a jelzés nélküli igen
24. `24-token-lot-exhausted.json` — a tétel kiürülésekor a felszabadítások
    összege pontosan a nettó érték
25. `25-token-credit-after-partial-use.json` — részben elfogyasztott csomag
    jóváírása (M6.4b PR 6): csak a fel nem használt érték fordul vissza a
    kötelezettségből, a felhasznált rész bevétele és ÁFÁ-ja marad. A PR #71
    biztonsági reviewere kérte feltételként; ÚJ fixture, meglévő nem változott.

## A PSP-díj két nyitott széle — HUMAN-QUEUE #97, tulajdonosi döntés 2026-10-01

26–29. változatlan (visszatérítés visszajövetele, devizás helyesbítő/leírás).

30. `30-psp-fee-huf-rounded.json` — egy Stripe HUF-díj, ami fillérben
    100-zal nem oszthatóan jön (19 050 fillér = 190,50 Ft). A kerekítés maga
    NEM a ledger dolga: az EGYETLEN kerekítés a Stripe-adapter saját
    határán, félnél felfelé, történik (`StripeAmountMapper::feeFromStripe()`),
    mielőtt az esemény egyáltalán megszületik — a ledger a már kész, egész
    forintos (191 Ft) összeget kapja, és a szokásos módon könyveli. Ez a
    forgatókönyv azt bizonyítja, hogy egy ilyen eredetű összeg a leképzésen
    semmiben nem különbözik egy kerek díjétól; a kerekítés aritmetikáját a
    `StripeAmountMapperTest` property-tesztje és a `StripeGatewayTest`
    feature-tesztjei mérik.
31. `31-psp-fee-own-currency.json` — egy EUR terhelés, aminek a díja a
    szolgáltató HUF egyenlegén jelenik meg. A díj a SAJÁT devizájában
    könyvel (5100 D / 1100 K), FX-konverzió nélkül — egy journal_entry csak
    egy devizát hordozhat, tehát a díj a maga, önálló tétele lesz, elválasztva
    a terhelés EUR tételeitől. Ami ebből KIMARADT: a korábbi `currency_mismatch`
    elutasítás, ami eddig egyáltalán nem engedte ezt az eseményt megszületni.


## Az elvesztett chargeback token-rendelésen — HUMAN-QUEUE #87, tulajdonosi döntés D8 (2026-10-28)

37. `37-token-dispute-lost-credit.json` — ÚJ fixture, a meglévők nem változtak.
    A részben elfogyasztott token-csomag fizetését a vevő bankja visszavitte
    (elvesztett vita, a követelés újranyílik — mint a 07-esben). A fel nem
    használt tokenek visszavonódnak, és pontosan az értékükre szól a
    helyesbítő (mint a 25-ösben) — de a KÖVETELÉST csökkenti
    (`receivable_relief_minor`), mert a pénz már visszament; a 2400-ra nem
    könyvel. A felosztás a `DisputeLosses` Domain-lekérdezésből jön: a
    bizonylat `paid_minor`-ja mínusz az elvesztett viták összege.


## A merchant-forgalom — ADR 0012 6., Connect V2b (2026-12-11)

38. `38-merchant-traffic-no-ledger.json` — ÚJ fixture, a meglévők nem változtak.
    Egy merchant (a bérlő ügyfele, aki maga is kereskedő) vendégfizetése, egy
    részleges visszatérítése és egy elvesztett vitája: **nulla** tétel. A pénz
    a merchant saját szolgáltatói fiókján mozog (direct charge), nem a Venture
    CO-é. A platformdíj addig 0, amíg nincs jóváhagyott számlatükör-sora
    (HUMAN-QUEUE #153); ha lesz, egy ÚJ aranyminta rögzíti, hogy pontosan a díj
    könyvelődik — ez a fixture akkor sem változik, mert a díj a merchant
    forgalmától külön esemény lesz.
