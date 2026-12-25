# ADR 0013 — Meilisearch kereső-index

**Állapot:** Elfogadva a csomaggal (M7.1, 2026-12-25) — a bekapcsolás a tulajdonos döntése (szerver-kapacitás, D8)
**Kapcsolódó:** ADR 0010 (admin kereső; a „Meilisearch (M7 BACKLOG)" feltételei), ADR 0004 (livemode), ADR 0002; `docs/plans/ui-v2.md` D4, D8; HUMAN-QUEUE #115, #132
**Érinti:** Customers, Payments (két új outbox-esemény), Platform (outbox), deploy

## Kontextus

Az ADR 0010 a Postgres-keresőt választotta, és négy feltételhez kötötte a Meilisearch-et: az index az
RLS-en **kívül** él, ezért a tenant- és mód-szűrést index-szinten kell kikényszeríteni; a szinkron az
outboxon át megy; a `forget-customer` és az offboard az indexből is töröl; a memóriaigény fedezett.
Ez az ADR azt rögzíti, hogyan teljesül ez, és mi marad Postgresben.

## Döntés

### Hatókör

Az **ügyfél**-találatok jönnek a Meilisearch-ből (név, e-mail, külső azonosító, a kártya utolsó négy
számjegye). A fizetés, a bizonylat és a fiskális bizonylat keresése pontos egyezés (azonosító, bizonylatszám,
gateway-referencia), amit egy index nem gyorsít — marad Postgresben. A pontos UUID-keresés is.

### Driver-választás

`SEARCH_DRIVER=postgres|meilisearch` (`ventpay.search.driver`), alap: `postgres`. A Meilisearch akkor válaszol,
ha a driver `meilisearch` **és** a `MEILISEARCH_HOST` és `MEILISEARCH_KEY` is be van állítva; bármi más —
nincs host, nincs kulcs, nem érhető el, időtúllépés — a Postgres-kereső válaszol. Ez **nem éles kapcsoló**
(nem pénzmozgás, nem külső írás), ezért a CLAUDE.md 6. fejezetének listájába nem kerül; kódból billenteni
ettől függetlenül tilos. A teljes tesztkészlet nulla hitelesítő adattal fut.

### Izoláció: egy index tenantonként és módonként, plusz kötelező szűrő, plusz RLS-visszaolvasás

Az index neve `<prefix>-customers-<tenant uuid>-<test|live>`. Három, egymástól független védvonal:

1. **Külön index** minden tenant és mód párra. A nevet a szerver építi a kötött `TenantContext`-ből; a
   keresőnek nincs olyan paramétere, amellyel másik indexet lehetne megnevezni. Egy elvétett szűrő
   itt sem keverhet, mert a másik tenant dokumentuma nincs ebben az indexben.
2. **Kötelező, szerveroldali szűrő** (`tenant_id = "…"`, `livemode = …`) minden keresésen, és minden
   dokumentum viseli a saját tenantját és módját. A találatot az adapter még egyszer ellenőrzi.
3. **RLS-visszaolvasás.** Az index csak *azonosítót* ad; a megjelenített név és e-mail egy RLS-kötött
   lekérdezésből jön (`customers`, `forgotten_at is null`). Ami az indexből tévedésből idegen tenantról
   vagy a másik módból érkezne, itt kiesik — az RLS-határ nem függ az indexről.

**Miért nem tenant token (aláírt keresési szabályok).** A token olyan kliensnek jó, amely maga hív
Meilisearch-et. Itt egyedül a szerver hív, és ugyanaz a szerver építené a tokent, amely a kérést is építi:
ugyanannyi bizalom, több mozgó alkatrész (kulcs-rotáció, lejárat). Ha a keresés valaha böngészőből közvetlenül
menne, a token kötelező — de akkor a kulcs is más ADR.

**Miért nem egyetlen index szűrővel.** Ott egy elfelejtett szűrő az összes tenant összes ügyfelét adná.
A külön index költsége kevés index (tenantok × 2), amit a Meilisearch bír, és a lemondás is olcsó: egy
index törlése.

A kulcs a master key: kizárólag az `env`-ből, a szerveren `set-secret.sh MEILISEARCH_KEY` (terminálból olvas,
argv-ben és logban nincs). Repóban nincs.

### Indexelés: outbox → saját sor

Új outbox-események (csak azonosítóval, a webhook-listán **nem** szerepelnek): `customer.created`,
`customer.forgotten`, `payment_method.stored`, `payment_method.detached`. A `CustomersServiceProvider`
listenere — csak ha az index `enabled()` — a `SyncCustomerSearchDocument` jobot sorba állítja a **`search`**
soron (soha nem a `payments`-en; saját `ventpay-search` supervisor, a `worker-io`-ban).

A job **nem az eseményt olvassa, hanem az ügyfél mai állapotát**: ezért az ismétlés, a késés és a
sorrendcsere ugyanarra a dokumentumra fut ki, és a „törölt" ugyanaz az út, mint a „módosult": nincs
dokumentum → eltávolítás. Újrapróbálkozás: 6 kísérlet, növekvő várakozás; a hibás job a `failed()` ágon
csak azonosítót és kivételosztályt logol.

### Mi kerülhet az indexbe

A `CustomerSearchDocument` az egyetlen hely, és az alakja a védelem: `id`, `tenant_id`, `livemode`, `name`,
`email`, `external_ref`, és a még le nem választott kártyák **márkája és utolsó négy számjegye**. Nincs mező
PAN-nak, lejáratnak, tokennek vagy kártyaországnak; a négyjegyű értéket a konstruktor pontosan négy
számjegyre ellenőrzi. A kártyára csak a négy számjegy kereshető, és szűrőként (`card_last_fours = "4242"`),
nem szövegként. Egy Luhn-érvényes, 13–19 jegyű beírt kifejezés **el sem hagyja a rendszert**: üres találatot kap.
A `q` nem kerül logba és kivételüzenetbe.

### Törlés (GDPR)

A `ForgetCustomer` → `customer.forgotten` → a job eltávolítja a dokumentumot. A hatás az outbox-relay
ütemétől és a sortól függ (percek), de **a kereső ebben az ablakban sem mutatja**: a visszaolvasás a
`forgotten_at`-ot nézi. Az offboard minden ügyfelet ugyanezen az úton felejt el, így a tenant indexe kiürül
(maga az üres index megmarad; `ventpay:reindex-search` után is üres).

### Újraindexelés

`ventpay:reindex-search [--tenant=ID] [--mode=test|live]`: tenantonként és módonként upsertel mindent
Postgresből, majd törli, ami az indexben van és Postgresben nincs. Idempotens, az indexet soha nem üríti ki
előbb, az alkalmazás-kapcsolaton (RLS alatt) fut. Az első feltöltés és a helyreállítás eszköze.

### Mentés és helyreállítás

Az index **származtatott adat**: a forrás a Postgres, amelynek mentése már megvan. Elvesztett vagy régi
index = `ventpay:reindex-search`. A Meilisearch saját mentése (dump/snapshot) ezért nem szükséges; a
kötet (`ventpay-meili`) csak azt szolgálja, hogy egy újraindítás ne jelentsen újraépítést.

### Deploy

A `meilisearch` szolgáltatás a `deploy/compose.data.yml`-ben, a `search` profil mögött él, így alapból nem
indul. A `deploy.sh` csak akkor adja hozzá a profilt, ha a `.env`-ben `SEARCH_DRIVER=meilisearch`. Üres
master key mellett (`MEILI_ENV=production`) a szolgáltatás nem indul el — zárt hibával. Nem publikál portot, 512 MB
memóriakorlát, a `data` hálón `meilisearch:7700`.

Bekapcsolás sorrendje (tulajdonosi lépés): szerver-átméretezés (D8, #115) → `set-secret.sh MEILISEARCH_KEY` →
`SEARCH_DRIVER=meilisearch` a `.env`-ben → `deploy.sh` → `ventpay:reindex-search` az ops konténerben.

## Következmények

- Alapból semmi nem változik: Postgres-kereső, nincs kimenő hívás, nincs új szolgáltatás.
- A Meilisearch kiesése nem a keresés kiesése: a kereső Postgresre esik vissza (figyelmeztetés a logban, a
  kifejezés nélkül).
- A Meilisearch-találatok a Postgresétől eltérhetnek: elgépelés-tűrés a névre, előtag-keresés szavanként.
  Az e-mailre és a külső azonosítóra a tűrés ki van kapcsolva.
- Az indexelés két új outbox-eseményt és két kis írást jelent az ügyfél-/kártyaműveleteknél, a kapcsolótól függetlenül.

## Kockázatok

- **Elavult dokumentum**: az outbox késése. A visszaolvasás a törölt ügyfelet kiszűri; a név régi lehet (az is
  a visszaolvasásból jön, tehát a megjelenített érték friss), csak a *találat* lehet régi.
- **Egy index sem szivárog, de a master key mindent lát.** A kulcs védelme a szerveré: csak env, csak
  `set-secret.sh`, a konténer nem publikál portot.
- **Memória**: a becslés 512 MB-ra szól; a tényleges igény a tenantok és ügyfelek számától függ — a D8
  átméretezés előtt nem kapcsolható be.

## Nyitott kérdések (a tulajdonos dönti el)

1. Mikor történik a szerver-átméretezés (D8, #115), és ki kapcsolja be a `SEARCH_DRIVER=meilisearch`-et?
2. Kell-e a fizetések és bizonylatok keresése is az indexben? (Javaslat: nem; pontos egyezés, Postgres elég.)

## Mérlegelt alternatívák

- **Egy index, tenant-szűrővel:** egy elfelejtett szűrő mindent kiad. Elvetve.
- **Tenant token:** lásd fent; csak közvetlen böngésző-hívásnál volna szükséges.
- **Az index adja a címkét is:** a törölt ügyfél neve még az indexben maradhatna a kereső kimenetén. Elvetve —
  a visszaolvasás a megjelenítés egyetlen forrása.
- **`pg_trgm`:** új adatbázis-függőség, részszó-keresés; az ADR 0010 nyitott kérdése, ettől független.
