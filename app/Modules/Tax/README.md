# Tax modul

**Felelősség:** lásd `docs/ventpay-specifikacio.md` 11. fejezet.

> Ez a modul **mérnöki keret, nem adótanács.** A szabályok adótanácsadói
> megerősítést igényelnek élesítés előtt — HUMAN-QUEUE #4, #44, #45, #46.

## Határok

- Kifelé csak `Domain/Contracts` interfészen, domain eventen vagy Query objektumon keresztül.
- Más modul `Application` vagy `Infrastructure` névtere **nem importálható**.
- A `Domain` réteg semmit nem importál kifelé.

## Rétegek

```
Http → Application → Domain ← Infrastructure
```

## A modul saját szabályai

- A döntési fa **konfigurációból** jön (`ventpay.tax.decision_tree`), nem kódból.
  Egy szabály módosítása így nem kódváltozás, ami az egyetlen módja, hogy a fenti
  figyelmeztetés ne legyen üres.
- Adókulcs **sehol nincs kódba égetve**. Kulcs hiányában a motor `UndeterminableTax`-szal
  elutasít — nem esik vissza „a szokásosra".
- Ellentmondó bizonyítéknál `manual_review`, soha nem „a legvalószínűbb" ország.
- Bizonyítékban **csak országkód**. Az `Evidence` konstruktora és a DB CHECK is zárja.
- A VIES **kimaradása ≠ érvénytelen**. A kettő összemosása egy kimaradás hosszáig
  minden fordított adózású vevőnek ÁFÁ-t számláz.
- A forintosítás az **Fx** modul dolga. Az adó a bizonylat devizájában dől el, és
  utána váltódik — fordítva két kerekítés lenne ugyanazon az összegen.

## Amit ez a modul soha nem tesz

- e-mailt küld (ventMail) · fájlt tárol (ventVault) · identitást kezel (ventSSO)
- floattal számol pénzt · adókulcsot éget kódba · nyers IP-t tárol
- idempotencia-kulcs nélkül ír állapotot — egy bizonylatra egy döntés áll, és ezt
  a `tax_determinations_one_per_document` részleges unique index tartja be, nem
  a hívó fegyelme

## Amit ez a modul NEM csinál

- Nem állít ki bizonylatot (az `Invoicing`, M3.3).
- Nem dönti el, mikor van teljesítés (az a `Billing`).
- Nem tölti be a kulcsokat: a `tax_rates` tábla feltöltése emberi döntés
  eredménye, forrásmegjelöléssel (#45).
