# ADR 0002 — A materializált egyenlegek és a row level security

**Állapot:** elfogadva (M0.5) · **Dátum:** 2026-09-11 · **Érinti:** Ledger, Reporting, Admin

## Kontextus

Az M0.5 packet 5. pontja `ledger_balances` materializált nézetet ír elő frissítő jobbal. A
tenant-izolációt ebben a rendszerben adatbázis szinten, RLS-sel kényszerítjük ki: minden
tenant-scoped táblán `ENABLE` + `FORCE ROW LEVEL SECURITY` és `tenant_isolation` policy van.

Egy tény ezt a képet elrontja: **a PostgreSQL a materializált nézetre nem alkalmaz row level
security-t.** A mögötte lévő tábla policyje a nézet *frissítésekor* számít, a nézet *olvasásakor*
nem. Egy `ledger_balances` matview tehát, amire az alkalmazás role `SELECT` jogot kap, minden
tenant egyenlegét kiadja — miközben a `journal_lines` policy sértetlenül a helyén van, és minden
szerkezeti ellenőrzés zöld.

A másik oldal ugyanennek a szimmetrikus párja: a frissítés minden tenant sorát olvassa, és a
tulajdonosként fut — akit a `FORCE ROW LEVEL SECURITY` **nem** hagy ki a policy alól. Egy nem
superuser tulajdonosnál (menedzselt adatbázis) a frissítés nulla sort látna, és csendben olyan
snapshotot írna, amiben minden egyenleg nulla. Nem hiba, nem üres nézet: rossz számok, magabiztosan.

## Döntés

**A matview owner-only, és az alkalmazás egy nézeten keresztül olvassa.**

- `ledger_balances_snapshot` a materializált nézet. Az alkalmazás role-nak **semmilyen** joga nincs
  rajta, tehát nincs mit elfelejteni: a szivárgás nem policy kérdése, hanem grant-é, és az nincs
  megadva.
- `ledger_balances` egy `security_barrier` nézet a snapshot fölött, ami ugyanarra a
  session-változóra szűr, mint a policyk (`ventpay.tenant_id`). A `security_barrier` azért kell,
  hogy a tervező ne tolhasson egy hívó által megadott, szivárgó függvényt a tenant-szűrés alá.
- Kötés nélkül a nézet **egy sort sem** ad — nem „minden sort". A `nullif(...)::uuid` NULL-t ad,
  és a NULL-lal való egyenlőség egy sorra sem igaz.

**A journal_lines kap egy explicit, csak olvasó policyt a tulajdonosnak** (`ledger_snapshot_refresh`,
`using (true)`). Ez nem gyengíti a határt: a határ az alkalmazás role, és azt nem érinti. A
tulajdonos a séma birtokosa, tehát a policyt bármikor át tudná írni — ezért itt nem jogot adunk,
hanem **determinisztikussá** tesszük a frissítést menedzselt adatbázison is.

**A frissítés a tulajdonos birtokolta SECURITY DEFINER függvényen át fut** (`refresh_ledger_balances_snapshot(boolean)`,
2026-12-11, HUMAN-QUEUE #11). Az eredeti döntés a parancsot a tulajdonos kapcsolatára tette; élesben viszont a
scheduler az alkalmazás role-jaként fut, a tulajdonos jelszava csak az ops konténerben van, így 2026-10-14 óta minden
ütemezett frissítés elbukott. A függvény: rögzített `search_path` (`pg_catalog, public, pg_temp`), csak egy boolean
argumentum, válaszként csak a frissítés ideje (sor, darabszám, tenant nem jut vissza), `EXECUTE` csak az alkalmazás
role-jának, blokkoló frissítés csak a tulajdonosnak, egyszerre egy frissítés (advisory lock), `lock_timeout`.
**A függvény a frissítés előtt ellenőrzi, hogy a tulajdonos minden tenantot lát** (az RLS rá nem vonatkozik, vagy a
fenti policy `using (true)`-val érvényes rá); ha nem, kivételt dob, és nem frissít — különben a riportok kiürülnének.

**A hivatalos egyenleg továbbra is a tételek összegzése.** `Ledger::balance()` a `journal_lines`-t
összegzi, és ez nem változik; a snapshot a riportok másolata. Minden sor viszi a saját
`refreshed_at`-jét, tehát az elavultság adat, nem feltevés. A `LedgerBalances::isProvisional()`
akkor is igazat ad, ha a snapshot még nem épült fel.

## Következmények

- Szerződéses teszt: **egyetlen olvasható matview sem** lehet az app role számára, és minden
  olyan olvasható nézetnek, ami *bármilyen láncon* scoped táblából származik, a
  session-változóra kell szűrnie. A fedés a függőségi láncot járja be (`pg_depend`/`pg_rewrite`),
  nem a `tenant_id` oszlopnevet: egy tenantok fölött összegző riportnézet oszlopnév nélkül is
  szivárogtat.
- Szerződéses teszt: egyetlen permissive policy sem adhat az app role-nak szűrés nélküli
  hozzáférést egy scoped táblához (`using (true)` VAGY-ként adódna a `tenant_isolation` mellé).
- Mindhárom őr **negatív kontrollal** fut: a teszt maga hozza létre a sértést (olvasható matview,
  szűretlen nézet, nyitott policy), elvárja a bukást, majd eldobja. Egy őr, ami sosem mondott
  nemet, nem őr — egy elgépelt `relkind` csendben, üres listával lenne zöld.
- A `CONCURRENTLY` frissítéshez unique index kell a snapshoton; ezért a
  `(tenant_id, account_code, currency)` hármas egyedi. Blokkoló frissítés csak opcióból.
- A `CONCURRENTLY` nem futhat tranzakcióban, és várakozik a nézeten lévő olvasási zárakra. Ezért
  ezek a tesztek nem `RefreshDatabase`-szel futnak, hanem commitolnak és utána takarítanak
  (`Tests\Concerns\CommitsToDatabase`).
- Az M4 ledger-leképzés ugyanezt a snapshotot használhatja; a leképzés maga továbbra is a
  `LedgerPoster`-en megy át.

## Amit ez a döntés nem fed le

Dev és CI környezetben az owner (`ventpay`) **superuser és BYPASSRLS**, tehát a frissítés mindig
az „RLS rám nem vonatkozik" ágon megy át, és a `ledger_snapshot_refresh` policy ága — vagyis épp
az a helyzet, amiért ez a policy létezik — **futásidőben nincs tesztelve**. *(2026-12-11: a CI „migrate with data as a non-superuser
owner" jobja mostantól két tenant tételével lefuttatja a frissítést az alkalmazás role-jával, és negatív kontrollként
szűkített policy mellett elvárja az elutasítást.)* A parancs
`row_security_active('journal_lines')`-t kérdez, tehát a viselkedés helyes lesz, de az éles
role-topológiát telepítéskor ellenőrizni kell: ki futtatja a migrációt, ki a frissítést, és
superuser-e ott az owner. `HUMAN-QUEUE.md` hordozza.
