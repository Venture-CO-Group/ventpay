# HUMAN-QUEUE.md — amit nem gép csinál

A runner ezeket a tételeket **soha nem lépi át és soha nem zárja le**. A rendszer Null driverrel
teljesen működik nélkülük; ezek az élesítés feltételei.

Állapot: ⬜ nyitott · 🟡 folyamatban · ✅ kész

| # | Tétel | Blokkolja | Állapot |
|---|---|---|---|
| 1 | **Számlatükör jóváhagyása könyvelővel** — a spec 14.2 táblája és a leképzések átnézése | `LEDGER_AUTHORITATIVE=true` | ⬜ |
| 2 | **Stripe fiók + éles kulcsok**, a HUF összegkezelési szabály ellenőrzése a hatályos doksiban | `PAYMENTS_LIVE=true` | ⬜ |
| 3 | **Számlázz.hu agent kulcs**, számlaszám-tartomány, teljesítési dátum konvenció, Agent API mezőnév- és hibakód-ellenőrzés | `INVOICING_LIVE=true` | ⬜ |
| 4 | **Adótanácsadói megerősítés:** OSS-regisztráció, MNB árfolyamválasztás bejelentése, fordított adózás számlaszövege, számlaszöveg-követelmények | M3 élesítés | ⬜ |
| 5 | **MNB árfolyam-szolgáltatás** hívási formájának ellenőrzése | `FX_LIVE=true` | ⬜ |
| 6 | **Adatkezelési tájékoztató** frissítése a spec 21.4 táblája alapján | v1 launch | ⬜ |
| 7 | **Dispute képviseleti folyamat** — ki válaszol, milyen bizonyítékkal, milyen határidőn belül | M2 élesítés | ⬜ |
| 8 | **Visszatérítési politika** — mikor sztornó, mikor helyesbítő, ki hagyja jóvá | M3 élesítés | ⬜ |
| 9 | **PCI SAQ-A önértékelés** kitöltése és évenkénti megújítása | v1 launch | ⬜ |

## Hosszú átfutású folyamatok — M0 alatt indítandók

Ezek hetekbe kerülnek, és nem a kód blokkolja őket. **Az M0 első napján indítsd.**

| Folyamat | Miért most |
|---|---|
| Stripe fiók verifikáció | üzleti dokumentumok, banki adatok, átfutás |
| Számlázz.hu előfizetés + Agent kulcs igénylés | adminisztratív átfutás |
| OSS-regisztráció megbeszélése az adótanácsadóval | jogi átfutás, negyedéves bevallási ciklus |
| MNB árfolyamválasztás bejelentése a NAV felé | adótanácsadói egyeztetés után |
| Könyvelői egyeztetés a számlatükörről | a #1 tétel előfeltétele |
