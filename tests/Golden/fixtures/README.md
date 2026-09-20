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
