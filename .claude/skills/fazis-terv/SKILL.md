---
name: fazis-terv
description: Turns a Venture phase or feature into an approved plan — scope, acceptance criteria, agent sequence and Definition of Done — before any code is written. Use at the start of every phase.
---

# Fázisterv

A cél: **jóváhagyott terv, mielőtt bármi kód születne.** A tulajdonos (Tamás) hagyja jóvá, kötegelve.

## Lépések

### 1. Olvasás (kód nélkül)

- Az app `CLAUDE.md`-je és a `docs/` alatti specifikáció érintett fejezete.
- A `PHASE.md`, ha van — ez mondja meg, hol tartunk.
- Az előző fázis DoD-ja: tényleg teljesült?

### 2. Kérdés, ha kell — 3–5 igen/nem kérdés, egy körben

Csak akkor kérdezz, ha a válasz megváltoztatja a tervet. Kötegelt jóváhagyás a norma: egy üzenetben minden kérdés, ne csepegtetve.

### 3. Terv

```markdown
# Fázis <N> — <név>

## Scope
- Benne van: ...
- NINCS benne (backlogba megy): ...

## Elfogadási kritériumok
1. <megfigyelhető viselkedés, nem implementációs lépés>

## Érintett modulok és fájlok
## Integrációk (melyik ventX szolgáltatás, milyen API-n)
## Agent-sorrend
1. venture-architect  → ADR (ha új modul vagy adatmodell)
2. venture-test       → piros tesztek az elfogadási kritériumokból
3. venture-backend / venture-frontend → implementáció
4. venture-db         → migrációk (ha séma változik)
5. venture-reviewer   → diff review
6. venture-contract-guard → kontraktus-riport
7. venture-security   → csak ha kripto / pénz / auth / PII
8. venture-docs       → spec + mockup + dev guide szinkron

## Definition of Done
- [ ] Minden elfogadási kritériumhoz tartozik zöld teszt
- [ ] aikido + nightvision tiszta
- [ ] coderabbit átment
- [ ] Nincs beégetett titok
- [ ] A spec érintett pontja teljesül
- [ ] main zöld

## Kockázatok
## Becslés (a fázis több nap, nem egy)
```

### 4. Jóváhagyás

Mutasd meg a tervet, és **állj meg.** Ne kezdj implementálni jóváhagyás előtt. Jóváhagyás után írd ki `PHASE.md`-be — ezt a `SessionStart` hook minden munkamenet elején beinjektálja.

## Szabályok

- **A scope szent.** Menet közben felmerülő új ötlet → a terv "Backlog" szakaszába, nem a fázisba.
- Egy fázis több napos. Ne szabdald fel úgy, hogy egy nap alatt kipipálható legyen — akkor nem fázis, hanem task.
- A sorrendet ne cseréld fel: teszt mindig az implementáció előtt, review mindig más kontextusban.
