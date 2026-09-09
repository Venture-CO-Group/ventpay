# ADR 0001 — A ventPay orchestrátor, nem fizetési szolgáltató

**Státusz:** elfogadva · **Dátum:** 2026-09-09

## Kontextus

A család minden SaaS-a fizetést és számlázást igényel. Két út volt: minden app saját
integrációt épít, vagy egyetlen szolgáltatás birtokolja a képességet.

## Döntés

Egyetlen szolgáltatás, ami **orchestrátorként** működik: a pénz a merchant saját PSP-fiókjába
folyik, a ventPay nem tart pénzt, kártyaadatot nem lát (SAQ-A), fiskális sorszámot nem oszt.
A ventPay a **jelentést** adja hozzá: előfizetés-életciklus, adómeghatározás, dunning,
entitlement, kettős könyvvitel.

## Következmények

- v1-ben nincs KYC és nincs payout — ezek a facilitator mód (v2) részei.
- A séma, a ledger és a KYC modul **már most** feltételezi a v2-t, hogy az ne migráció legyen.
- A `billing_document` és a `fiscal_document` szigorúan elkülönül.
