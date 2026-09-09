# Subscriptions modul

**Felelősség:** lásd `docs/ventpay-specifikacio.md` 5. fejezet.

## Határok

- Kifelé csak `Domain/Contracts` interfészen, domain eventen vagy Query objektumon keresztül.
- Más modul `Application` vagy `Infrastructure` névtere **nem importálható**.
- A `Domain` réteg semmit nem importál kifelé.

## Rétegek

```
Http → Application → Domain ← Infrastructure
```

## Amit ez a modul soha nem tesz

- e-mailt küld (ventMail) · fájlt tárol (ventVault) · identitást kezel (ventSSO)
- floattal számol pénzt
- idempotencia-kulcs nélkül állapotot ír
