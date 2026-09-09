# ADR 0002 — Fix per-deviza katalógus, MNB fallbackkel

**Státusz:** elfogadva, felülírható · **Dátum:** 2026-09-09

## Kontextus

Két lehetőség: minden devizára külön, kézzel karbantartott ár, vagy egy alap-ár automatikus
MNB-konverziója.

## Döntés

**A fix per-deviza katalógus az elsődleges.** Az ügyfél kerek, marketingelt árat lát, ami nem
mozog az árfolyammal. Ha egy devizára nincs explicit ár, és a tenanton be van kapcsolva a
`fx_fallback_enabled` (alap: **false**), a rendszer MNB-vel származtat, **eltárolja** az árat,
és nem számol újra kérésenként. Futó előfizetés árát árfolyammozgás soha nem változtatja meg.

## Következmények

- Több katalógus-karbantartás, cserébe kiszámítható ár és kevesebb támogatási teher.
- Az MNB árfolyam továbbra is kell: a HUF ÁFA-átszámításhoz és a ledger normalizálásához.
- Felülírható döntés: ha a devizák száma elszalad, a fallback bekapcsolása egy flag.
