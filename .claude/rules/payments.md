---
paths: ["app/Modules/Payments/**", "app/Modules/Webhooks/**"]
---

# Fizetési szabályok

- **Kártyaadat sehol.** PAN, CVV, lejárat — logban, hibaüzenetben, exportban sem. SAQ-A.
- PSP-specifikus típus vagy mezőnév **kizárólag az adapterben**. A `Domain` nem tud a Stripe-ról.
- Minden kimenő gateway hívás idempotencia-kulcsot visz, ami a **belső művelet** azonosítójából
  származik. Véletlenszám tilos.
- Nem deklarált képesség hívása `UnsupportedCapability` kivétel. A core soha nem feltételez.
- **A webhook payload nem adatforrás.** Aláírás → nyers tárolás → azonnali 200 → aszinkron
  feldolgozás → **visszakérdezés a PSP-hez**. A visszakapott állapot az igaz.
- Fordított sorrendű események: régebbi objektum-verzió nem írhat felül újabbat.
- `authentication_required` MIT esetén **nincs néma retry** — on-session megerősítés kérése.
- `stolen_card` / `fraudulent` esetén **nulla retry**, a fizetési mód azonnal leválasztva.
- **Nyers IP sehol** — csak országkód, a mandátumon és a bizonyítékokon is.
- Refund soha nem haladhatja meg a fizetés összegét.
- `PAYMENTS_LIVE=false` esetén az éles gateway feloldása kivétel.
