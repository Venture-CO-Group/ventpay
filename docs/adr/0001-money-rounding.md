# ADR 0001 — Kerekítési irány és az adó számítási útja

**Állapot:** elfogadva (M0.3) · **Dátum:** 2026-09-10 · **Érinti:** Platform/Money, Tax, Billing, Invoicing

## Kontextus

A spec 6.3 szerint a kerekítési irány konfigurált (`half_up`), és a bizonylaton látszik.
Egy `half_up` megvalósításban két dolog dönthető el szabadon, és mindkettő pénzben látszik:

1. **A fél merre kerekül negatív összegnél.** „Half up" jelenthet „mindig fel" (−2,5 → −2) és
   „nullától el" (−2,5 → −3).
2. **Mit kerekítünk bruttóból számolt adónál** — a nettót vagy az adót. A kettő holtversenynél
   ellentétes eredményt ad: 3 HUF bruttó 20%-kal a nettón kerekítve 3 + 0, az adón kerekítve 2 + 1.

## Döntés

**A fél nullától el kerekül.** `Rounding::halfUp` az abszolút értéken kerekít, tehát
`|f(−x)| = |f(x)|` minden összegre. Ennek az a következménye, hogy **a jóváíró bizonylat bitre a
számla tükre**: egy sztornó vagy egy arányosított jóváírás soha nem tér el egy minor unittal az
eredetitől. Egy „mindig fel" változat itt aszimmetriát adna, és a ledger nem záródna
ellentételezés után nullára.

**A bruttóból a nettót kerekítjük, és az adó a különbség.** `Money::netOf()` adja a nettót,
`Money::taxOf()` a bruttó és a nettó különbségét. Így `nettó + adó` **minden** összegre bitre a
bruttó — ezt teszt bizonyítja ±2000 minor unit minden értékére, több kulcson.

A másik út (adó = nettó × kulcs) tilos: 27%-nál a vizsgált bruttók ~21%-ánál más számot ad, és az
összeg nem áll vissza a bruttóra. Ezért van `taxOf()`, hogy a hívónak ne kelljen választania.

**Holtversenynél az adó nulla felé kerekül**, mert a nettó kerekül nullától el. Ez akkor látszik,
amikor a `10000/(10000+bp)` egyszerűsített nevezője páros — 20%, 50%, 100% —, és a bruttó pont
felezi. Elfogadjuk: az ügyfél javára szóló irány, és a `nettó + adó = bruttó` invariáns
sérthetetlen. Az adótanácsadói megerősítés (HUMAN-QUEUE #4) erre is kiterjed.

## Következmények

- `config('ventpay.money.rounding')` az egyetlen támogatott értéket veszi fel (`half_up`), és a
  Platform modul **boot közben ellenőrzi**: más érték hangos hiba, nem néma más viselkedés.
- Nettó alapú soron (`Money::percentage()`) az adó nullától el kerekül, bruttó alapú soron
  (`taxOf()`) nulla felé. Ez a két számítási irány szándékos különbsége; a bizonylaton látszik,
  melyik úton keletkezett a sor.
- A `Tax` modul (M3.2) kizárólag ezt a két belépési pontot használhatja.
