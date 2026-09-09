# PHASE.md — ventPay élő fázistracker

**Aktuális fázis:** M0 — Alap
**Aktuális packet:** M0.1 — Repo, konténerek, csontváz
**Track:** nincs (M0 kemény blokkoló, egy szálon fut)

---

## Hol tartunk

| Fázis | Állapot | Tag |
|---|---|---|
| M0 — Alap | 🟡 folyamatban | — |
| M1 — Katalógus + előfizetés (Track A) | ⬜ blokkolva M0-n | — |
| M2 — Stripe (Track B) | ⬜ blokkolva M0-n | — |
| M3 — Adó + FX + Számlázz.hu (Track C) | ⬜ blokkolva M0-n | — |
| M4 — Ledger, dunning, entitlement, token | ⬜ | — |
| M5 — Admin UI, reporting, SDK | ⬜ | — |
| M6 — Család-integráció, v2 előkészítés | ⬜ | — |

## Az aktuális fázis Definition of Done-ja

- [ ] `make init` tiszta gépen, nulla titokkal végigfut
- [ ] `make check` zöld
- [ ] a teljes tesztkészlet zöld **üres `.env`-vel is**
- [ ] RLS bizonyítottan zár nyers SQL-re
- [ ] a Money property-based tesztek zöldek
- [ ] a ledger DB-szinten kényszeríti a kiegyenlítettséget és az append-only-t
- [ ] `HUMAN-QUEUE.md` tartalmazza a 9 emberi kaput
- [ ] CI zöld, titok-szkenner zöld
- [ ] `main` zöld, `m0` tag

## Emlékeztető a session elején

Az M0 lezárása előtt **nincs párhuzamos track**. A `--track` argumentum ilyenkor hibát ad.
