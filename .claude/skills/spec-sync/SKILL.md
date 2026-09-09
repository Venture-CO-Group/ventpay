---
name: spec-sync
description: Keeps the Venture deliverable trio in sync — Hungarian spec, HTML mockup, dev guide — and reconciles them with the implemented code. Use at the end of a phase or after a feature lands.
---

# Spec-szinkron

A Venture hármas deliverable **együtt mozog**: magyar mesterspecifikáció, interaktív HTML mockup, fejlesztői útmutató. Appon belül egyik sem erősebb a másiknál; appok között a platform-spec (`venture-platform-spec.md`) dönt.

## Mikor fut

- Fázis lezárása előtt.
- Miután egy feature landolt.
- Amikor a kód és a spec ellentmondása kiderül.

## Lépések

1. **Olvasd be mind a hármat**, plusz a fázisban változott kódot.
2. **Drift-lista** — minden pont, ahol a négy forrás (spec / mockup / dev guide / kód) nem egyezik.
3. **Osztályozd:**
   - *Mechanikus* — elgépelés, halott link, elavult útvonal vagy verziószám. Javítsd magadtól.
   - *Tartalmi* — a kód mást csinál, mint amit a spec mond. **Ez döntés, nem javítás.** Vidd a tulajdonos elé: melyik az igazság?
4. A jóváhagyott változtatást **mind a három dokumentumban** vezesd át, egy körben. Egy helyen javítani újratermeli a driftet.
5. A mockupot a `/mockup-verify` hurokkal ellenőrizd újra, ha képernyő változott.

## Riport formátum

```
## Drift-riport — <app>, <fázis>
| # | Téma | Spec | Mockup | Dev guide | Kód | Javaslat |
|---|------|------|--------|-----------|-----|----------|

### Magamtól javítottam
### Döntést igényel
### Nem implementált spec-pont (marad, jelölve)
```

## Szabályok

- **A specet ne írd át csendben a kódhoz.** A spec döntési napló; a kód lehet a hibás fél.
- Nem implementált spec-pontot ne törölj — jelöld `(nem implementált)`-nak.
- Ne találj ki döntést. Ha a spec hallgat, az nyitott kérdés.
- Új dokumentumot ne hozz létre kérés nélkül.
