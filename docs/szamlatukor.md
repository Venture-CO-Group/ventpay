# ventPay — Számlatükör és könyvelési leképzés

**Kapcsolódó:** `docs/ventpay-specifikacio.md` 14. fejezet · `HUMAN-QUEUE.md` #1, #33, #37, #41, #70
**Forrás a kódban:** `database/migrations/2026_09_10_130000_create_ledger_accounts_table.php` ·
`config/ventpay.php` (`ledger.mappings`) · `app/Modules/Ledger/Domain/{LedgerMapper,HufNormalisation}.php` ·
`app/Modules/Ledger/Infrastructure/LedgerPoster.php` · `tests/Golden/fixtures/`

> **Emberi kapu.** A `LEDGER_AUTHORITATIVE` kapcsoló addig marad `false`, amíg egy könyvelő át
> nem nézte ezt a tükröt és a leképzéseket (HUMAN-QUEUE #1). Ez a dokumentum **nem helyettesíti**
> azt az átnézést — azt írja le, hogy a kód MA mit csinál, bitre egyezően a `tests/Golden/`
> aranyminta-fixture-ökkel. A `Számlaosztály`-oszlop **javaslat a könyvelőnek**, nem szakmai
> állásfoglalás.

---

## 1. A számlatükör

A `ledger_accounts` tábla tartalma (`database/migrations/2026_09_10_130000_create_ledger_accounts_table.php:26`).
`type` a `LedgerAccountType` enumra (`app/Modules/Ledger/Domain/LedgerAccountType.php:11`) van
DB CHECK-kel kötve (`ledger_accounts_type_known`).

| Kód | Név | Típus | `active` | Javasolt számlaosztály (nem szakvélemény) |
|---|---|---|---|---|
| 1100 | PSP követelés | eszköz | igen | 3. Pénzeszközök / követelések |
| 1200 | Vevőkövetelés | eszköz | igen | 3. Követelések |
| 1300 | Bankszámla | eszköz | **nem** (v2) | 3. Pénzeszközök |
| 2100 | Fizetendő ÁFA | kötelezettség | igen | 4. Rövid lejáratú kötelezettségek (ÁFA elszámolás) |
| 2200 | Halasztott bevétel | kötelezettség | igen, **de nem könyvel rá semmi** | 4. |
| 2300 | Token-kötelezettség | kötelezettség | igen | 4. |
| 2400 | Visszatérítési kötelezettség | kötelezettség | igen | 4. |
| 2500 | Merchant tartozás | kötelezettség | **nem** (v2) | 4. |
| 4100 | Előfizetési bevétel | bevétel | igen | 9. Értékesítés nettó árbevétele |
| 4200 | Token bevétel | bevétel | igen | 9. |
| 4300 | Egyszeri díj bevétel | bevétel | igen, **de nem könyvel rá semmi** | 9. |
| 4800 | Árfolyamnyereség | bevétel | igen — realizált és átértékelési különbözet (ADR 0011) | 9. (97. Pénzügyi műveletek bevételei) |
| 4900 | Egyéb bevétel | bevétel | igen — leírt követelés megtérülése (#91) | 9. (96. Egyéb bevételek) |
| 5100 | PSP díj | ráfordítás | igen | 8. Egyéb szolgáltatások |
| 5200 | Chargeback díj | ráfordítás | igen | 8. |
| 5300 | Árfolyam-különbözet | ráfordítás | igen, **de ma a behajthatatlan leírás könyvel rá, nem árfolyam** | 8. (átnevezés kérdéses, ld. 4. pont) |
| 5400 | Árfolyamveszteség | ráfordítás | igen — realizált és átértékelési különbözet (ADR 0011) | 8. (87. Pénzügyi műveletek ráfordításai) |

`active=false` csak az 1300 és 2500 kódra van beállítva
(`create_ledger_accounts_table.php:63`) — ez a séma szerint létező, de a v2 facilitátor módig
használaton kívüli számla (`ADR 0001`).

**Fontos eltérés a spec 14.2 táblájától:** a specifikáció "ráfordítás / bevétel" típust ad az
5300-nak; a séma egyetlen, rögzített típust enged (`LedgerAccountType`), itt `expense`. Ez nem
akadálya annak, hogy a számlát jóváírják — egy ráfordítás-számlát jóváírni (ellentételezésként)
számvitelileg rendben van —, csak a "típus" oszlop a riportban mindig `expense` lesz.

---

## 2. Esemény → könyvelési tétel

Forrás: `config/ventpay.php` (`'ledger' => ['mappings' => …]`), a `LedgerMapper::map()`
(`app/Modules/Ledger/Domain/LedgerMapper.php:40`) által értelmezve. A táblázat a mappingek
**bitre egyező** leképzése; a pontos összegek a `tests/Golden/fixtures/*.json` fájlokban vannak
rögzítve és ott is ellenőrizve (`tests/Golden/LedgerScenarioTest.php`).

| Esemény | Leírás | Sorok (számla — oldal — összeg-szerep) | Golden fixture |
|---|---|---|---|
| `billing_document.finalized` | Bizonylat véglegesítve | 1200 D `total` · 4100 K `net` · 2100 K `tax` | `01-subscription-huf.json` |
| `billing_document.credited` | Helyesbítő (jóváírás) | 4100 D `net` · 2100 D `tax` · 1200 K `receivable_relief` · 2400 K `refund_due` | `12`, `13` |
| `billing_document.uncollectible` | Behajthatatlan leírás | 5300 D `net` · 1200 K `net` | `10`, `14`, `15`, `29` |
| `billing_document.voided` | Érvénytelenítés (csak a még álló rész) | 4100 D `outstanding_net` · 2100 D `outstanding_tax` · 1200 K `outstanding` | `16`, `17`, `18` |
| `billing_document.vat_reversed` | ÁFA-visszafordítás behajthatatlanon | 2100 D `tax` · 1200 K `tax` | `14-vat-reversed.json` |
| `payment.succeeded` | Fizetés befolyt (bruttó, díj nélkül) | 1100 D `amount` · 1200 K `amount` | `01`, `02` |
| `payment.refunded` | Visszatérítés kiment | 2400 D `amount` · 1100 K `amount` | `05`, `06` |
| `payment.refund_reversed` | A visszatérítés visszajött (HUMAN-QUEUE #37) | 1100 D `amount` · 2400 K `amount` | `26`, `27-refund-reversed-fx.json` |
| `payment.received_on_closed_document` | Pénz void vagy teljesen helyesbített bizonylatra (#85) | 1100 D `amount` · 2400 K `amount` | `32-money-on-voided-document.json` |
| `billing_document.credit_applied` | Vevői jóváírás (visszajött visszatérítés) kiegyenlít (#93 b) | 2400 D `amount` · 1200 K `amount` | `33` |
| `billing_document.recovered` | Leírt követelés megtérülése (#91) | 1100 D `amount` · 4900 K `recovered_net` · 2100 K `restored_tax` · 1200 K `receivable_tax` · 2400 K `excess` | `34`, `35` |
| *(nem esemény)* realizált különbözet | Devizás 1200/2400 pozíció csökkenése, FIFO (ADR 0011) | HUF-tétel: 1200 D / 4800 K vagy 5400 D / 1200 K; 2400 D / 4800 K vagy 5400 D / 2400 K | `36` |
| `psp_fee.observed`‡ | PSP díja, amikor ismertté válik | 5100 D `fee` · 1100 K `fee` | `01`, `02`, `30`, `31` |
| `dispute.lost` | Elveszített chargeback | 1200 D `amount` · 1100 K `amount` | `07-dispute-lost.json` |
| `dispute.fee_charged`‡ | Chargeback díj | 5200 D `fee` · 1100 K `fee` | `07-dispute-lost.json` |
| `token_package.purchased` | Token-csomag vásárlás (egycélú utalvány, M6.4b) | 1200 D `total` · 2300 K `net` · 2100 K `tax` | `08`, `19` |
| `token_package.credited` | Token-csomag jóváírás | 2300 D `net` · 2100 D `tax` · 1200 K `receivable_relief` · 2400 K `refund_due` | `21`, `25`, `41` (EUR) |
| `token_package.voided` | Fizetetlen token-bizonylat érvénytelenítése | 2300 D `outstanding_net` · 2100 D `outstanding_tax` · 1200 K `outstanding` | `22-token-voided.json` |
| `tokens.consumed` | Token elhasználva | 2300 D `amount` · 4200 K `amount` | `08`, `20`, `24`, `40` (EUR) |
| `tokens.expired` | Token lejárt | 2300 D `amount` · 4200 K `amount` | `09-token-expiry.json`, `40` (EUR) |

**Eurós token-csomag (M6.14, HUMAN-QUEUE #188, könyvelői megerősítésre vár):** a felhasználás és a lejárat a vásárlás
könyvelt forintértékén szabadul fel, új átváltás nélkül. Részletek: ADR 0011, 2. pont.

‡ **Termelő (HUMAN-QUEUE #96 c, 2026-09-29; #97 a/b: döntés 2026-10-01, megvalósítás 2026-10-02):** mindkét eseményt a Payments
adja ki a Stripe `balance_transaction` díjából, visszakérdezéssel és determinisztikus
(`FeeEvent::idFor`, uuid5) azonosítóval. A díj a **saját pénznemében** könyvel — ha az eltér a
terhelésétől vagy a vitáétól (pl. EUR terhelés, HUF egyenleg), külön, saját devizájú tételként,
átváltás nélkül (`31-psp-fee-own-currency.json`). Egy nem egész forintos HUF-díjat a Stripe-adapter
a határon **egyszer**, félnél felfelé kerekít egész forintra; a domain fillért nem lát
(`30-psp-fee-huf-rounded.json`). A megnyert vitánál visszaadott díj (#97 c) még nincs beolvasva.

Egy esemény, aminek **nincs** bejegyzése a `ledger.mappings`-ban, nem könyvelési esemény —
a `LedgerMapper::map()` `null`-t ad vissza, és a legtöbb domain esemény ilyen (`LedgerMapper.php:37`).
Egy olyan esemény, aminek VAN bejegyzése, de nem leképezhető (ismeretlen `amount`-szerep,
kiegyenlítetlen tétel, hiányzó `currency`), **hangosan** áll meg: `UnmappedLedgerEvent`
(`app/Modules/Ledger/Domain/UnmappedLedgerEvent.php`).

### 2.1 `dispute.opened` és `dispute.won` — nem könyvelési esemény

Fontos, hogy ezek **hiányoznak** a fenti táblából, szándékosan: a `dispute.opened` csak
audit- és értesítési esemény (`DatabasePayments.php:1473` — `outbox->record('dispute.opened', …)`),
és a `dispute.won` sem könyvel semmit — nincs mit visszafordítani, mert csak a `lost` mozgatta ki
a pénzt a PSP-egyenlegből. Részletesen: `docs/vita-kepviseleti-eljaras.md`.

### 2.2 Token-dokumentumok — „másutt könyvelve” (`ledger_scope`)

Egy token-csomag bizonylata a `billing_document.*` életciklusán megy át (véglegesítés,
helyesbítés, érvénytelenítés), de **nem** a `billing_document` mappingjei szerint könyvel: az
esemény `ledger_scope: token_package` mezőt visz, és a `billing_document.finalized` /
`.credited` / `.voided` mappingjeinek `skip_scopes` listája ezt névvel kilépteti
(`LedgerMapper::isBookedElsewhere()`, `LedgerMapper.php:135`). Helyette a `token_package.*`
sorok könyvelnek (lásd a 2. táblában), a bevétel (4100) helyén a kötelezettséggel (2300).
Egy `ledger_scope` érték, ami **nincs** a `skip_scopes`-ban felsorolva, hangos hibát dob
(`UnmappedLedgerEvent::unhandledScope`) — nem csendes átcsúszást a szokásos könyvelésre.

**Golden fixture, ami ezt bizonyítja:** `23-token-finalized-not-booked.json`.

### 2.3 Late entry / lezárt hónap (`booked_late_from`)

Owner-döntés 2026-09-28 (HUMAN-QUEUE #70/a), megépült 2026-09-29
(`app/Modules/Ledger/Infrastructure/LedgerPoster.php:141`, `intoAnOpenMonth()`):

- Egy domain esemény, ami egy már **lezárt** hónapba tartozna (`accounting_periods` tábla),
  **nem** utasítódik el csendben és nem is a saját hónapjába könyvel: az **első nyitott**
  hónap első napjára kerül (a bérlő időzónájában), és a `journal_entries.booked_late_from`
  oszlop megőrzi az eredeti pillanatot (`2026_10_26_100000_a_late_journal_entry_says_when_it_happened.php:23`).
  „Első nyitott” a legutolsó zárás UTÁNI hónap, nem csupán a saját hónapja — egy sosem zárt
  március a nem-visszamenő szabály miatt sem kaphat utólagos tételt, ha április már zárva van.
- Ezzel szemben egy **hívó vagy ember által** dátumozott tétel (`LedgerPoster::post()` és
  `postManual()`, lásd 2.4) egyszerűen **elutasított**, nem mozgatott — a különbség szándékos:
  a relay-t nem szabad megállítani egy visszamenőleges eseményen, egy embert viszont igen.
- A konverzió (FX) az **eredeti** pillanat árfolyamán marad, sosem a könyvelés napjáén — ezt a
  rációt a kód kommentje mondja ki (`PostLedgerEntries.php:147-150`), a tényleges hívás
  `conversionMoment($event, $moment)` (`PostLedgerEntries.php:155`), a metódus definíciója
  `PostLedgerEntries.php:192`.
- Egy bizonylat **helyesbítője vagy érvénytelenítése** nem könyvel, amíg a bizonylat
  véglegesítése maga nincs lekönyvelve (`AwaitingEarlierEvent`, `PostLedgerEntries.php:129`) — a
  relay újrapróbálja, ahelyett hogy negatív követelést könyvelne egy nem létező tételre.

### 2.4 Ellentételezés csak ellentételező tétellel (5. tiltás)

`journal_entries`/`journal_lines`-on csak `select`/`insert` grant van az alkalmazás-role-nak
(`TenantPolicy::apply('journal_entries', ['select', 'insert'])` és ugyanez a `journal_lines`-ra,
`create_journal_tables.php:135-136`), UPDATE/DELETE nincs. Emellett egy trigger is fedezi a
lehetőséget, hogy egy cascade megkerülje a hiányzó grantot: `journal_lines_no_delete`, a
mögötte álló SQL-függvény a `ventpay_refuse_journal_removal()` (`create_journal_tables.php:267`,
a becsomagoló PHP-metódus `createRemovalGuard()` — `create_journal_tables.php:264`). Egy
helyesbítés `reverses_entry_id` hivatkozással új tételt ír (`LedgerPoster::reversal()`,
`LedgerPoster.php:305`); egy tétel legfeljebb egyszer sztornózható (`journal_entries_one_reversal`
unique index, `create_journal_tables.php:76`).

A lezárt hónapot két belépési pont a saját ellenőrzésével is védi: a rendszer által
indított `LedgerPoster::post()` (`LedgerPoster.php:51`) és a kézi, négyszemes
`LedgerPoster::postManual()` (`LedgerPoster.php:245`) egyaránt lezárt hónapot vizsgál könyvelés
előtt — mindkettő a `refuseAClosedMonth()`-ot hívja (`LedgerPoster.php:56` és `:262`), aminek
definíciója `LedgerPoster.php:164`.

### 2.5 FX (MNB) és a forint-oszlop

- Az árfolyam forrása az MNB (`app/Modules/Fx/Infrastructure/MnbRateProvider.php`); a napi
  betöltés és a hibatűrés a specifikáció 7. fejezetében.
- Minden tételhez **kötelező** forint-egyenérték (`journal_lines.huf_amount_minor`, `NOT NULL`,
  HUF tételen is — ekkor az összeg maga).
- A DB CHECK pontos tartalma (`journal_entries_fx_cited`,
  `2026_09_21_100000_journal_entries_cite_their_source.php:54-56`): `currency = 'HUF' or
  source_event_id is null or fx_rate_id is not null` — vagyis egy **eseményből eredő, nem-HUF**
  tételhez kötelező a `fx_rate_id`. A `fx_quote_date` oszlop **nullable**, a CHECK nem
  kényszeríti — azt kizárólag az alkalmazás tölti ki (`HufNormalisation::apply()` →
  `PostLedgerEntries::handle()`), a séma önmagában nem garantálja a jelenlétét.
- **Egy konverzió, egy tétel.** A `HufNormalisation::apply()` a tétel TELJES összegét váltja át
  egyszer, és largest remainder módszerrel osztja szét a forint-oldalakat soronként
  (`HufNormalisation.php:66`) — soronkénti konverzió helyett, ami HUF-ban kiegyenlítetlen
  könyvet eredményezhetne EUR-ban kiegyenlített mellett.
- Egy **helyesbítő/érvénytelenítő** esemény az **eredeti véglegesítés** árfolyamán vált át, nem a
  saját napján — különben a forint-oszlopon maradvány marad egy meg nem történt teljesítés után
  (HUMAN-QUEUE #70/b, `PostLedgerEntries.php:192`, `conversionMoment()`). A HUMAN-QUEUE #70 sora
  szerint a tétel állapota **„✅ (b: könyvelői megerősítésre)”** — a mechanizmus megépült, a
  könyvelő szakmai megerősítése a `#1` számlatükör-döntéssel együtt még hátravan.

---

## 3. Ismert nyitott pontok (nem hallgatom el, nem javítom a specifikációt)

1. **HUMAN-QUEUE #1 — a számlatükör könyvelői átnézése önmagában is nyitott**, annak ellenére,
   hogy az öt korábbi részletkérdés eldőlt (2026-09-19/20/24). A `LEDGER_AUTHORITATIVE=true`
   ez után billenthető.
2. **Az 5300 „Árfolyam-különbözet” számla elnevezési problémája** (HUMAN-QUEUE #1, 2026-09-24
   bejegyzés): ma **kizárólag** a behajthatatlan követelés leírása könyvel rá
   (`config/ventpay.php:941`), tényleges árfolyam-különbözet soha. A könyvelőre vár a döntés:
   átnevezés (és az árfolyam-különbözet saját számlát kap), vagy új „Behajthatatlan követelés
   leírása” számla — ez utóbbi aranyminta-fixture-váltás (**10, 14, 15 és 29** — mind az 5300-at
   használó fixture, `grep -l 5300 tests/Golden/fixtures/*.json`), külön review-val (14. tiltás).
3. **2200 (Halasztott bevétel) és 4300 (Egyszeri díj bevétel) seedelve, de nem használt.**
   A tulajdonos döntése (HUMAN-QUEUE #1/a): halasztott bevétel **NEM lesz** — a
   `billing_document.finalized` a teljes nettót a kibocsátás napján könyveli 4100-ra, éves
   előfizetésnél is. A token-csomaggal való következetlenség (ami 2300 kötelezettséget kap)
   tudatosan marad: a token egy meg nem szolgált egység, egy kifizetett előfizetési időszak egy
   megkötött szerződés.
4. **Spec 14.3 „Sikeres fizetés (PSP díj 3,20)” táblája egy tételként könyvelné a fizetést és a
   PSP-díjat** — a kód **két** eseményre bontja (`payment.succeeded`, majd külön
   `psp_fee.observed`, amikor a díj ismertté válik). A HUMAN-QUEUE #1/e rögzíti, hogy ez
   szándékos, és **a specifikációt kell módosítani, nem a leképzést** — a díj a fizetés
   pillanatában még nem ismert. A specifikáció szövegének tényleges módosítása a tulajdonos
   döntése; ez a dokumentum csak jelzi az eltérést.
5. **`psp_fee.observed` és `dispute.fee_charged`:** a termelő megépült (#96 c), a nem egész
   forintos HUF-díj és az eltérő devizájú díj könyvelése is (#97 a/b) — lásd a 2. tábla ‡
   lábjegyzetét. Nyitott: a megnyert vitánál visszaadott díj (#97 c), és élő fiókon mérendő, hogy
   a két szél egyáltalán előfordul-e (#21). **Könyvelői kérdés (HUMAN-QUEUE #106):** ha a díj
   más devizában jelenik meg, mint a terhelés, a PSP a bruttót is átváltotta — ezt az átváltást
   semmi nem könyveli, így az 1100 devizánkénti egyenlege szerkezetileg eltér a Stripe valódi
   egyenlegeitől; a kerekítés díjanként legfeljebb ±0,50 Ft maradványt hagy.
6. **Spec 14.5 „napi job”-ja megvan:** `Schedule::command('ventpay:reconcile')->dailyAt('04:10')`
   (`routes/console.php:93`) — ez a pont nem eltérés, csak megerősítés.
