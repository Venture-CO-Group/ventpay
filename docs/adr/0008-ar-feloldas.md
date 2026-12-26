# ADR 0008 — Ár-feloldás: bruttó/nettó ár és ország-felülírás

**Állapot:** Elfogadva (2026-10-14) — az ország-felülírás (3.–7. pont) megvalósítva az M7.3-ban (`v1.40.0`, 2026-12-25; eltérések: lásd „M7.3 megvalósítás”); a `tax_behavior` (1.–2. pont) megvalósítva az M7.4-ben (`v1.41.0`, 2026-12-25; eltérések és döntések: lásd „M7.4 megvalósítás”). Adótanácsadói megerősítés: D9, HUMAN-QUEUE #131 ✅
**Kapcsolódó:** `docs/plans/ui-v2.md` D9, U7; prompt §2.2, §2.6; spec 7.4, 11.2; ADR 0001 (pénz kerekítése), ADR 0002 (fix devizás katalógus), ADR 0004
**Érinti:** Catalog, Tax, Fx, Subscriptions, Billing, Invoicing

## Kontextus

Ma minden ár nettó (exclusive), és devizánként külön `price` sor van. MNB-fallback csak
`fx_fallback_enabled` mellett működik, `derived=true` jelöléssel tárolva (spec 7.4). Két kérés
jött: bruttó árazás (P6 — a vevő pontosan a kiírt összeget fizeti) és országszintű ár (P4). Az
irányt a tulajdonos jóváhagyta; a megvalósítás az adótanácsadói megerősítésig vár.

## Döntés

**1. `tax_behavior` áronként.** `prices.tax_behavior text NOT NULL DEFAULT 'exclusive'`
CHECK `in ('exclusive','inclusive')`. Az állandó default katalógus-szintű, sorírás nélkül.
Publikált `plan_version` árával együtt ez is megváltoztathatatlan.

**2. Inclusive számítás (Tax).**
- `adó = kerekít(bruttó × kulcs / (1 + kulcs))`, egész aritmetikával, float nélkül;
- a kulcs az adókulcs-táblából jön, kódba égetve soha (11. tiltás);
- egyetlen kerekítés, az ADR 0001 szabályával; `nettó = bruttó − adó` kivonással, nem második
  kerekítéssel;
- az exclusive út nem változik;
- a bizonylaton mindig mindhárom érték szerepel: nettó, adó, bruttó;
- kedvezmény-allokáció largest remainder módszerrel.

**3. Ország-felülírás.** Új tábla, `price_country_overrides`. A felülírás pénzneme az alap
`price` pénzneme.

**4. Feloldási sorrend** — Catalog Domain: `PriceResolver::resolve(planVersion, currency, ?country)`
→ `ResolvedPrice` (`Money`, `tax_behavior`, `source`, `override_id`, `fx_rate_id`, `country`):
1. Van explicit ár a kért devizában, megerősített az ország, és van rá felülírás → a
   felülírás összege.
2. Van explicit ár a kért devizában → annak összege.
3. Nincs ár a devizában, és `fx_fallback_enabled` → MNB-származtatás az alapdeviza árából,
   tárolva, `derived=true` (spec 7.4). Származtatott árra felülírás nem vonatkozik.
4. Különben `PriceNotAvailable`.

**5. Az ország.** A számlázási cím országa, **ugyanazzal a bizonyítéklogikával, mint az adó**
(spec 11.2). A Tax Domain Query-je (`ConfirmedCustomerCountry`) országot ad vissza, ha legalább
két egymásnak nem ellentmondó bizonyíték alátámasztja; egyébként `null`. `null` esetén nincs
felülírás, hanem a deviza-ár érvényes — nem „a legvalószínűbb ország". Ez kizárja, hogy egy
hamis címmel olcsóbb árat lehessen kapni.

**6. Rögzítés.** A `subscription_items` eltárolja:
- a feloldott összeget,
- a `price_source`-t (`override` / `currency` / `fx_derived`),
- a `price_override_id`-t és a `price_country`-t,
- a `tax_behavior`-t,
- az `fx_rate_id`-t.

A futó előfizetés ára a megújításig rögzített (spec 7.4). Újrafeloldás csak ott történik, ahol a
mai motor is újraáraz; országváltozás vagy árfolyammozgás önmagában soha nem változtat árat.

**7. Egy kalkulátor.** A `preview` végpont ugyanazt a `PriceResolver`-t és `TaxEngine`-t
hívja, mint a valós számlázás.

**Tesztek:**
- property-based: `nettó + adó = bruttó` bitre; inclusive árnál a fizetett összeg bármely
  táblakulcsnál pontosan a kiírt bruttó; 0%-nál `nettó = bruttó`; az allokált részek összege
  egyenlő az egésszel;
- aranyminta: új fixture-ök az inclusive útra. **A meglévő exclusive fixture-ök érintetlenek**
  (14. tiltás).

## Modulhatárok

- **Catalog:** `tax_behavior`, `price_country_overrides`, `PriceResolver` (Domain).
- **Tax:** az inclusive számítás és a `ConfirmedCustomerCountry` Query.
- **Fx:** konverzió, `fx_rate_id`-vel.
- **Subscriptions:** a rögzítés. **Billing:** a sorok számítása.
- **Invoicing:** a Számlázz.hu adapter a kiszámolt hármast küldi, saját adó-logikája nincs.
- **Admin:** U7 katalógus-varázsló, M7.

## Adatmodell

- **`price_country_overrides`** (tenant-scoped, módfüggetlen — katalógus, ADR 0004):
  - `id`, `tenant_id`, `price_id`, `country char(2)` (ISO 3166-1 alpha-2, nagybetűs CHECK),
    `amount_minor bigint` CHECK `>= 0`, `created_by_sub`, `created_at`;
  - `unique (tenant_id, price_id, country)`; FK `(tenant_id, price_id)` → `prices`;
  - csak a draft `plan_version` áraihoz szerkeszthető.
- **`prices`:** + `tax_behavior`.
- **`subscription_items`:** + a 6. pont mezői (additív, nullable a meglévő soroknál, ahol a
  `currency` a forrás).
- Audit: a katalógus-változás a meglévő katalógus-audit útján megy.

## Integrációk

Új horizontális szolgáltatás nincs. A Számlázz.hu a nettó/adó/bruttó hármast kapja.

## Következmények

- Az ügyfél az inclusive árnál pontosan a kiírt összeget fizeti; a merchant nettó bevétele
  országonként eltér (OSS).
- Az ország-felülírás csak megerősített országra érvényes, ezért a checkout korai pontján,
  kevés bizonyítékkal a deviza-ár érvényes.

## Kockázatok

- **Fordított adózás bruttó árnál** (B2B, EU): nem egyértelmű, hogy a vevő a teljes bruttót
  fizeti-e nettóként, vagy az ár csökken.
- **Kerekítési szint** (soronként vagy bizonylatonként): eltérés a Számlázz.hu
  újraszámolásától. Aranymintával kell ellenőrizni.
- **A bizonyíték hiánya a checkoutkor** hátrányos lehet a valódi helyi vevőnek.

## Nyitott kérdések (a tulajdonos dönti el, adótanácsadóval — HUMAN-QUEUE #131)

1. Fordított adózás és OSS bruttó árnál: mit fizet a vevő, és mi a számla szövege?
2. Kerekítési szint inclusive árnál: sor vagy bizonylat?
3. Engedélyezett-e felülírás lépcsős vagy mért áron? (Javaslat: csak fix egységáron.)
4. Ha az ország a checkout után válik megerősítetté, alkalmazzuk-e a felülírást a következő
   megújításkor?

## Mérlegelt alternatívák

- **Geo-IP árazás:** nyers IP-t igényelne (12. tiltás), és könnyen kijátszható. Elvetve.
- **Országonként külön `price` sor:** szétfeszítené a katalógust. A felülírás-tábla mellett a
  deviza-ár marad az alap.
- **Kérésenkénti FX-újraszámolás:** a spec 7.4 kifejezetten tiltja. Elvetve.

## M7.3 megvalósítás (2026-12-25) — eltérések az ADR szövegétől

- **Rögzítés a fázison.** A `price_country` a `subscription_phases`-en él, nem a `subscription_items`-en (6. pont): a
  számlázás és az arányosítás fázisokból számol. Az összeg, a forrás és a felülírás azonosítója nem tárolódik — a
  megjelentetett verzió felülírásai befagynak, tehát az újrafeloldás bitre ugyanazt adja.
- **Újrarögzítés fázis-nyitáskor**: létrehozás, azonnali és ütemezett váltás. Létszámváltás örököl; sima megújítás nem
  áraz újra (a 4. nyitott kérdésre: a felülírás a következő fázis-nyitáskor lép életbe).
- **Mód-független tábla** (nincs `livemode`), mint a katalógus többi táblája (ADR 0004). A tábla `updated_at`-ot is
  kapott (a `set` idempotens upsert).
- **Csak fix összegű modell** (flat, per_unit, package) — a 3. nyitott kérdés javaslata szerint; az adatbázis is megtagadja.
- **Feloldási sorrend 3. lépcsője (MNB-fallback)**: az M7.3-ban nem épült meg; a tulajdonos 2026-12-26-i döntése
  (HUMAN-QUEUE #178 (e)) nyomán megépült (`v1.48.0`), lásd az „MNB-fallback megvalósítása" szakaszt.
- **`PriceResolver::resolve(planVersionId, currency, interval, intervalCount, ?country)`** a ténylegesen megvalósult
  szignatúra (a számlázás intervallum szerint is keres), `ResolvedPrice` = ár (a felülírt összeggel) + forrás +
  felülírás-azonosító + ország.

## M7.4 megvalósítás (2026-12-25) — eltérések az ADR szövegétől, és a két nyitott kérdés

Az adótanácsadói megerősítés (D9, HUMAN-QUEUE #131) megvan; a tulajdonos 2026-12-25-én is megerősítette.

- **Migráció egy lépésben, backfill nélkül.** `prices.tax_behavior text NOT NULL DEFAULT 'exclusive'` — PG 11+ alatt
  metaadat-művelet, nincs újraírás és nincs backfill (a nem-superuser tulajdonos FORCE RLS alatt üres táblát látna, a
  backfillje csendben nem csinálna semmit). A CHECK `NOT VALID` marad (a minta: `subscription_phases.price_country`).
  A megjelentetett verzió ára a meglévő triggerrel együtt befagy. Új: `billing_document_lines.gross_amount_minor`
  (nullable; csak a bruttó árazású soron), CHECK: `amount + tax = gross`.
- **Egy kalkulátor.** A `TaxEngine` a `TaxContext`-ben kap egy nettó részt (`amount`) és egy bruttó részt
  (`grossAmount`): a nettóra ráteszi az adót, a bruttóból kivonja (`InclusiveTax::within`), **mindegyiket egy-egy
  kerekítéssel** (fél felfelé, egész számokon, bázisponttal; hitelesítő soron a nullától elfelé, tükörszerűen).
  A `DocumentTax` a két csoport adóját külön-külön, largest remainder módszerrel osztja a soraikra. Tisztán nettó
  bizonylaton ez bitre a régi számítás; tisztán bruttón: `nettó = bruttó − adó` kivonással, nem második kerekítéssel.
  Ugyanezen megy át a számlázó futás (előre és utólag), az arányosítás, a váltás-előnézet, a `previewNext` és a
  függő (adó nélküli) bizonylat későbbi értékelése.
- **Vegyes bizonylat** (nettó árú csomagról bruttóra váltás: a jóváírás és a terhelés más viselkedésű): a bizonylat nettója
  `N + G − T_g`, adója `T_n + T_g`, végösszege `N + G + T_n` (N: a nettó sorok összege, G: a bruttó soroké; `T_n` a nettóra
  ráadott, `T_g` a bruttóból kivont adó). Minden összegnek egy kerekítése van.
- **A sor a bizonylaton a NETTÓT mondja**, a bruttó mellette (`gross_amount_minor`): egy bruttó soron az adó eldöntése után
  `quantity = 1`, `unit = amount = nettó` (az `amount = unit × quantity` CHECK miatt; a darabszám a hivatkozott
  csomagváltás-sorokhoz hasonlóan elvész a bizonylaton, a megrendelés a fázison megvan). A bizonylat fejléce
  mindig nettó + adó = végösszeg; az előnézet sora is a nettót és az adót mutatja.
- **Az 1. nyitott kérdés (fordított adózás, OSS bruttó árnál):** a konzervatív olvasat — a vevő soha nem fizet többet a kiírt
  összegnél. Nulla kulcsnál (fordított adózás, tárgyi hatályon kívüli) az adó 0, a nettó = a bruttó, a vevő a kiírt összeget fizeti.
  A másik olvasat (az ár a nettóra csökken) NINCS megépítve; tulajdonosi döntés (HUMAN-QUEUE #179 (c)).
- **A 2. nyitott kérdés (kerekítési szint):** bizonylat-szint, ahogy a meglévő nettó út (`LineTax`): egy kerekítés a
  csoport egészén, a sorok largest remainder szerinti osztása. A Számlázz.hu a fejléc nettó/adó/bruttó hármasát kapja.
- **Nem épült:** token-csomag bruttó ára (a csomag ára mindig nettó), merchant-szintű (Connect) bruttó ár.

## MNB-fallback megvalósítása (2026-12-26, `v1.48.0`) — eltérések az ADR szövegétől

A 3. lépcső bérlőnként kapcsolható (`tenant_settings.fx_fallback_enabled`, alap: false). Részletes konzervatív döntések:
HUMAN-QUEUE #178 (e1–e11).

- **Rögzítés a fázison, az összeggel együtt.** A 6. pont `fx_rate_id`-ját a fázis négy oszlopa váltja ki
  (`price_source`, `price_amount_minor`, `price_fx_rate_ids`, `price_fx_quote_date`): az árfolyam mozog, így az
  összeg maga tárolódik, a hivatkozott `fx_rates` sorokkal. A feloldó a fázis `FxPricePin`-jét kapja, és nem kér árfolyamot.
- **Az árfolyam napja** a budapesti mai nap, az Fx modul szabályával; a kerekítés az Fx meglévő egyszeri fél-felfelé
  kerekítése. Csak fix összegű modell; a 0-ra kerekedő ár nem eladható.
- **`derived=true`** helyett `price_source = 'fx_derived'` (a `PriceSource` felsorolás értéke).

