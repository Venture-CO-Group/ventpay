# Átadás a ventSSO-nak — ami a ventPay UI v2-höz kell tőle (2026-10-14)

**Miért:** a ventPay UI v2 három képessége (friss MFA a nagy összegű műveletekhez, tagkezelés írása,
az utolsó `owner` védelme) identitás-funkció, ezért a ventSSO-é (8. tiltás: a ventPay nem építi
újra). Amíg a ventSSO nem szállítja, a ventPay fail-closed / read-only marad — kerülőút nincs.

**Mi van készen a ventPay oldalán:** ADR 0005 és 0006 (elfogadva, 2026-10-14); a `VentSsoOidc` ma az
aláírást, az `iss`, `aud`, `azp`, `exp` claimet és a nonce-t ellenőrzi.

## 1. Step-up — friss MFA (HUMAN-QUEUE #125, ADR 0005)

| Igény | Részlet |
|---|---|
| `max_age` / `prompt=login` | tiszteletben tartása: `max_age=0` mellett **valódi, friss** második faktor |
| `acr_values` | a kért `acr` kiadása az ID tokenben (a ventPay `ventpay.identity.step_up.acr`) |
| `auth_time` claim | az ID tokenben, a friss hitelesítés időpontjával |
| `amr` claim | az ID tokenben; MFA esetén legalább egy MFA-érték (`ventpay.identity.step_up.mfa_amr` lista) |

- A „megjegyzett eszköz" MFA **nem adhat** `amr: mfa`-t friss második faktor nélkül `max_age=0` mellett.
- A ventPay küszöb felett 5 percnél (`auth_time`) régebbi hitelesítést elutasít; hiányzó `amr` vagy
  `auth_time` esetén fail-closed (`step_up_unavailable`).
- Amíg ez nincs meg, a 100 000 Ft feletti visszatérítés nem indítható (nyitott kérdés: vészút — ADR 0005).

## 2. Tagkezelő API szolgáltatás-hitelesítéssel (HUMAN-QUEUE #126, ADR 0006)

- A ventPay szolgáltatásként (gépi hitelesítés, nem felhasználói token) hívja a tagság-kezelést:
  meghívás, szerepkör-módosítás, deaktiválás — `Idempotency-Key` fogadásával.
- Célpont: az `organizations/{org}/members` vagy a `ventpay` kliens szerepkör-hozzárendelése —
  **a ventSSO dönti el, melyik a helyes** (ADR 0006 nyitott kérdés 1).
- A válasz a művelet eredményét adja vissza; a ventPay tükre ebből frissül, nem a saját kérésből.
- Ötszintű ventPay-szerepkörkészlet: `owner`, `admin`, `finance`, `support`, `readonly`.

## 3. Az utolsó `owner` védelme (ADR 0006)

- A ventSSO **megtagadja** annak az `owner` szerepkörnek az eltávolítását vagy lefokozását, aki után
  egy szervezetben nulla `owner` maradna — a saját admin felületén és az API-n is.
- Ok: a ventSSO admin felülete megkerüli a ventPay-t, így a ventPay ezt maga nem tudja kikényszeríteni.
- A ventPay a számolást a ventSSO élő válaszából végzi és a saját oldalán is tiltja — ez
  védelem a mélységben, nem helyettesítés.

## Ellenőrzés

1. `max_age=0` + `acr_values` kéréssel az ID token tartalmaz `auth_time`-ot és `amr`-t; megjegyzett
   eszközről is friss faktort kér.
2. A szolgáltatás-hitelesített tag-API ismételt hívása ugyanazzal az `Idempotency-Key`-jel nem duplikál.
3. Az utolsó `owner` eltávolítása/lefokozása hibával tér vissza, mindkét úton.
