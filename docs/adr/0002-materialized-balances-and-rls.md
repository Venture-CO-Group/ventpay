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

**A frissítő parancs a frissítés előtt ellenőrzi, hogy a kapcsolat minden tenantot lát** (a role
superuser vagy BYPASSRLS, vagy a táblán nincs FORCE, vagy a fenti policy erre a role-ra érvényes).
Ha nem, leáll, és nem frissít. Ez az a hiba, ami különben néma: rossz kapcsolaton futó
`ventpay:refresh-ledger-balances` kiürítené a riportokat.

**A hivatalos egyenleg továbbra is a tételek összegzése.** `Ledger::balance()` a `journal_lines`-t
összegzi, és ez nem változik; a snapshot a riportok másolata. Minden sor viszi a saját
`refreshed_at`-jét, tehát az elavultság adat, nem feltevés. A `LedgerBalances::isProvisional()`
akkor is igazat ad, ha a snapshot még nem épült fel.

## Következmények

- Szerződéses teszt: **egyetlen olvasható matview sem** lehet az app role számára, és minden
  `tenant_id` oszlopú, olvasható nézetnek a session-változóra kell szűrnie. Mindkettő
  telepített sértéssel bizonyítva.
- Szerződéses teszt: egyetlen permissive policy sem adhat az app role-nak szűrés nélküli
  hozzáférést egy scoped táblához (`using (true)` VAGY-ként adódna a `tenant_isolation` mellé).
- A `CONCURRENTLY` frissítéshez unique index kell a snapshoton; ezért a
  `(tenant_id, account_code, currency)` hármas egyedi. Blokkoló frissítés csak opcióból.
- A `CONCURRENTLY` nem futhat tranzakcióban, és várakozik a nézeten lévő olvasási zárakra. Ezért
  ezek a tesztek nem `RefreshDatabase`-szel futnak, hanem commitolnak és utána takarítanak
  (`Tests\Concerns\CommitsToDatabase`).
- Az M4 ledger-leképzés ugyanezt a snapshotot használhatja; a leképzés maga továbbra is a
  `LedgerPoster`-en megy át.
