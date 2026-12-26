# ADR 0010 — Admin kereső és parancspaletta

**Állapot:** Elfogadva (2026-10-14) — Postgres-kereső most (U3); Meilisearch: M7.1, lásd ADR 0013
**Kapcsolódó:** `docs/plans/ui-v2.md` D4, D8, U1, U3, U5; HUMAN-QUEUE #115, #132; ADR 0002, ADR 0004; v1.3.3 (admin rate limit)
**Érinti:** Admin, Customers, Payments, Billing, Invoicing, Subscriptions

## Kontextus

Az operátornak egyetlen billentyűvel (Cmd/Ctrl+K) kell eljutnia egy ügyfélhez, fizetéshez vagy
bizonylathoz — e-mail-cím, név, a kártya utolsó négy számjegye, bizonylatszám, belső vagy
külső azonosító alapján. A D4 szerint a kereső most Postgres-alapú, a Meilisearch M7. A D8
a Meilisearch-öt a trust boxon a #115 szerver-átméretezéssel együtt hagyta jóvá.

## Döntés

**Végpont:** `POST /admin/search`, JSON törzzsel `{ "q": "…" }`.
- **Azért POST**, hogy az e-mail-cím és a név ne kerüljön URL-be, access logba és
  böngészőelőzménybe. Csak olvas, ezért `Idempotency-Key` nem kell.
- A kérés a kötött tenant és mód (ADR 0004) alatt fut, így az RLS automatikusan szűr: más
  tenant és a másik mód sora nyers SQL-lel sem jön vissza.
- Minden admin szerepkör használhatja (`readonly`+), és pontosan azt látja, amit a
  listaképernyők is mutatnak neki.

**Bemenet-osztályozás** (determinisztikus, minden ág indexelt):
- UUID → pontos azonosító-keresés minden entitástípusban;
- pontosan 4 számjegy → `payment_methods.last4`, az ügyfélhez vezetve;
- `@`-ot tartalmaz → e-mail-prefix;
- egyéb szöveg → név- és e-mail-prefix, `external_ref` pontos egyezés, bizonylatszám és
  fiskális bizonylatszám pontos egyezés, gateway-referencia pontos egyezés.

A gateway-referencia mintáját (például `pi_`) a mag nem ismeri. A Payments Domain Query-je a
tárolt értékkel hasonlít, mintafelismerés nélkül, így a PSP-specifikum az adapterben marad.

**Korlátok:**
- minimum 2 karakter;
- típusonként 5, összesen 25 találat;
- `SET LOCAL statement_timeout = '500ms'` — a `SET LOCAL` csak tranzakción belül hat, ezért a keresés explicit tranzakcióban fut;
- a személyre méretezett admin rate limit (v1.3.3);
- csak prefix-keresés (`text_pattern_ops`), `%x%` soha.

**Adatvédelem:**
- a `q` nem kerül logba és auditba;
- a keresés nem auditált, ugyanúgy, mint a listaképernyő-olvasás;
- a kártya-találat formája: márka, `•••• 4242`, lejárat (D1). PAN soha.

**Parancspaletta:**
- a `VtCommandPalette` (U1) komponens; hiányzó elem esetén jelentés, nem helyi gyártás;
- billentyűzet-első: Cmd/Ctrl+K, nyilak, Enter, Esc; a keresés 200 ms-os debounce-szal, és a
  folyamatban lévő kérés megszakad, ha jön új;
- szekciók: „Ugrás" (navigáció) és „Műveletek" (gyorsműveletek) — mindkettő **szerveroldalon**,
  az `AdminRole` szerint szűrve — valamint „Találatok";
- Enterre a drawer nyílik (`?open=<type>:<id>`, U5);
- a paletta jelzi az aktuális módot (teszt módban borostyán).

**Meilisearch (M7 BACKLOG)** csak akkor jön, ha a következők mind teljesülnek:
1. Az index az RLS-en **kívül** él, ezért a tenant- és mód-szűrést index-szinten kell
   kikényszeríteni: szerveren aláírt tenant tokenek, `tenant_id` és `livemode` szűrőszabállyal.
   Kliens által megadott szűrő soha.
2. A szinkron outboxon át megy.
3. A `forget-customer` és az offboard az indexből is töröl (GDPR).
4. Mentés és helyreállítás tisztázott.
5. A memóriaigény a #115 átméretezéssel fedezett.

## Modulhatárok

- Modulonként egy Domain Query: `Customers\…\SearchCustomers`, `Payments\…\SearchPayments`,
  `Billing\…\SearchDocuments`, `Invoicing\…\SearchFiscalDocuments`. Mindegyik `SearchHit`
  value objectet ad vissza (`type`, `id`, `label`, `sublabel`).
- **Admin Application:** `SearchAggregator` osztályoz, hív és összefésül. Más modul táblájához
  nem nyúl.
- **Admin Http:** a végpont és a paletta-props.

## Adatmodell

Új tábla nincs. Új indexek (`CREATE INDEX CONCURRENTLY`, az ADR 0004 után):
- `customers (tenant_id, livemode, lower(email) text_pattern_ops)`;
- `customers (tenant_id, livemode, lower(name) text_pattern_ops)`;
- `customers (tenant_id, livemode, external_ref)`;
- `payment_methods (tenant_id, livemode, last4)`;
- `billing_documents (tenant_id, livemode, number)`;
- `fiscal_documents (tenant_id, livemode, number)`;
- a gateway-referencia meglévő egyedi indexe, ha a sorrendje illeszkedik; ha nem, módos
  változata.

## Integrációk

Új horizontális szolgáltatás nincs. A Meilisearch a zárt stack része; M7, a #132 szerint.

## Következmények

- A kereső az RLS miatt szerkezetileg nem szivárogtathat tenantok és módok között; ehhez nem
  kell külön szűrő-kód.
- A `%x%` jellegű részszó-keresés nem működik — a nevekre prefix-keresés van.

## Kockázatok

- **Ügyfél-felsorolás e-mail-prefixszel alacsony jogú szerepkörrel:** ugyanannyit lát, mint a
  listaképernyőn; a rate limit kezeli.
- **Lassú lekérdezés nagy tenantnál:** a `statement_timeout` és a típusonkénti limit
  korlátozza.
- **Egy későbbi Meilisearch-index**, amely elfelejti a módszűrőt, keverne. Szerződéses teszt
  kell, negatív kontrollal.

## Nyitott kérdések (a tulajdonos dönti el)

1. Engedélyezed-e a `pg_trgm` bővítményt (új adatbázis-függőség) a részszó-kereséshez?
2. Auditáljuk-e a kereséseket (a lekérdezés szövege nélkül)?
3. Kell-e `owner`-nek tenantokon átívelő keresés? (Javaslat: nem; az aggregátum külön
   útvonal, ahogy az `AdminScope` mondja.)

## Mérlegelt alternatívák

- **Meilisearch most:** a D4 és a D8 M7-re tette; a külön index RLS nélkül többletkockázat.
- **Kliensoldali szűrés:** nem skálázódik, és minden adatot a böngészőbe vinne. Elvetve.
- **GET `?q=`:** PII kerülne az URL-be és a logokba. Elvetve.

---
