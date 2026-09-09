---
name: teszt-elobb
description: The mandatory Venture implementation loop — red test, small implementation step, green, review. Use for every code change in a Venture repo.
---

# Teszt előbb

Ez a Venture kötelező implementációs hurka. Nem stílus kérdése: enélkül a többi kapu is értéktelen.

## A hurok

```
1. PIROS      venture-test megírja az elfogadási kritériumból a bukó tesztet
              → futtasd le, és nézd meg, hogy A JÓ OKBÓL bukik
2. KIS LÉPÉS  venture-backend / venture-frontend a legkisebb szeletet írja meg,
              ami egy tesztet zöldre vált
3. ZÖLD       teljes tesztfutás
4. ISMÉTELD   amíg minden kritérium zöld
5. REVIEW     venture-reviewer + venture-contract-guard — MÁS kontextusban
6. KAPU       /pr-kapu
```

## Miért a "jó okból bukik"

Egy elgépeléstől bukó teszt nem bizonyít semmit. Mielőtt implementálsz, olvasd el a hibaüzenetet: a hiányzó *viselkedésre* panaszkodik, vagy hiányzó importra? Ha az utóbbi, előbb a tesztet javítsd.

## Amit soha

- **Soha ne gyengíts tesztet azért, hogy zöld legyen.** Ha a teszt rossz, mondd ki és állj meg — ez döntés, nem javítás.
- Soha ne törölj vagy skippelj tesztet a zöld érdekében.
- Soha ne írj implementációt és tesztet ugyanabban a lépésben.
- Soha ne jelentsd késznek pirossal vagy skippelt teszttel.

## Kivételek

Tiszta formázás, kommentjavítás, dokumentáció: nem kell teszt. Minden más igen — beleértve a "csak egy config" és a "csak egy rename" változtatásokat is, ha viselkedést érintenek.

## Gyors parancsok

```bash
composer test                 # teljes Pest suite
./vendor/bin/pest --filter=X  # egy teszt
./vendor/bin/pint             # formázás
npm run typecheck             # vue-tsc, a type hiba is piros teszt
npm run e2e                   # Playwright flow-k
```
