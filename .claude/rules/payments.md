---
paths: ["app/Modules/Payments/**", "app/Modules/Webhooks/**"]
---

# Fizetési szabályok

- **Kártyaadat sehol.** PAN, CVV — logban, hibaüzenetben, exportban sem. SAQ-A. A lejárati hó/év
  (tulajdonosi döntés, 2026-10-14, UI v2 D1) csak a PSP visszakérdezett objektumából, a márka és az
  utolsó négy számjegy mellett tárolható; a bejövő webhook-payloadból redaktáljuk, és logba,
  hibaüzenetbe, auditba, a kimenő eseményekbe nem kerül.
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
