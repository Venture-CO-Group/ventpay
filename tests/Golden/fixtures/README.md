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
