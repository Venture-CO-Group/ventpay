---
paths: ["app/Modules/Metering/**"]
---

# Token- és használatmérési szabályok

- Fogyasztás **kizárólag `consumption_key`-jel**, ami unique. Ugyanaz a kulcs kétszer nem von
  le kétszer — párhuzamosan sem. Ez a modul legfontosabb szabálya.
- Az egyenleg **származtatott**: a tranzakciókból. Közvetlenül írni tilos.
- Negatív egyenleg alapból tiltott; overdraft csak explicit tenant-engedéllyel, limittel.
- Lejárat FIFO szerint; a ledgerben `2300 Token-kötelezettség` → `4200 Token bevétel`.
- A fel nem használt token **kötelezettség**, nem bevétel.
- `token.balance_low` a küszöb átlépésekor **egyszer**, nem minden fogyasztásnál.
