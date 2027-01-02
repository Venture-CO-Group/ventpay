# PHASE.md — ventPay élő fázistracker

**Aktuális fázis:** M0–M6 **kész** (`m6` tag) → az M7 maradéka
**Aktuális packet:** nincs nyitott M6-csomag: a zárási kör (#207–#213) és a #206 beolvasztva, kiadás: `v1.55.0`. Leltár: `docs/zaras-m6-m7.md`.
**Következő:** az M7 maradéka (leltár 3. pont); emberi lépések: HUMAN-QUEUE #110, #192, #193.
**Utolsó kiadás:** `v1.57.0` (2027-01-02); az `m6` tag a `v1.55.0` commitján.
**Éles kapcsolók:** `FX_LIVE=true` és `INVOICING_LIVE=true` (2027-01-01), a többi `false`. Éles számla a `PAYMENTS_LIVE`-ig nem készül (#110).
**Az M7-ből kész:** M7.1–M7.8 (az M7.8b is: `v1.49.0`), M7.10–M7.12. Nyitva: az M7.9 maradéka és az utómunkák (leltár 3. pont).

**Track:** nincs (M0 kemény blokkoló, egy szálon fut)

---

## Hol tartunk

| Fázis | Állapot | Tag |
|---|---|---|
| M0 — Alap | ✅ kész | `m0` |
| M1 — Katalógus + előfizetés (Track A) | ✅ kész | `m1` |
| M2 — Stripe (Track B) | ✅ kész | `m2` |
| M3 — Adó + FX + Számlázz.hu (Track C) | ✅ kész | `m3` |
| M4 — Ledger, dunning, entitlement, token | ✅ kész | `m4` |
| M5 — Admin UI, reporting, SDK | ✅ kész (2026-09-29) | `m5` |
| M6 — Család-integráció, v2 előkészítés | ✅ kész (2027-01-01) | `m6` |
| M7 — UI v2 folytatás | 🟡 M7.1–M7.8, M7.10–M7.12 kész; M7.9 maradéka nyitva | — |

## Kiadások 1.46–1.56 (2026-12-26 – 2027-01-01)

| Verzió | Tartalom | HUMAN-QUEUE |
|---|---|---|
| `v1.56.0` | a ventSuite jogot ad az egyes appokra | #194 |
| `v1.55.1` | a ventCookie-csomagok korlátai | — |
| `v1.55.0` | M6 zárás: eurós token-csomag, árfolyam a devizás számlán, termékhez kötött kliens; termékre szűkített jogosultság | #188–#193 |
| `v1.54.0` | a ventHub katalógusa (32 csomag, köztük a ventStudio 29/49/59), termékenként egy előfizetés | — |
| `v1.53.0` | M7.11 devizánkénti kimutatások; `/health` családi formátumban | #187 |
| `v1.52.0` | M7.10 könyvelési riport | #186 |
| `v1.51.0` | M7.12 várható payout-dátum | #185 |
| `v1.49.0` | **M7.8b** connector-titkok az adminból, KMS-pecséttel | #183 |
| `v1.48.0` | MNB-fallback ár bérlőnként | #178 (e) |
| `v1.47.0` | csak olvasó társ-kliens | #184 |
| `v1.46.0` | `period_total` az előnézetben | — |
| `v1.45.1` | link-változók a ventMail `t:variables`-ben | — |

Az 1.50.0 szám kimaradt. Részletek: `CHANGELOG.md`.

## v1.45.0 — M7.8a: a connector-titok KMS infrastruktúrája (2026-12-26)

- **Felület, titok-tábla és élő kapcsoló nincs.** Könyvtár vagy gyűrű nélkül a `NullSecretSealer` van kötve; a teljes tesztkészlet nulla hitelesítő adattal és könyvtár nélkül is fut.
- **Függőségek (tulajdonosi jóváhagyás, 2026-12-26):** `venture/crypto-core`, `venture/kms` (ideiglenesen a PR #6 commitjára pinnelve, a címke után `^0.3.0`; a `scripts/release-pins.php` addig megállítja a `v*` kiadást), `ext-ffi`.
- **Kriptó:** SealedSecret v2, per-tenant HKDF-KEK, `test`/`live` az AAD-ban és a KEK-infóban; saját primitív nincs (`NoRawCryptoTest`).
- **Üzemeltetés:** `set-secret.sh --generate <kid>`, append-only gyűrű; `ventpay:secrets:rewrap` / `kek-status` az `ops`-ból, tenantonkénti GUC-cal a FORCE RLS miatt.
- Következik: M7.8b. Döntések és nyitott kérdések: HUMAN-QUEUE #183.

## v1.43.0 — M7.2: Reverb valós idejű értesítések (2026-12-25)

- **Opcionális:** `BROADCAST_CONNECTION` alapértéke `null` — Reverb nélkül az értesítési központ lekérdezéssel megy, mint eddig; a teljes
  tesztkészlet nulla hitelesítő adattal fut. Nincs új élő kapcsoló, kódból semmi nem billen.
- **Csatorna:** `private-ventpay.admin.{tenant}.{test|live}` — bérlőnként ÉS módonként; a teszt módú riasztás nem megy az éles csatornára, és fordítva.
- **Hitelesítés:** `POST /admin/broadcasting/auth` a meglévő ventSSO admin sessionre (`admin.session:readonly`), és csak a session saját bérlőjének és
  módjának csatornáját írja alá; idegen bérlő / másik mód / nem-privát / hibás név: 403.
- **Tartalom:** csak azonosító + fajta + idő; a szöveget a képernyő a saját katalógusából adja, a viewer nyelvén. Nincs PAN, titok, e-mail, nyers payload, összeg.
- **Frontend:** `VtToast`-sor, azonnal frissülő olvasatlan számláló, a dashboard dunning/FX adatainak újraolvasása és élő riasztás-sáv; saját, függőség nélküli Pusher-protokoll kliens.
- **Prod (opcionális, kikapcsolva):** `reverb` szolgáltatás a `realtime` profilon, `/app` útvonal a web rétegben. Bekapcsolás: tulajdonosi döntés (D8), #181.
- Döntések és nyitott kérdések: HUMAN-QUEUE #181.

## v1.42.0 — M7.1: a Meilisearch ügyfél-index (2026-12-25)

- **Alapból Postgres.** `SEARCH_DRIVER=postgres|meilisearch` (`ventpay.search.driver`); a Meilisearch csak akkor válaszol, ha
  választott ÉS van host és kulcs — különben, vagy ha nem érhető el, a Postgres-kereső. Nem éles kapcsoló, nincs a CLAUDE.md
  6. listájában; nulla hitelesítő adattal fut minden teszt.
- **Izoláció (ADR 0013):** index tenantonként és módonként (a nevet a szerver építi a kötött kontextusból) + kötelező
  szerveroldali szűrő + RLS-visszaolvasás (az index csak azonosítót ad, a megjelenítés a Postgresből jön; a törölt ügyfél azonnal
  eltűnik). Negatív kontroll: a szűrést figyelmen kívül hagyó index mellett sincs idegen találat.
- **Indexelő:** outbox-esemény (`customer.created`/`forgotten`, `payment_method.stored`/`detached`) → `SyncCustomerSearchDocument`
  a `search` soron (`ventpay-search`, `worker-io`), állapot-alapú, idempotens. `ventpay:reindex-search` idempotens.
- **Kártya:** csak márka + pontosan négy számjegy, szűrőként; lejárat, szám, token nincs; a Luhn-érvényes beírt szám nem hagyja el a rendszert.
- **Deploy:** profilhoz kötött `meilisearch` szolgáltatás a `compose.data.yml`-ben (alapból nem indul); a bekapcsolás tulajdonosi lépés (#180).

## v1.41.0 — M7.4: az ár `tax_behavior` (bruttó/nettó) (2026-12-25)

- **Előfeltétel (D9, #131):** az adótanácsadói megerősítés megvan (tulajdonos, 2026-12-12 és újra 2026-12-25) — rögzítve: #179.
- **Adat:** `prices.tax_behavior` (`exclusive` alap | `inclusive`), `NOT NULL DEFAULT 'exclusive'`, egyetlen metaadat-lépés,
  backfill nélkül (a nem-superuser tulajdonos FORCE RLS alatt üres táblát látna); `billing_document_lines.gross_amount_minor`.
- **Egy kalkulátor:** `adó = kerekít(bruttó × kulcs / (1 + kulcs))`, egész aritmetikával, EGY kerekítéssel, `nettó = bruttó − adó`;
  a nettó és a bruttó sorok adója külön-külön egy kerekítés, a soronkénti osztás largest remainder; a kulcs az adókulcs-táblából.
  Számlázó futás (előre/utólag), arányosítás, váltás-előnézet, `previewNext` és a függő bizonylat utólagos értékelése ugyanazon megy.
- **Felülírás:** az alapár viselkedését örökli; az adó sosem kerül rá kétszer.
- **Varázsló:** bruttó/nettó választó áranként (szerver-validált) és országonkénti nettó/adó/bruttó táblázat (backend számolja, formázza).
- **/v1 (additív):** `tax_behavior` az áron és az arányosítási soron; OpenAPI + SDK-típusok.
- **Aranyminták (új, külön review-ra):** `tests/Golden/fixtures/39-gross-priced-document.json`, `tests/Golden/billing/gross-priced-document.json`.
- Döntések és nyitott kérdések: HUMAN-QUEUE #179 (fordított adózás bruttó árnál: a tulajdonos dönt).

## v1.40.0 — M7.3: országszintű ár-felülírás (2026-12-25)

- **Előfeltétel (D9, #131):** az adótanácsadói megerősítés megvan (tulajdonos, 2026-12-12 és újra 2026-12-25).
- **Egy ár-feloldó:** `PriceResolver` (Catalog Domain): ország-felülírás → deviza ár → (MNB-fallback: `v1.48.0`-tól,
  bérlőnként, `fx_fallback_enabled`) → `PriceNotAvailable`. A számlázó futás (előre és utólag), az arányosítás és a
  váltás-előnézet mind ezen át árazza a fázist; nincs második út.
- **Rögzítés:** az ország a FÁZISON (`subscription_phases.price_country`) rögzül, amikor a fázis nyílik (létrehozás,
  azonnali és ütemezett váltás); létszámváltás örökli; sima megújítás és bizonyíték-mozgás nem áraz újra.
- **Ország:** `Tax\ConfirmedCustomerCountry` — legalább két, egymásnak nem ellentmondó bizonyíték (ugyanaz a gyűjtő, mint az
  adóé: `CustomerEvidence`); különben nincs felülírás.
- **Adat:** `price_country_overrides` (mód-független katalógus-tábla, bérlő-RLS, a verzióval befagyó trigger); csak fix
  összegű modellre (flat, per_unit, package).
- **Varázsló:** felülírás-lépés az árak lépésén (`…/overrides`, `…/overrides/remove`, kulcsos, szerver-validált).
- Döntések és nyitott kérdések: HUMAN-QUEUE #178. Következik: M7.4 (`tax_behavior`).

## v1.39.0 — M7.7: publikus bizonylatoldal (2026-12-25)

- **/v1 (additív):** `POST /v1/invoices/{invoice}/document-links` (`invoices.write`, Idempotency-Key) → `/p/invoice/{token}`
  (ADR 0007, `kind = document`, **90 nap** a kiadástól — D13 —, visszavonható; az új link a régit visszavonja, a 90 nap
  utáni újrakérés is ez). A DB-ben csak a hash; lejárt/visszavont/ismeretlen link egyformán 404.
- **Oldal** (Blade + tokenes CSS, JS nélkül): kiállító, számlázói sorszám, dátumok, tételek nettó/adó/bruttó, állapot,
  a számlázó saját PDF-je (`/pdf`; ha nincs kiállítva/archiválva: állapot, 409 — nem 500). A vevő adata nincs rajta.
- **Visszavonás:** admin (`POST /admin/documents/{id}/public-link/revoke`, finance), forget-customer, kivezetés.
- **Értesítés:** `ventpay.invoice.document_ready` sablon, `document_url` (ventMail `t:` mező); csak `notify: true`-ra.
- Caddy web-tier naplóredakció `/p/invoice/…`-ra; a trust-box edge tükrözése a tulajdonosé. Döntések: HUMAN-QUEUE #177.

## v1.38.1 — a lezáró végszámla helyesbítői, kézi prune, ventMail `t:` (2026-12-25)

- **Tulajdonosi döntés (#155 (6)):** a lezáró (`settles_deposit`) végszámla után a hátralék-fizetés a végszámla növelő
  helyesbítője, a foglaló (vagy az ilyen hátralék) visszatérítése a végszámla csökkentő helyesbítője, teljes
  visszatérítésnél (helyesbítő nélkül) a sztornója — az előlegszámlához nem nyúlunk. A meglévő V7b-gépezet: postaláda-sor,
  szülőre várás/öröklés, idempotens nyitás, fagyasztó trigger; a végszámla sorzára sorosítja a döntéseket.
  Pénz: `SettledFinalInvoice` (kimondott bruttó + növelők − csökkentők), property-tesztekkel. Egy új migráció
  (`reversal_check` lazítva, `payment_own_unique`). Új aranyminta külön review-ra: `merchant-final-increase-correction.xml`.
- **#174 (a):** a `ventpay:prune-fiscal` sincs ütemezve — kézi `ops`-futás (`docs/elesitesi-lepesek.md` 6.).
- **ventMail-review (#176):** a `*_url` változók `t:` mezőként mennek (titkosítva, küldés után törölve, vissza nem írva).
- Döntések: 5%/18% most nem (#45); a lemondási szövegek jóváhagyva (#175 (h), #129).

## v1.38.0 — M7.6: hosztolt kártyafrissítő link (2026-12-25)

- **/v1 (additív):** `POST /v1/subscriptions/{id}/card-update-links` → `/p/card/{token}` (ADR 0007, `kind = card_update`,
  72 óra, egyszeri, ügyfélhez és előfizetéshez kötött; az új link a régit visszavonja; a DB-ben csak a hash). Idempotens,
  auditált, PSP-mező nélkül.
- **Hosztolt oldal** (Blade + tokenes CSS, JS és PSP-szkript nélkül): merchant neve, csomag, dunningnál az esedékes összeg;
  a gomb a meglévő hosztolt-checkout képességen át setup módú Stripe Checkoutot nyit a ventPay `/r/` címén keresztül
  (SAQ-A változatlan). A visszatérő oldalakon (`/p/card/done`, `/p/card/canceled`) nincs token.
- **Laphoz kötött megerősítés:** a link csak a saját legutóbbi checkoutjával, a saját világában, a visszakérdezett
  customer egyezésével használódik el, atomikusan; utána `card_update_link.used` → a Dunning újrapróbálást ütemez.
- **Dunning-levél:** új sablonváltozó `card_update_url` (csak a törzsben; a publikált eseményben és a naplóban nincs).
  Küldés: `log + TODO: ventMail`. Forget-customer és offboarding visszavonja a linkeket.
- Konzervatív döntések, edge-redakció, nyitott kérdések: HUMAN-QUEUE #176.

## v1.37.0 — M7.5: lemondási flow mentőajánlattal (2026-12-24)

- **/v1 (additív):** `POST /v1/subscriptions/{id}/cancellation-sessions` → `/p/cancel/{token}` (ADR 0007, `kind =
  cancellation`, 60 perc, egyszeri, az új session a régit visszavonja); `GET …/save-offer`; `POST …/save-offer/accept`
  (kupon-motor, előfizetésenként egyszer); a `/cancel` opcionális `reason_code` / `reason_text`. Idempotens, auditált.
- **Hosztolt oldal** (Blade + tokenes CSS, JS nélkül): egy képernyő, egy űrlap, opcionális ok, legfeljebb egy ajánlat, két
  azonos gomb egymás mellett; a periódus végére mond le; a visszaigazolás kiírja a dátumot. Szöveg: `lang/*/cancel.php`
  (hu elsődleges, en alap, de/fr/it/es/ru), Claude írta (#129).
- **Admin `/admin/retention`** (finance): ajánlat beállítása / kikapcsolása, okonkénti és havi-csomagonkénti statisztika
  (elfogadási arány a backendről), bérlő- és világ-scoped. Szabad szöveg sehol: 730 nap a `reasons`-ben.
- Konzervatív döntések, nyitott kérdések, edge-napló: HUMAN-QUEUE #175.

## v1.36.0 — kedvezményes kulcskódok, megőrzés utáni törlés, mentési pont (2026-12-24)

- **Két magyar kedvezményes kulcs** (V7a-utó, V7b-utó (2), #155 (1)): `tax_rates.code` finomítja a fajtát
  (`reduced_5`, `reduced_18`); a kizárási megkötés a `coalesce(code, kind)` szerint; a `reduced` hivatkozás változatlanul
  a kód nélküli sort olvassa. A merchant adóprofilja a kódot nevezi meg, a bizonylat a sor azonosítóját és bázispontját
  tárolja, a Számlázz.hu `afakulcs` „5" / „18". Betöltés: `ventpay:load-tax-rates --hu-reduced` (kérésre).
- **Megőrzés lejárta** (V7b-utó, #152; tulajdonosi döntés: 10 év): `ventpay:prune-merchant-fiscal` (kézi `ops`-futás, nincs ütemezve — #174; owner
  kapcsolat, alapból próbafutás, `--force`): a `retain_until` után a vevő-pillanatkép és a PDF megy, a váz marad; a
  vendég vevőadat-sora tíz év érintetlenség és bizonylat-igény hiányában megy. Bérlőnként és világonként, a FORCE RLS
  alatt nem superuser tulajdonossal is (tesztelve), számokkal auditálva.
- **Mentési pont fizetésenként** a `ventpay:reconcile-merchant-invoices`-ban (a `v1.35.0` biztonsági review-ja).

## v1.35.0 — „az időpont után" végszámla és az egyeztető söprés (2026-12-24)

- **Végszámla az időpont után** (V7b-utó (1), #152 (a)): `POST /v1/merchant-payments/{id}/final-invoice` a csak
  foglalót fizetett foglaláshoz — levonja az előlegszámlát, a foglaló a teljes ár (`remaining_amount` csak 0), a
  teljesítés napja a `service_date` (alapból a merchant mai napja). A meglévő V7b kiállító úton (postaláda-sor, újrapróbálás,
  `DocumentArchive`, `merchant_invoice.*`, a teszt világ kulcs-őre). 409/422 problémák: a fizetés állapota, az
  előlegszámla léte és sikere, már levont előleg, hátralék-fizetés, bekötetlen számlázó, jövőbeli dátum.
- **Egyeztető söprés** (V7b-utó (9), #155 (3)): óránként a türelmi időn (30 perc) túli, bizonylat nélküli sikeres
  merchant-fizetés ugyanazon az idempotens úton kapja meg a bizonylatát; tenantonként RLS alatt, korlátos köteg és
  olvasás (továbbvitt kurzor), audit, PII nélküli log.
- **Séma:** `merchant_fiscal_documents.settles_deposit` (expand-only); a fizetésenkénti elsődleges-bizonylat index a
  lezáró végszámlát kihagyja. Aranyminta nem változott (a végszámla törzse ugyanaz).

## v1.34.1 — flat/mért ár darabszáma a váltáson (HUMAN-QUEUE #172, 2026-12-24)

- **Hibajavítás:** a `/change` és a `/preview` (és a `changeNow()`, `scheduleChange()`) flat vagy mért cél-árra egynél
  több darabot 422 `quantity-not-applicable`-lel utasít el — ugyanaz a `SeatQuantity` szabály, mint a v1.33.0 útjain;
  az elhagyott darabszám az örököltet jelenti. Helyesbített gyökérok: a flat ár N darabbal a számlán és az
  arányosításban is N-szeres volt (konzisztensen); most nem keletkezhet ilyen sor. Az arányosítás képlete változatlan;
  property-teszt (HUF, EUR) méri, hogy az arányosítás a ténylegesen kiszámlázott összegek arányos része. A régi sorok a
  tulajdonosi döntésig a mostani számlázásukon maradnak.
- **Adatellenőrzés:** `ventpay:list-seat-quantity-mismatches` (csak olvas, azonosítók és darabszám); élesben futtatandó (#172).
- Aranyminta-fixture nem változott; migráció nincs; kapcsoló nem érintett.

## v1.34.0 — az üzemeltetői csapat a ventSSO tagkezelő API-n (2026-12-13)

- **Adapter:** `VentSsoMembershipAdmin` a `MembershipAdmin` Domain szerződés mögött (Identity): lista, meghívás,
  szerepkör (`admin`/`member`), deaktiválás, újraaktiválás a ventSSO `v1.15.0` szolgáltatás-API-ján; `client_credentials`
  token (`members:read`/`members:write`), minden íráson `reason` (zárt kódból) és `on_behalf_of` (a belépett admin
  ventSSO-azonosítója), `Idempotency-Key`. A 404/409/422/429 domain-kivétel (`MembershipRefused`), a nem elérhető
  ventSSO `MembershipAdminUnavailable`; RFC 7807 JSON-nak, hibakód a képernyőnek.
- **Null driver** (`NullMembershipAdmin`), amíg a három env-kulcs nincs beállítva: nulla hitelesítő adattal is feláll és
  lefut a teljes tesztkészlet; a szándék naplózódik, e-mail nélkül.
- **UI:** `/admin/team` (admin, owner), en + hu; nincs helyi felhasználó, a lista a ventSSO-ból jön; az írás auditált
  (`operator_member.*`, zárt okkóddal, szabad szöveg és e-mail nélkül).
- **Nyitott:** a bekötés szerveroldali lépései (HUMAN-QUEUE #173); a bérlői `workspace_members` tükör (BACKLOG M7.9). Tulajdonosi döntés
  (2026-12-13): nincs step-up az `/admin/team` írásain, az audit bérlőnkénti marad.
- Aranyminta-fixture nem változott; migráció nincs; kapcsoló nem érintett.

## v1.33.0 — ventMail sablonkulcs, ventPay-saját linkek, férőhelyszám (2026-12-13)

- **ventMail:** a dunning-értesítés sablonkulcsa `ventpay.dunning.customer_action_required` (ventMail v1.6.3), tárgyat már
  nem küldünk (a sablon tárgya érvényesül); `docs/integration/ventmail-templates.json` + szerződéses teszt. #127 szövege
  helyesbítve. `VENTMAIL_ENABLED` marad `false`.
- **Linkek:** a checkout és a kártyacsere-portál új, additív `hosted_url` mezője a ventPay `/r/{token}` linkje
  (`ActionLinks`, migráció nélkül); a `url` változatlan (gateway-cím), elavultnak jelölve. A checkout-link a gateway-oldal
  lejáratáig él, a portálé `PAYMENTS_PORTAL_LINK_MINUTES` (5). HUMAN-QUEUE #171: az `url` kivezetése tulajdonosi döntés.
- **Férőhelyszám:** checkout `quantity`; `PATCH /v1/subscriptions/{id}` `{quantity}` a meglévő `changeNow()` +
  arányosítással; ár-szabály (`SeatQuantity`); `subscription.changed` `change: quantity` + `quantity` mező;
  OpenAPI + SDK; webhook-consumers 1.8.
- Aranyminta-fixture nem változott; főkönyvi sor nem keletkezik (az arányosítás a számlázási futás dolga).

## Connect V7a — a merchant saját számlázója (`v1.30.0`, 2026-12-12)

- `merchant_invoicer_accounts` (bérlő + világ RLS FORCE): az agent-kulcs csak rejtjelszövegként — Laravel `Encrypter`,
  AES-256-GCM, külön `VENTPAY_MERCHANT_SECRETS_KEY`, a sorhoz és célhoz kötve (#155 (a)); KAT-vektorok.
- `PUT/DELETE /v1/merchants/{id}/invoicer`, `POST …/invoicer/test` (új scope: `merchants.invoicer.write`); az
  `invoicing` blokk valós, `key_hint` + `last_tested_at` bővítéssel.
- `INVOICING_MERCHANT_LIVE` (új kapcsoló, `false`), `verify-deployment` két új ellenőrzése,
  `ventpay:rotate-merchant-secrets`, `set-secret.sh` a kulcsra (felülírás csak rotációval), offboarding-törlés.
- Kiállítás nincs (V7b, #152 után). Eltérések: PLAN „A V7a eltérései".

## Connect V6a — merchantok az adminban, admin-visszatérítés (`v1.29.0`, 2026-12-12)

- `finance`, csak olvasható: `/admin/merchants`, `/admin/merchants/{id}`, `/admin/merchant-payments`,
  `/admin/merchant-payments/{id}`; a U5-keret (mentett nézet, oldalfiók, CSV — auditált); a világválasztó a
  livemode-szűrő. Szolgáltató neve, fiókja, hivatkozása sehol.
- `POST /admin/merchant-payments/{id}/refund`: `AuthorizeSensitiveOperation` (limit, 100 000 Ft fölött step-up, MNB)
  → V4b `MerchantRefunds::refund()`, az admin kulcsa a kérés-kulcs; élő világban `CONNECT_LIVE` nélkül 409.
- Migráció nincs, `/v1` változatlan. Eltérések: PLAN „A V6a eltérései". (A #169 azóta eldőlt: (b), lásd a V6b-t.)

## Connect V6b — a vendég platform-kártyája a merchanton (`v1.32.0`, 2026-12-13)

- **Tulajdonosi döntés (#169 (b)):** a platform-kártya klónozódik a merchant fiókjára és csatolódik a vendég ottani
  ügyfeléhez — csak a merchantra szóló mandátum elfogadása után, a `/m/pay` oldalon (`offer_saved_cards` a linken,
  `POST /m/pay/{token}/card`). Az ár: a merchant a Dashboardról mandátumon kívül is terhelheti. **A kötelező enyhítés
  megépült:** a ventPayen kívüli terhelések észlelése (`merchant_off_platform_charges`, admin-jelzés,
  `merchant.off_platform_charge_detected`; pénztükör és főkönyv nélkül).
- Részleges állapot nincs (a klón az első írás előtt), a csatolás hibája azonnal visszavon; a klón a mandátummal és a merchant
  lekapcsolásakor leválik. Migráció: expand-only. `/v1`: additív. `CONNECT_LIVE` érintetlen.
- Eltérések: PLAN „A V6b terve és eltérései". **Nyitott:** a Stripe-alakok dokumentáció-alapúak a #150-ig; a deploy előtti
  emberi kapuk (#150, #165) változatlanok.

## Connect V7b — merchant-számlák (`v1.31.0`, 2026-12-12)

- `merchant_fiscal_documents` / `merchant_fiscal_buyers`; előleg-/végszámla/számla, sztornó/helyesbítő a #152 döntései
  szerint; kiállítás a merchant-eseményekből a `invoicing` sorról, visszakérdezéssel; `/v1` fiscal-documents, PDF,
  vevőadat-PUT; `merchant_invoice.issued/failed`; söprögető + újranyitás. Főkönyvi tétel nincs.
- A teszt világ őre: csak deklarált teszt-fiók ujjlenyomatú kulccsal állít ki (`INVOICING_MERCHANT_TEST_KEY_FINGERPRINTS`).
- Nyitott: lásd BACKLOG „V7b-utó"; a négy új aranyminta külön review-ra vár.

## Connect V5a — visszatérési originek, hosztolt onboarding (`v1.28.0`, 2026-12-12)

- `tenant_return_urls` (bérlő + világ RLS, `ReturnOrigin` értékobjektum, `ventpay:set-tenant-return-urls`, auditált):
  a merchant-fizetés `success_url`/`cancel_url`-je és a hosztolt onboarding `return_url`-je csak listás originre;
  üres lista = 422 mindkét világban. **Deploy előtt: #165.**
- `mode: hosted` + `return_url` → `hosted_url` (`/m/onboarding/{token}`): egyszeri, 30 perces token; a GET csak mutat
  (WebView-ban a rendszerböngészőt kéri), a POST költi el és adja a komponens oldalát (Vue + `@venture-co-group/ui`, a
  szolgáltató CSP-kivétele csak itt, az adapter originjeivel); `POST /m/onboarding/session` nonce-szal frissít.
- Session `locale` (blob `l`), `docs/connect-embedded-csp.md` (a V5b SDK-nak), Caddy-redakció `/m/onboarding`-ra.
- Telepítve 2026-12-12 (`v1.28.0`); a `vemoa` tesztvilág listája (#165), az `onboard.ventureco.app` (#167) és az edge-redakció (#162) kész.
- Utána: `v1.28.1` — a mandátum napi terhelés-korlátja (#161).
- Következik: V5b (SDK + venture-ui, külön repók), V6.

## Connect V4a — vendégfizetés a merchant fiókján (`v1.27.0`, 2026-12-12)

- Megépült: `POST/GET /v1/merchant-payments`, `GET /v1/merchant-payments/{id}` (új scope-ok: `merchant_payments.read/write`);
  Stripe Checkout a merchant fiókján (direct charge, `Stripe-Account`), a ventPay `/r/{token}` linkje, a kulcs a rekordból
  (`merchant-payment:<id>:checkout:1`), platformdíj 0 (#153); kártyamentés mandátummal (12.3) — a mandátum, a vendég-ügyfél és a
  kártya csak a visszakérdezett megerősítésből; a Connect Checkout-események feldolgozása (feloldás csak a saját, igényelt
  Checkout-azonosítón át, fiók + világ + összeg egyezéssel — B1); `merchant_payment.succeeded/failed` (webhook-consumers 1.3);
  a `--connect` feliratkozás bővült. Főkönyvi tétel nincs.
- Eltérések: PLAN „A V4a eltérései" (a mandátum a fizetőgomb melletti szövegként, ≤ 1200 karakter; `accepted_country` null;
  a visszatérési címek listája a V5-ben). A fixture-ök dokumentációból valók a #150-ig.

## Connect V4b — off-session terhelés, visszatérítés (`v1.27.1`, 2026-12-12)

- Megépült: off-session terhelés a vendég ennél a merchantnál mentett kártyájára, csak a saját mandátumával (cél,
  pénznem, plafon), egy szolgáltatói hívás a rekord kulcsával; SCA → új hosztolt oldal `/r/{token}` mögött
  (`merchant_payment.requires_action`); visszatérítés `merchant_refunds.write` scope-pal (`origin: api/provider`,
  `merchant_payment.refunded`); mentett kártyák listája és törlése (a mandátum visszavonásával); a Connect
  szándék- és visszatérítés-események (B1: csak a tárolt azonosítóinkon át); söprögető (15 perc) és napi egyeztetés.
- Review (reviewer: 2 blokkoló, security: 1 blokkoló + 8 SHOULD, contract: 2 SHOULD) — mind javítva a packetben: a
  rekord a hívás előtt véglegesített és a `/v1` kulcshoz kötött (nincs dupla terhelés/kifizetés összeomlás után),
  ellopott/csalárd kártya azonnal le, emberre váró állapot (`needs_attention_at`), SCA előtt a szándék lemondva,
  visszatérítés-lista, lapozott kártyalista; PLAN 11–20.
- Eltérések: PLAN „A V4b eltérései”. Nyitott: #160 (sandbox-rögzítés), #161 (mandátum-gyakoriság), BACKLOG „V4b-utó”.

## Connect V2a — merchantok (`v1.25.0`, 2026-12-12)

- Megépült: a PSP-szivárgás szerződéses tesztje (`PspNamesDoNotLeakTest`, `psp_leaks()` a válaszokra is); a merchant-domain
  (`merchants`, `merchant_gateway_accounts`, `merchant_onboarding_sessions`, RLS + világ, KYC-oszlop nélkül), az állapotgép
  (`MerchantStatus::of`), a `connect` képesség, a `ConnectGateway` szerződés és a Null Connect driver; `/v1/merchants`
  (létrehozás, lista, lekérés, kapcsolattartási adat) és `/onboarding-sessions` (csak `embedded`, átlátszatlan
  `client_bootstrap`); `CONNECT_LIVE` (alapból `false`; éles világban futásidejű 409, boot-hiba csak `PAYMENTS_LIVE` nélkül,
  `verify-deployment` ellenőrzés). A kérésnapló a merchant-írások törzsét nem tárolja (ADR 0012 14. (g)).
- A V5-be tolva: a `hosted` mód, a `return_url` és a `tenant_return_urls` (a V2a-ban nincs hívója).
- Review: venture-reviewer, venture-security (újra-review: jóváhagyva), venture-contract-guard — minden blokkoló javítva.

## Connect V2b — a merchant-pénz tükre (`v1.25.2`, 2026-12-11)

- Hat új tábla (`merchant_customers`, `merchant_mandates`, `merchant_payment_methods`, `merchant_payments`,
  `merchant_refunds`, `merchant_disputes`), bérlő + világ RLS, világot is nevező összetett FK-k, pénz-invariánsok
  CHECK-kel. Kártyaadat nincs (márka, utolsó négy, lejárat); a mandátum a szöveget és az országkódot őrzi, IP-t nem.
- `PlatformFeeSchedule` (egy kerekítés, lefelé, a terhelésnél szigorúan kisebb) és `PlatformFeeRefund` (largest
  remainder a még vissza nem térített díjon) — property-tesztekkel.
- `MerchantPayments` tükör: állapotgép, idempotens visszatérítés és vita a szolgáltatói hivatkozásra, a visszajött
  visszatérítés visszanyit; minden írás auditált, élesben `CONNECT_LIVE` nélkül 409.
- Aranyminta 38: merchant-fizetés, -visszatérítés és elvesztett vita → **nulla** `journal_entries`.
- `/v1`-végpont és kimenő esemény nincs: azok a V4-é. A verzió `1.25.2`, mert az `1.25.1` a #157 javítása (külön PR).
- A review-k nyomán: a kártya a fizetés merchantjáé és vendégéé, a mandátuma is (összetett FK); az API-eredetű
  visszatérítés a szolgáltatói hívás előtt rögzül (`openRefund`); a visszatérítés állapotgépe a zár alatt olvasott
  sorból dönt; a szolgáltatói hivatkozás-ütközés `MerchantReferenceReused`; a `CONNECT_LIVE` billentésének új
  feltétele a vendéghez kötött sorok törlési útja (#151).

## Connect-orchestráció a Vemoa szolgáltatóinak — V0 (2026-12-11, jóváhagyva)

- Tulajdonosi döntések (Tamás, 2026-12-11): a Vemoa szolgáltatóinak vendégfizetése a szolgáltató saját Stripe Connect
  fiókjába folyik, direct charge-dzsal; a ventPay technikai proxy marad (`FACILITATOR_LIVE` `false`), KYC-t a Stripe
  beágyazott onboardingja végez; a merchant kap Dashboardot, a veszteség nem a platformé; a vendégszámlát a ventPay
  állítja ki merchantonkénti Számlázz.hu-kulccsal; a `vemoa` bérlő előfizetése vissza Stripe-ra (V1, külön PR).
- V0, csak dokumentum: `docs/adr/0012-connect-orchestracio.md`, `docs/openapi/drafts/ventpay-v1-connect.yaml` (a
  `ventpay-v1.yaml` érintetlen), `docs/plans/connect-orchestration.md` (Stripe-ellenőrzési tábla linkekkel, PR-bontás
  V1–V7b, elfogadási feltételek), HUMAN-QUEUE #147–#156, #140 kiegészítve.
- Javaslatok a tulajdonosnak: full Dashboard (nem Express) és Accounts v1 `controller` (#147); átlátszatlan
  `client_bootstrap` (#149); Stripe Checkout a merchant fiókján, nem beágyazott Payment Element (#154).
- Jóváhagyva (2026-12-11): full Dashboard + Accounts v1 `controller` (#147), átlátszatlan `client_bootstrap` (#149),
  Stripe Checkout (#154), merchant-kulcs Laravel `Encrypter`-rel külön kulccsal (#155 (a)). Nyitva: #148, #150–#153, #155 (b), #156.
- Következik: V2a (PSP-szivárgás szerződéses teszt előbb, merchant-domain, Null Connect driver, `CONNECT_LIVE`).

## A `vemoa` bérlő vissza Stripe-ra — Connect-prompt V1 (`v1.24.0`, 2026-12-11)

- Tulajdonosi döntés (Tamás, 2026-12-11): a `vemoa` bérlő előfizetés-gatewaye visszaáll Stripe-ra; az Elavon adapter
  marad (NovoPayment), a bérlőnél nem aktív. Kód nem törlődött.
- Megépült: a pull-feed csak aktív vagy élő objektummal rendelkező fiókra fut (`ElavonStandbyTest`); operátori lépések
  (`docs/elesitesi-lepesek.md` 0.4), Vemoa-melléklet 1.2 tervezet, HUMAN-QUEUE #142–#145 felfüggesztve, #146.
- Ami emberi: az állapotfelmérés a szerveren, a deploy, a Stripe-kulcsok és a váltás (teszt, majd éles), az 1.2 közzététele.

## Bérlőnként választható gateway, Elavon, ÁSZF 1.1 (`v1.22.0`, 2026-11-01)

- Tulajdonosi döntés (Tamás, 2026-11-01): a gateway bérlőnként (szolgáltatásonként) választható; a Stripe megmarad; a
  `vemoa` bérlő az Elavont használja (a Venture CO Group Kft. saját Elavon-kereskedői fiókja, kulcs telepítésenként
  env-ből, mint a Stripe-é, a `@venture/kms`-ig).
- Megépült: `GatewayProviders` (az egyetlen hely, ami a `PAYMENTS_DRIVER`-t olvassa; szerződéses teszt őrzi), a bérlő
  világonként egy aktív fiókja (`gateway_accounts.active`), `ventpay:activate-gateway` és a connector-képernyő
  „aktiválás” gombja (tulajdonos, indok, audit); a meglévő objektum a saját gatewayén marad (visszatérítés, megújítás);
  webhookot minden olyan szolgáltatótól fogadunk, akinek valamely bérlőnél fiókja van. **Elavon adapter**
  (`Payments/Infrastructure/Elavon/`): hosztolt kártyamentés 3DS-sel, MIT-megújítás, refund/void, visszakérdezés,
  `customReference`-alapú idempotencia keresés-előbb mintával, push-aláírás (KAT) + pull-feed
  (`ventpay:poll-gateway-notifications`, ötpercenként), regisztráció `isDemo`-ellenőrzéssel, kulcsrések
  (`ELAVON_*`, `ELAVON_LIVE_*`) a `set-secret.sh`-ban. ÁSZF 1.1 és Vemoa-melléklet 1.1 közzétéve, nem hatályos; a
  `docs/jog` tervezetek és a PCI-dokumentumok Elavonnal frissítve.
- Ami emberi: a deploy és a lépések (`docs/elesitesi-lepesek.md` 0.3, #144), a sandbox-ellenőrzés (#142), a
  hozzájárulás/ÁSZF-elfogadás az Elavon-oldal előtt (#143), az 1.1 hatályba léptetése.

## Nyilvános ÁSZF, kibocsátói adatok, SAQ A (`v1.21.0`, 2026-10-28)

- Tulajdonosi válaszok (2026-10-28): bankszámla és közösségi adószám a kibocsátóba (#111 ✅, a `verify-deployment`
  kibocsátói kapuja átmegy); az ÁSZF és a Vemoa-melléklet közzététele a ventPay-en (#113): https://pay.ventureco.app/aszf,
  `/aszf/1.0`, `/aszf/vemoa`, `/aszf/vemoa/1.0` — süti és szkript nélkül, verziónként megváltoztathatatlanul; #87 részleges
  vita: riasztás + emberi döntés (lezárva); SAQ A kitöltve (#9), a v4.0.1 r1 kutatva; az asztali gyakorlat forgatókönyve
  (#96 f, javasolt 2026-11-04).
- Ami emberi marad: a `v1.21.0` deployja, a Vemoa szolgáltatói ÁSZF-oldala (https://vemoa.app/aszf/szolgaltatoknak — a melléklet
  hivatkozik rá, a Vemoa még nem szolgálja ki; előfeltétel), `ops ventpay:set-tenant-terms vemoa --url=https://pay.ventureco.app/aszf/vemoa/1.0
  --terms-version=1.0`, Stripe Public details (ToS: `https://pay.ventureco.app/aszf`, cégnév: Venture CO Group Kft.); SAQ A:
  Stripe AOC/szerződés, Stripe Dashboard MFA, ASV, telefonszám + `acct_…`, aláírás; az asztali gyakorlat.

## Élesítés a Vemoa-előfizetéshez — végleges döntések (`v1.20.0`, 2026-10-28)

- Tulajdonosi döntések, VÉGLEGES D1–D8 (HUMAN-QUEUE #141, a 2026-10-26-iakat felülírja): **mind a négy kapcsoló élesedik**
  (`PAYMENTS_LIVE`, `INVOICING_LIVE`, `FX_LIVE`, `LEDGER_AUTHORITATIVE`); a könyvelő megerősítette a könyvelési pontokat
  (#1, #114, #119); riasztás: director@ventureco.group (`VENTPAY_ALERT_EMAIL`, csak `.env`); kibocsátó a Venture CO Group Kft.;
  ÁSZF + Vemoa-melléklet; #31/#32/#76 (c) lezárva; a vita gazdája a tulajdonos (#7); az incidens-terv jóváhagyva (#96 f).
- Megépült: **ventSSO step-up** a 100 000 Ft feletti admin-visszatérítéshez és -jóváíráshoz (#125: `step_up_challenges`,
  `/admin/step-up/{id}` → ventSSO `prompt=login`/`max_age=0`/`acr_values` → `/auth/callback` → `/admin/step-up/complete`,
  ugyanaz a kérés ugyanazzal a kulccsal egyszer); **éles token-értékesítés**: fizetett tárcán nincs overdraft (#82 a),
  elvesztett vitánál a fel nem használt tokenek visszavonása és helyesbítő a követelés csökkentésével (#87, `DisputeLosses`,
  37-es aranyminta), a `token_order.paid_not_credited` e-mailben (#88); **dead letter** riasztás + `ventpay:replay-outbox`
  (#94 c); `booked_late_from` a `/v1` főkönyvi exportban (#94 f); `FX_MAX_STALE_DAYS` 5 (#5 szünnap); a `verify-deployment`
  `FX_LIVE` (#38) és `INVOICING_LIVE` kibocsátói kapuja (#111); kibocsátó `config/issuers/venture-co-group.php`.
- Dokumentumok: `docs/jog/aszf-vemoa-melleklet.md` (C. melléklet), `docs/pci-saq-a-kitoltes.md` (SAQ-A tervezet aláírásra),
  `docs/elesitesi-lepesek.md` 0.2. A `master` ág védett (kötelező zöld CI, force push és törlés tiltva).
- Ami emberi marad: bankszámlaszám (#111), Stripe éles kulcs, ÁSZF közzététele (#113), SAQ-A aláírás (#9), asztali gyakorlat
  (#96 f), ventMail-sablon és bekapcsolás (#26, #99), első éles rekonciliáció (#60 a), box 4/16 (#115).

## Élesítés a Vemoa-előfizetéshez — a kódrész (`v1.19.0`, 2026-10-26)

- Tulajdonosi döntések D1–D8 (HUMAN-QUEUE #141): csak `INVOICING_LIVE` (egy nappal korábban) és `PAYMENTS_LIVE`;
  `FX_LIVE`, `LEDGER_AUTHORITATIVE` `false`, csak HUF. A kapcsolók ebben a kiadásban is `false`-ok.
- Megépült: K1 élő módú Stripe-szkriptek (`--live`), külön élő portál-konfiguráció, `update-scripts.sh`,
  `VENTMAIL_API_KEY` a `set-secret.sh`-ban; K2 `ventpay:seed-vemoa-catalog`; K3 bérlőnkénti ÁSZF
  (`ventpay:set-tenant-terms`, magyar elfogadó mondat); K4 e-mailes riasztás a ventMailen át (`VENTPAY_ALERT_EMAIL`);
  K7 HUMAN-QUEUE (#26, #60, #75, #86, #118, #135, #116, #31, #32, #76 (c), #99, #113, #140, #22).
- Hátra (emberi): a lépések `docs/elesitesi-lepesek.md` 0.2 szerint; a riasztási cím (D3); a ventMail-sablon
  `ventpay.operator_alert`; a RUNBOOK-trust 8.3–8.5 javítása (venture-infra PR).

## Vemoa M3.4 — a ventPay oldala (`v1.18.0`, 2026-10-23)

- Tulajdonosi jóváhagyás 2026-10-23: ami a Vemoa előfizetéséhez a ventPay-ből hiányzott. `/v1` csak bővül,
  minden kapcsoló `false`.
- Megépült: éles service-token ellenőrzés (ventSSO `client_credentials`, JWKS + kulcsforgatás, `iss`/`aud`/`exp`/`nbf`,
  `tenant_id` claim → bérlő, `ventpay:<scope>` → a kliens sora a plafon; a fejlesztői ellenőrző csak kibocsátó
  nélkül, local/testing alatt); a `customer_ref`-előtag mindkét rése zárva (előtag nélküli kliens, személy);
  `GET /v1/subscriptions/{id}`, `POST …/cancel` (alapból periódus végére), `POST …/resume`;
  `entitlement.changed.cancel_at_period_end` verzióugrással; `GET /v1/invoices?customer_ref=` és
  `GET /v1/invoices/{id}/pdf` (`invoices.read`); webhook v2 aláírás (`docs/webhook-consumers.md` 1.1);
  `ventpay:register-service-client`.
- Hátravan (emberi + ventSSO): HUMAN-QUEUE #140 — a ventSSO-nak kliensenkénti `tenant_id` claim kell az M2M
  tokenben, utána a Vemoa kliens felvétele és attesztálása.

## UI v2 és funkcióbővítés — indul (2026-10-14)

- Forrás: `docs/prompts/ventpay-ui-v2-prompt.md`; jóváhagyott terv és tulajdonosi döntések (D1–D10):
  `docs/plans/ui-v2.md`. Packetek U0–U12, mindegyik saját ágon és PR-ral, packetenként megállás.
- Fázisbesorolás: ami lezárt fázis (M1 katalógus, M3/M4 adatai, M5 admin) bővítése, az most
  épül (U1–U10, U12); ami új termékterület vagy pénzügyi-jogi döntést kíván, az **M7** BACKLOG
  packet (Meilisearch, Reverb, P4/P6 árazás, lemondási flow, ügyféloldali tokenes oldalak,
  könyvelési riport, devizás kimutatás, várható payout-dátum, titok-bevitel UI-ból,
  tagkezelés-írás).
- A U2 (`livemode`) a D3 döntés szerint M6-bővítésként most, a többi UI-packet előtt.
- **`v1.16.0` (2026-10-16):** U3 shell/Cmd+K/értesítési központ, U4 dashboard, U5 listák/CSV export, U6 részletek + D1 kártyalejárat, U7 varázslók, U8 connector-panelek, U9 limitek/step-up (fail-closed)/admin visszatérítés, U10 ügyfél-értesítések, U12 audit + fejlesztői napló, és az A4: a Stripe fixture-ök a teszt sandboxból rögzítve (#21 ✅, #34 ✅). Nyitott tételek: BACKLOG „Nyitva a v1.16.0 után".
- U0 (spec-sync) ✅, U2a (`v1.5.0`) ✅, **U2b-1 + U2b-2 + A3 (`v1.6.0`, `feat/ui2-livemode-b`)** — módra szűrő RLS, kötelező mód, Stripe világonként, teszt módú Számlázz.hu. U2c (`v1.7.0`, `feat/ui2-livemode-c`): admin világ-váltó és sáv, riport `livemode` (alapból éles), ventMail teszt világban nem küld, audit `livemode`. Következik: U1 (`venture-ui` 0.3.0) és a többi UI-packet; élesítési ütemterv A4–A10.

## A korábbi fejléc (történet, 2026-12-26-ig)

**`v1.45.0` — M7.8a: a connector-titok KMS infrastruktúrája felület nélkül (`venture/kms` + `venture/crypto-core`, `ext-ffi`, pinelt natív könyvtár, `SecretSealer`/Null-sealer, `ventpay:secrets:rewrap` és `kek-status`, `set-secret.sh --generate`), 2026-12-26 (ADR 0014; döntések: #183)**; előtte **`v1.44.0` — a ventHub ügyfél-API (licencek, költés, visszatérési originek, changelog-feed), 2026-12-26**; előtte **`v1.43.0` — M7.2: Reverb valós idejű értesítések (opcionális): privát csatorna bérlőnként ÉS módonként, csatorna-hitelesítés a ventSSO admin sessionnel, csak azonosító + fajta + idő a broadcastban, élő toast/olvasatlan számláló/dashboard, lekérdezéses visszaesés Reverb nélkül, opcionális `realtime` profil a prod composeban, 2026-12-25 (döntések: #181)**; előtte **`v1.42.0` — M7.1: a Meilisearch ügyfél-index, 2026-12-25 (döntések: #180)**; előtte **`v1.41.0` — M7.4: az ár `tax_behavior` (bruttó/nettó): `prices.tax_behavior`, a `TaxEngine` bruttó ága egy kerekítéssel, közös számítás számlázásban/arányosításban/előnézetben, varázsló-választó és országonkénti nettó/adó/bruttó kijelzés, additív `/v1` mező, új aranyminták külön review-ra, 2026-12-25 (döntések: #179)**; előtte **`v1.40.0` — M7.3: országszintű ár-felülírás (`price_country_overrides`, `PriceResolver`, fázison rögzített ország, varázsló-lépés), 2026-12-25 (döntések: #178)**; előtte **`v1.39.0` — M7.7: a publikus bizonylatoldal (`/p/invoice/{token}`, `POST /v1/invoices/{id}/document-links`), 2026-12-25 (döntések: #177)**; előtte **`v1.38.1` — a lezáró végszámla helyesbítői (hátralék: növelő, visszatérítés: csökkentő/sztornó), a `prune-fiscal` ütemezése kivezetve, link-változók ventMail `t:` mezőként, 2026-12-25 (döntések: #155 (6), #174, #45, #175, #129, #176)**; előtte **`v1.38.0` — M7.6: a hosztolt kártyafrissítő link (`/p/card/{token}`, `POST /v1/subscriptions/{id}/card-update-links`, dunning-levél változó), 2026-12-25 (döntések: #176)**; előtte **`v1.37.0` — M7.5: a lemondási flow mentőajánlattal (`/p/cancel/{token}`, `save-offer`, `/admin/retention`), 2026-12-24 (szöveg: Claude, #129; döntések: #175)**; előtte **`v1.36.0` — a két magyar kedvezményes áfakulcs (`reduced_5`, `reduced_18`), a merchant-bizonylatok megőrzés utáni törlése (`ventpay:prune-merchant-fiscal`), mentési pont fizetésenként az egyeztető söprésben, 2026-12-24 (V7a-utó, V7b-utó (2) és „megőrzés lejárta")**; előtte **`v1.35.0` — „az időpont után" végszámla (`POST /v1/merchant-payments/{id}/final-invoice`) és a merchant-számlák egyeztető söprése (`ventpay:reconcile-merchant-invoices`), 2026-12-24 (V7b-utó (1) és (9))**; előtte **`v1.34.1` — flat és mért áron a `/change` és a `/preview` sem visz egynél több darabot (HUMAN-QUEUE #172, 2026-12-24); előtte `v1.34.0` — az üzemeltetői csapat a ventSSO tagkezelő API-n (`VentSsoMembershipAdmin`, `/admin/team`, 2026-12-13; bekötés: HUMAN-QUEUE #173); előtte `v1.33.0` — ventMail sablonkulcs, ventPay-saját hosztolt linkek (`hosted_url`), férőhelyszám (2026-12-13); előtte Connect V6b — a vendég platform-kártyája a merchanton, a mandátum elfogadása után; a ventPayen kívüli terhelések észlelése (`v1.32.0`, 2026-12-13, #169 (b) ✅; a Stripe-alakok dokumentáció-alapúak a #150-ig)**. *Előtte:* **Connect V7b — merchant-számlák kiállítása a merchant fiókjából (`v1.31.0`, 2026-12-12, #152 ✅; a négy új aranyminta külön review-ra vár)**. *Előtte:* **Connect V7a — a merchant saját számlázó-kapcsolata, titkosított kulccsal (`v1.30.0`, 2026-12-12; deploy előtt `VENTPAY_MERCHANT_SECRETS_KEY` a szerverre; a kiállítás — V7b — a #152 után)**. *Előtte:* **Connect V6a — merchantok az adminban (lista, adatlap, fizetések, CSV), admin-visszatérítés step-uppal (`v1.29.0`, 2026-12-12; a V6b a #169 után)**. *Előtte:* **A mandátum napi terhelés-korlátja (`v1.28.1`, 2026-12-12, HUMAN-QUEUE #161: alapból napi 1, budapesti nap)**. *Előtte:* **Connect V5a — `tenant_return_urls`, hosztolt onboarding `/m/onboarding/{token}`, session `locale` (`v1.28.0`, 2026-12-12; telepítve; a `vemoa` tesztvilág listája kész — #165; az `onboard.ventureco.app` él — #167; edge-redakció — #162)**. *Előtte:* **Connect V4c — fizetési link (`/m/pay`), vita-életciklus, `merchant_payment.disputed` / `merchant_dispute.closed` (`v1.27.2`, 2026-12-12; a fixture-ök a #150 után, #160)**. *Előtte:* **Connect V4b — off-session terhelés, visszatérítés, mentett kártyák (`v1.27.1`, 2026-12-12; a fixture-ök a #150 után, #160)**. *Előtte:* **Connect V4a — vendégfizetés a merchant fiókján, Checkout + mandátum, `merchant_payment.succeeded/failed` (`v1.27.0`, 2026-12-12; a fixture-ök a #150 után)**. *Előtte:* **Connect V3b — Connect-webhook, `merchant.updated` (`v1.26.2`, 2026-12-12; a fixture-ök és a végpont a #150 után, #160)**. *Előtte:* **Connect V3a — Stripe Connect adapter (`v1.26.0`, 2026-12-12; a fixture-ök a #150 után rögzítendők)**. *Előtte:* **A főkönyvi pillanatkép frissítése élesben (`v1.25.4`, 2026-12-11, HUMAN-QUEUE #11)**. *Előtte:* **Modulhatár a `Http` rétegre is (`v1.25.3`, 2026-12-11, HUMAN-QUEUE #158)**. *Előtte:* **Connect V2b — a merchant-pénz tükre, nulla főkönyvi tétel (`v1.25.2`, 2026-12-11; következik V3a, a #148 sandbox-tényeire vár)**. *Előtte:* **Idempotencia-kulcs a hívóé (`v1.25.1`, 2026-12-11, HUMAN-QUEUE #157)**, **Connect V2a — merchantok, Null Connect driver, `CONNECT_LIVE` (`v1.25.0`, 2026-12-12; következik V2b)**. *Előtte:* **A `vemoa` bérlő vissza Stripe-ra, Elavon készenlétben (`v1.24.0`, 2026-12-11, HUMAN-QUEUE #146; Connect-prompt V1)** és **Connect-orchestráció — V0: ADR 0012, OpenAPI-tervezet, PLAN (2026-12-11, jóváhagyva: #147 full + v1, #149 (A), #154 Checkout, #155 (a) Laravel `Encrypter`; következik V2a)**. *Előtte:* **Bérlőnként választható gateway + Elavon adapter + ÁSZF 1.1 (`v1.22.0`, 2026-11-01, HUMAN-QUEUE #142–#144)**. *Előtte:* **Nyilvános ÁSZF-oldalak, kitöltött kibocsátó, SAQ A (`v1.21.0`, 2026-10-28, HUMAN-QUEUE #111, #113, #87, #9, #96 f)**; *még előtte:* **Élesítés a Vemoa-előfizetéshez — VÉGLEGES döntések, mind a négy kapcsoló; kódrész kész (`v1.20.0`, 2026-10-28, HUMAN-QUEUE #141)**; `v1.19.0` (2026-10-26). *Előtte:* **UI v2 kész — U3–U10, U12 + A4 egy csomagban (`v1.16.0`, 2026-10-16)**; következik az élesítés emberi lépései kapcsolónként (`docs/elesitesi-lepesek.md`). Előtte U2c (2026-10-14), deploy teszt módban, `v1.0.0`–`v1.4.0` — lásd lent. *Előtte:* a tervezett packet-lista lezárva (2026-09-29). #58, #64, #65, #63, #28, #35, #37, #70, magyar szerveroldali üzenetek, #71 (b)(c), #62 (a)(c), dokumentumok (számlatükör, PCI SAQ-A, vita-képviselet) — mind ✅. Ami az élesítésig hátravan — emberi döntések, műveletek a nyitott kódtételek (#81, #83, #92, #95 (f), #96 (c)(e)(g)) 2026-09-29-én megépültek — kapcsolónként: `docs/elesitesi-lepesek.md`.

## Deploy teszt módban — `v1.0.0` (2026-10-12)

- A ventPay a trust boxon fut teszt módban (`https://pay.ventureco.app`): minden kapcsoló `false`,
  Null invoicer előnézettel, gateway Null vagy Stripe test kulccsal. Terv és döntések (D1–D14):
  `docs/plans/deploy-test-mode.md`.
- Megépült: ventSSO OIDC-belépés (JWKS-ellenőrzés), teszt-mód őr, `/health`, kibocsátó-konfig,
  Null-előnézet, TEST ventMail-katalógus, Számlázz.hu kérés-snapshot, production image és blue/green
  deploy, release workflow, infra-bővítések (futásidejű DB-szerep, ellenőrzött feltöltés,
  ventPay-invariánsok a restore-tesztben).
- Nem épült meg: a checkout (Stripe Checkout + Customer Portal) — HUMAN-QUEUE #119.
- Nyitott emberi tételek: HUMAN-QUEUE #109–#124.

## M6.9 — család-integráció, a ventPay oldala: `customer_ref` az eseményekben (2026-09-29)

- Az `entitlement.changed`, a `subscription.changed` és a `subscription.canceled` a lista végén
  viszi a fogyasztó app saját ügyfél-hivatkozását (`customer_ref`, a `customers.external_ref`,
  null, ha nincs). Ez `/v1`-bővítés. A Customers Domain `externalRefOf()`-ján át olvasva.
- A `docs/webhook-consumers.md` 3.0.3 leírja az ajánlott fogyasztói folyamatot: aláírás,
  deduplikálás az `X-VentPay-Event-Id`-n, visszakérdezés a
  `GET /v1/entitlements?customer_ref=` végponton, ETag/304.
- Következő lépés: a ventCookie fogadója erre a szerződésre áll át (külön PR a ventcookie
  repóban).

## M6.8 — ventVault archiválás, a ventPay oldala (2026-09-29)

- A `DocumentArchive` driver-választón át kötött (`ventpay.invoicing.archive.driver`, alapértelmezés
  `pending`). Új `retrieve()` bérlőre szűkítve és path traversal ellen védve.
- `ventpay:archive-pending-to-vault`: alapból próbafutás, `--force`-szal bérlőnként átviszi a helyben
  várakozó PDF-eket (visszaolvasás, tárolás, a hivatkozás frissítése, helyi törlés, ebben a sorrendben),
  idempotensen és auditálva. A `pending` driverrel nem fut.
- A `ventvault` driver ma szándékosan megtagad: a ventVault `/v1` API-jának nincs egyetlen útvonala sem
  (F4b, a ventSSO `client_credentials`-re vár). Saját tárolót nem építettünk (8. tiltás). HUMAN-QUEUE #100.

## M6.7 — ventMail élesítés, a ventPay oldala (2026-09-29)

- A `VentMailMailer` a ventMail valódi szerződése szerint küld (`docs/openapi/ventmail-v1.yaml` a ventmail
  repóban): Bearer API-kulcs, `Idempotency-Key`, tárolt sablon, `v:*` változók. A `VENTMAIL_ENABLED`
  kapcsoló mögött van, alapértelmezés a null driver.
- A küldés soha nem szinkron: egy `mail_dispatches` sor (RLS) és egy id-t kapó job, saját `mail` sorral.
  A 4xx végleges, nincs újrapróbálás; az 5xx és a timeout a sor backoffjával próbál újra. A napló nem
  tartalmaz címzettet és adatot.
- A behajtási levél címzettje a Customers Domain `billingEmail()`-jéből jön. Cím nélkül nincs levél,
  csak figyelmeztetés.
- A személyes adat vége: 30 napos megőrzés (`ventpay:prune-mail-dispatches`), és a `forget-customer`
  a sorokat is törli.
- Útközben javítva: szinkron sorban a job már nem oldja fel a hívó bérlő-kötését.
- Az emberi lépések: HUMAN-QUEUE #99.

## M5 lezárva (2026-09-29)

A DoD (`docs/ventpay-fejlesztesi-terv.md`, M5) négy pontja — a negyedik az `m5` tag, amely a lezáró PR merge-commitjára kerül:

- **A 11 képernyő Playwright-tal igazolt.** `make e2e`: 22 teszt zöld (2026-09-29, a PR #91 ágán).
  A 11 képernyő mellett a kupon- és a platform-nézet, a részletnézetek, a money rail, a
  `readonly` szerepkör 403-a és egy valódi dunning-átütemezés is mérve van. A CI-ban nem
  fut, mert privát csomag (`NPM_TOKEN`) és böngésző kell hozzá (#56).
- **A mockup screenshot-hurokkal ellenőrzött.**
  - `docs/mockup/ventpay-admin.html`: a 11 képernyő a TÉNYLEGESEN megépített Vue-oldalak
    mezőivel és feliratával, a `@venture-co-group/design` valódi tokenjeivel.
  - A money rail mind a 8 előfizetés- és 8 fizetési állapotban szerepel, a dunning-lépésenként
    gyorsuló pulzussal és a `prefers-reduced-motion` statikus változattal.
  - Hat hurok-iteráció 1440 és 390 px szélességen. Javítva a mobil topbar, a rács-túlcsordulás
    (`minmax(0,1fr)`) és a `dt`/`dd` szövegtörés. **Egy hiányzó token:** a `@venture-co-group/design`-ban nincs
    világos (success) felületre való szövegszín (`--vt-on-success`); a mockup addig `--vt-bg`-t használ.
    Jelentendő a design-csomagnak (HUMAN-QUEUE #98).
  - A review után a példaadat felismerhetően kitalált (`@example.test`, „Példa”/„Minta” nevek, érvénytelen
    ellenőrzőjegyű adószám), a főkönyv a valós számlatükörrel és kiegyenlített egyenleggel, az audit a
    valós akciónevekkel szerepel.
- **Az SDK szinkronban az OpenAPI-val.** `SdkTypesInSyncTest` (M5.2b); a `/v1` változásai
  után `make sdk-types`.

**Amit a lezárás észrevett:**
- A backend a pénzt ezres tagolás és lokalizáció nélkül formázza (`3218400 HUF`). Termékdöntés:
  HUMAN-QUEUE #98.
- A `/admin/platform` (owner, minden bérlő) megépült, de sem a spec 20.1, sem a navigáció nem
  sorolja fel. A mockup ezért kihagyja.

## M5.3 packet állapota — Kimenő webhook-kézbesítés (2026-09-17)

Ág: `feat/m5-webhooks-out`. Spec 19.

- [x] **nincs tárolt titok.** A végpont aláíró kulcsa EGY platform-titokból és a
      végpont azonosítójából származik (`hmac`), tehát az adatbázis egy
      verziószámot tart és semmi ellopni valót. Egy adatbázis-dump a realista
      mód, ahogy kulcsok kiszivárognak — laptopon lévő mentés, staging-be
      visszaállítás, support-export —, és egy aláírókulcs-tábla ellopni való
      abban az értelemben, amiben egy verziószám-tábla nem
- [x] **a kulcsforgatás végpontonként megy.** Egy közös kulcs forgatása
      mindenkinek kiesés lenne; így egy kiszivárgott kulcs egy fogyasztó
      incidense, nem az összesé
- [x] **az aláírás az IDŐBÉLYEGET ÉS a törzset fedi**, ugyanabban a
      konstrukcióban, amit a bejövő Stripe-ellenőrző is használ — a család-appok
      egy dolgot implementálnak, nem kettőt. Csak a törzset aláírva egy elkapott
      kérés örökre újrajátszható lenne
- [x] **a kézbesítés két lépés.** A `fanOut` csak ÍR: végpontonként egy sort.
      A HTTP külön történik, mert egy fogyasztó válaszideje nem lehet benne
      abban a tranzakcióban, ami az eseményt kiváltotta — egy harminc
      másodpercig lógó fogyasztó harminc másodpercig tartana nyitva egy
      előfizetés-változást
- [x] **az ELSŐ kísérlet azonnal megy, saját soron** (`webhooks-out`). A söprés
      percenként fut, a spec 22 budgetje 10 s p95 — azt egy percenkénti söprés
      semennyire gyors HTTP-hívással sem tudja tartani. A söprés marad annak,
      ami: háló a újrapróbálások és az elveszett kiadások alatt
- [x] **a létra a SORBAN él, nem a queue-ban.** Egy queue-szintű retry egy
      második, láthatatlan létra lenne más időzítésekkel; a soron lévő
      `attempts` túléli a worker újraindulását, és egy ember el tudja olvasni
- [x] **az újrajátszott esemény EGY kézbesítés marad.** A relay legalább-egyszer
      működik; két sor azt jelentené, hogy a fogyasztó ugyanazt más
      azonosítóval kapja meg kétszer, és az idempotenciája nem tudná összekötni
      őket. Egyedi index `(bérlő, végpont, esemény)`-re, beágyazott
      tranzakcióval — a hívó rendszerint tranzakcióban van, és egy bukott
      INSERT Postgresben az egészet abortálja
- [x] **engedélylista arról, mi hagyhatja el a rendszert.** Az outbox a rendszer
      saját idegrendszere is: riadókat visz, amikről egy fogyasztó appnak semmi
      köze tudni. Mindent publikálva minden belső eseménynév véletlenül a
      publikus kontraktus része lenne, és az első átnevezés tönkretenne egy
      integrációt. Ami a listán van, az ÍGÉRET
- [x] **sikeres kézbesítésnél nem tároljuk a fogyasztó válaszát.** Egy siker
      mellett nincs mit diagnosztizálni, a válasz törzse viszont egy MÁSIK
      rendszer payloadja — megőrizni olyasmit, ami semmilyen kérdésre nem felel,
      kitettség a semmiért. Hiba esetén csonkolva, 500 karakterben
- [x] **holtlevél, és visszaút belőle.** A spec az adminból kéri; az admin
      külső csomagokon blokkolva (#56), ezért parancsból megy, ugyanazon a
      kontraktuson, amit a képernyő majd hív. A visszaküldés NULLÁZZA a
      kísérletszámot: a létra a fogyasztó kiesését mérte, azt pedig valaki
      megjavította
- [x] **csak HTTPS.** Sima HTTP-n a payload és az aláírás is nyíltan utazik, és
      az aláírás onnantól csak azt bizonyítja, hogy aki a vezetéken figyel, meg
      tudja ismételni. Az adatbázis is kényszeríti, nem csak az alkalmazás

### Amit a review megfogott

- **a kapcsolati hiba SOHA nem léptette a létrát.** A `Http::post()` timeoutra,
  halott DNS-re és lejárt tanúsítványra KIVÉTELT dob, nem választ ad — vagyis a
  fogyasztó-kiesés legtipikusabb formái átugrották a `fail()`-t. Mérve: tíz
  söprés húsz szimulált óra alatt, a kísérletszám NULLA, a következő időpont
  mozdulatlan, holtlevél sehol. És mivel a beragadt sorok a lekérdezés elejére
  kerülnek, száz ilyen sor után a bérlő teljes kimenő csatornája éhezik.
  Ugyanez állt elő hiányzó aláíró titoknál — ami egy FRISS telepítés
  alapértelmezett állapota volt, mert a kulcs sem a `.env.example`-ben, sem a
  `ventpay:verify-deployment`-ben nem szerepelt
- **a kikapcsolás nem volt vészfék.** A `deactivate()` csak az új kézbesítéseket
  állította meg; a már sorban állók a létra teljes hosszán — nagyjából
  harminchat órán át — tovább mentek. Egy feltört fogyasztónak. A
  kulcsforgatás sem segít: az aláírás nem titkosítás
- **SSRF.** A bérlő adja az URL-t, és mi POST-olunk rá. A `169.254.169.254`, a
  saját adatbázis-portunk, a `10.0.0.0/8` és a `user:pass@` alak mind átment —
  és a hibás kézbesítés válasz-részlete olvasási csatornát is adott hozzá. Most
  minden feloldott címet ellenőrzünk, regisztrációkor ÉS kézbesítéskor (a DNS
  közben átállítható), és nem követünk átirányítást: a `https` kényszer
  egyébként csak az ELSŐ ugrásra vonatkozna
- **KAT vektorok nélküli kriptó.** Az egyetlen aláírás-teszt ugyanazzal a
  koddal számolta újra, amit ellenőrzött: `sha512`-re váltva, a kulcsot és az
  üzenetet megcserélve vagy nyers bájtra állítva MINDKÉT oldal együtt mozdult
  volna, a teszt zöld marad, és minden fogyasztó aláírás-ellenőrzése egyszerre
  romlik el. Most rögzített vektorok vannak, és egy szerződéses teszt a kimenő
  aláírást a saját BEJÖVŐ ellenőrzőnkön futtatja át — a „szimmetria" eddig
  állítás volt, nem tény
- **és három teszt, ami nem azt mérte, amit a neve mond.** A bérlő-izolációs az
  RLS SELECT-szűrőjét mérte, nem a fan-outot (a `record()` mindig az aktuális
  bérlőt írja, tehát a nulla akkor is kijön, ha a lekérdezés idegen végpontot
  ad). A kikapcsolás-teszt csak a fan-outot fedte — épp azt a hiányt takarta,
  ami blokkoló lett. A titok-teszt csak annyit állított, hogy a származtatás
  dob; hogy a kivétel a kézbesítési hurokban elnyelődik, nem nézte meg

### Amit ez a packet NEM csinál

- **nem ígér SORRENDET.** Két esemény ugyanarra az előfizetésre fordítva is
  megérkezhet: az első kísérlet bukik és egy percet vár, a második azonnal
  sikerül. A fogyasztónak idempotensnek kell lennie és az esemény-azonosítóra
  kulcsolnia — ezt meg tudjuk ígérni; a sorrendet egy újrapróbálkozó hálózaton
  nem
- nincs admin felület a végpontokhoz (#56); a regisztráció ma a kontraktuson át
  megy, és a `/v1` API-n nincs végpontja
- a `ventpay:resend-webhook` nem listáz — a `WebhookDeadLetter::pending()`
  megvan, a képernyő nincs

---

## M5.4 packet állapota — Használatmérés (2026-09-17)

Ág: `feat/m5-usage`. Spec 3.4, 17, 18.1.

> A spec 3.4 négy dolgot sorol fel, amit egy fogyasztó app lát. Az egyik a
> `POST /v1/usage` — és **egyáltalán nem létezett**.

- [x] **ez nem hiányzó funkció volt, hanem csendben rossz számla.** A katalógus
      elfogadott mért árat, az előfizetés létrejött, a számlázás pedig az
      egységárat a **FÉRŐHELYSZÁMMAL** szorozta — vagyis egy tízezer API-hívást
      fogyasztó vevő egy egységnyi díjat kapott, és semmi nem szólt. A sor
      tökéletesen jól formáltnak látszott
- [x] **a mért ár a mérésből kapja a mennyiséget**, és mérés nélkül NINCS
      díjsor. Nulla fogyasztás nulla díj — nem egy egységnyi
- [x] **a `usage_records` append-only, triggerrel.** Egy fogyasztási sor a
      számlasor mögötti bizonyíték; ami utólag rendbe rakható, az nem válaszol
      semmilyen kérdésre. Egyetlen oszlop mozdulhat: melyik bizonylat
      számlázta ki — és azt a tulajdonosi kapcsolat mozgatja a futás alatt
- [x] **a referencia mérőnként EGYEDI INDEX, nem ellenőrzés.** A jelentő egy
      külső szolgáltatás, és minden ilyen újrapróbál: két egyidejű jelentés
      mindegyike „még nincs sor"-t lát, és ezt versenyhelyzet nélkül csak az
      adatbázis tudja eldönteni. Ugyanaz az alak, mint a token fogyasztási
      kulcsa, ugyanazért
- [x] **ami kiszámlázódik, az a KISZÁMLÁZATLAN, nem egy dátumtartomány.** Egy
      késve érkező jelentés — a jelentő kiesett, a batch csúszott — tartomány
      szerint vagy KÉTSZER, vagy SOHA nem számlázódna, attól függően, melyik
      végét írta valaki. A tény a soron van
- [x] **`occurred_at` és `recorded_at` külön oszlop.** „Melyik időszakhoz
      tartozik" és „tudhattuk volna-e" két különböző kérdés, és egy késve
      érkező batch mindkettőre más választ ad
- [x] **három aggregáció, mert három különböző dolgot mérünk.** `sum` a
      számlálóknak, `max` a mérőóráknak (csúcs-tárhely: a vevő a legrosszabb
      pillanatért fizet, nem a pillanatok összegéért), `last` a szinteknek — és
      a `last` a MEGTÖRTÉNÉS sorrendje szerint, nem az érkezésé: egy késve
      beérkező régi leolvasás nem írhatja felül a frissebbet
- [x] **ismeretlen mérőre 422, nem csendes elnyelés.** Elfogadva a sor örökre a
      táblában ülne és soha nem érne számlára — nincs ár, ami arra a kulcsra
      hivatkozna —, a jelentő pedig azt hinné, hogy számlázzuk, és a negyedév
      végén tudná meg
- [x] **a mennyiség EGÉSZ.** Egy fogyasztási mennyiség megtörtént dolgokat
      számol; a tört érték mérés lenne, és lebegőpontos számot tenne a pénz mellé
- [x] a végpont KÉT kulcsot ismer: a platformét (ugyanaz a KÉRÉS ugyanazt a
      választ kapja) és a jelentőét (ugyanaz a BATCH egyszer kerül pénzbe)

### Amit a review megfogott — hat blokkoló, mind mérve

- **mérés nélküli mért előfizetés ÖRÖKRE megakasztotta a számlázást.** Nulla
  fogyasztás → nincs díjsor → „nothing to bill" kivétel → `failed` tétel → és a
  `settle()` SOHA nem futott le: az óra nem lépett, az előfizetés minden
  futásban újra kiválasztódott és újra elhasalt. A vevőnek egy ingyen periódus,
  a rendszernek egy hónap lemaradás — a következő számlája már a RÉGI ablakra
  szólt volna. **És a tesztem, aminek ezt kellett volna fognia, üresen igaz
  volt:** egyetlen állítása „nincs díjsor", ami akkor is teljesül, ha a futás
  összeomlott. Nem tudta megkülönböztetni a két világot
- **a futás KÖZBEN érkező jelentés „kiszámlázottra" bélyegződött, de soha nem
  került számlára.** A `markBilled` predikátummal szűrt, nem a beolvasott
  sorokra — READ COMMITTED alatt így mindent megjelölt, ami a SELECT és az
  UPDATE között commitolt. A reviewer reprodukálta: 500 egység × 5 Ft
  véglegesen eltűnt, és a bizonyíték-lánc — a tábla létezésének indoka —
  elszakadt. Most azonosító szerint jelöl
- **a periódus VÉGE UTÁN történt fogyasztás a lezárt periódusra számlázódott**,
  a megtörténésnél korábbi adóponttal. Mivel a futás sosem esik pontosan a
  határra, **minden mért számla** vitt volna egy szeletet a következő
  periódusból. Az „ami kiszámlázatlan, nem ami dátumtartományba esik" érvelés a
  KÉSŐN érkezőre helyes, a még el nem teltre hamis
- **a `last` aggregáció döntetlenjét VÉLETLEN UUID döntötte el.** Az
  `occurred_at` `timestamp(0)` — a `timestampTz()` csonkol —, tehát azonos
  másodpercbe eső leolvasások megkülönböztethetetlenek. Mérve: 10 → 20 → 30
  sorrendben rögzítve a `last` húszat adott. A számla összege nem volt
  determinisztikus. **Ötödik tábla ugyanezzel a tanulsággal**
- **a végpont a LEGRÉGEBBI előfizetésre könyvelt — akár egy lemondottra.** A
  `forCustomer()` állapotra szűretlenül ad vissza mindent, legrégebbi elöl. 2000
  hívás × 5 Ft, 201-gyel nyugtázva, soha nem számlázva, a jelentő pedig azt
  hitte, számlázzuk. Két számlázható előfizetésnél most megnevezést kér
- **egy irreális jelentés véglegesen kiszámlázhatatlanná tett egy
  előfizetést.** A `Money::times()` helyesen dob — de a tábla append-only, a
  mennyiség triggerrel védett, DELETE jog nincs: a hibás sort csak DBA tudta
  volna eltávolítani. Most van felső korlát és van VISSZAVONÁS, ami a sort
  meghagyja

A reviewer tizenkét mutációt futtatott a három tesztfájlon. Négyet megöltek,
**nyolc túlélt** — köztük az egyedi index törlése, amit a commit üzenete a
valódi versenyvédelemnek nevezett. Ezek most mind mérve vannak.

### A második kör — és a felismerés, ami a legtöbbet ér

Egy ÚJ blokkoló: **a `max` és a `last` mérő késve érkező jelentésnél
túlszámláz.** A „ami kiszámlázatlan, azt visszük" szabály ÖSSZEADÓ mérőre
helyes — a késés csak eltolja a mennyiséget, a végösszeg stimmel. Egy
mérőórára nem: a késve érkező MÁJUSI csúcs a JÚNIUSI számlán jelenik meg
júniusi csúcsként, egy fiskális bizonylaton, olyan értékkel, ami abban a
hónapban nem fordult elő. Mérve: 320 forint ott, ahol 250 a helyes — a csomag
két saját képessége feszült egymásnak. A nem additív mérő most MINDKÉT végén
kötött, a lezárt periódusra érkező pedig `usage.late_for_closed_period`
riadót ad: nem számlázzuk és nem dobjuk el, valakinek el kell döntenie, kell-e
helyesbítő bizonylat.

**A felismerés viszont a mutációs mérésből jött.** A reviewer huszonnégy
mutációt futtatott; tizenkettőt megöltek, és a **túlélők MIND
adatbázis-szintű garanciák** voltak:

| Kivéve | A készlet |
|---|---|
| az egyedi index `(bérlő, mérő, referencia)` | 120/120 zöld |
| az idegen kulcs a bizonylatra | 120/120 zöld |
| a mennyiség két CHECK-je | 120/120 zöld |
| a trigger három oszlop-védelme | 120/120 zöld |
| a `meters` UPDATE-visszavonása | 120/120 zöld |

Az alkalmazás-szintű javítások kivétel nélkül rögzítve voltak; a séma-szintűek
közül egyet sem rögzített semmi. Ez nem véletlen, hanem egy hiányzó
teszt**fajta**. Egy versenyhelyzet ellen szóló egyedi indexet nem lehet
viselkedéssel megfogni — szekvenciálisan a megelőző ellenőrzés kapja el a
duplikátumot, az index sosem tüzel. Amit meg lehet fogni, az hogy a kényszer
LÉTEZIK: `tests/Contract/UsageSchemaGuaranteesTest.php`, ugyanaz a gondolat,
mint a `RowLevelSecurityTest`-ben. Egy fájl, kilenc mutáció.

Mellette: a kiszámlázott sort DB-szinten is tilos visszavonni (eddig csak egy
PHP-beli `if` őrizte); a megőrzés a REFERENCIÁT üríti, nem a sort törli — a
személyes adat a mezőben van, a sor meg egy fiskális bizonylat mögötti
bizonyíték; a felső korlát a domainbe is bekerült, ahol a padló van; és a
próbaidős előfizetés MOST MÁR rögzíthet fogyasztást — eddig minden jelentése
404-et kapott és a fogyasztás elveszett, mert egy prorációs kérdésre adott,
saját docblockja szerint IDEIGLENES választ használtunk pénzt rögzítő végpont
irányítására. Saját predikátumot kapott.

### A harmadik kör — a mentőöv maga lyukas volt

Két blokkoló, és **mindkettő abban a kódban, amit az előző kör JAVÍTÁSÁRA
írtam.** Ez a kör legfontosabb tanulsága.

- **A kitakarás felszabadította a referenciát.** Az egyediséget maga a
  `reference` hordozta; amikor a megőrzés kitakarta, az eredeti string újra
  szabaddá vált, és **ugyanaz a batch másodszor is kiszámlázódott** — mérve. A
  packet címlapállítása („ugyanaz a batch egyszer kerül pénzbe"), amire saját
  teszt is van, kapott egy kimondatlan lejárati időt. És nem kellett hozzá 400
  nap: az alkalmazás-szerepnek táblaszintű UPDATE joga volt, tehát AZONNAL ki
  tudott takarni — visszakapva azt az írást, amitől a prune saját fejléce
  szerint szándékosan megfosztottuk. Most egy KULCSOLT digest hordozza az
  identitást (a nyers hash visszafejthető lenne egy szólistából, tehát pont azt
  az azonosítót hagyná ott, amit a kitakarás eltávolít), a referencia írása
  pedig oszlopszintű joggal elvéve
- **A késő mérőóra-riadó pont a csendes hónapban hallgatott.** A
  `raiseDocument()`-ben ült, tehát csak akkor szólalt meg, ha bizonylat is
  készült — miközben a mért terméknél a csendes hónap nem kivétel, épp ezért
  írtam meg a „nincs mit számlázni" ágat. A másik irányban meg túlszólt: a sor
  sosem lesz kiszámlázott, tehát MINDEN jövőbeli futás újra jelentette. Egy
  riadó, ami havonta ismétli ugyanazt, néhány hónap múlva nem riadó

**És a séma-állítás, amit az előző körben írtam, a CÍMKÉT őrizte, nem a
jelentést.** Az idegen kulcsot `check (true)`-ra cserélve, a plafont
tízezerszeresére emelve, a padlót ellazítva — mind a három átment, mert a teszt
a `conname`-et nézte. Egy „gyorsan emeljük meg a plafont" változtatás pontosan
ilyen alakú. Most a `pg_get_constraintdef()` definícióját állítja.

Két további rés ugyanebből a körből: a jelentő `[retention]-` előtaggal
**kiiratkozhatott a megőrzésből** — állandó PII-parkoló a tábláinkban, pont az
ellenkezője annak, amiért készült —, és a próbaidős tesztem nyers írással
állította az állapotot, megkerülve az állapotgépet, olyan bemenetet építve
(`aktív → trialing`), amit a rendszer soha nem állít elő.

### Amit ez a packet NEM csinál

### A negyedik kör — a kriptográfia, amit az előző kör javítására írtam

Három blokkoló, és **mind a hármat a harmadik kör javítása hozta be.** Ez a
minta most már nem véletlen: minden kör a saját javításán bukik el, tehát a
javítás maga kap ugyanolyan review-t, mint az eredeti kód.

- **A digest üzenete NEM volt egyértelmű.** `mérő . ":" . referencia` — és a
  mérőkulcs tartalmazhat kettőspontot, a `defineMeter` csak trimmel. A
  `ventstudio` mérő `api:batch-1` referenciával és a `ventstudio:api` mérő
  `batch-1` referenciával ugyanazt az üzenetet adta. Mérve: a második
  jelentés duplikátumként elnyelődött, a válasz 201 volt a MÁSIK mérő nevével,
  száz egység sosem került számlára. Ráadásul a keresés csak a digestre szűrt,
  miközben az egyedi index `(bérlő, mérő, digest)` — egy az indexénél szűkebb
  keresés. Most minden rész **hossz-prefixes** (`9:ventstudio11:api:batch-1`),
  és a bérlő is az üzenet része
- **A titok forgatása felszabadított volna mindent.** Nem volt kulcsazonosító,
  tehát egy `VENTPAY_USAGE_REFERENCE_SECRET` csere minden eddigi digestet
  kiszámíthatatlanná tett volna — mérve, két sor, kétszáz egység. És egy
  KITAKART referenciát soha többé nem lehet újra digestelni, mert az üzenet
  már nincs meg: azok a sorok kézzel sem lettek volna átvihetők. Most a sor
  megmondja, melyik kulcs írta, a keresés pedig minden konfigurált kulcsot
  megkérdez. A forgatás additív; egy kulcs nyugdíjazása a szándékos,
  visszafordíthatatlan aktus
- **A migráció hamis digestet töltött fel.** `encode(sha256(id), 'hex')` —
  helyes alakú, helytelen konstrukciójú érték, amit az alkalmazás soha nem
  számol ki újra; egy ilyen sor batch-e másodszor is kiszámlázható. Egy
  feltöltés, ami nem tud helyes lenni, ne próbálkozzon: a migráció most
  **visszautasítja a nem üres táblát**, és megmondja, mi az ember dolga

És három teszt-lelet, ami többet ért a blokkolóknál:

- **A séma-szerződés nem építette fel a sémát.** Egyetlen `uses()` sem volt
  benne: friss adatbázison kilenc állításból nyolc elhasalt, és csak azért volt
  zöld, mert a Feature-készlet előbb fut. A review ELSŐ mérése is emiatt lett
  hibás. Egy szerződéses teszt, aminek kell egy másik teszt, nem szerződés
- **A kitakarási teszt sosem takart ki.** A tulajdonosi kapcsolat a saját
  munkamenetében fut, és **nem látja a teszttranzakció sorait** — az UPDATE
  nulla sort érintett, a referencia végig olvasható maradt, a teszt mégis zöld
  volt. A packet fő javításának nem volt viselkedési tesztje: a keresést a
  nyers referenciára visszaállítva mind a 123 Metering-teszt zöld maradt. A
  bizonyítás átköltözött a `PruneKernelTest`-be, ahol a fixture-ök a
  tulajdonosi kapcsolaton születnek — ott tényleg megtörténik a kitakarás, és
  utána a jelentés ÚJRA befut az alkalmazás-kapcsolaton
- **Egy általam írt új teszt sem tudott elbukni.** A „keresés a mérőre is szűr"
  tesztet megmérve a szűrő kivétele után mind a 25 teszt zöld maradt — mert a
  mérő benne van a digest üzenetében, tehát a szűrőnek nincs mit kiszűrnie.
  Kivettem: egy teszt, ami nem tud elbukni, rosszabb a hiányánál, mert azt
  állítja, hogy őriz valamit

A KAT vektorok a **`tests/Golden/vectors/`** alá kerültek, teljes értékben. A
korábbi alak nyolc darabra törte a hexát, hogy a GitGuardian ne lássa — de egy
digest nem titok, hanem kimenet, és a darabolás azt tanította volna a következő
szerkesztőnek, hogy a szkennert meg lehet kerülni. Aranymintaként viszont a
tizennegyedik tiltás védi őket, ami pontosan az, amire egy KAT vektornak
szüksége van. A vektorokat egy **független implementáció** állította elő, nem
az ellenőrzött osztály.

Öt beültetett defekt mérte, hogy a tesztek harapnak: az egyértelmű keretezés
visszavétele 4 tesztet, a csak-aktuális-kulcs 2-t, a nyers referenciára
visszaállított keresés 1-et, a migráció feltöltése 1-et buktatott.

### Az ötödik kör — a rétegzés, ami egy réteggel feljebb lyukas volt

Két blokkoló, **megint ebből a körből.** Ötödször. A minta ennyi ismétlés után
nem véletlen, hanem szabály: *a javítás ugyanolyan review-t érdemel, mint az
eredeti kód* — és mindkét mostani blokkoló az előző kör két javításából jött, a
bérlő üzenetbe emeléséből és a kulcsazonosítóból.

- **A forgatás alatt ugyanaz a batch két sort kapott.** Két kulcs ugyanannak a
  referenciának KÉT digestet ad, tehát egy soronkénti digest-oszlop egyedi
  indexe sosem látja, hogy ugyanaz a jelentés. És nem kellett hozzá
  versenyhelyzet: egy gördülő deploy alatt az új pod `{v1, v2}`-t ismer, a régin
  a V2 env még nincs kitöltve, a jelentő újrapróbál és a régire esik. Mérve:
  két sor, kétszáz kiszámlázandó egység egyetlen jelentésre. A védelem így
  visszacsúszott arra az olvasás-majd-írásra, amiről a `DatabaseUsageRecords`
  SAJÁT osztálykommentje mondja ki, hogy nem elég. Most külön
  **identitás-tábla** van, kulcsonként egy sorral: minden helyesírás ugyanabba
  az egyedi indexbe esik, tehát a régi kulcsot ismerő pod beszúrása a másik pod
  sorába ütközik, és megint az adatbázis dönt
- **A nagybetűs bérlő-UUID második identitást adott.** A bérlő az üzenet része
  lett — ez volt a negyedik kör SHOULD-ja —, a `tenant_id` viszont `uuid`
  oszlop, amit a Postgres kanonizál, a digest üzenete meg a nyers szövegformát
  vitte. A `Str::isUuid` kis- és nagybetűset is elfogad, a token `tenantId`
  claim-je érintetlenül jut el idáig. Mérve: két sor, kétszáz egység. Ugyanaz a
  hibafajta, mint a B10, egy réteggel feljebb — az identitás egy harmadik fél
  által megadott szöveg ALAKJÁTÓL függött. A kanonizálás most egy helyen van, a
  `TenantContext::bind()`-ban

És a kör legfontosabb szerkezeti tanulsága, ami nem blokkoló volt:

- **Az emberre szabott őr nem őrzött.** A migráció „utasítsd vissza a nem üres
  táblát" ellenőrzése `count(*)`-ot futtat — a `usage_records`-on viszont
  `force row level security` van, ami a tábla TULAJDONOSÁRA is áll, és a
  migráció nem köt bérlőt. A számolás tehát nullát mond akármilyen tele táblára,
  vagyis az őr pont azt az esetet engedte volna át, amiért létezik. A kézenfekvő
  `set row_security to off` rosszabb lett volna: azzal a Postgres MEGTAGADJA a
  lekérdezést minden olyan szerepnek, amire a policy-k állnak, tehát egy nem
  superuser tulajdonosú telepítésen a migráció sosem futna le. A FORCE-ot a
  számolás idejére levenni az, amit a tulajdonos mindig meg tud tenni

Amit a review helyesnek mért: a netstring-keretezés injektív (kimerítő keresés
1728 kombináción, 0 ütközés), és a nyolc KAT vektor **független
implementációval** (Python `hmac`) újraszámolva mind egyezik.

Amit magamtól javítottam a leletek nyomán: a `verify-deployment` most MINDEN
konfigurált kulcsrést ellenőriz (egyetlen csonka titok bárhol megöli az egész
végpontot, a parancs korábbi alakja mégis „ok"-ot írt fölé), és megszámolja azt
is, hány identitás áll már nem konfigurált kulcson — a kulcs nyugdíjazása az
egyetlen romboló lépés a forgatásban, és eddig semmi nem mondta meg a méretét.
Új emberi kapu: **#59**, a forgatás sorrendjéről.

A „nem tud elbukni" leletekre két válasz született. A kulcsazonosító-minta
tesztje azért nem harapott, mert a rossz címke egyúttal hiányzott a kulcstárból
is — most bele is kerül, tehát az elutasítás egyetlen oka a minta. A keresés
szűrőit pedig **szerkezeti** állítás őrzi (a lekérdezés WHERE-oszlopai lefedik az
egyedi indexet), mert viselkedésből nem megfoghatók — ugyanaz a tesztfajta, ami
a `UsageSchemaGuaranteesTest`-ben már bevált.

Nyolc beültetett defekt mérte, hogy a tesztek harapnak; a két blokkolóé közülük
2 és 1 tesztet buktatott.

### A hatodik kör — a komment, ami az ellenkezőjét állította annak, amit a kód csinált

Egy blokkoló, és **megint ebből a körből.** Hatodszor.

- **A keresés SZŰKEBB volt az egyedi indexnél.** A komment szó szerint azt
  mondta: „Narrower than the unique index is never safe; these are exactly its
  columns" — az index viszont `(bérlő, mérő, digest)`, a `digest_key_id` pedig
  NINCS benne, a keresés mégis a résnévvel PÁROSÍTVA szűrt. Egy extra
  predikátum, tehát szűkebb. Két hétköznapi forgatási lépésen ölte meg a
  `POST /v1/usage`-t: ha az operátor ugyanazt a titkot másolja a következő
  résbe (a forgatás ELSŐ fele), a többsoros INSERT önmagával ütközik az egyedi
  indexen; ha átnevezi a rést változatlan titokkal, a keresés nem találja meg,
  az írás meg belefut. Mindkét esetben a hívó azt a hibaüzenetet kapja, hogy a
  sor „nincs ott" — holott ott van, csak nem az indexet kérdeztük. Most a
  keresés `whereIn` a digesteken, az írás pedig **helyesírásonként** egy sort ír,
  nem résenként

A kör legfontosabb mellékága: **a saját szerkezeti tesztem rögzítette a hibát a
helyén.** Az ötödik körben írt „a keresés WHERE-oszlopai lefedik az egyedi
indexet" teszt megkövetelte, hogy a `digest_key_id` szerepeljen a WHERE-ben —
vagyis épp azt az extra predikátumot, ami a blokkoló volt. Egy teszt, ami harap,
de rossz invariánsra. Most az elvárt oszloplista **magából az indexből** jön
(`pg_index`), és „pontosan", nem „lefedi": ami nincs az indexben, annak a
WHERE-ben sem szabad ott lennie.

A többi lelet nyomán: a `verify-deployment` árva-kulcs ellenőrzése `ACCESS
EXCLUSIVE` lockot vett `lock_timeout` nélkül, egy parancsban, amit a saját
docblockja élesben javasol futtatni — mérve: bármely nyitott olvasó mögött
korlátlanul várt, és a Postgres lock-sora mögé minden későbbi írót is
besorolt, vagyis a végpont megállt. Most `set local lock_timeout` és
`statement_timeout` van rajta: a rossz eset egy megbukott ELLENŐRZÉS, nem egy
megállt végpont. A `rollBack()` helyességét saját teszt őrzi (mérve: `commit`-ra
cserélve semmi nem szólt, és tartósan kikapcsolta volna a bérlő-izolációt az
identitás-táblán). A `down()` mostantól visszautasítja a nem üres identitás-
táblát: a visszagörgetés eldobná az idempotencia-adatot és utána az `up()` sem
engedne előre — mindkét irány zárva. És a hibaüzenet többé nem hivatkozik egy
re-digest parancsra, ami nem létezik.

Két rendszerszintű hiány is bekerült: a `ModuleTableAccessTest` tulajdonosi
térképéből a **teljes Metering modul hiányzott** (más modul nyersen
lekérdezhette a `usage_records`-ot, és az őr nem szólt), és a `usage_records`
egyediségének elvétele után semmilyen adatbázis-kényszer nem követeli meg, hogy
egy fogyasztás-sorhoz tartozzon identitás — ezt ma egyetlen tranzakció tartja,
és egy szerződéses teszt mondja ki, hogy egyetlen írója van. Ez őszintén
kevesebb, mint egy index, és a teszt ki is mondja, hogy az.

A kör egy tesztről azt is megmutatta, hogy **mást mér, mint amit a neve állít**:
a migráció-őr tesztje a nem-tulajdonosi ágat méri, mert a dev és a CI
tulajdonosa superuser, tehát nála a FORCE-levétel no-op. A teszt neve és
kommentje most ezt mondja; a tulajdonosi ág megméréséhez egy nem superuser,
de tulajdonos szerep kellene a teszt-adatbázisban.

### A hetedik kör — a szimmetria hiánya

Egy blokkoló, és a legkínosabb fajta: **ugyanaz a hiba, ugyanabban a fájlban,
húsz sorral lejjebb.**

- **A `down()` őre vak volt.** Az `up()` őrét a hatodik körben azzal javítottam,
  hogy a FORCE-ot leveszem a számolás idejére — húsz sor kommenttel arról, hogy
  egy sima `count(*)` egy FORCE-olt táblán akármilyen tele táblára nullát mond.
  Aztán a `down()` őrét sima `count(*)`-gal írtam meg. Nem superuser tulajdonos
  mellett tehát átengedte volna a visszagörgetést: eldobja az összes identitást,
  és visszateszi az egyediséget a kitakarható referenciára — pont az az állapot,
  aminek a megszüntetéséért a migráció létezik. A dev és a CI tulajdonosa
  superuser + BYPASSRLS, tehát **itt sosem derült volna ki.** Most egy közös
  `countIgnoringRowSecurity()` szolgálja mindkettőt

A kör második nagy leletét magam sem láttam: **az árva-kulcs ellenőrzés éles
forgalom mellett vagy megállítja a végpontot, vagy nem tud választ adni.** A
`lock_timeout` csak a lock MEGSZERZÉSÉT korlátozza; ha megvan az ACCESS
EXCLUSIVE, a számolás alatt minden más blokkol — mérve, egy `POST /v1/usage` a
saját időkorlátjáig állt. A másik irányban bármely nyitott olvasó mellett maga
az ellenőrzés mond „nem tudom"-ot. Egy ellenőrzés, ami éles alatt nem tud
átmenni, olyan, amit megtanulnak figyelmen kívül hagyni. A DDL teljesen kikerült
belőle: most **bérlőnként, a policy alatt** olvas — nulla lock, nulla
sémaváltás.

A mutációs mérés négy javításról mutatta ki, hogy **egyiket sem méri semmi**:
a `down()` őrét, a hiányzó tábla tűrését, a `drop constraint if exists`-et és a
`lock_timeout`-ot. Az ok szerkezeti: a készlet soha nem hív `down()`-t, mert a
`RefreshesSchema` `migrate:fresh`-t használ. Az őrre most van teszt; a két
részleges-állapot tűrésről a migráció docblockja **kimondja, hogy nem méri őket
a készlet**, és hogy kézzel, egy elavult fejlesztői adatbázison lettek mérve —
ami pontosan az az állapot, amiért léteznek.

És egy teszt, amiről kiderült, hogy gyengébb, mint amit a fejléce állít: a
`UsageHasOneWriterTest` a `table('…')` literális alakot kereste, tehát egy
konstansban tartott táblanevű második író **zölden átment rajta**. Most a NÉVRE
keres, idézőjeltől függetlenül, relatív útvonalat listáz, és van önmérése is.
Mérve: a szintetikus második írót mindkét állítás elkapja.

A többi: a kulcsazonosító mintáját most **minden rés** megkapja (egy nem
aktuális rés rossz neve „ok"-ot kapott a telepítés-ellenőrzőtől, és utána minden
`record()` egy nyers driver-kivétellel halt meg, benne a kapcsolat hostjával és
portjával); a helyesírás-dedupálás elnevezési szabályát külön teszt méri (az
eddigi nem tudta, mert ott az aktuális kulcs egyúttal az első is volt); egy üres
helyesírás-halmaz most hangosan megáll, mert az `insert([])` csendben `true`-t
ad, és az identitás nélküli fogyasztás-sor megint kétszer kiszámlázható batch.

### A nyolcadik kör — nulla blokkoló, és két mérési lyuk, ami zölden visszavonható volt

A packet **átment**. Ami maradt, azt a `BACKLOG.md` sorolja fel; két tételt
viszont még ebbe a PR-be tettem, mert nem hibák voltak, hanem **mérési lyukak** —
és pont a kör két legfontosabb javítását hagyták őrizetlenül:

- **A `countIgnoringRowSecurity()` tulajdonosi ága mérhetetlen volt.** A FORCE
  levétele meg volt mérve, de az, hogy a számolás MIT AD VISSZA, nem: a
  visszatérést `return 0;`-ra cserélve és a két őr küszöbét `> 1`-re állítva a
  teljes készlet zöld maradt — vagyis mindkét őr no-op lehetett volna,
  észrevétlenül. Most egy teszt a tulajdonosi kapcsolaton futtatja mindkét
  irányt; mind a három mutáció bukik rajta
- **A bérlőnkénti árva-kulcs olvasás mérhetetlen volt.** A bérlő-kötés egyetlen
  sorát törölve minden zöld maradt — mert a dev és a CI tulajdonosa superuser
  BYPASSRLS-sel, tehát a globális lekérdezés kötés nélkül is őszinte. Élesben,
  ahol a tulajdonos szándékosan nem superuser, ez az egyetlen, amitől az
  ellenőrzés lát bármit is. Az új teszt az alkalmazás-szerepen futtatja a
  parancsot, ami ugyanazt a policy-utat járja

És két valódi hiba, mindkettő szűk felületen:

- **A `finally` megkerülte a saját fertőtlenítő `catch`-ét.** A `catth` ág
  szándékosan csak a kivétel osztálynevét adja vissza, mert a driver üzenete
  viszi a kapcsolat nevét, hostját, portját és adatbázisát — a `finally`-ból
  dobott kivétel viszont PHP-ban FELÜLÍRJA a `catch` visszatérési értékét, és
  akkor a nyers üzenet mégis a telepítési riportba kerül. A realista kiváltó ok
  egy kapcsolatvesztés a ciklus közben. A `check()` általános ága is ezt tette
  minden ellenőrzésre
- **Egy `2026` nevű kulcsrés `int`-té alakul.** A PHP a decimális tömbkulcsot
  visszaalakítja egésszé, és a `(string)` cast az ÉRTÉKADÁSNÁL nem állítja meg —
  az előző kör N14-es javítása tehát no-op volt, csak a `TypeError` költözött
  odébb, miközben a telepítés-ellenőrző „ok"-ot írt fölé. A címke most **betűvel
  kezdődik**: egy azonosító, ami nem lehet egész szám, a legolcsóbb módja annak,
  hogy végig string maradjon

**Nyolc kör mérlege.** Tizenhat blokkoló, és az elsők után **mind a saját
előző kör javításából jött**. A minta annyira megbízható lett, hogy szabállyá
érdemes tenni: *a javítás ugyanolyan review-t kap, mint az eredeti kód* — és a
review első kérdése az legyen, hogy az előző kör mit hozott be. A másik
állandó: egy zöld teszt lehet zöld rossz okból, és ezt csak mutáció mutatja meg
— ebben a packetben hatszor fordult elő, hogy egy általam írt új teszt nem
tudott elbukni, egyszer pedig hogy a hibát rögzítette a helyén.

- **nem definiál mérőt a katalógusból.** Egy ár a KULCSRA hivatkozik; a mérő
  egysége és aggregációja olyan tudás, amit a katalógus nem hordoz. Egy
  elgépelt kulcs egy áron ma addig csendes, amíg valaki fogyasztást nem jelent
  rá — akkor viszont hangosan 422
- nem ad sávos (tiered) mért árazást: a `PriceCalculator` ismeri a sávokat, de a
  mért ár ma egységár × mennyiség. A sávos mért árazás a v2 „usage-based árazás
  mélyítése" tétele (spec 23)
- nem ad fogyasztási riportot — a `GET /v1/reporting` a futási ütemről szól, és
  a mért előfizetés ott továbbra is `usage_based` néven kimarad belőle, mert a
  havi összege a hónap végéig nem ismert

---

## M5 állapota — az admin SPA BLOKKOLVA, a sor folytatódik (2026-09-17)

| Packet | Állapot |
|---|---|
| M5.1 — Admin SPA + money rail | 🟢 **felszabadult (2026-09-21)**: `@venture-co-group/design` és `/ui` publikálva |
| M5.2 — ventOS reporting API | ✅ kész (PR #29) |
| M5.2b — `@venture-co-group/sdk` generálás | 🟢 **felszabadult (2026-09-21)**: a csomag publikálva · **út eldöntve 2026-09-24: a ventPay generál** (lásd „Tulajdonosi döntések”) |
| M5.3 — Kimenő webhook-kézbesítés | 🟡 folyamatban |

**Miért M5.3, ha a fázistervben nincs ilyen packet.** Az M5.1 és az SDK külső
csomagokon áll, amiket a szabály tiltja lokálisan pótolni; az M6-ot a tulajdonos
elhalasztotta. A fázistervben tehát nem maradt nem blokkolt packet — viszont a
spec 19.2 **kimenő webhook-kézbesítése egyáltalán nincs megépítve**, és az egész
M6 ezen áll: a ventSign, a ventCookie és a többi család-app ebből tudja meg, hogy
egy előfizetés változott. A `config/ventpay.php` már hordozza a spec 19.2
újrapróbálási létráját, a Horizon-terv a `webhooks-out` sort — csak a kézbesítés
maga hiányzik. Ez tehát nem új scope, hanem egy kihagyott lépcsőfok a meglévő
úton. Ha a tulajdonos másképp sorolná, egy mondat visszafordítja.

---

## M5.2 packet állapota — Reporting API (2026-09-17)

Ág: `feat/m5-reporting`. Spec 18.1, 20.1.

- [x] **három csak olvasható végpont** `reporting.read` scope mögött: futási
      ütem, előfizetői bázis, főkönyvi tételek. Csak `GET` van bejegyezve, tehát
      írásra a router 405-öt ad — nem 404-et, ami azt üzenné a hívónak, hogy
      elgépelt
- [x] **minden válasz megmondja, hogy ELŐZETES-e.** Amíg a `LEDGER_AUTHORITATIVE`
      hamis, a számok az üzemi táblákból jönnek, nem a könyvekből. Egy mező
      olcsóbb, mint utólag elmagyarázni annak, aki döntést hozott egyre
- [x] **az MRR normalizálása VÉGIG PONTOS, egyetlen kerekítéssel a végén.**
      Előfizetésenként kerekítve ezer éves csomag ezer forintot veszít havonta,
      és a hiba nem zaj, hanem egy irányba dőlő torzítás, ami a vevőszámmal nő.
      A tételek pontos törtként gyűlnek — egész számláló egész nevező felett,
      nevező szerint kosarazva, a kosarak a legkisebb közös többszörösükön
      összevonva. Float sehol
- [x] **az ARR a PONTOS összegből jön, nem a kerekített haviból.** 100 000 évente
      100 000 évente; a kerekített 8333 tizenkétszerese 99 996 lenne
- [x] **property-based teszt**, a `.claude/rules/money.md` szerint. Nem második
      implementációval — az ugyanazt a hibát követné el —, hanem magának a
      „fél felfelé" kerekítésnek a definíciójával, pontos egész aritmetikával:
      |N − r·D| · 2 ≤ D, és döntetlennél a nullától elfelé. Ez egyszerre zárja
      ki a köztes kerekítést és a rossz irányt
- [x] **ami nem bevétel, az meg van SZÁMOLVA, nem elhallgatva.** A próbaidő és a
      használatalapú ár darabszámmal szerepel: egy ütem, ami csendben kihagy
      előfizetéseket, nem egyeztethető a vevőlistával. A használatalapú ár havi
      összege a hónap végéig nem ismert — nullaként beszámítva az ütem alábecsül,
      kitalált számmal még rosszabb
- [x] **a devizás ütem megmondja, MILYEN ÁRFOLYAMON lett forint** (jegyzés-azonosítók,
      a legrégebbi jegyzés napja, elavultság). Enélkül egy szám, ami azért mozdult,
      mert az árfolyam mozdult, nem különböztethető meg a növekedéstől. Amit nem
      lehetett átváltani, az meg van NEVEZVE — kihagyva a forintos összeg
      csendben kisebb lenne a valóságnál
- [x] **kurzoros lapozás, soha nem offset.** Egy offsetes lap elmozdul az olvasó
      alatt: közben új tétel születik, és az olvasó tételeket hagy ki — egy
      főkönyvi exportban ez hiányzó pénz. A kurzor a monoton `sequence`, nem az
      időbélyeg: az `occurred_at` precizitása nulla, tehát két azonos
      másodpercben könyvelt tétel megkülönböztethetetlen
- [x] **a modulhatárok Query-objektumokon keresztül.** A Reporting egyetlen
      másik modul tábláját sem olvassa: az előfizetések mondják meg, mely
      terhelés hordoz pénzt, a katalógus, hogy mennyibe kerül, az Fx, hogy az
      mennyi forint, a ledger pedig, hogy bármi hivatalos-e. Négy határ, és az
      alternatíva — négy join egy lekérdezésben — gyorsabb lenne, és ez a fájl
      lenne a hely, ahol a „mi számít bevételnek" másodszor is eldől
- [x] **a riport-olvasás SEMMIT nem ír**, és ezt nem a modulhatár-teszt méri,
      hanem magának a kérésnek a lekérdezései

### Amit a packet KÖZBEN talált

- **a séma-paritás csak a `/v1/subscriptions/` útra vonatkozott.** Hat
  katalógus-végpont dokumentálatlan volt — és mivel a `@venture/sdk` ebből a
  fájlból generálódik, azok a végpontok egyszerűen **nem léteztek volna a
  kliensben**, hangtalanul. A séma most teljes, a paritás mindkét irányban
  őrzött (bejegyzett-de-nem-dokumentált ÉS dokumentált-de-nem-létező)
- **két művelet nem nevezte meg a scope-ját** a sémában (`/subscriptions/{id}/preview`
  és `/change`), pedig a router mindkettőre követel. Az új teszt azonnal
  kifogta. A `security` blokk hiánya nem „nyilvános végpont", hanem elfelejtett sor
- **a ledger „egyetlen belépési pont" őre minden érintésre illeszkedett, nem csak
  az írásra.** A riport olvasó lekérdezése elbukott rajta. Nem engedélylistával
  oldottam meg — egy puszta kivétel azt jelentené, hogy a fájlba HOLNAP beírt
  `insert()`-et már semmi nem fogja meg —, hanem az őr most megkülönbözteti az
  olvasót az írótól, és az olvasónak meg is tiltja az írást

### Amit ez a packet NEM csinál

- **nincs admin SPA (M5.1).** A tizenegy képernyő `@venture/design` és
  `@venture/ui` csomagokon áll, amik nincsenek meg, és a szabály tiltja a
  lokális pótlásukat. HUMAN-QUEUE #56
- **nincs SDK-generálás.** A `@venture/sdk` nem ebben a repóban él; ami innen
  megtehető — a teljes séma és a kétirányú paritás-őr —, az kész. #56
- nem számol churn-ARÁNYT, csak a két részét. Egy arány elrejti, melyik szám
  mozdult: a nevező esésétől megduplázódó churn más üzleti esemény, mint a
  távozóktól megduplázódó
- nem ad exportot (CSV/XLSX) — a spec 20. említi, de a lapozott JSON-ból
  előállítható, és a formátum az admin UI kérdése

---

## M4 lezárva (2026-09-17)

| Packet | Ág | PR | Amit a review megfogott |
|---|---|---|---|
| M4.1 — Ledger-leképzés + aranyminta | `feat/m4-ledger` | #24 | `tax_minor: null` → kiegyensúlyozatlan tétel; jóváíró bizonylat kifizetetlenre; a 02-es fixture árfolyama úgy volt megválasztva, hogy a soronkénti és a tételenkénti átváltás EGYBEESSEN |
| M4.2 — Dunning | `feat/m4-dunning` | #25 | egy `ForbiddenTransition` az egész bérlői futást megölte; minden kivétel végleges `unknown` lett; a bizonylat `open` maradt leírás után; `payment_methods` döntetlen rendezés |
| M4.3 — Entitlement | `feat/m4-entitlements` | #26 | a cache-érvénytelenítés SOHA nem futott (hiányzó esemény + hiányzó `customer_id`); az `incomplete` kipányvázatlan; a saját fail-open elnyelte a `forget()` hibáit; olvasás-írás verseny |
| M4.4 — Token | `feat/m4-tokens` | #27 | a duplikátum-ág HALOTT KÓD Postgres alatt; tenant-szintű kulcs másik tárcára; az audit `[redacted]`-et írt a mennyiség helyére; a token→ledger ág nem létezik, és ezt egyszer tévesen jelentettem megoldottnak |

### A fázis tanulsága, egy mondatban

**Egy zöld teszt lehet zöld rossz okból** — mert két számítás a választott
bemeneten egybeesik (FIFO-sorrend, bérlői zóna vs UTC, az etag bemenetei, a
lecsatolt kártya és a mandátum átfedése, egy összeg, ami mindkét sorrendre
teljesül), vagy mert a teszt olyan bemenetet épít, amit a valódi út soha nem
állít elő (az entitlement-érvénytelenítés payloadja, az aranyminták kézzel
gyártott eseményei), vagy mert olyan állapotra fut, ahol az állítása üresen
igaz. Négy packetben nyolcszor.

**És az időbélyeg arra válaszol, MIKOR — arra soha, hogy MILYEN SORRENDBEN.**
Négy tábla kapott monoton `sequence` oszlopot: `fx_rates`, `payment_methods`,
`token_transactions`, és ugyanez a hiba bukott ki a dunning ütemezett idejének
zónájánál. A `timestampsTz()` precizitása Laravel 12-ben **0**, a Postgres
másodpercre kerekít.

**Egy bukott utasítás Postgresben az EGÉSZ tranzakciót abortálja** (SQLSTATE
25P02). Ezt négyszer tanultuk meg: `DatabaseIdempotencyStore`, `DatabaseOutbox`,
a dunning-kísérletek, és kétszer a tokeneknél. A duplikátum-kezelő ág
beágyazott tranzakció (savepoint) nélkül **pont abban a versenyben halott kód,
amire íródott**.

### Ami az M4-ből emberi kapura vár

#1 (számlatükör + öt könyvelői kérdés) · #45 (adótanácsadói megerősítés) ·
#52 (token-lánc ÁFA + tokenenkénti érték) · #53 (ügyfél-törlési útvonal) ·
#54 (token-mozgások megőrzése / tömörítés) · #55 (a helyesbítő ledger-ága)

---

## M4.4 packet állapota — Token (2026-09-17)

Ág: `feat/m4-tokens`. Spec 16.

> A spec maga jelöli ki a packet gerincét: „Ugyanaz a kulcs kétszer nem von le
> kétszer. **Ez a legfontosabb szabály az egész modulban.**"

- [x] **a fogyasztási kulcs UNIQUE INDEX, nem ellenőrzés.** A fogyasztást egy
      külső szolgáltatás jelenti — egy lezárt aláírás —, és az ilyen jelentés
      újrajátszódik: egy háromszor megérkező webhook három tokenbe kerülne, és
      a vevő azt látná, hogy a csomagja harmadannyit ér. Két egyidejű jelentés
      mindegyike „még nincs sor"-t lát; ilyet versenyhelyzet nélkül csak az
      adatbázis tud eldönteni
- [x] **az ismételt hívás a MEGLÉVŐ mozgást adja vissza, nem hibát.** Egy
      kivétel arra kényszerítené a hívót, hogy megkülönböztesse a duplikátumot
      a valódi hibától — és a legtöbb hívó ezt rosszul teszi
- [x] **nulla egyenlegnél megáll** (`InsufficientTokens`, HTTP 409). Egy csendben
      negatívba csúszó egyenleg azt jelentené, hogy a szolgáltatás ingyen fut,
      amíg valaki észre nem veszi — a vevő pedig meglepetésként találkozik a
      tartozással. A részben fedezett fogyasztás sem megy át félig
- [x] **overdraft csak explicit engedéllyel, limitig** — és a limitet az
      adatbázis is őrzi, nem csak az alkalmazás
- [x] **az egyenleg materializált, de származtatható**, és egy kétszáz véletlen
      mozgást futtató teszt bizonyítja, hogy a kettő megegyezik. Csak az összeget
      tárolva a „miért 47 az egyenlegem" megválaszolhatatlan; csak a sorokat
      tárolva minden egyenleg-lekérdezés teljes olvasás
- [x] **FIFO, feljegyezve.** A fogyasztás rögzíti, MELYIK tételből vont le
      (`token_allocations`) — enélkül a „legrégebbi tokenek járnak le" állítás
      becslés két összegből, és a kétszer vásárló vevő a rosszakat veszíti el
- [x] **a lejáratkor csak a MARADÉK évül el.** A már elköltött rész a
      fogyasztáskor lett bevétel; újra leírva kétszer számolnánk el ugyanazt
- [x] **a lejárat kétszer futtatva sem ír le kétszer**, és a lejáratás
      pillanatában újraolvas a zár alatt: egy közbeeső fogyasztás különben a
      vevő valódi egyenlege alá nyomná a tárcát
- [x] **`token.balance_low` az ÁTLÉPÉSKOR**, nem minden fogyasztásnál. Egy
      figyelmeztetés, ami mindig jön, a fiók normál állapotává válik, és onnantól
      senki nem olvassa el. Feltöltés után újra élesedik
- [x] a végpontok KÉT kulcsot ismernek: a platformét (ugyanaz a KÉRÉS ugyanazt a
      választ kapja) és a domainét (ugyanaz az ALÁÍRÁS egyszer kerül pénzbe,
      akárhány kérésből). A kettő nem versengő, más rétegben véd

### Amit a packet KÖZBEN talált

- **negyedszerre ugyanaz a hiba**: a FIFO `created_at` szerint rendezett, ami
  precision-0 — fagyasztott órán két tétel azonos időbélyeget kap, tehát a
  sorrend a véletlen UUID-re esett vissza. A teszt egyedül futva szerencséből
  ment át, a másik fájllal együtt elbukott. Monoton `sequence` lett belőle,
  ahogy az `fx_rates`-nél és a `payment_methods`-nál. **Az időbélyeg arra
  válaszol, MIKOR — arra soha, hogy MILYEN SORRENDBEN**

### Amit a review megfogott

- **a duplikátumkulcs-kezelő ág HALOTT KÓD volt** — pont abban a versenyben,
  amire íródott. Postgresben a hibára futó INSERT az egész tranzakciót
  abortálja (SQLSTATE 25P02), így a `catch`, ami a meglévő mozgást adná
  vissza, maga is hibára futott: a hívó 500-at kapott, és újrapróbálkozáskor
  másodszor is levont. A teszt zöld volt, mert szekvenciálisan hívta a
  végpontot — ott az előzetes ellenőrzés elkapta a duplikátumot, és a
  `catch`-ig el sem jutott a vezérlés. Beágyazott tranzakció (savepoint) lett
  belőle. **Harmadszor ugyanez a hiba a projektben**
- **a fogyasztási kulcs unique indexe tenantra szól, nem tárcára.** Ugyanannak
  a tenantnak két tárcája ugyanazzal a kulccsal egymás mozgását kapta volna
  vissza — a „duplikátum" válasz egy másik tárca terheléséről szólt volna.
  `sameWalletOrRefuse()` összeveti a tárcát és a mennyiséget is, és eltérésnél
  `ConsumptionKeyReused` (409): egy kulcs, ami mást jelent, hívói hiba, nem
  ismétlés
- **a token→ledger ág NEM LÉTEZIK, és az első javítás ezt tévesen jelentette
  megoldottnak.** Az első kör azt találta, hogy a modul `token.*` néven ad ki
  eseményt, a leképzés meg máshogy kulcsol; átneveztem `token_wallet.*`-ra, és
  „megjavítva" címszóval küldtem tovább. A második kör kimérte: a leképzés
  kulcsai `tokens.consumed` / `tokens.expired` / `token_package.purchased`, és
  **ilyen nevű eseményt a kódbázisban senki nem bocsát ki** — sem az átnevezés
  előtt, sem utána. Az átnevezés jó döntés volt (a `token.*` név azt sugallta
  volna, hogy könyvelhető), de a lánc nyitott, és a #52 alatt áll: a
  kötelezettség feloldásához tokenenkénti érték kell, amit senki nem árazott be.
  Kitalált értéken könyvelni rosszabb volna
- **és ez a hibaosztály nem a tokeneké.** A leképzés tizenegy kulcsából
  **hatnak** nincs kibocsátója (`billing_document.credited`, `psp_fee.observed`,
  `dispute.fee_charged` és a három token-esemény). A hiba jele a NULLA: egy nem
  érkező esemény nem dob kivételt, a mérleg egyensúlyban marad, a kötelezettség
  meg ott ül a számlán. Az aranyminták nem fogják meg, mert **kézzel gyártott
  eseményeket etetnek a mapperbe** — pontosan olyan bemenetet, amit a valódi út
  soha nem állít elő. Új szerződéses teszt
  (`tests/Contract/LedgerMappingsHaveProducersTest.php`) követeli meg, hogy
  minden leképzéshez legyen kibocsátó, vagy egy emberi kapura hivatkozó,
  kimondott halasztás
- **az audit a mennyiséget `[redacted]`-ként írta le.** A redakció
  SUBSTRINGGEL illeszt, a tiltólistán rajta van a `token`, tehát a `tokens`
  nevű mező kiredaktálódott: a nyom szerint történt egy terhelés egy adott
  aláírásra, ismeretlen mennyiséggel. Pont az az egy szám hiányzott, amiért a
  sor megszületett — és az `audit_logs` append-only, nyolc évig áll, tehát
  visszamenőleg javíthatatlan lett volna. `quantity` lett belőle, és most van
  teszt, ami a sor TARTALMÁT nézi
- **az overdraften elköltött tokent egyetlen tétel sem fedezte**, és egy
  későbbi vásárlás után is fedezetlen maradt: az egyenleg visszaállt, de a
  FIFO lejáratás nem látta, mit költöttek el belőle. `settleOverdraft()` a
  vásárláskor először a korábbi fedezetlen fogyasztásokat allokálja az új
  tételre
- **és a meglévő „egyenleg = mozgások összege" teszt ezt SOHA nem fogta volna
  meg**: az egyenleg a mozgásokból jön, az allokációktól függetlenül — zöld
  maradna akkor is, ha az `allocate()`-et teljesen kivennénk. A hiányzó
  állítás három invariáns, és a harmadik az, ami a `settleOverdraft()`
  helyességét egyáltalán kimondja: **nyitott tétel és fedezetlen fogyasztás
  soha nem létezik egyszerre**. Rögzített maggal fut, hogy a talált hiba
  reprodukálható legyen; magvetés nélkül háromból egyszer a hibás kódra is zöld
  volt — mérve
- **az `open()` ugyanazt a halott ágat hordozta, mint a `consume()`.** A B1
  javítása csak a fogyasztást tette savepointra; a tárcanyitás duplikátum-ága
  ugyanúgy 25P02-vel halt volna. Egy tranzakcióban futó hívóból — egy
  számlázási futásból, egy provisioning lépésből — ez a normál eset, nem az
  egzotikus

### Kontraktus-változás (2026-09-17)

- **`POST /v1/tokens/consume` ismeretlen termékre 404 `token-wallet-not-found`,
  nem 409 `insufficient-tokens`.** A végpont többé nem nyit tárcát. Korábban
  sikeres kérés nem lett hibás — egy frissen nyitott tárca egyenlege és
  overdraft-limitje is nulla, tehát a régi úton a fogyasztás MINDIG elbukott —,
  de a HIBAKÓD változott: aki a `type` mezőre ágazott el, most az általános
  404-es ágán kapja meg. Amíg integrált fogyasztó nincs, ez elfogadható; egy
  élő fogyasztó előtt már törés lenne, és a `/v1` szabálya szerint nem mehetne

### Amit ez a packet NEM csinál

- **nincs auto-feltöltés.** A spec opcionálisnak jelöli (16.3), és a MIT-ként
  való terhelés a katalógus `one_time` tételén, bizonylaton és fizetésen át
  vezet — az a lánc a Billing dolga, és külön packet. Amíg nincs, az alacsony
  egyenleg eseménye szól, és a vevő maga tölt fel
- nem küld értesítést: a `token.balance_low` esemény kimegy, az e-mail a
  ventMailé
- a token-csomag ÁRA a katalógusban él; ez a modul a darabszámot kezeli, és a
  kettő összekötése a #52 alatt nyitott kérdés (a token-lánc ÁFA-kezelése)
- **nem könyvel.** A `token_wallet.*` események fogyasztóknak szólnak; a
  főkönyvi ág a #52 mögött áll, és a szerződéses teszt ezt ki is mondja
- a lejáratás egy bérlő ÖSSZES lejárt tételét memóriába húzza, `limit` nélkül.
  Egy hosszabb kiesés utáni első futáson ez sok sor. Teljesítmény, nem
  helyesség — a szakaszolás akkor kerül be, amikor van mérés, ami indokolja

## M4.3 packet állapota — Entitlement (2026-09-17)

Ág: `feat/m4-entitlements`. Spec 15.2–15.3.

> A kérdés nem az, hogy mit tud a rendszer az ügyfélről, hanem hogy a fogyasztó
> app mit tehet, ha a ventPay **nem érhető el**. Ezért pillanatkép a válasz, nem
> jogosultság-kiértékelés.

- [x] **három hozzáférési szint, nem logikai érték.** A középső a lényeg: aki
      nem fizetett, megtartja az adatát és nem tud hozzáírni. Igen/nem
      jogosultsággal minden fogyasztó appnak választania kellene aközött, hogy
      kizárja az embereket a saját munkájukból, vagy ingyen adja a szolgáltatást
- [x] **a lépcső TELJES függvény**: minden előfizetői állapotra van válasz,
      `default` ág nélkül. A veszélyes alapértelmezés a `Full` lenne — egy
      leképezetlen állapot kiadná a fizetős terméket
- [x] **a késedelmes még teljes hozzáférést kap.** Aki az első sikertelen
      terhelésnél kizárja az ügyfelet, olyan vevőt veszít el, aki csak
      elfelejtette frissíteni a kártyáját
- [x] **a visszavont jogosultság SEMMIT nem sorol fel.** A séma is zárja: egy
      „visszavonva, ötven projekt" sort az első fogyasztó, aki a funkciókat nézi
      a hozzáférés ellenőrzése nélkül, megadja — és nem is téved, a kettőt
      egyezőnek várni jogos. **Ezt a kényszer fogta meg, nem a teszt**
- [x] **több előfizetésnél a TÖBBET adó dönt**, holtversenynél a később lejáró.
      Különben a kizárás a sorok véletlen sorrendjén múlna
- [x] **az ETag a tartalomtól függ, a sorrendtől nem.** Rendezetlen
      funkciólistával minden lekérdezés más etaget adna, a fogyasztó app
      folyamatosan frissítene, és a valódi változás elveszne a zajban
- [x] **`entitlement.changed` CSAK valódi változásra.** Egy minden olvasásra
      kiadott esemény megtanítja a fogyasztót, hogy ne figyeljen oda — és akkor
      az az egy, ami számít, a zajba érkezik
- [x] **a pillanatképek verziózva**, append-only granttal. A kérdés hónapokkal
      később érkezik: „mit tudott csinálni az ügyfél tizennegyedikén, amikor azt
      mondja, hogy nem engedte az exportot"
- [x] **a gyorsítótárat esemény érvényteleníti, nem a lejárat.** Aki most
      fizetett, ne várjon ki egy TTL-t — az az a pillanat, amikor a
      legvalószínűbben nézi
- [x] `GET /v1/entitlements?customer_ref=…`, idézőjeles ETag fejléccel. Az
      ismeretlen hivatkozás **404**, nem üres jogosultság: a kettő különbözik —
      az egyik a fogyasztó app konfigurációs hibája, a másik egy nem fizető
      ügyfél

### Amit a packet KÖZBEN talált

- **a szerződéses teszt megint modulhatárt fogott**: az Entitlements a
  `customers` és a `subscriptions` táblát olvasta közvetlenül. Két szerződés
  bővült — `Customers::findByExternalRef` és `Subscriptions::forCustomer` —, és
  az utóbbi szándékosan MINDEN állapotot ad vissza: hogy melyik előfizetés
  számít, nem a Subscriptions dolga eldönteni
- a `Catalogue` kapott egy `plan()` metódust: a plan kulcsa a katalógus saját
  szava a saját dolgáról, tehát elkérni a határ működése, nem a megsértése
- **egy mutáció ekvivalensnek bizonyult**: a gyorsítótár kulcsából a bérlőt
  elhagyva sem bukik teszt — a vevőazonosító UUID, tehát bérlők között nem
  ütközik. A előtag védekezésből marad, de nem tartja a határt; a határt az RLS
  és a szerződések tartják

### Amit a biztonsági review megfogott (PR #26)

Két blokkoló, és az első pontosan az a hibaforma, amit három packet óta
keresek — csak most a saját tesztemben:

- **a gyorsítótár-érvénytelenítés az ÉLES eseményúton egyáltalán nem futott
  le.** Két független ok: a `subscription.canceled` — az egyetlen esemény, ami
  hozzáférést VESZ EL — kimaradt a névlistából, a `subscription.changed`
  payloadja pedig soha nem hordozott `customer_id`-t, tehát a listener azonnal
  visszatért. A tesztem azért volt zöld, mert **maga állította elő azt a
  payloadot, amit a kód várt** — olyat, amilyet a rendszer soha nem gyárt. A
  többi teszt `Cache::flush()`-sal kerülte meg a kérdést. Élesben ez azt
  jelentette, hogy a lemondott ügyfél a teljes TTL-ig `full` hozzáférést kap,
  és mivel a pillanatkép csak cache-miss esetén íródik, `entitlement.changed`
  sem keletkezik — a fogyasztó app pedig hetekig cache-el. Most minden
  `subscription.*` esemény viszi az ügyfelet, a listener előtag szerint
  illeszt, és a teszt a tranzíciótól a relayen át megy végig
- **az `incomplete` és `incomplete_expired` állapotot semmi nem rögzítette.**
  A reviewer `Full`-ra állította mindkettőt, és a 2127 tesztes készlet zöld
  maradt: a regisztrált, de soha nem fizető ügyfél megkapta volna a fizetős
  terméket. A látszólagos védelem — „minden állapotra van válasz" — vákuumban
  igaz volt, mert egy enumot visszaadó `match`-re a „kapott valamit" állítás
  mindig teljesül. Most állapotonként megnevezett elvárás áll, plusz egy teszt
  arra, hogy a felsorolás lefedi az összes állapotot

További javítások ugyanebből a körből: a próbaidős előfizetés többé nem győzi le
a fizetőt (a nagyobb funkciókészletet adta volna ki a próbaidő végével mint
`valid_until`); az etag a plantól és az érvényességtől is függ, és ezt most
teszt rögzíti; a pillanatkép beszúrása savepointot kapott (egy elkapott
egyediség-hiba különben megmérgezte volna a hívó tranzakcióját); a gyorsítótár
kiesése nem viszi magával a választ; a `If-None-Match` valódi 304-et kap; az
OpenAPI leírás követi a végpontot; és az `entitlement_snapshots` megőrzési
szabálya végre kap végrehajtót — a legfrissebb sort kortól függetlenül megtartva,
mert az az érvényes jogosultság.

A migráció mostantól kimondja, hogy ez **megfigyelési napló**: a sor akkor
íródik, amikor valaki kérdez, tehát a `created_at` az első ÉSZLELÉS ideje, nem
a változásé. Aki innen időpontra következtet, téved — az a
`subscription_events`-ben van.

### A második review-kör után

Blokkoló nem volt, de a kör egy **visszalépést** talált, amit én okoztam a
javítás közben:

- **a cache-hibatűrés az ÉRVÉNYTELENÍTÉS hibáját is elnyelte.** Az olvasásnál a
  fail-open helyes — az adatbázis tud válaszolni —, de a `forget()` csendes
  bukása azt jelenti, hogy a relay kézbesítettnek jelöli az eseményt, soha nem
  próbálja újra, és a lemondott ügyfél a TTL végéig megtartja a terméket. A
  javítás előtti állapotban a kivétel kiszállt és az outbox újrapróbálta. Most
  az érvénytelenítés **hangosan** bukik
- **a verseny az olvasás és az érvénytelenítés között megmaradt**, és a
  fenti javítás után ez lett az egyetlen út, amin a lemondott ügyfél megtartja a
  terméket. Generációs kulcs oldja meg: az olvasó a számítás ELŐTT kiolvassa a
  generációt és oda ír; ha közben érvénytelenítés jön, a generáció mozdul, és
  amit az olvasó ír, egy olyan kulcs alá kerül, amit többé senki nem olvas
- **a `dunning.*` és a fizetési ág érvénytelenítését egyetlen teszt sem fedte**,
  pedig a packet saját indoklása („aki most fizetett, ne várjon ki egy TTL-t")
  éppen erre hivatkozik. A 304-logika `*` és vesszős-lista ága ugyanígy
- **a prune új, ROMBOLÓ ága teszt nélkül ment be**: owner-kapcsolaton törlő,
  az append-only grantot megkerülő művelet személyes adaton. Mostantól két
  teszt fedi — és a szabály szigorodott: a legfrissebb sort csak akkor tartjuk
  meg kortól függetlenül, ha még ad is valamit. Egy `revoked` sor nem „a
  hatályos jogosultság", hanem éppen annak a hiánya
- a többes AKTÍV előfizetés **nem támogatott modell** — a resolver ezt most
  kimondja ahelyett, hogy csendben egy nyertest választana

### Amit ez a packet NEM csinál

- **a `@venture/sdk` fail-open kliense az M5** — az a csomag nem ebben a
  repóban él. Amit ez a packet ad hozzá, az a feltétele: egy ELTÁROLHATÓ válasz
  etaggel és `valid_until`-lal, amiből a fogyasztó app a kimaradás alatt is
  tud dolgozni
- nem dönt hozzáférésről a fogyasztó app helyett: a választ adja, a
  kikényszerítés ott történik, ahol a funkció van
- a `ventpay.entitlements.grace_hours` a KLIENS türelmi ideje — a szerver nem
  használja, és ez így helyes

## M4.2 packet állapota — Dunning (2026-09-17)

Ág: `feat/m4-dunning`. Spec 15.

> A fokozatosság szándékos: az azonnal kizárt ügyfél nem jön vissza, a végtelen
> türelem pedig ingyen szolgáltatás. A kettő között a HIBAKÓD dönti el, hogy
> egyáltalán van-e értelme újra kérdezni.

- [x] **az ütemterv konfiguráció** (`ventpay.dunning.schedule_days`). Az
      újrapróbálás időzítése kereskedelmi döntés, ami a számokkal változik —
      telepítés legyen, ne kiadás
- [x] **a kísérletek munkanapi ablakban, a BÉRLŐ zónájában.** A hétvégi retry
      mérhetően kevesebbet hoz vissza, egy elégetett kísérlet pedig egy
      elvesztett ügyfél. A zóna azért kell, mert hajnali fél egy Budapesten már
      hétfő, UTC szerint még vasárnap — és a kísérlet egy nappal csúszna.
      **Ezt a hibát a saját tesztem kétszer nem fogta meg:** a hétvégi tolás és
      a szigorú sorrend a két értelmezést a legtöbb bemeneten egymásra viszi,
      úgyhogy kerestem egy olyat, ahol tényleg eltérnek
- [x] **két kísérlet nem eshet egy napra.** „5. nap" és „7. nap" hétfőről indulva
      a hétvégi tolás után ugyanarra a hétfőre esne — két terhelés egy napon egy
      elpazarolt kísérlet és egy bosszús ügyfél
- [x] **a lopott kártyát NULLA alkalommal próbáljuk újra, és a fizetési mód
      azonnal megy.** A nulla retry önmagában a tokent a fájlon hagyná, és a
      következő megújítás megpróbálná — ez a tiltott retry, egy hónappal később
- [x] **az erős ügyfélhitelesítés nem néma retry**, hanem kérés az ügyfél felé
- [x] **a „nincs mivel fizetni" nem elutasítás.** A kihagyott kísérlet nem
      fogyaszt ütemtervet: holnap sem lesz kártya, és a kimerülés úgy érne
      véget, hogy senkinek nem szóltunk
- [x] **egy bizonylatra egy folyamat**, unique indexszel. Kettő két terhelést
      jelentene ugyanarra a számlára
- [x] **a lezárt folyamatot egy késői hibaesemény nem támasztja fel** — egy
      újrajátszott webhook nem indíthat követelést egy rendezett számlára
- [x] **az entitlement-lépcső a NAPTÁRT követi, nem az ütemtervet.** Az ütemterv
      a hetedik napon elfogy, a lépcső a harmincadikig megy: feladni a kártyát
      nem ugyanaz, mint feladni az ügyfelet
- [x] **a behajthatatlanság a LEMONDÁSKOR mondódik ki**, nem a kimerüléskor — a
      hetedik napon még visszük az ügyfelet. Az esemény viszi az ÁFA-bontást,
      tehát a ledger fel tudja dolgozni (M4.1)
- [x] a kísérlet-tábla **append-only** granttal: „négyszer terheltétek meg a
      kártyámat" kérdésre olyan válasz kell, amit nem lehetett utólag rendezni

### Amit a packet KÖZBEN talált

- **a szerződéses teszt négy modulhatár-sértést fogott meg**: a Dunning a
  `billing_documents`, a `payment_methods` és a `payments` táblát olvasta
  közvetlenül. A Payments szerződése ezért kapott egy `usablePaymentMethodFor`
  metódust — a „használható" az ő szava: egy leválasztott sor létezik, de soha
  nem terhelhető, és ezt egy hívónak tudnia kellett volna, aztán elfelejtette
  volna
- **a leválasztandó kártya a BUKOTT fizetésé**, nem az ügyfél aktuálisa. A kettő
  pont akkor tér el, amikor számít — és a rossz leválasztása a lopott kártyát a
  fájlon hagyja, miközben egy jót töröl
- **az ütemezett időpont zónástul került az adatbázisba**, tehát a budapesti
  10:00 UTC 10:00-ként íródott be: minden kísérlet két órát csúszott. A
  `timestamptz` oszlop pillanatot tárol, nem falióra-időt

- **a tárolt kártyák sorrendje nem volt eldönthető.** A `usablePaymentMethodFor`
  a `created_at` szerint kereste a legutóbbit — az oszlop viszont másodperc
  pontosságú (`timestampsTz()` = precision 0), tehát két egy másodpercen belül
  rögzített kártya döntetlen, és fagyasztott órán mindig az. Az azonosító sem
  segít: a `Str::uuid()` véletlen. Élesben ez azt jelenti, hogy az újrapróbálás
  a vevő RÉGI kártyájára mehet, miközben az imént hozzáadott új ott ül
  használatlanul — és a vevő egy olyan fizetést lát elbukni, amit szerinte már
  megjavított. A megoldás monoton `sequence`, ugyanaz, amit az `fx_rates` már
  használ ugyanerre a hibaosztályra. **Ez a harmadik alkalom, hogy a precision-0
  időbélyeg rendezésre használva megbukik** (M3.1: FX-jegyzések, M4.2: ütemezett
  időpont zónája, most a kártyák)

### Amit a biztonsági review megfogott (PR #25)

Két blokkoló, és egyik sem a pénz mozgatásánál volt — hanem ott, ahol a futás
elhasal, és ahol egy tranziens hiba véglegesnek minősül:

- **egyetlen ügyfél megállította a tenant összes többi ügyfelét.** A lépcső
  ráparancsolta a célállapotot az előfizetésre, az állapotgép viszont nem
  minden ugrást enged: `active → unpaid` nincs, `trialing → past_due` nincs,
  szünetelőből sehova. Az első ütköző sor kivétele **kidobta az egész ciklust** —
  óránként, örökre. Akinek vissza kellett volna venni a hozzáférését,
  megtartotta; akit jelezni kellett volna, azt senki nem jelezte. És a
  leggyakoribb kiváltó ok teljesen hétköznapi: aki nem fizet, annak a következő
  ciklusban is kimegy a számla. Mostantól a lépcső **kérdez** (`allows()`) és
  egy fokot lép, soronként külön hibahatárral
- **egy időtúllépés véglegesen leállította a behajtást.** A `chargeOffSession`
  bármely kivétele `unknown` hibakódként landolt, az pedig végleges — a
  folyamat lezárult, a maradék három kísérlet sosem futott, értesítés nem ment,
  és a lépcső a harmincadik napon leírta azt a tartozást, amit **egyszer sem
  próbáltunk beszedni**. A mi hibánk nem a szolgáltató elutasítása: az új
  `deferred` kimenetel feljegyzi a történteket, nem fogyaszt ütemtervet, és egy
  órán belül újra próbál

Négy további javítás ugyanebből a körből:

- **a leírás után a bizonylat `open` maradt**: a ledger szerint leírva, a
  Billing szerint nyitva és behajtható — egy már leírt követelésre később
  érvényesen indítható lett volna terhelés. A `writeOff()` most a Billing
  modulban él, a státusz és a ledger-esemény egy tranzakcióban
- **a leírás a BIZONYLAT korából következik**, nem abból, hogy az előfizetés
  lépett-e: két fizetetlen bizonylatnál az első lemondta az előfizetést, a
  második pedig soha nem lett volna leírva
- **az ismeretlen hibakód menet közben újrapróbált**, nyitáskor viszont
  megállított — egy szolgáltatóoldali kódváltozás így a tiltott retry útja lett
  volna
- **a kihagyott kísérlet elégetett egy fokot** az ütemtervből: a vevő négy
  helyett hármat kapott, pont akkor, amikor épp nem volt mivel fizetnie

És a `usablePaymentMethodFor` szerződése **mandátumot is ígért**, az
implementáció viszont csak a leválasztást nézte. Most tényleg azt adja, amit
kimond — és a mandátum nélküli kártya kihagyott kísérlet lesz, nem a
szolgáltató elutasítása.

### A második review-kör után

A blokkolók feloldva; egy dolgot élesítés előtt kért, és igaza volt:

- **a halasztás korlátlan hurkot nyitott.** A kör 1-ben egy időtúllépés
  VÉGLEGESEN megállította a behajtást; a javítás az ellenkező irányba billent.
  Egy félrekonfigurált gateway-fiók óránként halasztott volna, az ütemterv
  pozíciója befagyva a nullán: a folyamat örökre `active`, sosem merül ki, sosem
  riaszt — és óránként ír egy sort egy olyan táblába, amiből az alkalmazás nem
  tud törölni. **Egy teljesen törött bérlő pontosan úgy nézett volna ki, mint
  egy működő.** Mostantól korlátos, és a MI hibánk a mi nevünkön zárul
  (`deferred_exhausted`)
- **a lépcső átugorta a fokokat egy hosszabb kimaradás után.** Az `active →
  canceled` LEGÁLIS átmenet, tehát a `stepTowards` csak a 14–29. napos ablakra
  érvényesült: egy 45 napos kimaradás után az ügyfél egyetlen passzban
  kizáródott, `past_due` és `unpaid` nélkül. Pont az azonnali kizárás, amit a
  spec 15.2 tilt — csak most a mi kimaradásunkon keresztül
- **a sztornózott bizonylat „recovered"-ként zárta a folyamatot.** Senki nem
  fizetett, a számla szűnt meg — és egy leírt követelés is így záródott volna.
  Minden behajtási ráta, ami a `dunning.recovered`-re épül, felfelé torzított
  volna, az audit nyom pedig tényszerűen hamisat állított

És két teszt, ami **rossz okból volt zöld**: a leválasztott kártya tesztje a
mandátum-szűrő miatt ment át (a leválasztás a mandátumot is visszavonja, tehát
két ok esett egybe), a kártyák sorrendjéé pedig fagyasztott óra alatt, azonos
időbélyegekkel — holtversenyben, szerencséből. Mindkettő kapott olyan bemenetet,
ahol tényleg a mérni kívánt dolog dönt.

A `dunning_processes` és `dunning_attempts` mostantól megőrzési szabály alatt
áll (`ventpay.retention.dunning_months`), és a prune az owner-kapcsolaton törli
őket — az append-only grant az alkalmazásra vonatkozik, nem a megőrzésre.

### Amit ez a packet NEM csinál

- nem küld e-mailt: az ventMail. A döntést rögzíti és a `Mailer` szerződésen
  keresztül kéri, a null mailer pedig logol
- nem dönt hozzáférésről: az előfizetés állapotát lépteti, az entitlement-válasz
  az M4.3
- a `dunning.*` események kibocsátva, de a fogyasztójuk (webhook, admin) az M5

## M4.1 packet állapota — Ledger-leképzés (2026-09-17)

Ág: `feat/m4-ledger`. Spec 14.3.

> Ez az a packet, ahol a legkönnyebb csendben elrontani a pénzügyet: egy rossz
> leképzés kiegyenlített tételt ír, a mérleg stimmel, és az állítás hamis.

- [x] **a leképzés KONFIGURÁCIÓ** (`ventpay.ledger.mappings`). Ugyanaz az érv,
      mint az adódöntési fánál: a számlatükör könyvelői jóváhagyásra vár (#1),
      és a jóváhagyott változás legyen telepítés, ne kiadás. A motor annyit tud,
      hogy egy eseményből összegszerepeket számol (`total`, `net`, `tax`,
      `amount`, `fee`), és a szerepeket a táblázat szerint teszi számlákra —
      kifejezés a konfigurációban nincs, mert egy kifejezéseket kiértékelő
      konfiguráció bármit meg tud csinálni
- [x] **a mapper TISZTA**: esemény be, tétel ki, olvasás nélkül. Ettől jelent
      valamit az aranyminta: a forgatókönyv egy eseménylista és egy elvárt
      sorhalmaz, és nincs köztük semmi, ami egy eltérést megmagyarázna
- [x] **egy tételen belül EGY konverzió van.** Soronként konvertálva és
      soronként kerekítve a forintos tartozik- és követel-oldal eltérhet, míg a
      deviza bitre egyezik — a trigger ezt nem fogja meg, mert az a tétel
      devizáját nézi. A tétel összege konvertálódik egyszer, és a largest
      remainder osztja szét. **Ezt a hibát a saját tesztem nem fogta meg**
      (minden esetemben az első sor összege megegyezett a tételével); a
      hibaültetés mutatta meg, és lett belőle teszt
- [x] **a nulla ÁFA nem nulla forintos sor, hanem HIÁNYZÓ sor.** A fordított
      adózásnál nem volt ÁFA — nem csak éppen semennyi
- [x] **a hiányzó mezőt nem olvassa nullának.** Egy hiányzó összeg nullaként
      kiegyenlített, értelmetlen tételt ad; a hiányzó deviza forintként pótolva
      két-háromszázszoros összeget tenne a mérlegbe
- [x] **idempotens az esemény azonosítójára**, részleges unique indexszel. A
      relay legalább egyszer kézbesít, az ötödik tiltás szerint pedig ledger
      sort törölni nem lehet: a duplikátumnak megírhatatlannak kell lennie, és
      ez csak az adatbázisban lehet igaz
- [x] **tíz aranyminta-fixture**, kézzel a spec 14.2 tükréből és 14.3
      tételeiből — nem a kód kimenetéből. Egy futtatásból generált elvárás csak
      azt állítja, hogy a kód ugyanaz maradt, nem azt, hogy helyes
- [x] a teljes visszatérítés forgatókönyve után **minden érintett számla
      egyenlege nulla**, és ezt a futtató külön méri
- [x] **az esemény a saját idejében könyvelődik.** Egy kimaradás után futó relay
      különben pénteki bevételt könyvelne hétfői árfolyamon

### Amit a biztonsági review megfogott (PR #24)

Négy blokkoló, és kettő közülük **csendben hamis tételt írt**:

- **`tax_minor: null` kiegyenlített, hamis tételt adott.** Az `array_key_exists`
  igaz nullra is, a `(int) null` nulla, a nulla sort pedig a mapper eldobja —
  az eredmény egy tétel, ami azt állítja, hogy fordított adózású ügylet volt,
  a bevétel az ÁFÁ-val túlkönyvelve, a 2100-on semmi. Semmi nem állt meg. A
  hiányzó KULCS megállt; a null ÉRTÉK nem, és a PHASE.md ezt már kipipálva
  állította. Most `is_int` a feltétel, tehát a tört és a szöveges összeg sem
  csúszik át csonkolva — a payload JSON-on érkezik, és az első tiltás nem csak
  a tárolásra vonatkozik
- **a jóváíró bizonylat kifizetetlen számlára is visszatérítési kötelezettséget
  írt.** Így a vevő tartozott nekünk ÉS mi tartoztunk neki, ugyanazzal az
  összeggel: a mérleg felfúvódott, a vevőanalitika behajtandót mutatott egy
  sztornózott számlára. Két esemény lett belőle — a kifizetetlen a KÖVETELÉST
  vezeti ki, a kifizetett keletkeztet kötelezettséget
- **semmi nem bizonyította, hogy a bevétel a végösszeg mínusz az ÁFA.** A
  reviewer beültette a listaárat (`subtotal_minor`) használó mutánst, és mind a
  2005 teszt zöld maradt: egyetlen forgatókönyv sem vitt kedvezményt. A
  tizenegyedik fixture ezt méri
- **a 02-es aranyminta nem bizonyította, amit a saját leírása állított.** Kerek
  árfolyammal a soronkénti és a tételszintű konverzió ugyanazt adja; az
  árfolyam most `387.505`, ahol a kettő egy forinttal eltér

És egy sor, ami a csendes hibák másik fajtája volt: a `UniqueConstraintViolationException`
elkapása **bármely** egyedi kényszer sérülését „ez már el van könyvelve"-ként
nyelte le — a relay publikáltnak jelölte az eseményt, és soha nem keletkezett
tétel. Most visszaolvas, és ha nem a forrásesemény indexe sértett, tovább dob.

A könyvelési nap innentől a **bérlő** napja, nem az UTC-é: Budapesten január 1.
00:30 UTC-ben még december 31., tehát előző évi árfolyamon konvertálódott volna,
miközben a rekonciliáció — ami már a bérlő zónájában dolgozik — januárba teszi.

### A második review-kör után

Jóváhagyva, két javítással és egy szerkezeti döntéssel:

- **a 11-es fixture lehetetlen bizonylatot írt le.** A kedvezmény pozitívan
  szerepelt, holott a séma `discount_minor <= 0` és
  `total = subtotal + discount + tax` — az adatbázis kétszeresen is elutasította
  volna. Egy aranyminta nem mondhat ellent egy CHECK kényszernek ugyanabban a
  repóban. A javítás mellékesen felfedte, hogy `total − tax ≡ subtotal + discount`
  MINDEN elfogadható bizonylatra, tehát az a mutáns ekvivalens — a fixture
  továbbra is megfogja a listaárat használót
- **a helyesbítő egy esemény lett, két összegszereppel.** A kettéválasztás
  (`credited_unpaid` / `credited_paid`) a tiszta eseteket eltalálta, a RÉSZBEN
  fizetett bizonylatot viszont mindkét ág elrontotta: az egyik megszűnt
  követelést mutatott, a másik soha be nem folyt pénzre vallott tartozást. A
  „fizetett-e” nem eldöntendő kérdés, hanem **összeg** —
  `receivable_relief + refund_due = total`, és a rossz bontást a tétel
  kiegyenlítettsége ingyen elkapja. A kibocsátó még nem létezik, tehát ez most
  volt ingyen megváltoztatható
- **két új aranyminta** a kifizetetlen és a részben fizetett sztornóra, mindkettő
  `net_zero` állítással

És a fedetlennek hagyott ág mégis tesztelhető: a reviewer adott rá DDL-mentes
utat (ugyanaz a tétel-azonosító, más forrásesemény — így az elsődleges kulcs
sérül, nem a forrásesemény-index). Most teszt fedi.

### Amit a packet KÖZBEN talált

- **a `billing_document.finalized` esemény nem vitte az ÁFA-bontást**, tehát
  élesben minden véglegesítés elakadt volna a ledgeren. Az esemény most viszi a
  nettót, az ÁFÁ-t és a kedvezményt — a leképzés nem származtathat ÁFÁ-t
  kulccsal, amit nem is ismerhet (tizenegyedik tiltás)
- a `dispute.lost` eredeti leképzése visszatérítési kötelezettséget oldott, ami
  nem igaz: a chargebacknél nem egyeztünk bele semmibe. A **követelés áll
  vissza**, és hogy behajtjuk-e vagy leírjuk, az külön döntés, külön eseménnyel
  — így a 07-es és a 10-es forgatókönyv egymásra épül

### Amit ez a packet NEM csinál

- nem billenti a `LEDGER_AUTHORITATIVE` kapcsolót — a számlatükör és a
  leképzések könyvelői jóváhagyása a #1
- a `psp_fee.observed`, `dispute.fee_charged`, `billing_document.credited`,
  `billing_document.uncollectible` és a token-események **leképzése kész, a
  kibocsátójuk még nincs** — az M4.2 és az M4.4 hozza őket. A leképzés előbb
  van bizonyítva, mint a kibocsátó, és ez szándékos
- az ÁFA visszafordítása behajthatatlan követelésnél adójogi kérdés, a
  könyvelői jóváhagyás része (#1)

## M3.3 packet állapota — Fiskális kiállítás (2026-09-16)

Ág: `feat/m3-invoicing`. Spec 13.

> A hatodik tiltás ennek a packetnek a formáját adja: a ventPay **nem oszt
> fiskális sorszámot és nem hív NAV-ot**. Amit itt tárolunk, az egy külső
> szolgáltató válasza, nem a mi állításunk.

- [x] **a séma mondja ki a hatodik tiltást.** `issued` állapot nem létezhet
      sorszám és külső azonosító nélkül (`fiscal_documents_issued_has_number`),
      `failed` pedig nem hordozhat sorszámot. Enélkül a tábla tarthatna egy
      sort, ami azt állítja, hogy létezik egy számla, ami nem létezik
- [x] **bérlőnként pontosan egy aktív invoicer**, részleges unique indexszel.
      Kettőnél az dönti el, melyik szolgáltató állítja ki a számlát, hogy melyik
      sort érte el előbb a lekérdezés — és a sorszámtartomány a szolgáltatónál
      számlafiókonként él
- [x] **a kiállítás soha nem blokkolja a fizetést.** Külön tábla, külön
      állapotgép, külön sor. Egy szolgáltatói kimaradás a számlázást állítja
      meg, semmi mást
- [x] **a kimaradás és az elutasítás két különböző válasz.** Kimaradás →
      `pending`, UGYANAZZAL a kulccsal, mert a szolgáltató lehet, hogy kiállította,
      miközben a kapcsolat megszakadt. Elutasítás → `failed`, és SOHA nem
      újrapróbálva: a szolgáltató megértette és nemet mondott, egy hurok körülötte
      egy számlázatlan teljesítés, amiről senki nem tud
- [x] **minden kísérlet sort hagy**, a kimenő üzenet DIGESZTJÉVEL. Egy adóvitában
      a kérdés az, hogy ugyanazt kérdeztük-e újra — erre egy hash válaszol, és nem
      őrzi meg a vevő nevét és címét arra a nyolc évre, amíg a bizonylat áll
- [x] **sztornó vagy helyesbítő: egy helyen dől el.** Teljes visszatérítés →
      sztornó, részleges vagy adatjavítás → helyesbítő (`StornoOrCorrection`).
      Devizakeveredés, nem pozitív vagy a számlánál nagyobb visszatérítés:
      megáll, nem választ
- [x] **a szolgáltató XML-je, mezőnevei és hibakódjai kizárólag az adapterben.**
      A `InvoicerRejected` a hibakódot viszi, a szolgáltató szövegét nem — az a
      számlát idézi vissza
- [x] **a PDF-archívum interfész, nem implementáció.** A gazda a ventVault; amíg
      nem él, a fájl a `ventvault-pending/` könyvtárba megy, bérlőnként külön, és
      MINDEN írás figyelmeztetést logol. `VENTVAULT_ENABLED=true` mellett viszont
      **megáll**: a kapcsoló azt ígéri, hogy a fájl titkosítva a vaultban van, és
      ezt csendben lokális diskre írva hazugság lenne egy nyolcéves archívum elején
- [x] **üres vagy nem-PDF tartalom nem kerül be.** A szolgáltató 200-zal is
      küldhet hibaoldalt; eltárolva nyolc évig egy HTML-t őriznénk számla néven
- [x] **a PDF hibája nem vonja vissza a kiállítást.** A sorszám ekkor már létezik
      a szolgáltatónál és bejelentve; egy `pending`-be visszaeső sor MÁSODIK
      számlát kérne ugyanarra a teljesítésre. A hivatkozás marad null, a következő
      kör felveszi, és a sor magán viseli, hogy melyik bizonylatnak nincs fájlja
- [x] **a véglegesítés kiállítást INDÍT, de nem vár rá** — a
      `billing_document.finalized` outbox eseményen keresztül, saját `invoicing`
      soron. Billingnek nem kell tudnia, hogy létezik számlázó
- [x] **a bérlőt a munka viszi magával** (`runFor`), és utána nem marad bekötve:
      egy worker túléli a jobot, és a bent felejtett bérlő a következő munka
      csendes adatszivárgása

### Amit a biztonsági review megfogott (2026-09-16, PR #22)

Négy blokkoló, és mind a négy olyan, amit a zöld tesztkészlet nem mutatott:

- **a devizás számla összege százszoros lett volna.** A kimenő törzs a nyers
  `amount_minor`-t vitte: 127,00 EUR helyett 12 700 EUR — elfogadva kiállítva
  és a NAV felé bejelentve, és mivel az elutasítás soha nem kerül
  újrapróbálásra, ez nem javult volna ki magától. Forintnál véletlenül helyes
  volt, és minden teszt forinttal dolgozott. Most a kitevő a nyilvántartásból
  jön, és eltérésnél megáll
- **az idempotencia-kulcs nem hagyta el a rendszert.** Három helyen állítja a
  kód, hogy „a kulcs az, ami miatt biztonságos újra kérdezni" — közben a kulcs
  egy lokális unique index volt. Most kimegy; de mivel a szolgáltatói
  deduplikáció nem igazolt (#49), a valódi védelem a **visszakérdezés**:
  kimaradás után előbb megkérdezzük, létezik-e már a bizonylat
- **két egyidejű belépés két valódi számlát kért.** A szolgáltatói hívás UTÁN
  robbanó unique index nem védelem, hanem baleseti jelentés. Most egy
  **bérlet** van a folyamatban lévő kísérleten: a második belépő nem hív
- **a 13.2 szerinti retry élesben nem létezett.** Az `issueFor` lenyelte a
  kimaradást és normálisan visszatért, tehát a job sikerrel zárt, a queue nem
  próbált újra, és a `tries`, a `backoff()` meg az egész `RetrySchedule` halott
  kód volt. A retry tesztje kézzel hívta azt, amit élesben senki. Most a
  kimaradás a sorra száll vissza, és a tesztek a **jobot** hajtják

A **második review-kör** három új blokkolót talált, és mind a három a
javításokból keletkezett — ez a kör tanulsága:

- **a bérlet és a néma visszatérés együtt örökre elakasztott egy bizonylatot.**
  Az igénylés a kérés összeállítása ELŐTT futott, tehát egy név nélküli vevő
  vagy egy ismeretlen deviza a bérletet bent hagyta; a vesztes igénylő pedig
  normálisan tért vissza, amit a queue sikernek könyvel. Nulla kísérletsor,
  üres hibakód, egyetlen logsor nélkül — pontosan az a csendes kudarc, amit
  B4 megszüntetett, egy másik ajtón visszahozva. A kérés most az igénylés előtt
  épül, a bérlet minden váratlan hibán felszabadul, és az elvesztett igénylés
  **dob**, nem hallgat
- **a `ShouldBeUnique` lejárat nélküli zárat vett.** Egy kilőtt worker után
  minden további dispatch csendben eldobódott volna ugyanarra a bizonylatra
- **a visszakérdezés fail-open volt.** Minden elutasítást úgy olvasott, hogy
  nincs ilyen bizonylat — beleértve a jogosultsági hibát és a rate limitet —,
  tehát a következő lépés egy MÁSODIK valódi számla lett volna. Most csak a
  megnevezett hibakódok jelentik azt, hogy nincs ilyen; minden más azt, hogy
  nem tudjuk. A csere tudatosan aszimmetrikus: a megállt kiállítás emberre vár
  és visszafordítható, a dupla fiskális számla sztornó és adóesemény

Két művelet inkább megtagadja magát, mint hogy hiányosat küldjön: a helyesbítő
(nem tudja kifejezni, mire helyesbít) és a nyugta (nincs hová tennie az
összeget). A képességlista sem ígéri őket. A tartalmilag teljes számlatörzs
külön packet (#51).

És egy régi hiba, amit ez a kör hozott felszínre: a Számlázz.hu adapter
`capabilities()`-e `nav_report`-ot sorolt fel a `nav_reporting` helyett, vagyis
**minden hívása kivételt dobott** — csak sosem hívta senki. Most szerződéses
teszt őrzi, hogy minden adapter képességlistája felépíthető.

A **harmadik kör** elfogadta a packetet, két feltétellel — és mindkettő
adatvesztés volt a dupla számla ÉSZLELÉSEKOR, nem újabb dupla számla:

- **a második sorszám sehol nem volt eltárolva.** A komment azt állította, hogy
  a kísérletsor megőrzi; nem őrizte meg. Pont abban a helyzetben, amiért az őr
  készült — két valódi, NAV-hoz bejelentett szám egy teljesítésre —, a
  sztornózandó szám egyetlen logsorban élt, ami kilencven nap múlva nincs meg.
  A migráció szerint viszont a kísérlettábla az, amivel egy adóvitában
  védekezni lehet
- **elutasított vagy feladott soron a SAJÁT sikeres kiállításunk veszett el.**
  Az őr három helyzetet mosott össze. Ha a párhuzamos hívó elutasítást kapott,
  a sor `failed`, sorszám nélkül — miközben a szolgáltatónál létezik egy
  valódi, bejelentett számla, amiről a rendszer nem tud, és amit így soha senki
  nem sztornóz és nem küld ki. Ez a hatodik tiltás inverze: nem kitalált szám,
  hanem elveszített. A két baleset most külön üzenetet kap, és a szám mindkét
  esetben sorba kerül

A helyesség egy hármas reláción áll — Horizon worker-időkorlát (45) < bérlet
(50) ≤ újrapróbálási alapidő (60) —, és ezt most szerződéses teszt őrzi. Aki a
worker időkorlátját 90-re emeli, mert „lassú a szolgáltató", az egy lépéssel
visszahozná a két párhuzamos szolgáltatói hívást.

Emellett tíz mutáció élte túl a tesztkészletet — köztük a NAV-státusz
beégethetősége, a kulcsszármaztatás, a válasz törzsének kiszivárgása a
hibaüzenetbe és az XXE-védelem teljes teszteletlensége. Mind kapott tesztet.

### Amit ez a packet NEM csinál

- nem oszt sorszámot és nem hív NAV-ot — soha nem is fog
- nem küldi ki a számlát e-mailben: az ventMail, és még nem él
- `INVOICING_LIVE=false` mellett a `NullInvoicer` fut, `NULL-INV-` előtagú
  sorszámmal — a teljes készlet nulla hitelesítő adattal zöld
- **a kimenő számlatörzs tartalmilag hiányos**: nincs benne ÁFA-kulcs, nettó,
  tételnév, eladó, és a helyesbítő nem mondja meg, mire helyesbít. Ez meg nem
  írt kód, nem dokumentáció-kérdés — külön packet, `INVOICING_LIVE` előtt (#51)
- **az archivált PDF-eknek nincs megőrzési szabálya és törlési útja** (#50)
- a Számlázz.hu mezőneveinek és hibakódjainak élő ellenőrzése nyitott (#3),
  a szolgáltatói idempotenciáé pedig #49

## M3.2 packet állapota — Adómeghatározás (2026-09-19)

Ág: `feat/m3-tax`. Spec 11.

> A fejezet maga mondja ki: **mérnöki keret, nem adótanács.** Ez a packet ezt
> nem enyhíti, hanem szerkezetbe teszi.

- [x] **a döntési fa KONFIGURÁCIÓ, nem kód** (`ventpay.tax.decision_tree`).
      Rendezett szabálylista, az első illeszkedő dönt; a motor négy tényt tud
      megállapítani (`in_eu`, `domestic`, `business`, `vies_valid`) és egy
      listát végigjárni. Azt nem tudja, hogy Magyarország 27%-ot számít, hogy
      Ausztria uniós tagállam, vagy hogy a rossz adószámú cég fogyasztó —
      mindhárom konfigurációban vagy a kulcstáblában él, és mindhárom volt már
      valakinél rossz. Ha egy adótanácsadói megerősítés mást mond, az telepítés,
      nem kiadás
- [x] **adókulcs sehol nincs kódba égetve.** Kulcs hiányában `UndeterminableTax`
      — nem „a szokásos 27%". Egy számla adóhatóság felé tett állítás, és egy
      kitalált kulcsú számla hamis állítás. A `tax_rates` tábla ezért
      **szándékosan üres**: a feltöltése emberi döntés, forrásmegjelöléssel (#45)
- [x] **ellentmondó bizonyítéknál emberi elbírálás.** Nem „a legvalószínűbb"
      ország: ez az az eset, ahol a gép a leghasznosabb és a legveszélyesebb
      lenne egyszerre, mert AT és DE között a különbség két adóhatóság. A DB
      kényszere is zárja: `manual_review` sor nem hordozhat teljesítési helyet
      vagy kulcsot, különben előbb-utóbb válaszként olvassák
- [x] **bizonyítékban csak ORSZÁGKÓD.** Az `Evidence` konstruktora és a
      `char(2)` + CHECK is zárja. A checkout IP-címe a határon lép be és
      országként lép ki: a tizennégy tiltás nem a hívó fegyelmén áll
- [x] **a VIES KIMARADÁSA ≠ érvénytelen.** A kettő összemosása egy kimaradás
      hosszáig minden fordított adózású vevőnek ÁFÁ-t számláz, és mindegyik
      számlát utólag helyesbíteni kell. A gyorsítótárat CSAK bukás után nézi —
      élő szolgáltatás mellett használva minden hitelesítés csendben öregedne —,
      és csak SIKERES ellenőrzés helyettesít
- [x] belföldi B2B-nél meg sem kérdezi a VIES-t: a válasz nem változtat a
      elbánáson, tehát egy kimaradás semmiért állítana meg egy belföldi számlát
- [x] **a döntés és minden bizonyítéka egy tranzakcióban rögzül**, append-only
      táblán. Egy döntés, aminek a bizonyítékai nem íródtak meg, rosszabb a
      semminél: teljesítési helyet állít, mögötte semmivel
- [x] a null VIES driver **soha nem mond érvényeset**. A kézenfekvő fake —
      „érvényes, hogy a tesztek átmenjenek" — nulla százalékos fordított adózású
      számlákat gyártana hitelesítő adat nélkül
- [x] devizás bizonylaton az adó a bizonylat devizájában dől el, és UTÁNA
      forintosodik az Fx modulon át — fordítva két kerekítés lenne ugyanazon az
      összegen
- [x] tizenhárom ültetett hiba, mind elbukott (hármat csak a második körben: a
      VIES-kimaradás útja fedetlen volt)

### A hat review-kör után

Tizenhárom blokkoló összesen — 3 + 3 + 2 + 2 + 2 + 1 —, és mind ugyanarra a néhány mintára megy
vissza. Érdemes sorrendben látni őket, mert minden kör eggyel FELJEBB csúszott:

1. **A szabály nincs betartatva.** Kitalált árfolyam, nem záró kényszer.
2. **A szabály több helyen van leírva, és elcsúszik.** Négy alakszabály az
   adószámra; a legszigorúbb az alapértelmezett driveré, tehát egy `HU 12345678`
   — ahogy az emberek írják — három helyen átment és a negyediken robbant.
3. **A javítás a kimentésbe kerül, nem a TÉNYRE**, amit a döntési fa olvas. Egy
   német adószám osztrák vevővel megkapta a fordított adózást.
4. **A javítás az ESETRE kerül, nem a HALMAZRA.** Az `EL` elutasítása egyelemű
   tiltólista volt; `SP`, `UK`, `XI` átment és némán nullázódott.
5. **A javítás a RITKA ágra kerül, nem a gyakorira.** A rögzítő őre csak üres
   bizonyítéknál futott — vagyis a hétköznapi bizonylaton soha.

Mellette a másik visszatérő alak, és ez a saját fegyelmem hibája volt, nem a
kódé: **hat teszt, ami rossz okból zöld.** Egy bizonyítékkal futó teszt, ami a
darabszám-szabályon akadt meg, nem azon, amit a címe állít; egy őr tesztje, ami
egyetlen sorban sértett két feltételt, tehát bármelyik felét ki lehetett venni a
kódból; egy nyers insert, ami két kényszert sértett egyszerre; egy szerződéses
teszt, ami nem a produkciós táblát olvasta, hanem az előző tesztfájl maradékát.

Ezeket nem az fogta meg, hogy a teszt zöld volt. Az ültetett hiba fogta meg —
és a hatodik körtől a review MUTÁCIÓVAL mérte a javításaimat, ami az egyetlen
módszer, ami megkülönbözteti a „van teszt" állapotot a „a teszt bizonyít
valamit" állapottól. A hetedik kör így találta meg, hogy **huszonkét
DB-kényszerből tizenhat törölhető volt zöld CI mellett**, és hogy a honos kulcs
őre SOHA nem futott le: a kulcstábla szándékosan üres, tehát a hurok nulla soron
iterált, egy másik teszt pedig ugyanazt a hurkot ÚJRA leírta ahelyett, hogy
meghívta volna. Két docblock mutatott rá mint az ellenőrzés helyére.

A feltevés ezért `HomeRateAssumption`-ként hívható kód lett, és a
`ventpay:check-tax-rates` parancs méri a VALÓDI kulcsokon — mert azokat ember
tölti egy éles adatbázisba (#45), és amit a CI lát, az per definíció üres.

A legérdemibb szerkezeti tanulság a `DecisionGrounds`: a rögzítő korábban
TALÁLGATTA, mi alapozta meg a döntést, és a három alapból csak kettőt ismert fel
— a harmadikra (belföldi adószám) elvből nincs nyom. A találgatás volt a hiba,
nem a szabály. A döntés most kimondja, mire állt.

## Amit az M3.2 NEM csinál

- Nem állít ki bizonylatot — az az M3.3.
- Nem tölti be a kulcsokat. A tábla üres, és ez nem hiányosság: a feltöltés
  emberi döntés (#45).
- Nem hívja meg magát a `Billing` véglegesítésekor. A `TaxDeterminations::record`
  megvan és tesztelt, a bekötés az M3.3 dolga, amikor van mit kiállítani.

## M3.1 packet állapota — MNB FX (2026-09-18)

Ág: `feat/m3-fx`. Spec 7.

- [x] `fx_rates` — nem bérlőre szűrt, mint a `currencies`: egy árfolyam egy nap
      ténye, mindenkinek ugyanaz, és egy bérlőnkénti másolat egy második hely
      lenne, ahol elromolhat. `select, insert`, semmi más: egy jegyzés
      helyesbítése új sor egy új lekérésből, nem a régi átírása
- [x] **az árfolyam SZÖVEGKÉNT tárolódik**, és ez szándékos. A `NUMERIC` lett
      volna a kézenfekvő, és az lett volna a rossz: a tizennégy tiltás
      `DECIMAL`-t és `FLOAT`-ot tilt a migrációban, és egy szerződéses teszt
      kivétel nélkül betartatja — abban a pillanatban, amikor ennek kivétel
      kell, megszűnik szabály lenni, és a következő kivétel egy pénzoszlopon
      lesz. Az árfolyam nem pénz, de a DB soha nem is számol vele: az
      alkalmazás sztringként olvassa és bcmath-tal szoroz
- [x] **az egységszorzó OLVASVA, nem feltételezve.** A jen forint per SZÁZ
      jenben van jegyezve; egyet feltételezve a számla százszoros, és a kódban
      ez semminek látszik. Az adapter a hiányzó egységre nem esik vissza egyre,
      hanem elutasítja a jegyzést
- [x] **a tizedesVESSZŐ.** A közzétett alak `402,37`; `(float) '402,37'` a
      PHP-ban 402.0 — a tört csendben elveszik, minden jegyzésen, olyan
      irányban, amit senki nem vesz észre. Az érték sztringként megy a
      forrástól az adatbázisig
- [x] **egy összeg életében egy kerekítés.** Két deviza közti konverzió EGY
      kifejezésben számol, nem forinton át kétszer: 79 € → 85,41 $, nem 85,40.
      A két árfolyam skálája a szorzón és az osztón át kiegyenlítődik, nem
      úgy, hogy előbb kerekítjük valamelyiket
- [x] **árfolyamot nem becsülünk.** Nincs interpoláció, nincs jövőbeli jegyzés
      a mai teljesítésre, és a küszöbön túl nincs „elég közeli": a válasz
      elutasítás, mert egy kitalált árfolyamon kiállított bizonylat olyan
      forintösszeget állít az adóhatóság felé, amit senki nem publikált
- [x] a hétvége nem hiány: az előző munkanap jegyzése érvényes, `stale`
      jelöléssel, és a válasz a JEGYZÉS napját adja vissza, nem a kérdését
- [x] a stale konverzió riadót ad — devizapáronként és naponként egyszer, mert
      konverziónként egy riadó az a mennyiség, aminél a riadót nem olvassák
- [x] a napi betöltés idempotens (az első körben a tábla kulcsán — a harmadik
      kör ezt a legutolsó megfigyeléshez mérő összehasonlításra cserélte, lásd
      lent), a parancs újrapróbál,
      és a végén nem tesz úgy, mintha sikerült volna. A könyvelési devizára nem
      tárol jegyzést: egy 1.0-s HUF sor azt tenné igazzá, hogy „van
      árfolyamunk" egy olyan konverzióra, ami sosem néz árfolyamot
- [x] nyolc ültetett hiba, mind elbukott

### A biztonsági review után (2. kör)

A `venture-security` négy blokkolóval elutasította az első kört. Mind a négy
javítva, tesztekkel:

- [x] **a null driver kitalált árfolyamai nem érnek adatbázisig.** Az
      alapértelmezett éles konfiguráció `FX_PROVIDER=null`, az ütemezés pedig
      feltétel nélkül fut: naponta négy hamis sor került volna az `fx_rates`-be
      (EUR 400,00), és egy számla azon forintosított volna, `stale=false`-szal.
      A betöltő forrás nélkül nem ír, az olvasó forrás nélkül nem olvas, és az
      `applicableOn` **a beállított forrásra szűr** — egy másik adapter sora
      nem versenyezhet, és azonos napon nem is dőlhet el véletlenszerűen. Ára:
      forrás nélküli telepítésen a konverzió megtagad. Ez a helyes kudarc
- [x] **kereszt-devizás konverziónál MINDKÉT jegyzés rögzítve.** Az osztóban
      ülő árfolyam ugyanúgy része a válasznak; csak az egyiket rögzítve a
      bizonyíték teljesnek LÁTSZIK. Eltérő napú jegyzéseknél a régi válasz
      önmagának mondott ellent: a rate_id a 03-16-i soré, a dátum a 03-13-i
      jegyzésé. Az `FxConversion` most `AppliedRate` listát hordoz
- [x] **a szorzó bcmath-ban épül.** Két nyolc tizedesű jegyzés és egy kétjegyű
      kitevő szorzata 4·10^20: egész aritmetikával némán float, `strict_types`
      mellett `TypeError` egy számlázási úton. A `Rounding::halfUpExact` a
      64 bites ellenőrzést oda teszi, ahová való — az EREDMÉNYRE. A `scaled()`
      `(int)` castja is elment: `(int) '4023…'` 19 jegy fölött `PHP_INT_MAX`,
      kivétel nélkül. A tárolt skálát ezen felül CHECK korlátozza (12 egész,
      8 tizedes) — ezt adta volna ingyen a `NUMERIC(p,s)`, és a szöveges
      oszlopnál ki kell mondani
- [x] **property-based teszt a konverzióra.** Nem második implementáció — az
      ugyanazt a hibát követné el —, hanem a „fél felfelé" DEFINÍCIÓJA pontos
      egész aritmetikával: |N − r·D|·2 ≤ |D|, döntetlennél a nullától elfelé.
      Ezer véletlen eset, negatív összegekkel; mellé a jóváírás tükrözése
      ötszáz eseten és a monotonitás

Komoly szintű javítások ugyanebben a körben:

- [x] az MNB endpoint alapértéke **https**, explicit timeouttal és
      válaszmérettel: titkosítatlan csatornán bárki megválaszthatta volna a
      számla árfolyamát
- [x] **a publikáló helyesbítése eltárolható.** A régi kulcs
      `(source, currency, quote_date)` volt, a betöltő pedig szótlanul nyelte
      az ütközést — az MNB helyesbítése után ventPay örökre a rosszat
      használta volna, riadó nélkül, „0 jegyzés tárolva" üzenettel. A kulcsban
      most a közzétett ÉRTÉK is benne van, a helyesbítés új sor, és az olvasó a
      legutolsó lekérést veszi
- [x] `fx.rate_stale` felkerült a `ventpay.outbox.alarms` listára — enélkül a
      „riadó" egy adatbázissor volt olvasó nélkül
- [x] `fx_rates` felkerült a modul-tulajdonosi térképre
- [x] **egy olvashatatlan jegyzés nem viszi magával a nap többi devizáját.** A
      küszöb mindegyiken egyszerre ketyeg, tehát egy rossz mező a forrás
      oldalán néhány nap alatt leállította volna a devizás számlázást. Az
      elérhetetlen forrás viszont NEM devizánkénti probléma: `FxSourceUnavailable`
      azonnal megáll, nem kérdez rá hatszor
- [x] a válaszból származó nyers szöveg csonkolva és normalizálva kerül
      hibaüzenetbe: sortöréssel log-injekció, hosszal loginfláció

### A második review-kör után

Blokkoló nem volt; három komoly pont és a nitek javítva.

- [x] **a visszavont helyesbítés is helyesen végződik.** A→B→A sorozatban a
      harmadik megfigyelés a közzétett értékre kulcsolva a SAJÁT első sorával
      ütközött volna, a betöltő „már megvan"-ként lenyelte volna, és a
      visszavont B maradt volna érvényben — örökre. A sorrendet most monoton
      `sequence` számláló dönti, nem a `fetched_at`: annak a kapcsolat
      dátumformátuma elveszi a mikroszekundumát, tehát két azonos másodpercben
      írt sor döntetlenjét egy véletlen UUID döntötte volna el — egy
      helyesbítés és a helyesbített szám között, sorsolással
- [x] **a séma elutasítása is devizánkénti.** A CHECK-sértés SQLSTATE 23514,
      ami NEM `UniqueConstraintViolationException` — elkapatlanul kirobbant
      volna a ciklusból, és a regiszterben utána következő devizák be sem
      töltődtek volna. Pontosan az a kimenet, ami ellen az előző kör javítása
      készült
- [x] **a property-teszt döntetlen-ága mostantól állít is valamit.** Eddig csak
      annyit mért, hogy az eredmény nem nulla — a fél felfelé és a fél lefelé
      egyaránt átment rajta, vagyis a packet saját tézise (a jóváírás a számla
      tükre) a property-tesztben nem volt mérve. A döntetlen ráadásul véletlen
      árfolyamokkal elhanyagolható valószínűségű, tehát a ciklusban lévő ág
      ŐR; a fedezetet egy szándékosan előállított eset adja (EUR 1,00 /
      USD 2,00 mellett a hányados pontosan az összeg fele). A generátor
      tartománya is kiszélesedett: 1-nél kisebb árfolyam és a CHECK 12 jegyű
      felső vége is előáll, és az egzakt hányados már nem a `scaled()`
      sztring-darabolásának másolatából épül
- [x] az adapter nem írhat más forrás neve alatt, mint amiként regisztrálva
      van; a dokumentumszintű bukás (értelmezhetetlen boríték, méretkorlát) a
      válasz baja, nem egy devizáé, tehát nem legyeződik szét; az `excerpt()`
      érvénytelen UTF-8-on hexet ad, nem üres sztringet; a `Sleep` fake-elve, a
      visszalépés mérve; a nulla árfolyamot a konverter is elutasítja, nem csak
      a CHECK; a `halfUp` forró útja nem futtat alakellenőrzést sztringeken,
      amik `(string) int`-ből jönnek

### A harmadik review-kör után

Blokkoló megint nem volt. A három komoly pont mindegyike arról szólt, hogy az
előző kör javítása EGY lépéssel korábban állt meg:

- [x] **a lekérés pillanata dönt, nem a soré.** Két átfedő betöltésnél — egy
      kézi visszatöltés az ütemezett mellett — az, amelyik korábban kérdezte a
      forrást, később írhat sort. A `sequence` ezt nem tudja megoldani, mert
      azt a BESZÚRÁS osztja: épp a felülírt jegyzést tette volna legfelülre, a
      helyesbítés fölé, tartósan — a táblán nincs update jog, és egy visszavont
      helyesbítésnél soha nem jön újabb publikálás, ami helyrerakná. A
      megfigyelés pillanata most az `FxQuote`-on utazik, az adapter állítja be a
      hívás ELŐTT, és mikroszekundummal együtt kerül a sorba (sztringként — a
      kapcsolat dátumformátuma a másodpercnél megáll). A `sequence` maradt
      végső döntetlenfeloldónak
- [x] **az infrastruktúra hibája nem „olvashatatlan jegyzés".** A `QueryException`
      elkapása mindent elnyelt, amit a Postgres adhat: kapcsolatvesztés,
      deadlock, hiányzó grant. Egy kieső adatbázisnál a parancs azt logolta
      volna, hogy a JEGYZÉSEKET nem lehetett olvasni, felsorolva minden devizát
      — miközben az MNB hibátlanul válaszolt. Most a 23-as osztály és a 22001
      esik a devizánkénti ágra, SQLSTATE-tel logolva; minden más tovább dobódik
- [x] **a halott ág és a hamis komment kivezetve** — illetve csak átíródott, és
      a negyedik kör ezt megint elkapta: a `UniqueConstraintViolationException`
      helyére került `23505` ág ugyanazt a nemlétező védelmet írta le. Most
      nincs ilyen ág, és a helyén az áll, hogy MIÉRT nincs. A parancs
      docblockja is javítva („idempotent by the table's own key" — olyan kulcs
      nincs)

Mellé: a válasz devizája és napja is ellenőrzött, nem csak a forrás neve (egy
rossz deviza alatt bejegyzett árfolyam közvetlenül számlaösszeg); a teljesen
jegyzés nélküli nap figyelmeztetést ír, mert hétvégén ez az igazság, de egy
megváltozott dátumformátum a forrás oldalán pontosan így néz ki — MUNKANAPON,
mert hétvégén az MNB amúgy sem jegyez semmit, és évi száznégy hamis riadóban
tűnne el az az egy, ami számít (ezt a szűkítést az ötödik kör hozta); az `FxQuote`
elavultság-mezője kivezetve, mert senki nem olvasta.

### A negyedik review-kör után — 1 BLOKKOLÓ, 2 komoly

- [x] **`timestampTz('fetched_at')` = `timestamptz(0)`.** A Laravel
      alapértelmezett timestamp-precizitása NULLA, a Postgres pedig a
      `timestamptz(0)`-ba íráskor a legközelebbi másodpercre KEREKÍT. A
      harmadik kör egész munkája — „a lekérés pillanata dönt, mikroszekundum
      pontossággal" — így a sémában nem létezett: egy másodpercen belül a
      `sequence` döntött, vagyis pontosan az, amit a harmadik kör leváltott.
      A javítás egy karakter (`timestampTz('fetched_at', 6)`), a tanulság nem:
      **a garancia négy helyen le volt írva — kódkommentben, commit üzenetben,
      a teszt nevében és a tulajdonosi sorban — és egy helyen sem volt
      implementálva.** A bizonyító teszt ráadásul VÉLETLENÜL ment át: `.100000`
      és `.900000` másodpercre kerekítve két KÜLÖNBÖZŐ másodperc, tehát
      precizitás nélkül is átment volna. Most `.100000` / `.400000`, ami
      kerekítve egybeesik, és a készlet magát a séma-precizitást is állítja
      (`datetime_precision = 6`), nem csak a viselkedést
- [x] **változóárnyékolás a válasz-őr ciklusában.** A destrukturálás elvette a
      devizaszámláló nevét (`$asked`), tehát az első sikeres jegyzés után a
      számláló egy dátumsztringet tartott, és devizánként egy `E_DEPRECATED`-et
      írt minden napi futásban. A figyelmeztető ág ma is helyes marad, de a
      vezérlés véletlenéből, nem tervből
- [x] **a 23505-ös ág megint halott volt, megint hamis kommenttel.** Az előző
      kör kivezette a `UniqueConstraintViolationException` elkapását — és a
      helyére tett SQLSTATE-ág ugyanazt a nemlétező védelmet írta le. A táblán
      a közzétett érték kikerülésével nincs mivel ütközni. Most nincs ilyen ág,
      és a helyén az áll, hogy MIÉRT nincs

### Az ötödik review-kör után — nincs blokkoló, 4 SHOULD (mind dokumentáció)

Mind a négy azt a hibát ismételte, amit ez a packet minden körben termelt: a
komment, ami nem azt írja le, amit a kód csinál.

- [x] a `PHASE.md` a hétvégi figyelmeztetésről az ellenkezőjét állította a
      kódnak; a `routes/console.php` „a bérlő zónájá"-ra hivatkozott, holott a
      publikálóé — és az ütemezés zónáját semmi nem őrizte. Most teszt köti a
      parancs `PUBLISHER_TIMEZONE` konstansához: a kettő két külön fájlban
      külön-külön is értelmesnek látszik, együtt viszont az a szabály, hogy a
      lekérés a közzététel UTÁN essen
- [x] az `FxProvider` szerződése háromból egy kivételt mondott ki. A különbség
      üzemeltetési súlyú (átlép / devizánként tűr / a nap egészét elhagyja), és
      egy jövőbeli adapter írója ezt máshonnan nem tudná meg
- [x] ez a tracker a harmadik körnél megállt — a negyedik kör blokkolója és két
      komolyja nyomtalan volt benne, beleértve azt, hogy a `timestampTz`
      második paramétere a packet legdrágább karaktere

### Amit ez az öt kör tanított

Egy hiba osztály ötször jött vissza, mindig egy ajtóval arrébb: **a komment,
ami a lecserélt implementációt írja le.** A harmadik, a negyedik és az ötödik
kör legélesebb találata mind ez volt, kétszer olyan kommentről, amit az ELŐZŐ
kör commit üzenete javítottnak mondott. (A második köré nem: ott a visszavont
helyesbítés, a 23514-es leképzés és a semmit nem állító property-ág állt, mind
viselkedési hiba. Az első változat ezt a kört is ide sorolta — az az állítás
ugyanaz a hiba volt, amiről a bekezdés szól.) A második
visszatérő alak ehhez tartozik: **a teszt, ami jó okból látszik zöldnek.**
Három ilyen volt (a `fetched_at`-rendezés, ami kétszer háromból szerencsével
ment át; a nulla árfolyam, amihez a kód el sem jutott; a mikroszekundum, amit
a kerekítés aritmetikája fedett el). Mindhármat az ültetett hiba fogta meg,
egyiket sem az, hogy a teszt zöld volt.

## Amit az M3.1 NEM csinál

- a `fx_fallback_enabled` katalógus-konverzió (spec 7.4) — a rögzített
  per-deviza ár az elsődleges, és a származtatott ár tárolása a Catalog dolga
- a fiskális forintosítás bekötése a bizonylatba — az M3.3-é, a Tax után

## M2.4 packet állapota — rekonciliáció (2026-09-17)

Ág: `feat/m2-reconciliation`. Spec 14.5.

- [x] `reconciliation_runs` / `reconciliation_items` / `accounting_periods`.
      A futás a HASONLÍTOTT SZÁMOKAT is eltárolja, nem csak az eltéréseket:
      egy „nulla eltérés" a figurák nélkül megkülönböztethetetlen attól, hogy
      semmit nem hasonlítottunk össze
- [x] a négy típus a spec szerint: `missing_event`, `unknown_transaction`,
      `amount_mismatch`, `fx_difference` — az utolsó KÜLÖN, mert ott a két
      számnak kell eltérnie, és a kérdés az, hogy az árfolyam magyarázza-e
- [x] **BRUTTÓT hasonlítunk, nem nettót.** A nettót olvasva minden egyes
      tranzakció pont a jutalékkal térne el, a lista csupa hamis tétel lenne —
      és egy lista, amin minden eltérés, olyan, mint egy üres lista
- [x] a kifizetés (`payout`) nem hiányzó esemény: nincs és nem is lehet mögötte
      fizetés
- [x] **előjeles olvasómodell** (`SettledMovements`): a visszatérítés és az
      elvesztett vita negatív. Abszolút értékként összegezve egy hónap pont a
      visszatérítések KÉTSZERESÉVEL térne el — ami rendszerszintű szolgáltatói
      hibának néz ki, nem a mi számtanunknak
- [x] **automatikus elsimítás nincs** — a packet egyetlen tiltása, teszttel
      őrizve: a zárás után nulla journal-tétel keletkezik
- [x] a hó végi zárás **elutasítja** a zárást nyitott tétellel, és a magyarázat
      egy emberé: üres szöveg és névtelen magyarázó elutasítva
- [x] az újrafuttatás nem törli, amit valaki leírt; az eltűnt eltérés
      `resolved` lesz, nem törlődik — egy findings tábla, amit a napi job
      kiüríthet, semmit nem bizonyít. A visszatérő eltérés újra nyílik
- [x] a `balance_transactions` lapozva olvasódik végig; az első oldalnál
      megállva minden további tranzakció „nálunk van, ott nincs" lenne
- [x] a napi futás a TEGNAPI napot nézi (egy futó nap könyvei nem zárultak le),
      minden bérlőt végigjár, és **egy bérlő hibája nem állítja meg a többit** —
      egy éjszakai kimaradás különben egyetlen bérlőt sem rekonciliálna, és az
      első hír róla egy zárhatatlan hónap lenne
- [x] `signedFromStripe`: a szolgáltató saját könyvén a visszatérítés, a
      kifizetés és a vita negatív, és ez a jelentésük, nem hiba. A szigorú
      `fromStripe` (terhelés csak pozitív lehet) változatlan
- [x] tizenegy ültetett hiba, mind elbukott — egy csak a második tervezés
      után: a magyarázat-megőrzés őrét egy MEGLÉVŐ eltérésen nem lehet mérni,
      mert az ág oda el sem jut; a valódi eset az, amikor a magyarázat után az
      adat utoléri magát

## M2.4 — biztonsági review első kör (2026-09-17): 3 blokkoló, 9 komoly

A packet fegyelme (nem simít el, nem ír journal-tételt, a magyarázat emberé)
rendben volt. A baj a másik oldalon: a szolgáltatói könyv OLVASÁSA.

- [x] **B1 — a szolgáltatói könyv az egész platformé, az összevetés egy
      bérlőé.** Egy fiók szolgál ki minden bérlőt (#22), tehát Béta `pi_…`
      hivatkozása Alpha `reconciliation_items` sorába került volna
      `missing_event`-ként: egy másik ügyfél azonosítója egy idegen bérlő
      könyvelésébe, amit egy embernek kell kimagyaráznia zárás előtt. **A
      tenancy-határ nem fogja meg**, mert a sor jogszerűen Alpháé. Az
      attribúció most az M2.3-ban épített `gateway_object_owners`-en át megy;
      a senkihez nem tartozó mozgás nem lesz csendben egy bérlőé, hanem
      hangosan jelentve
- [x] **B2 — devizakeveredés.** A listahívás nem szűrt devizára, az összegzés
      viszont egy devizát feltételezett: egy EUR+HUF forgalmú bérlőnél MINDEN
      futás `CurrencyMismatch`-re szállt volna el, nulla sort hagyva — és mivel
      a zárás csak nyitott tételeket számol, a hónap ettől **simán zárult
      volna**, minden hónapban. Most `currency` szűrő megy ki, és a
      megjelenítési összeghez mérünk, nem az elszámolásihoz
- [x] **B3 — a visszatérítés és a vita a fizetési szándékra kulcsolódott.** A
      szolgáltató a refund ÉS a dispute objektumra is ráteszi a
      `payment_intent`-et; a mi sorainkon viszont `re_…` és `dp_…` áll. Minden
      visszatérítés két hamis tételt adott volna naponta (a terhelés hiányzó
      eseményként, a saját sorunk ismeretlen tranzakcióként), havi ablakban
      pedig a fizetés mínusz kétszeresét. A forrás TÍPUSA dönti el, mire
      kulcsolunk
- [x] K1 a zárás lefedettséget követel; az elhasalt futás sort hagy, mert a
      negatív bizonyíték is bizonyíték · K2 a hónap a bérlő naptára szerint
      zárul, nem UTC szerint · K3 a megmagyarázott tétel újra nyílik, ha az
      összeg megváltozik — egy magyarázat egy SZÁMRA szól · K4 a lenyomatban
      benne a szolgáltató mozgás-azonosítója, és adatbázis-unique őrzi · K5 a
      riadó kulcsa abból jön, MELYIK tételek nyitottak, nem hányból · K6 a vita
      dátuma `resolved_at`, nem `updated_at` · K7 a három tábla a tulajdonosi
      térképen · K8 megőrzési szabály a magyarázatokra, redakcióval a
      `prune-kernel`-ben · K9 a bérlő-felsorolás saját, konzolra kötött
      kontraktus (`TenantDirectory`), szerződéses teszttel
- [x] a megfontolandókból: az olvashatatlan sort elutasítjuk (némán nullává
      téve teljes összegű hamis eltérés lett volna, és egy 1970-es időbélyeg
      rossz hónapba tette volna a mozgást) · a lapozó kurzor a nyers sorból jön
      · a megnyert vita külön típus · csak a bérlő által HASZNÁLT devizákra
      futunk · a futás auditsort hagy · lezárt hónapba nem ír új tételt ·
      jövőbeli hónap nem zárható
- [x] **a tesztek a két döntő ponton a saját fixtúrájukat mérték**, ahogy a
      reviewer mondta: a szintetikus olvasó eldobta a kért devizát (ez fedte el
      a B2-t), a fixtúra pedig sztringet adott `source`-nak, amit az adapter
      élesben soha nem kap (`expand[]=data.source`) — ez fedte el a B3-at. Új
      adapter-szintű tesztek kibontott refund-, dispute- és devizás forrásra,
      plusz egy **kétbérlős, valódi rekonciliálóval futó** teszt a B1-re
- [x] tizenkét ültetett hiba; egy csak a második tervezés után bukott el — a
      lenyomat-ütközést a terhelés+visszatérítés páron nem lehet mérni, mert a
      hivatkozásaik már eleve különböznek; a valódi eset két mozgás UGYANARRA a
      hivatkozásra

## M2.4 — biztonsági review második kör (2026-09-17): 2 blokkoló, 6 komoly

Ugyanaz a minta, mint az első körben, egy réteggel beljebb: a két könyv
ugyanazt a pénzt **más devizában, illetve más időpontban** ismeri el.

- [x] **R2-B1 — az `fx_difference` élesben nem tudott lefutni, és minden
      devizás fizetés KÉT hamis tételt gyártott.** A javításom két féllépésből
      állt, és a kettő kioltotta egymást: a szolgáltató `currency` szűrője az
      ELSZÁMOLÁSI devizára szól, tehát a megjelenítési oldal sosem egyezhetett
      a futás devizájával. Egy EUR-ban terhelt, HUF-ban elszámolt fizetés az
      euró futásban `unknown_transaction`, a forintban `missing_event` lett
      volna — egy helyes fizetésre két nyitott tétel. Most a szolgáltatótól
      szűrő NÉLKÜL kérünk, és a megjelenítési deviza dönti el, melyik futásba
      tartozik egy mozgás: pontosan egybe
- [x] **R2-B2 — a vita a szolgáltatónál a MEGNYITÁSKOR mozgatja a pénzt,
      nálunk a lezáráskor.** Az olvasómodell csak `lost` sorokat adott,
      `resolved_at`-tel datálva; a Stripe viszont a létrehozáskor von le és a
      megnyeréskor ad vissza. Vitánként három hamis tétel: hiányzó esemény a
      megnyitás napján, ismeretlen tranzakció a lezárás napján, és megnyert
      vitánál hiányzó esemény a visszatérítésre — mert a megnyert vita ki sem
      került az olvasómodellből. A docblockom tényként mondta ki a hibát
      („a dispute under review withholds money without moving it"), és a teszt
      a rossz felét rögzítette bizonyítékként. Most két mozgás: levonás a
      megnyitáskor, visszatérítés a megnyeréskor, és a párosítás a mozgás
      FAJTÁJÁRA is kulcsol — egy `dp_…` két mozgást hordoz
- [x] R2-K1 a fizetés nélküli bérlő is kap futást, különben sosem zárhatna
      hónapot · R2-K2 a lefedettség intervallumon számol, nem napcímkén — a
      napra kerekítés akár egy napot fed el, és a helyi hónap peremén pont azt
      az órát, amit egy elhasalt futás nézett volna · R2-K3 a platform-szintű
      jelzések (`foreignCount`, `unattributed`) lekerültek a bérlőnek szóló
      eredményről egy külön `ReconciliationDiagnostics`-ra, szerkezeti
      teszttel őrizve · R2-K4 a gazdátlan mozgás riasztása futásonként egyszer
      szól, nem bérlőnként×devizánként · R2-K5 a magyarázat megőrzése nyolc
      év, a fiskális rekordé — öt év rövidebb volt annál, amihez tartozik, és
      a komment az ellenkezőjét állította · R2-K6 a hivatkozás-ütközés hangos:
      ez a sor már nem útvonalat választ, hanem azt dönti el, kinek a könyvébe
      kerül egy pénzmozgás
- [x] a megfontolandókból: egy későbbi kimaradás nem veszi vissza a már
      elvégzett összevetést · a `reconciliation_items` egyedi indexe
      `coalesce()`-on áll, mert Postgresben két NULL nem ütközik — épp a
      leggyakoribb tétel-alakot engedte volna duplázni · az ablak a futás
      tranzakcióján belül újra ellenőrződik
- [x] **két időzóna-hiba, amit a mutánsok találtak meg, nem a review**: egy
      offsetet hordozó Carbon a kapcsolat dátumformátumán át ELVESZTI az
      eltolást — előbb tárolásnál (a helyi hónapkezdet egy órával későbbi
      pillanatként került be), aztán a lekérdezés kötéseinél (a határon
      végződő futás kiesett a lefedettségi lekérdezésből). Mindkettő UTC-re
      normalizálva; a bérlő naptára dönti el, MELY pillanatok a hónap, az UTC
      pedig azt, hogyan utaznak
- [x] tizenhat ültetett hiba; három csak a második tervezés után bukott el, és
      mindhárom lelet volt: a deviza-szűrő hiányát csak a kimenő kérésen lehet
      mérni, a lefedettség napra kerekítését csak a helyi hónap peremén, a
      kimaradás utáni állapotot pedig csak egy MÁR befejezett futás mellett

## M2.4 — biztonsági review harmadik kör (2026-09-17): 1 blokkoló, 4 komoly

Ugyanannak a családnak a harmadik tagja: a két könyv ugyanazt a pénzt más
kulcson (1. kör), más devizában (2. kör), és most más **órán** ismerte el.

- [x] **R3-B1 — a mi oldalunk a saját óránkkal datált, a szolgáltató a
      sajátjával, az ablak pedig kemény határ.** A `settled_at`, az `opened_at`
      és a `resolved_at` mind a feldolgozás pillanatát írta. A vita **soha nem
      szinkron** — kizárólag webhookon jön, sorbaállítással, újrapróbálással és
      holtlevélből újrajátszással —, tehát a rés nincs korlátozva: egy
      2026-03-28 23:58Z-kor nyitott, 04-05-én újrajátszott vita márciusban
      `missing_event`, áprilisban `unknown_transaction`. Egy helyes vitára két
      nyitott tétel, két hónapban. Mostantól a szolgáltató `created` mezője
      datál, a mi óránk csak a kimondott fallback
- [x] R3-K1 — **a könyv a platformé, tehát ablakonként EGYSZER lapozzuk
      végig.** Futásonként újrakérve 200 bérlő × 2 deviza × 50 oldal húszezer
      kérés éjszakánként egy 100/s plafon ellen: a job saját magát fojtaná meg,
      a 429-ből olvashatatlan válasz lenne, az ablak `failed`, a hónap
      zárhatatlan. Új `ProviderLedger` memoizál; a tulajdonos-keresés
      kötegelve megy egy lekérdezésben; a lapozás nem spread-del épít (az
      négyzetes másolás egy forgalmas hónapon)
- [x] R3-K2 — **az olvashatatlan megjelenítési összeg elutasítva**, nem
      elszámolásiként olvasva. A 2. kör óta ez a mező dönti el, melyik deviza
      futásába tartozik egy mozgás: egy „nem tudtam elolvasni" null pontosan
      azt a két hamis tételt gyártaná, amit a mező megelőzni hivatott. Az
      adapter mindenhol máshol elutasítja, amit nem tud elolvasni — itt is
- [x] R3-K3 — a `ReconciliationDiagnostics` szétválasztása önmagában
      konvenció; szerződéses őr mondja ki, hogy csak konzol-kód olvashatja.
      A #32 miatt a tartalma tartósan MÁS bérlők régi hivatkozása lesz, és az
      M5.1 admin végpontja egy kézmozdulatnyira van attól, hogy megjelenítse
- [x] R3-K4 — a nulla-forgalmú bérlő a K1 memoizálásával megszűnt külön
      teherként
- [x] a megfontolandókból: a bukott futás sem íródik lezárt hónapba · a
      lefedettségi hiba megmondja, **hiányzó vagy bukott** futás-e (a kettő más
      választ kíván) · explicit `->utc()` a lefedettség-összehasonlításban
- [x] hat ültetett hiba; kettő csak a második tervezés után bukott el (a
      memoizálást két futással kell mérni, a hibaüzenet tartalmát pedig
      állítani), egy pedig **szándékosan túlélte**: a kötegelt
      tulajdonos-keresés ugyanazt a választ adja kötegelve és anélkül, tehát
      egy teszt csak a saját sorát állítaná vissza magának — ez kimondva áll
      ott, nem teszttel álcázva

## M2.4 — biztonsági review negyedik kör (2026-09-17): 1 blokkoló, 4 komoly

- [x] **R4-B1 — a `created`, amit olvastam, nem a pénzmozgás pillanata.** A
      PaymentIntent `created`-je azt mondja meg, mikor NYITOTTUK a szándékot; a
      rekonciliáció viszont a balance transaction `created`-jére ablakoz. Egy
      3DS-fizetésnél a kettő a vevő kihívásának két oldalán van: 23:50-kor
      nyitott, 00:10-kor befejezett intent egy helyes fizetésre márciusban
      `unknown_transaction`, áprilisban `missing_event`. A `findPaymentIntent`
      útján — épp azon az aszinkron úton, amiért a datálás készült — a rés
      percektől napokig terjed. Mostantól `latest_charge.balance_transaction`
      `created`-je, kibontva kérve; ha az nincs, a terhelésé; ha az sincs,
      **semmi** — egy magabiztosan kimondott rossz pillanat rosszabb, mint egy
      hiányzó, amiről a hívó tudja, hogy visszaesett a saját órájára
- [x] **és a teszt NEGYEDSZER mérte a saját fixtúráját ebben a packetben**: a
      fixtúra az intent `created`-jét a rendezés pillanatára állította, ami
      csak a szinkron úton igaz — azon az egyetlen úton, ahol a javításra nem
      volt szükség
- [x] R4-K1 — **a memoizálás kikerülte a bérlőnkénti szolgáltatói-fiók
      kaput.** A `StripeClient::get()` saját kommentje pont erről szól: „a
      szabály megszűnik szabály lenni abban a pillanatban, amikor van egy
      második kijárat az épületből" — a memo volt az. Egy bérlő, aki sosem
      kötötte be a szolgáltatót, az első bérlő után simán rekonciliált és
      zárhatta a hónapjait. A kapu most a memo ELŐTT fut, és a `ProviderLedger`
      kötése kimondottan `scoped`, nem a konténer véletlenje
- [x] R4-K2 — **egy olvashatatlan sor megállította volna az EGÉSZ platform
      hónapzárását.** A kivétel önmagában helyes volt, de a másik javítás
      megváltoztatta a hatókörét: a közös lekérésben keletkezve nem egy bérlő
      futását dönti el, hanem mindenkiét — és mivel a memo csak sikerre ír,
      minden bérlő újra végiglapoz és újra elhasal. A sort utasítjuk el, nem a
      futást: a mozgás nevesítve megy a diagnosztikába, a többi összevetődik
- [x] R4-K3 — a már eldöntötten érkező vita `resolved_at`-je nem a megnyitás
      pillanata. Új `provider_resolved_at` oszlop: a `resolved_at` marad
      „mikor írtuk le", a mozgás datálása a szolgáltató pillanatára megy, és
      ennek hiányában a megnyert vita **nem mozgás** — egy nyilvánvalóan
      hiányos sor jobb, mint két magabiztos hamis tétel két hónapban
- [x] R4-K4 — az őr nem nézte az `app/Http`-t, pedig a saját docblockja egy
      admin VÉGPONTOT nevez meg fenyegetésként. Szintetikus próbával mérve:
      a bővített hatókörrel megszólal, a szűkítettel néma
- [x] a megfontolandókból: a `recordFailure` kivétele nem nyeli el az eredetit
      (a kimaradásról kell hallani, nem arról, hogy a hónap zárva) · a
      szolgáltatói óra hiánya `Log::warning`-ot ad, mert egy VISSZATÉRŐ
      fallback egy hónap rossz órán datált rendezéseit jelenti · a memónak
      tételszám-plafonja is van, nem csak oldal- · az `array_filter` kimondja,
      mit szűr

## M2.4 — biztonsági review ötödik kör (2026-09-17): 1 blokkoló, 3 komoly

- [x] **R5-B1 — az `expand[]` egy IDEMPOTENS POST kérésalakját változtatta
      meg.** A szolgáltató az idempotens kérés paramétereit összeveti az
      eredetiével, és eltérésre hibát ad; a kulcsok legalább 24 órát élnek. Egy
      telepítés előtt kiadott, utána újrapróbált kulcs `idempotency_error`-t
      kapna — amit ez az adapter **nem újrapróbálhatóra** képez —, tehát a
      fizetés véglegesen bukna, miközben az első kérés jó eséllyel már
      terhelt. Gördülő telepítésnél mindkét irányban működik
- [x] **a javítás nem a javasolt út.** A kulcs verziózása elkerülné a hibát és
      rosszabbat venne: egy friss kulcs a szolgáltató felé ÚJ kérés, vagyis egy
      olyan hívás újrapróbálása, ami már terhelt, **másodszor terhel**. Az
      `expand` ezért lekerült a létrehozó POST-ról, és csak az olvasáson
      (`findPaymentIntent`) maradt — ott, ahol a pillanat számít: egy szinkron
      megerősítés ezen a körfordulaton belül rendeződik, ahol a két óra
      ezredmásodpercekben tér el, a később rendeződő fizetés pedig webhookon
      át, kibontott olvasással érkezik
- [x] R5-K1 — **a két óra szétválasztása aszimmetrikus volt**: a feloldás
      megkapta a szolgáltatói oszlopot, a MEGNYITÁS nem — pedig az a láb, ami
      mindig létezik (minden vitát megnyitnak, csak a megnyerteket fordítják
      vissza). A kevert oszlop a gyakoribb ágon maradt. Új
      `provider_opened_at`, ugyanazzal a szabállyal: hiányában a megnyitás sem
      mozgás
- [x] R5-K2 — **a `MAX_TRANSACTIONS` olyan lépést kért, ami nem létezett.** A
      parancs csak egész napot fogadott, a hibaüzenet viszont rövidebb ablakot
      kért — és a hónapot, amit blokkol, semmilyen más úton nem lehet lezárni
      (#33). A parancs mostantól `--from`/`--until`-t is fogad, a fél ablakot
      pedig elutasítja, mert a másik fele némán a napra esne vissza
- [x] R5-K3 — az `expand` a PII-felületet a legforgalmasabb útra vitte volna;
      a POST-ról levéve ez nagyrészt megszűnt. Ami marad, arra őr van: a
      gateway-válasz törzse nem kerülhet naplóba, sorosításba vagy
      kivétel-üzenetbe, önteszttel együtt. Ma nincs szivárgási pont — ez a
      következő embert állítja meg, aki egy `Log::debug($body)`-t tesz be
- [x] a megfontolandókból: a nem rögzíthető futás naplósora **mindkét** hibát
      viszi (a felülírót és az eredetit); a szolgáltatói óra hiányára szóló
      figyelmeztetés a visszakérdezés útjára szűkült, ahol számít; a
      duplikált `@param` törölve

## M2.4 — biztonsági review hatodik kör (2026-09-17): 1 blokkoló, 2 komoly

A reviewer **visszavonta** az ötödik kör javaslatát: a kulcs-verziózás tényleg
rosszabb, mint az `expand` elhagyása, mert a friss kulcs a szolgáltató felé új
kérés — vagyis egy már terhelt hívás újrapróbálása másodszor terhelne. Az
indoklás bekerült a `createPaymentIntent()` fölé.

- [x] **R6-B1 — a visszatérítés a MI óránkat hordozta.** A négy pillanatból,
      amire az olvasómodell ablakoz (fizetés rendezése, vita megnyitása és
      feloldása, visszatérítés), ez volt az utolsó rossz — és az **egyetlen,
      aminek az útja MA él**: a vita a #35 miatt írott betű, a visszatérítés
      nem. A `refund.updated` sorban áll, újrapróbálódik, néha a holtlevélből
      játszódik újra. `RefundResult::$settledAt` a refund
      `balance_transaction.created`-jéből; a lekérdezés **GET**, tehát nincs
      idempotencia-kockázata, mint a fizetés létrehozásánál volt
- [x] R6-K1 — **a jövőbe nyúló ablak hamis lefedettséget gyártott.** Az
      üzemeltetőt a `MAX_TRANSACTIONS` üzenete maga küldi a `--from`/`--until`
      felé, és a kézenfekvő reakció az ÉPPEN FUTÓ hónap újrafuttatása: az a
      futás befejeződik, és lefedésnek számítva a hónap olyan napokra zárulna,
      amiket senki nem hasonlított össze. A zárás mostantól csak olyan futást
      fogad el lefedésnek, aminek a `finished_at`-je eléri a `period_end`-jét —
      egy futás nem kezeskedhet olyan időért, ami a lefutásakor még nem telt
      el. A parancs a jövőbe nyúló ablakot eleve elutasítja
- [x] R6-K2 — **az őr két változónévre volt kötve**, pontosan abba a hibába
      futva, amit a reviewer az eredetin kifogásolt: a PII ebben az adapterben
      `$row`-ban, `$source`-ban és `$charge`-ban él, nem `$body`-ban. A minta
      most a nyers törzset hordozó változók teljes körére szól, csak a puszta
      változóra (`$refund->id` skalár), kommentek nélküli forráson, és a
      Webhooks modulra is. Plusz egy általános tiltás a hibakereső kiírásokra
      (`dd`, `dump`, `var_dump`, `print_r`, `ray`) az egész `app/`-ra
- [x] **és a minta első változata három téves találatot adott** — egy
      kommentben említett `dd()`, egy `Log::warning(['refund_id' => $refund->id])`
      és egy `presentedAmount($row)` hívás. Egy őr, ami hétköznapi kódon
      akad fönn, egy hónapon belül kikapcsolásra kerül; ezért szerkezetre
      illeszt, nem névre
- [x] hat ültetett hiba, mind elbukott

## M2.4 — biztonsági review hetedik kör (2026-09-17): JÓVÁHAGYVA, 1 komoly

Nincs blokkoló. A négy körön át üldözött hibacsalád — ugyanaz a pénz más
kulcson, más devizában, más órán — mind a négy tagja lezárva, és mindegyikhez
tartozik olyan teszt, ami a VALÓDI szolgáltatói alakot használja, nem a
sajátját.

- [x] **az őr minősége volt az egyetlen komoly, és igaza volt.** A nyíl első
      karaktere a `-`, nem a `>`, tehát a `$refund->id` átcsúszott volna a
      tiltáson; a tömbindexelt kiolvasás (`$row['id']`) viszont TÉVESEN
      fennakadt volna — pedig az azonosító naplózása az, amit valaki
      természetes módon tenni fog. Mindkettő javítva, és a névlista kimondva
      az őr gyenge pontjaként
- [x] **az önteszt elsodródott az őrtől**: az őr már a spread-kizárással
      futott, az önteszt még nélküle — vagyis egy MÁSIK mintát vizsgált, ami
      pontosan annyit bizonyít, mint amennyit nem. A minták egy függvénybe
      kiemelve, hogy ne tudjanak szétválni
- [x] a `--date` ugyanúgy elutasítja a jövőbeli napot, mint a `--from/--until`
      az ablakot: két opció kétféleképpen ellenőrizve az az alak, ahogy az
      egyik csendben a másik megkerülésévé válik
- [x] **HUMAN-QUEUE #37**: a bukott visszatérítés ellentételező mozgása
      (`refund_failure`) nincs bekötve — a vita-visszafordítás tükörképe,
      csak ritkább. A #34 sandbox-menetében nézendő, egy menetben

## Amit ez a packet NEM csinál

- **a ledger 1100 összevetése ma `null`**, nem nulla. A leképzés az M4.1-é,
  tehát az 1100 egyenlege ma azért nulla, aminek semmi köze a szolgáltatóhoz —
  némán nullaként kezelve MINDEN tranzakció eltérés lenne. A spec szövege az
  1100-hoz méri; amíg az nem hivatalos forrás (HUMAN-QUEUE #1), a
  rekonciliáció a saját rögzítéseinkhez mér, és ezt kimondja
- admin nézet a tételekhez (M5.1)

## M2.3 packet állapota — webhook fogadás (2026-09-16)

Ág: `feat/m2-webhook-ingest`. Spec 12.5, a negyedik tiltás packetje.

- [x] `POST /webhooks/{provider}` — **a `/v1` szerződésen kívül**, zárt
      szolgáltatói listával. Nincs bérlő és nincs `Idempotency-Key`: a hívó a
      szolgáltató, ami egyiket sem tudja; az idempotencia-kulcs az esemény
      azonosítója, és a unique index az, ahol az ismételt kézbesítés megáll
- [x] a sorrend, amit a szabály mond: **aláírás → nyers tárolás → azonnali 200
      → aszinkron feldolgozás**. Mind a négy mérve, a válaszidő is
- [x] a törzs **bitre** úgy tárolva, ahogy érkezett — az aláírás EZEKRE a
      bájtokra szól, és egy újraszerializált másolat már nem ellenőrizhető
- [x] **két tábla, nem egy**: a `gateway_events` append-only (grant, nem
      alkalmazáslogika), mert a payload teljes értéke az, hogy a szolgáltató
      szó szerinti üzenete; a mozgó munkaállapot (`attempts`, `last_error`)
      mellette áll a `gateway_event_processing`-ben. Egy táblán az UPDATE jog
      pont az a jog lenne, amivel a payload átírható
- [x] **a feldolgozó VISSZAKÉRDEZ** (GET), és a kapott állapotot használja. A
      teszt szándékosan ellentmondó payloadot küld: a webhook azt mondja,
      sikerült, a szolgáltató azt, hogy még vár — és a rendszer az utóbbit írja
- [x] a kérdés a **saját összegünkkel** megy ki, és az adapter elutasítja a
      más objektumról vagy más összegről szóló választ (`GatewayContradiction`)
- [x] **sorrend-függetlenség** a szolgáltatói óra szerint: egy régebbi esemény
      nem kérdez vissza újra, és nem ír felül újabb állapotot. A második zár a
      fizetés-állapotgép: rendezett fizetésből nem vezet ki nyíl
- [x] ismeretlen típus → tárolva, feldolgozatlanul, **riasztás nélkül**; zárt
      típuslista, nem prefix-illesztés
- [x] ismeretlen objektum → **kivétel**, nem csendes eldobás: jellemzően verseny
      (a Stripe hamarabb szól, mint ahogy commitoltunk), tehát a sor vár és
      újrapróbál, majd holtlevél
- [x] holtlevél + újrajátszás: `php artisan ventpay:replay-gateway-events` — és
      az újrajátszás a MOSTANI állapotot kérdezi meg, nem a régi eseményt hiszi
- [x] **HUMAN-QUEUE #23 lezárva**: a bérlő a PSP-hivatkozásból derül ki, a
      `gateway_object_owners` táblán át. A tábla szándékosan az RLS határán
      kívül van, és ezt a `RowLevelSecurityTest` nevesíti és indokolja
- [x] **HUMAN-QUEUE #24 részben lezárva**: az `unknown` fizetés a
      visszakérdezéssel feloldódik; az esemény nélküli, periodikus feloldás az
      M2.4-é
- [x] két őr pontosítva, nem lazítva: a `KernelGuaranteesTest` szóhatárral
      keresi az `Event::dispatch`-et (a részsztring a
      `ProcessGatewayEvent::dispatch`-et is találatnak olvasta), a
      `RowLevelSecurityTest` pedig nevesített, indokolt kivétellistát kapott
- [x] `make check` zöld (pint, Larastan 6, titok-szkenner, 1443 teszt)
- [x] hét ültetett hiba mind elbukott — és a nyolcadik (a sorrend-őr kivétele)
      **átment**: a teszt segédfüggvénye álló tesztórán `received_at` szerint
      választott sort, tehát kétszer ugyanazt az eseményt dolgozta fel. A
      sorrend-teszt eddig nem mért semmit; a szolgáltatói azonosító szerinti
      keresés után már mér

## M2.3 — biztonsági review első kör (2026-09-16): 2 blokkoló, 7 komoly

- [x] **B1 — a nyers törzs kártyalejáratot és személyes adatot hordozott, egy
      olyan táblán, aminek nincs DELETE joga.** A szolgáltató dokumentált
      alakjai a `last_payment_error.payment_method.card.exp_*`-ot, a vevő nevét,
      e-mail-címét és számlázási címét hozzák, a `review.*` pedig nyers IP-t —
      és hogy melyik típus érkezik, az a szolgáltató felületén egy
      jelölőnégyzet. A 2. és a 12. tiltás abszolút, a „tárold nyersen" nem:
      `PayloadRedaction` mezőnév-lista **és** érték-alak alapján szűr, a
      ténylegesen érkezett bájtok SHA-256 lenyomata pedig külön oszlopban áll.
      A `ventpay.retention.gateway_events_months` végre hajtva is van
      (`ventpay:prune-gateway-events`, a tulajdonos kapcsolatán) — eddig egy
      megőrzési szabály volt kód nélkül. Az eltérést a spec szövegétől a
      HUMAN-QUEUE #31 rögzíti
- [x] **B2 — a visszakérdezés a fizetés hivatkozásából kereste az objektumot.**
      Egy újrapróbálás új intentet nyit és felülírja azt a hivatkozást, tehát a
      régiről szóló minden esemény holtlevél lett volna — és a legrosszabb eset
      **kétszeres terhelés**: a vevő visszamegy a nyitva hagyott fizetési
      oldalra, a régi intent fizet, és a rendszer egyetlen „ismeretlen objektum"
      sorral reagál. Most a **kísérlet** hivatkozásából oldódik fel, és három
      kimenet van: nem rendezett → csak a kísérlet sora; rendezett, a fizetés
      nyitott → ez a fizetés rendezése, akármilyen régi az intent; rendezett, a
      fizetés máshol már rendezett → `payment.double_settlement` riadó,
      felülírás nélkül (HUMAN-QUEUE #30)
- [x] S1 — a sorrend-őr `>=`-t használt, a szolgáltatói óra viszont másodpercet
      számol: egy azonnali fizetés `processing` és `succeeded` eseménye
      ugyanabba a másodpercbe esik, és a második némán kimaradt. Szigorú `>`,
      és a sor kizárja önmagát
- [x] S2 — a `payment.failed` / `payment.requires_action` / `payment.outcome_unknown`
      nem volt deduplikálva. Amíg csak a saját hívás írta, ez kísérletenként egy
      esemény volt; webhookról ismételve **annyi dunning-lépés és annyi levél,
      ahány értesítés**. `recordOnce`, kísértetenként és állapotonként — a
      hibakód szándékosan nincs a kulcsban: ugyanaz az elutasítás máshogy van
      megfogalmazva a létrehozás hibatestjében és a visszaolvasott intenten
- [x] S3 — ugyanaz a gyökér, mint a B2, ugyanaz a javítás
- [x] S4 — a `gateway_object_owners.tenant_id` FK `cascadeOnDelete` nélkül volt:
      egyetlen PSP-objektummal rendelkező bérlőt nem lehetett volna törölni
- [x] S5 — a `/v1`-en kívülre tétel egy **névteret** nyitott meg, amiről egyik
      szerződéses teszt sem mondott semmit. A gyökér-útvonalak halmaza most
      nevesített és zárt, az írhatók ütemkorláttal, a Horizon kapuja külön
      állítással
- [x] S6 — a `gateway_events`, `gateway_event_processing` és
      `gateway_object_owners` felkerült a tábla-tulajdonosi térképre: RLS
      nélküli táblákon egy jövőbeli Reporting-lekérdezés bérlőhatáron át
      olvasna, és semmi nem szólt volna érte
- [x] S7 — az RLS-őr szó szerint a `tenant_id` oszlopnevet kereste, tehát a
      `resolved_tenant_id`-t nem is mérlegelte. `like '%tenant_id'`, és a
      kivétellista mindkét táblát nevesíti
- [x] a megfontolandókból: a szolgáltató-név mostantól egyeznie kell a
      beállított driverrel (különben egy bennmaradt titok mellett egy null
      driveres telepítés valódi eseményeket kezdene feldolgozni); explicit
      1 MiB törzsméret-korlát (enélkül a plafon a PHP `post_max_size`-a, ami
      ÜRES törzset ad, tehát egy jogos nagy esemény hamis aláírásnak látszana);
      az azonosító-oszlopok 255-re bővítve és a hosszabb 400-at kap, nem 500-at;
      index a `gateway_reference` oszlopokra; az ütemkorlát kulcsa hashelt cím;
      a `Dispatchable` trait-re külön őr; a Webhooks saját kivételt dob, nem a
      Payments-ét
- [x] a kísérlet-azonosítónk mostantól a fizetési intent metaadatában is ott van
      (`ventpay_attempt_id`) — enélkül egy elveszett létrehozó válasz olyan
      terhelés, amit semmi nem talál meg
- [x] tizennégy ültetett hiba, mind elbukott

## M2.3 — biztonsági review második kör (2026-09-16): 1 blokkoló, 2 komoly

- [x] **A negyedik eset, amit magam kerestem és nem találtam meg.** Az
      `isSettled()` csak a `succeeded`-et jelenti, az állapotgép viszont a
      `failed`-ből és a `canceled`-ből sem enged nyilat sehová — a „nem
      rendezett, tehát nyitott" olvasat egy lezárt fizetésnél
      `ForbiddenPaymentTransition`-be futott. Az út mai kódon végigjárható:
      elutasított kártya → újrapróbálás → az is véglegesen bukik → a vevő a
      nyitva hagyott fülön befejezi az ELSŐ intentet. **A pénz a bankban, a
      fizetés `failed`, a bizonylat nyitva, a dunning újra terhel** — és a
      jelzés nem a riadó, hanem egy átmenet-hiba a holtlevélben. A vágás most
      `isFinal()`, az esemény neve pedig `payment.money_after_close`: a régi
      `double_settlement` egy bukott fizetésnél a rossz helyzetet írta le
- [x] **A 3DS átirányítás `client_secret`-je túlélte a szűrést.** A mező neve
      `url`, tehát a névlista nem fogta, az alakvizsgálat pedig teljes értékre
      illesztett — miközben ugyanaz a képesség van benne, amit a `client_secret`
      tiltás kizár, és MINDEN 3DS-es eseményen érkezik. Részsztring-szabályok a
      string értékekre: titok, szövegbe ágyazott IP, szövegbe ágyazott e-mail
- [x] **Az e-mail három mezőnéven is bent maradt** (`receipt_email`,
      `customer_email`, `email`), miközben ugyanaz az e-mail a
      `billing_details`-en belül eltűnt. Nem a 2./12. tiltás esete, de pont ez
      az a mező, amiről egy törlési kérés szól — egy bérlőhöz nem kötött
      táblában, amit a feldolgozó nem is olvas
- [x] mért rések, mind mérésből: IPv4-be ágyazott IPv6 (`::ffff:…`), szövegbe
      ágyazott IP, 12 jegyű PAN (az ISO 7812 enged ilyet, a minta 13-tól indult)
- [x] a redaktor és a beolvasó mélységkorlátja közös konstans — a lazább
      redaktor csendben `[unreadable]`-t termelne, ha valaki a parsert emeli
- [x] a megelőzött kísérlet állapotírása auditsort hagy; a kísérlet-keresés
      rendezett (`ordinal`), nem a `first()` néma választása
- [x] a `payment.failed` dedupe-kulcsa a hibakód helyett a **következményeket**
      viszi (`retryable`/`needs_customer`/`must_detach`): ugyanannak az
      elutasításnak a két megfogalmazása összeolvad, egy MÁSIK következményű
      viszont átmegy — a vevő ugyanazt az intentet másik kártyával is
      megerősítheti, új kísérlet-sor nélkül. A `requires_action` kulcsában ott
      az `action_url` lenyomata: egy lecserélt kihívásnál a régi címre
      visszaküldeni a vevőt annyi, mint sehová
- [x] a >8 MiB törzs eddig **aláírás-hibaként** naplózódott: a PHP
      `post_max_size`-a némán üres törzset ad, amit a HMAC elutasít. A
      `Content-Length` és az üres törzs együtt 413-at ad, nem hamisítvány-riadót
- [x] a `metadata.ventpay_attempt_id` valójában `payment:{uuid}:{ordinal}` volt,
      tehát a belső fizetés-azonosítónkat vitte a bérlőre nem szűrt payloadba.
      Most átlátszatlan `ventpay_operation` lenyomat — ugyanúgy megtalálható
      annak, aki ki tudja számolni, és semmit nem mond annak, aki nem
- [x] a takarítás nyomot hagy és darabol; a nyom a logban, nem az
      `audit_logs`-ban — minden auditsor egy bérlőé, ezeknek az eseményeknek
      pedig nincs bérlőjük, és a futást bérlőnként szétosztva olyasmit
      rögzítenénk, ami bérlőnként nem történt meg
- [x] hét ültetett hiba; **három túlélte**, és mindhárom lelet volt: az URL-ben
      álló titkot egy másik szabály is fogta (külön teszt kellett arra az
      alakra, ahol csak a paraméternév véd), az e-mail-névlista és az
      alakvizsgálat szándékosan átfed (kimondva, nem teszttel álcázva), a
      darabolás és a `horizon/` prefix pedig olyan pontosítás, aminek ma nincs
      megfigyelhető különbsége — ez is kimondva

## M2.3 — biztonsági review harmadik kör (2026-09-16): 0 blokkoló, 2 komoly

- [x] **A blokkoló javítása teljes, nem csak szűkítés.** A reviewer végigvette
      az állapotgépet: mind az öt nem-végleges állapotból vezet nyíl a
      `succeeded`-be, a középső ág célállapota pedig mindig az — tehát az
      `isFinal()` vágás után a `settle()` ebből az ágból **egyáltalán nem tud**
      átmenet-hibát dobni
- [x] **A riadó nem lett halkabb.** A javítás előtt ez az eset holtlevélbe
      esett: rossz mechanizmus, de zajos. Egy outbox-sorra cserélve, aminek
      nincs fogyasztója, a rendszer csendesebb lett volna arról, hogy pénz van a
      bankban, amit egy fizetés sem fedez — ez pont az a csere, amit a
      HUMAN-QUEUE #26 tilt. Mostantól `Log::error` is megy, és a #26 kimondja,
      hogy **három** olvasó nélküli riadó van, és mindháromnak gazdát kell
      találni a `PAYMENTS_LIVE` előtt
- [x] **A takarítás nyomvonala tábla lett, nem logsor.** A reviewer nem vitatta,
      hogy az `audit_logs` nem lehet a helye (bérlőre szűrt, RLS alatt, a
      bérlővel cascade-del törlődik) — hanem azt mutatta meg, mit NEM ad a log:
      a spec nyolc évet ad az auditnak és semmit a naplónak, egy logsor nem
      append-only senkivel szemben, és az `actor` mező **mindig null** volt,
      mert a kötetlen `RequestActor` `system()`-et ad `id` nélkül. Új
      `maintenance_runs`: bérlő nélküli, `select, insert`, FK nélkül (nincs
      honnan cascade-elni), **kötegenként** írva, a törléssel egy tranzakcióban
      — egy félbeszakadt futás így is elszámol azzal, amit már elvitt
- [x] **A közös mélységkorlát eddig csak állítás volt.** A `MAX_DEPTH`
      docblockja azt írta, „shared rather than chosen twice", miközben
      mindhárom olvasó a saját beégetett 16-osával hívott — vagyis pontosan az
      a hiba, amit a komment leír. Most `ventpay.webhooks.max_payload_depth`,
      egy `ReadsPayloadDepth` trait, és egy szerződéses teszt, ami tiltja a
      `json_decode` mélység-literált a Payments és a Webhooks alatt
- [x] a túl-redakció iránya (minden pontozott négyes érték `[redacted]` lesz)
      kimondva; a SEPA/ACH mezők felülvizsgálata a BACKLOG-ban, annál a
      packetnél, ami először hozza őket
- [x] a harmadik túlélő mutánsról a reviewernek volt igaza: a `horizon/`
      pontosításnak **van** mérhető különbsége, csak a másik tesztben — egy
      jövőbeli `horizon-export` a régi prefixszel kiesett volna a
      gyökér-listából, az újjal beesik és a nevesített lista elbukik rajta

## M2.3 — biztonsági review negyedik kör (2026-09-16): 1 komoly, 0 blokkoló

- [x] **A nyomvonal az ALAPÉRTELMEZETT kapcsolatra írt** — vagyis pontosan az a
      hiba állt fenn a javításban, amit a javítás orvosolni akart: három
      docblock állította, hogy a törléssel egy tranzakcióban van, a
      `DatabaseManager::connection()` argumentum nélkül viszont az
      alkalmazás-role kapcsolatát adja, míg a takarítás a tulajdonoséra nyit
      tranzakciót. Az insert ott is átment (van rá jog), csak autocommitban, a
      tranzakción kívül — egy visszagördülő törlés mellett maradt volna egy
      sor, ami azt állítja, hogy megtörtént. Az ültetett hibám sem fogta: a
      hívás HELYE volt jó, a KAPCSOLAT rossz, és arra a mutáns nem kérdezett rá.
      A `record()` mostantól kötelezően kapja a kapcsolatnevet
- [x] a nyomvonal sorszámot kapott, az `audit_logs` mintájára: a grant a
      tulajdonost nem köti, ugyanaz a szerep törli az eseményeket és tudná
      törölni a törlés nyomát — a monoton, egyedi sorszám ezt nem
      megakadályozza, hanem **láthatóvá teszi**. Négy sor, és pont az ellen véd,
      amiért a tábla létezik
- [x] trigger nem kell: a `maintenance_runs`-ra nem mutat FK, tehát nincs
      cascade, ami a jogosultság-ellenőrzést megkerülné — kimondva, nem
      feltételezve. `options` `jsonb`, hogy az admin később kérdezhessen rá
- [x] **a riadó nem három, hanem öt**, és a `payment.refund_outcome_unknown`-t
      magamtól nem soroltam fel. A megoldás nem öt `Log::error` szétszórva:
      `ventpay.outbox.alarms` lista, és a `DatabaseOutbox` minden rajta
      szereplőt logol is — egy változtatás, abban a modulban, ami az outboxot
      birtokolja, és a hatodikat is lefedi magától
- [x] a mélységkorlát traitje a `Platform\Domain`-be került: a szám egyik modul
      fogalma sem, a bejövő-törzs csővezetéké, amiben a Payments és a Webhooks
      is áll. Ezzel a két mechanizmus (trait az adaptereknek, közvetlen
      `Config` a redaktornak) eggyé vált — az aszimmetria volt az, ami az
      elsődleges csúszást is okozta
- [x] a `maintenance_runs` felkerült a tábla-tulajdonosi térképre (Platform)

## M2.3 — biztonsági review ötödik kör (2026-09-16): tiszta

- [x] nincs blokkoló, nincs komoly; a reviewer a maga részéről mergelhetőnek
      mondta. Három apróság javítva merge előtt:
- [x] a migráció kommentje félrevihetett: **a hézag nem bizonyíték törlésre.**
      A Postgres sorszáma nem tranzakciós, tehát egy visszagördülő köteg is
      elhasznál egy számot — és épp most vezettük be a kötegenkénti
      tranzakciót. Amit a sorszám garantál, az a szűkebb állítás: egy kivett sor
      helye nem tölthető ki utólag
- [x] **a saját új tesztem tautológia volt.** Az „őr tényleg megszólal"
      állítás ugyanabból a táblanévből építette a sztringet, amiben aztán
      kereste — vagyis a PHP-t mérte, nem az őrt, és a térképről kivett név
      ellen sem védett. A predikátum kiemelve egy függvénybe, és ugyanazzal
      hívva szintetikus bemeneten: most a „kivett név" mutáns elbukik rajta
- [x] egy tesztnév négyet mondott, miközben ötöt állított
- [x] az outbox-riadó kommentje pontosítva: az insert azért a jó hely, mert az
      dönti el, hogy ez **új** esemény-e — egy deduplikált ismétlésnél a
      kivétel száll, és a riadó el sem indul. A fordított sorrend nem „riadó
      nélküli eseményt" adna, hanem minden ismétlésnél riasztana
- [x] a riadó logsora viszi az `outbox_event_id`-t, tehát a riasztásból
      egyenesen a sorra lehet ugrani

## Amit ez a packet NEM csinál

- **vita- és `charge.*` események** (HUMAN-QUEUE #28): tárolva, feldolgozatlanul.
  Az M2.2-ben megírt `openDispute`/`advanceDispute` útnak ezért ma nincs hívója
- **ellentmondott visszatérítés** feloldása: hivatkozás nélkül maradt sor,
  amit csak periodikus söprés talál meg — M2.4
- kimenő webhook-továbbítás a bérlők felé (M5)

## M2.2 packet állapota — fizetési folyamat, SCA, MIT (2026-09-15)

Ág: `feat/m2-payment-flow`.

- [x] `PaymentState` + `PaymentStateMachine` a spec 12.2 szerint, a teljes
      mátrix végigjárva. A **rendezett fizetés állapota nem mozdul** — a
      visszatérítés saját rekord, nem állapotváltás
- [x] a diagram a leghosszabb utat rajzolja, nem az egyetlent: a szinkron
      megerősítés egy hívásban rendez, az elutasított kártya pedig
      `requires_payment_method`-ba esik (a szándék él, a vevő adhat másikat) —
      mindkét él kimondva, nem véletlenül elfogadva
- [x] `payments` / `payment_attempts` külön: egy kártya, ami kétszer bukik és
      aztán működik, csak így marad olvasható — a dunning ebből dönt, és egy
      chargeback ezzel védhető
- [x] **egy ÉLŐ fizetés bizonylatonként**, részleges unique indexszel: ez az,
      ami két párhuzamos munkás mellett is tart
- [x] **kártyaadat sehol** (SAQ-A): márka és utolsó négy jegy, mert a vevő azon
      ismeri fel a saját kártyáját. **Nyers IP sehol**: a mandátumon országkód,
      CHECK-kel kikényszerítve
- [x] mandátum nélkül **nincs** off-session terhelés (spec 12.3) — az elutasítás
      minden írás előtt
- [x] SCA-kérésre **nincs néma újrapróbálás**: egy hívás, `requires_action`
      állapot, és `payment.requires_action` esemény az outboxon
- [x] a `mustDetach()` végrehajtva: a csalárdnak jelölt kártya **azonnal
      leválasztva**, és a mandátum vele együtt visszavonva — a hozzájárulás EGY
      kártyára szólt. Nem a végállapothoz kötve: egy lopottként elutasított
      kártya `requires_payment_method`-ban hagyja a szándékot, és pont ott
      ajánlaná valaki ugyanazt a kártyát újra
- [x] a visszatérítés a **már visszatérítettek összegéhez** mér, nem a
      fizetéshez: három részlet, ami külön-külön belefér, együtt a duplája
- [x] a bizonylat `paid`-re állítása a **Billing kontraktusán** át megy, nem a
      táblájába nyúlva
- [x] vázlat és sztornózott bizonylatra nem lehet beszedni
- [x] **dispute-életciklus** (spec 12.6): a figyelmeztetés nem vita — a pénz még
      nálunk van —, a lezárt vita pedig nem nyílik újra, mert egy újranyíló vita
      ÚJ vita, saját bizonyítékkal. Az elvesztett vita eseménye **kimondja** az
      entitlement-döntést (`revoke`), nem a fogyasztóra bízza, hogy kitalálja
- [x] **„nem tudjuk" mint válasz**: egy olvashatatlan válasz (edge 502, timeout)
      után a kimenetel ISMERETLEN, nem bukott. Bukottnak könyvelve a részleges
      unique index felszabadítja a bizonylatot, a `payment.failed` esemény
      ráadásul újrapróbálhatót mond — és a vevő kétszer fizet. A megkülönböztetés
      nem a státuszkódon áll, hanem azon, hogy **megértettük-e a választ**
- [x] a `requires_payment_method`-ból van kiút: `retryWith()` másik kártyával,
      `cancel()` a feladott fizetésre. Enélkül a fizetés a leválasztott kártyára
      volt szögezve, és a bizonylat SEMELYIK kártyával nem volt beszedhető
- [x] a **bizonylat és a rendezés eseménye** egy tranzakcióban (a fizetés sora
      az azt megelőzőben commitál — ezért KELL a gyógyító út, és az meg is van):
      a félbeszakadt rendezés a következő hívásnál befejeződik. Enélkül a pénz
      nálunk, a bizonylat örökre nyitva, a dunning fizető vevőt zaklat
- [x] a bizonytalan kimenetelű visszatérítésről **visszakérdezünk** (a gateway
      kontraktus kapott olvasó metódust): a létrehozó végpont újraküldése csak
      addig kérdés, amíg a szolgáltató idempotencia-kulcsa él, utána második
      visszatérítés. És a válasz szemantikája is más: egy 4xx egy KÉRDÉSRE
      („már visszatérítve") épp azt bizonyítja, hogy a pénz kiment
- [x] az **élő** vita is leköti a pénzt (`isWithheld()`), nem csak a lezárult:
      különben a visszatérítés ugyanazt az összeget küldi vissza másodszor
- [x] a visszatérítés kulcsa a **hívó saját hivatkozásából** (`refund:{id}:{ref}`),
      ellenőrzött alakkal; a sor a hívás ELŐTT íródik, a bukott visszatérítés
      **nem** ad `payment.refunded` eseményt, a bizonytalan kimenetelűt pedig
      **ugyanazzal a kulccsal kérdezzük vissza** — új hivatkozásra kényszerítve
      a hívót a pénz másodszor is visszamenne
- [x] a leválasztás **fail-closed**: előbb nálunk, utána a szolgáltatónál — és a
      szolgáltató hibája nem nyeli el a fizetés eredményét
- [x] a már lezártan érkező vita is kimondja a következményét, a sorrenden kívüli
      webhook pedig **elhal**, nem örökké piros job lesz
- [x] `Outbox::recordOnce()` a Platformon: egy megtörtént esemény kétszer
      kihirdetve kétszer könyvelt pénz
- [ ] **nem ebben a packetben: a payments Horizon-sor.** A fázisterv kéri, de ma
      nincs mire kösse magát: a fizetési hívások szinkronok, job nincs. Egy
      használatlan sornév a configban pontosan az a „megírva, sehová bekötve"
      hiba, amit az M2.1 review-ja nálam már egyszer megfogott. A sor az
      **M2.3**-mal jön, ahol a webhook-feldolgozás valódi aszinkron munka

## M2.1 packet állapota — gateway absztrakció és Stripe adapter (2026-09-14)

Ág: `feat/m2-stripe-adapter`.

- [x] `StripeGateway` a `PaymentGateway` kontraktus mögött — **saját HTTP kliens,
      nem a Stripe SDK**: egy SDK típusai az első visszaadott objektummal
      kilépnek az adapterből, és onnantól a második szolgáltató nem adapter,
      hanem projekt. Szerződéses teszt őrzi
- [x] `StripeAmountMapper`: a HUF ×100 szabály **kizárólag itt**. A domainben a
      forint kitevője nulla, a Stripe századokban és százzal oszthatóan kéri —
      a ×100 a szabályt konstrukcióból teljesíti, és a kitevő ellenőrizve van,
      nem feltételezve. Fillérben tárolt forint elutasítás, nem százszoros számla
- [x] `StripeErrorMapper` → `GatewayFailure`: a dunning ebből dönt, nem nyers
      Stripe-kódokból. Az **ismeretlen kód nem újrapróbálható** — a másik
      alapértelmezés az, ami egy halott kártyát hónapokig terhelne
- [x] az SCA-kérés soha nem néma újrapróbálás (spec 12.3): saját hibakód, ami
      kimondja, hogy a vevő kell hozzá
- [x] idempotencia-kulcs a **belső** műveletből, **tenantra szórva** — enélkül
      két bérlő ugyanazzal a kulccsal a MÁSIK fizetésének a válaszát kapná
- [x] webhook aláírás: HMAC-SHA256 a `t.payload`-on, 300 s tűrés **mindkét
      irányban**, `hash_equals`, csak `v1` séma, több aláírás elfogadva (ez a
      titokcsere útja)
- [x] `gateway_accounts` tábla, **titok nélkül** — lásd HUMAN-QUEUE #22
- [x] a fixture-ök **nem éles sandboxból** valók, és ez ki van írva — #21
- [x] a szolgáltató válaszát **a kéréshez mérjük**: eltérő összeg, eltérő deviza
      vagy hiányzó összeg `GatewayContradiction`. Ez az egyetlen réteg, ami a
      kettőt egyszerre látja
- [x] a `gateway_accounts` ellenőrzése **minden kimenő hívás előtt** fut: fiók
      nyilvántartás nélkül, vagy éles fiók + teszt kulcs esetén a hívás el sem
      indul. Egy teszt terhelés éles kulccsal valódi pénzt vesz el
- [x] **M2.2 kötelezettsége**: a `GatewayFailure::mustDetach()` igazra a fizetési
      módot azonnal le kell választani (`.claude/rules/payments.md`) — az enum
      most kimondja, a végrehajtás a fizetési folyamaté

## M1.7 packet állapota — tárolt lezárult ablak (2026-09-14)

Ág: `feat/m1-closed-window`. Az M1.6 hatodik biztonsági köre nevezte meg, és
kérte, hogy ne csússzon több packetet.

- [x] `subscriptions.previous_period_start`: a lezárult ablak **tárolva**, nem
      a horgonyból levezetve. A levezetés csak egyenletes periódusoknál igaz —
      egy szünet megnyújt egyet, a próbaidő vége újrahorgonyoz, és utána a
      levezetett ablak olyan, amilyen az előfizetésnek soha nem volt
- [x] mérve a javítás előtt: valós 61 napos ablak 30 naposként levezetve, és
      ugyanaz a rögzített váltás **11 366 Ft**-ként olvasva vissza ott, ahol a
      bizonylat **5 590 Ft**-ot vitt. A futás soha nem volt érintett — az a
      tárolt oszlopokból dolgozik —, tehát a számla jó volt és a vevőnek
      mutatott szám rossz, ami a rosszabbik irány
- [x] az első periódusban `null`: nincs lezárult ablak. A levezetés kitalált
      egyet a születés előttről, amit az `existedAt()` őrnek kellett kiszűrnie
- [x] **`PeriodCalculator::preceding()` törölve.** Nincs hívója, és nem is
      lehet: a „menj vissza egy intervallumot" helyes implementáció, csak nem
      válasz arra a kérdésre, hogy melyik ablak zárult. Egy helyes, de
      félrevezető eszköz a Domainben pontosan így termel hibát
- [x] nincs backfill: a horgonyból visszatölteni ugyanaz a fikció volna, csak
      tárolt oszlopba írva, ahol utólag senki nem veszi észre. Ennek az ára
      kimondva: a `null` ág **némán** az aktuális periódusról felel, nem
      hibázik — egy migráció előtti sor, aminek a periódusa épp a váltás és a
      visszaolvasás közé gördül, nulla arányosítást jelentene. A sor első
      görgetésekor magától bezárul, és ma egyetlen ilyen sor sincs (az M1 soha
      nem élt); a masteren ugyanez a néma ág létezett az első periódusra
- [x] szerződéses teszt (`tests/Contract/ClosedWindowWritesTest.php`): minden
      `current_period_start`-ot író tömb megmondja, mi zárult le — ez tartja a
      három írót hármon
- [x] a `period_advanced` és a `reanchored` auditsor viszi a lezárult ablakot:
      ez az oszlop mostantól az, amihez egy vevőnek mutatott összeg méri magát
- [x] **`existedAt()` is törölve**: hívó nélkül maradt, és ugyanaz az érv áll rá,
      mint a `preceding()`-re — amit őrzött (a születés előtti kitalált ablak),
      az most szerkezetileg nem áll elő

## M1.6 packet állapota — szünet-óra (2026-09-13)

Ág: `feat/m1-pause-clock`. A tulajdonosi döntés kódba ültetve: **a szüneteltetés
megállítja a periódus óráját.**

- [x] `subscriptions.paused_at` + `paused_from`, CHECK-kel a státuszhoz kötve
- [x] `periodAfterPause()`: a fordulónap a szünet naptári napjaival tolódik a
      tenant zónájában — nem eltelt másodpercekkel, mert az óraátállítás átvinné
      a fordulónap óráját
- [x] **a próbaidő órája is megáll** — enélkül a szünet elégetné azokat az
      ingyenes napokat, amiket a vevő soha nem használt fel, ami pontosan az a
      méltánytalanság, amit a döntés a fizetős periódusból kivett
- [x] a szünetből **oda térünk vissza, ahonnan indultunk**: a próbaidős előfizetés
      próbaidőbe, nem aktívba. Az „aktív" azt állítaná, hogy elindult egy fizetős
      periódus, miközben még ingyenes napokkal tartozunk — és a billable-period
      kényszer ezt a sort vissza is utasítja
- [x] a lemondás az egyetlen kivétel, és minden szünetből kivezető út törli a
      `paused_at`/`paused_from` oszlopot ugyanabban az írásban
- [x] a **horgony** a véggel együtt mozdul — enélkül a következő fordulónap
      teljes áras rövid hónapként visszavette volna a szünetet, és a packet
      ígérete pontosan egy periódusig élt volna
- [x] a szünet hossza a **ténylegesen eltelt idő** egész napokra lefelé kerekítve,
      nem az átlépett naptári napok: két perc éjfél körül egy egész napot ért,
      és semmi nem korlátozza, milyen gyakran lehet szüneteltetni
- [x] a **lejárt, de még fel nem seperT próbaidő** szüneteltetése előbb lezárja a
      próbaidőt — enélkül a visszatérés fél év szünetet számlázott vissza
- [x] a szünet alatt **nem jár le a periódusvégi lemondás**, és **nem válik
      esedékessé az ütemezett váltás**; a váltás a szünettel együtt tolódik
- [x] a **szünetből lemondó** vevő a szünet előtti leszolgált napjait kifizeti
- [x] a döntést hordozó periódusoszlopok a feltételes UPDATE WHERE-ébe kerültek
- [x] **HUMAN-QUEUE #17 és #18 lezárva**
- [x] migráció: backfill → `NOT VALID` → `VALIDATE`, plusz `paused_from` szótár,
      amit szerződéses teszt köt az állapotgéphez
- [x] **második kör**: a javítások négy új blokkolót hoztak, mind javítva —
      a napokban tolt horgony 60 napos periódust adott egy havi díjért (és a
      31-ei fordulónapúnak egynaposat), az újraolvasás miatt a verseny-védelem
      a rossz ablakot fedte, a rövidített ablakon hagyott frontier óránként
      újra sorba tette a lemondott vevőt, a lemondás-seprés pedig soha nem
      engedte el a határ után szüneteltetőt
- [x] a szünet a bérlő **fali óráján** mérve, maradék-átvitellel: sem az
      óraátállítás, sem a gyakori rövid szünet nem vesz el **napot** a vevőtől.
      Órákra nem pontos: az őszi óraátállítás egy plusz órája a fali órás
      átváltásban elvész, a tavaszi egy órát ad — évi ~1 óra, a 31 000 Ft-os
      havidíjnál kb. 43 Ft, és a döntés (fali óra) ettől még a helyes
- [ ] **nem ebben a packetben**: a lezárult periódus levezetése a horgonyból
      fikciót ad szünettel nyújtott periódus után (a preview kb. kétszeresét
      mondhatja annak, amit a bizonylat visz). Nem M1.6-regresszió — a
      próbaidő-újrahorgonyzás ugyanezt termeli az M1.3 óta —, és a javítás a
      lezárult ablak tárolása: **M1.7**
- [x] **szünet alatt nincs csomagváltás** — a `changeNow()` és a `/preview` is
      409-et ad (`subscription-paused`), minden írás előtt. Az indoklás: az álló
      óra mellett a szünetet tartalmazó periódus KI LESZ számlázva, a szünet
      alatt nyitott fázis viszont nem arányosít, tehát a különbözetet soha
      senki nem árazta be (felfokozásnál 22 000 Ft a tenanton, lefokozásnál
      15 613 Ft a vevőn, véglegesített bizonylaton). Hogy egyáltalán lehessen-e:
      **HUMAN-QUEUE #19**
- [x] a biztonsági review **hat körben tizennégy blokkolót** és húsz should-ot
      talált; mind javítva, mindegyikhez elbukó teszt, mindegyikre ültetett hiba
- [x] **HUMAN-QUEUE #20**: a rövidített ablakon több fázist tartalmazó számlázás
      hangos hibája — nulla bizonylat a leszolgált napokra, és óránként új
      futáselem egy távozott vevő azonosítójával

## M1.5 packet állapota — tulajdonosi döntések (2026-09-13)

Ág: `feat/m1-owner-decisions`

Négy kérdés eldőlt. Kettő azonnali kódmunkát jelentett, egy megerősítette a mai
viselkedést, egy pedig külön packetet nyitott.

- [x] **Sztornózott periódus újraszámlázható.** A `(subscription_id, period_start)`
      egyediség részleges indexszé vált: `where status <> 'void'`. Egy hibás bizonylat
      sztornója után a javított kiállítható ugyanarra a hónapra — enélkül az a hónap
      **véglegesen** számlázhatatlan maradt volna, és ez az a fele a döntésnek, amit
      később nem lehet pótolni
- [x] a futás `documentExists()` őre a nem sztornózott bizonylatot nézi
- [x] **a javított bizonylat összeállítása szándékos emberi művelet** (M5 admin), nem a
      futásé: a futás mindig csak azt a periódust nézi, amiben az előfizetés éppen van,
      tehát egy visszaléptetett frontiernek nem volna fogyasztója
- [x] **Az indoklás kódolt enum + megjegyzés.** A `/v1` `reason` mezője zárt listát vesz
      fel (`ChangeReason`), és mellé opcionális `note` jön. A megjegyzésnek saját megőrzési
      szabálya van (`retention.change_note_days`, 2 év), és a metszés **kiüríti, az
      eseményt meghagyva** — a kódolt indoklás az auditnyom, a megjegyzés az, amiről egy
      törlési kérés szól
- [x] az auditsor a **kódot** viszi, sosem a megjegyzést: az auditnaplónak nincs törlési
      útja, a megjegyzésnek van
- [x] **A fordulónap a próbaidő végére kerül** — a mai kódviselkedés megerősítve, változás
      nincs (HUMAN-QUEUE #16 lezárva)
- [ ] **Szüneteltetés: a periódus órája megáll** — külön packet (M1.6). Amíg nincs kész, a
      kód a régi szabályt követi (a fordulónapi állapot dönt), tehát a szüneteltetés
      élesítése előtt meg kell lennie

### Első biztonsági kör (1 blokkoló + 8 SHOULD)

- [x] **a `system` benne maradt a publikus zárt listában.** A hívó a saját váltását „a
      rendszer csinálta"-ként írhatta volna egy olyan táblába, aminek nincs UPDATE joga —
      vagyis örökre hamisat, épp abban a rekordban, ami azért van, hogy megmondja, mi
      történt. És a `/v1` befagy: egy enum-értéket utólag kivenni breaking change. A
      tulajdonos hat értéket hagyott jóvá, a kód hetet fogadott el
- [x] **a megjegyzés két úton is kiszökhetett, és egyik mutációra sem mozdult teszt:** az
      outbox payloadjába (ami külső fogyasztóknak megy ki), és a
      `subscription_events.reason` oszlopba fűzve (aminek nincs megőrzési szabálya). A
      `note` szétválasztása csak akkor ér valamit, ha a szöveg ott marad, ahol a megőrzés
      eléri
- [x] a megőrzésnek **mindkét fele** kimondva: a friss megjegyzés túléli a metszést, a
      lejárt eltűnik. Eddig csak az utóbbit mértem, tehát „minden megjegyzés azonnali
      törlése" ugyanúgy zöld lett volna
- [x] **a `recordEvent()` kódolt indoklása kötelező paraméter lett.** `system`-re
      alapértelmezve minden vevő által kezdeményezett lemondás „rendszer"-ként rögzült —
      ugyanaz az alakzat, amiért a `quantity = 1` kilenc licencet mondott le
- [x] a futás `documentExists()` őrének kommentje kimondja, hogy **M5-re előretartott
      védekezés**, és a mai viselkedés (a futás nem pótolja a sztornózott hónapot) külön
      teszttel rögzítve
- [x] a metszés kimenete két külön számot ad: a törölt sor eltűnik, a kiürített megjegyzés
      eseménye áll
- [x] a két migráció docblockja kimondja, hogy a `down()` **adattal nem mindig
      visszafordítható**, és hogy a backfill+constraint egy migrációban precedensnek rossz

### Második biztonsági kör — **blokkoló nincs**

- [x] **az S5 javítása a `cancel()` felén nem történt meg**, és a commit üzenetem az
      ellenkezőjét állította: az azonnali lemondás a hívó szavait változatlanul a
      megőrzés nélküli `reason` oszlopba írta, `system` kóddal — épp az a hamis
      attribúció, amit a blokkoló tiltott. Most mindkét ág a `note`-ba teszi
- [x] **a `reason_code` öt írójából egy volt mérve.** A létrehozás `migration`-nek, az
      átmenet `correction`-nek, a periódusvégi lemondás `system`-nek átírva mind túlélte
      a teljes készletet. Mind az öt állítva
- [x] **a zárt lista három kézzel karbantartott példányban él** — a PHP enum, az OpenAPI
      séma és egy DB-kényszer —, és semmi nem kötötte össze őket. A szétcsúszásuk nem
      szintaktikai hiba, hanem 500-as válasz: a validáció átengedi, a CHECK elutasítja.
      Szerződéses teszt köti össze a hármat
- [x] a periódusvégi lemondás és a visszavonás szabad szövege sem megy ki az outboxra
- [x] a metszés `$description`-je és docblockja a megjegyzés-ürítést is elmondja
- [x] a migráció kimondja, hogy **egy garancia házat költözött**: a részleges egyediséggel
      a dupla számlázás elleni utolsó védvonal a `billed_through` lett, ami PHP-ből íródik
      — a DB-be az M5 exclusion constraintje hozza vissza

**Átvitt tételek:** a `void()` indoklása még szabad szöveg (M5), a megjegyzésekre nincs
kérésre-törlési út (HUMAN-QUEUE #15 nevesíti), és a pótbizonylat szerkezeti kényszere
(exclusion constraint a periódus-tartományra) az M5-tel egy packetben.

## M1.4 packet állapota

Ág: `feat/m1-billing-run`

- [x] `billing_documents`, `billing_document_lines`, `billing_runs`, `billing_run_items`,
      mind RLS alatt, `(tenant_id, id)` összetett kulcsokkal a kereszthivatkozásokhoz
- [x] **idempotencia:** `UNIQUE (subscription_id, period_start)` — a futás nap közben is
      újraindítható
- [x] a megszakított futás folytatható: saját `billing_run_items` naplója van, tehát a
      folytatás azt olvassa, ami hátravan, nem kezdi újra
- [x] a sorrend fordítottja annak, aminek látszik: előbb a bizonylat a **záruló**
      periódusra, és csak utána a periódusgörgetés — fordítva a záruló periódus már nem
      olvasható az előfizetésről
- [x] az alapsor a periódus **eleji** fázis planjéé, az arányosítás igazítja hozzá — ez az
      M1.3-ban tesztbe írt szerződés (31 000 − 16 000 + 32 000 = 47 000)
- [x] **fagyasztás DB-triggerrel:** `open` bizonylat összegei és sorai nem módosíthatók,
      csak a státusz mozdulhat tovább (paid / void / uncollectible)
- [x] `void`: az eredeti sorai bitre ugyanazok, a ledger ellentételezését **esemény** kéri
- [x] draftot nem lehet sztornózni — nincs mit ellentételezni
- [x] a zár a Subscriptions kontraktusán át (`lockAndFind`), nem a Billingből nyersen
- [x] **nightly mérés: tízezer előfizetés < 10 perc** (mért: a teljes teszt 74 mp,
      fixture-építéssel együtt). A mérés valódi hibát talált: az elemek egyetlen
      beszúrásban 70 000 paramétert kötöttek volna, ami átlépi a Postgres 65 535-ös
      korlátját — a futás ~9 000 előfizetés fölött **el sem indult volna**
- [x] a nightly teszt nem fut egyetlen óriás tranzakcióban, mert az nem azt mérné, amit az
      éles futás csinál (a beágyazott tranzakciók mentőpontjai elfogyasztják a
      subtransaction-slotokat)

### Hetedik biztonsági kör — **blokkoló nincs**

- [x] a periódus közben váltó **és** korán véget érő előfizetés hangos hibája tesztelve:
      az őr nélkül 35 000 Ft-os bizonylat ment volna ki, benne 32 000 Ft terheléssel egy
      le nem szolgált időszakra — némán
- [x] a fagyasztás oszloplistája a periódusra, a felekre és a véglegesítés pillanatára is
      tesztelve. A `period_start` a futás idempotencia-kulcsa: ha mozgatható, a
      `(subscription_id, period_start)` egyediség többé nem véd
- [x] a `billed_through` előre-mutató triggere tesztelve — a PHASE.md eddig állította,
      teszt nélkül
- [x] **a metszés élesben némán nulla sort törölt volna.** Mind a négy tábláján
      `force row level security` van, tehát a policy a tulajdonosra is vonatkozik:
      session-változó nélkül a predikátum NULL-lal hasonlít. Fejlesztésben ez csak azért
      nem látszik, mert ott az owner superuser. A parancs mostantól **tenantonként állítja
      a hatókört**, és a végén el is engedi — egy pool-olt kapcsolat, ami az előző tenant
      azonosítóját viszi tovább, kereszt-tenant olvasás
- [x] a futásnapló sorát egy második munkás nem írhatja felül befejezett állapot fölött
- [x] a pontosan a fordulónapon induló szünet esete tesztelve — a #18 szabálya épp ott
      kétértelmű

**Amit mérni nem lehet, és ezért ki van mondva:** a trigger `tax_minor` záradéka
önmagában elérhetetlen (az adó mozgása vagy a `total`-t is mozdítja, amit az őr fog, vagy
a kényszert sérti), és a metszés hatóköre fejlesztésben azért nem mérhető, mert az owner
superuser — a garanciát a kód szerkezete adja, az éles role-topológia pedig a
HUMAN-QUEUE #11 alatt van.

### Hatodik biztonsági kör (1 blokkoló + 3 SHOULD)

- [x] **az előző körben hozzáadott megőrzési út véglegesített bizonylat mellett elhasalt** —
      a `SET NULL` közönséges UPDATE, tehát a fagyasztó trigger a futáshivatkozás mozgását
      is tiltotta. A tesztem pont azt az egy státuszt használta (`draft`), amire a szabály
      nem vonatkozik. A nullázás megengedett, az **átirányítás** nem: „melyik futás
      állította ki" üzemi metaadat, „egy másik" viszont már állítás a pénzről
- [x] **az alapsor adópontja sehol nem volt állítva.** A tesztem 1-től indexelt egy
      nulla-alapú gyűjteményen, tehát az alapsort kihagyta — és mivel a jóváírás adópontja
      történetesen ugyanaz, a teszt igaznak olvasódott. A `tax_point_at` dönti el, melyik
      adókulcs és árfolyam vonatkozik a sorra, és véglegesítéskor befagy
- [x] a végállapotú frontier-továbbvitel és a kiválasztási predikátum is tesztelve — eddig
      mindkettő törölhető volt zöld készlet mellett
- [x] **a HUMAN-QUEUE #18 szövege még mindig nem azt írta le, amit a kód csinál.** A valódi
      szabály: **a fordulónapi állapot dönt** — aki a periódus közben szüneteltet, de a
      fordulónapon aktív, a teljes hónapot fizeti, a szüneteltetett napokkal együtt. Ez
      most teszttel is rögzítve van, hogy a termékdöntés ne hamis premisszán szülessen

### Ötödik biztonsági kör (1 blokkoló + 3 SHOULD)

- [x] **a fordulónap UTÁN indított szünet a végig leszolgált hónapot némán eltüntette.**
      Az ügyfél minden fordulónap után egy perccel szüneteltet, kettővel később visszatér:
      három hónap megszakítás nélküli szolgáltatás, **nulla bizonylat, nulla forint**,
      egyetlen hibás elem és egyetlen logsor sem — havonta ismételhetően, az ügyfél
      kezében
- [x] **a határvonal, amit elmulasztottam:** ha a szünet a periódus lezárulta UTÁN
      kezdődik, abban a hónapban **nulla szüneteltetett nap** van — a teljes periódus
      `active` alatt telt, és az adat, ami ezt eldönti, már ma is ott van az
      eseménytörténetben. Ez nem termékkérdés, hanem hiba volt. A HUMAN-QUEUE #18 szövege
      többet állított, mint ami igaz; a határvonal most ki van mondva benne
- [x] a futás nem terminális, nem számlázható állapotnál megkérdezi, **mikor** lépett ki a
      számlázható állapotból (`leftBillableStateAt()`) — ugyanaz a mechanizmus, amit a
      `stateWhenEnded()` már használt
- [x] **minden kihagyás megmondja, miért** (`billing_run_items.skip_reason`): egy elveszett
      hónap eddig megkülönböztethetetlen volt attól, hogy „nem volt dolgom"
- [x] a végállapotú, soha nem járó előfizetés frontiere is elmozdul — eddig minden órában
      újra kiválasztódott, a tenant életének végéig
- [x] az unique-ütközés `skipped` lesz, nem `done` bizonylat nélkül
- [x] **a megőrzési szabálynak végrehajtója lett**: a `ventpay:prune-kernel` metszi a
      lezárult futásokat, az elemek a kaszkádon mennek, a bizonylat marad — a futásra
      mutató hivatkozása nullázódik. Enélkül a szabály ígéret volt törlési út nélkül, egy
      `subscription_id`-vel kulcsozott soron

### Negyedik biztonsági kör (1 blokkoló + 6 SHOULD)

- [x] **a `resume()` a továbbgördítési döntést zár nélküli olvasásból hozta**, és a
      feltételes UPDATE nem mondta újra: egy közben commitoló futás `billed_through`-ja
      után a resume nem gördített, és az előfizetés ugyanúgy befagyott — csak
      versenyhelyzetben. A döntés mostantól a zárolt újraolvasásból születik
- [x] a periódus első pillanatában lemondó nem hagy örökre hibás futáselemet: nulla
      szélességű ablakra a kényszer elutasít, és az elem minden órában újra elhasalt volna.
      Nem szolgáltunk semmit — kihagyás a helyes válasz
- [x] a `billed_through` mozgása bekerült a bizonylat auditsorába: enélkül egy később
      sztornózott bizonylat után a „meddig van rendezve" nem rekonstruálható
- [x] a `stateWhenEnded()` rendezése **védekező** — egy előfizetés nem tud kétszer véget
      érni, tehát a mutáció nem harap. Kimondva, nem tesztet színlelve

**Emberi kapuba emelve (#18):** a szüneteltetéssel végződő periódus ma kiszámlázhatatlanná
válik — aki a hónap utolsó napján szüneteltet, ingyen kapja az egész hónapot, havonta
ismételhetően. A kézenfekvő kódjavítás (ne horgonyozzunk újra) **túlkorrigál**: akkor a
teljes periódus kiszámlázódna a szüneteltetett napokkal együtt, és utána minden
végigszünetelt hónap is. A helyes válasz a ténylegesen leszolgált intervallumok ismerete,
amit a fázisok nem tartanak nyilván — és előtte egy termékdöntés arról, hogy egy
szüneteltetéssel végződő periódus díjköteles-e egyáltalán.

### Harmadik biztonsági kör (2 blokkoló + 6 SHOULD, mind javítva)

- [x] **ingyenes próbaidőt számláztunk ki.** Az előző kör javítása minden lemondott
      előfizetést számlázhatónak mondott, függetlenül attól, milyen állapotban telt a
      leszolgált ablak — a próbaidő alatt nemet mondó vevő 14 000 Ft-os bizonylatot kapott
      egy ingyenes próbaidőről, és a mechanizmus a lemondási seprés, tehát tömegesen.
      Alulszámlázásból túlszámlázás lett: **a vevő pénze ment rossz irányba**
- [x] a kérdés nem az, hogy MOST mi az állapot, hanem hogy a leszolgált ablakot milyen
      állapotban szolgáltuk le. A lezáró esemény maga rögzíti, honnan jött
      (`stateWhenEnded()`) — pillanat-alapú rekonstrukció helyett, ami épp akkor
      kétértelmű, amikor számít: szünetel és lemond egy órajelre
- [x] `subscription_events.sequence` — uuid-vel rendezve a válasz véletlen volt; ugyanaz a
      hiány, amit a fázisok és az auditnapló már megkapott
- [x] **a futás után visszavont lemondás örökre befagyasztotta az előfizetést.** A
      `billed_through` a periódus végén állt, a periódus nem gördült, és a kiválasztás
      feltétele soha többé nem teljesült: jogosult, kiszolgáljuk, és soha nem számlázunk
      neki. A `resume()` mostantól továbbgördíti a már kiszámlázott periódust — ez az az
      út, ami nem a számlázáson keresztül megy
- [x] a periódus első napján lemondó **egy napot** fizet, nem nullát (a nulla forintos
      bizonylatra az M2 fizetési kísérletet indítana)
- [x] a rövidített ablak is viszi a férőhelyeket (10 × 31 000 × 15/31 = 150 000)
- [x] a sorfagyasztó trigger `for share`-rel olvas — enélkül `draft`-ot láthat, miközben a
      `finalize()` épp `open`-t commitál, és az M3 adósora pont ezen az úton érkezik
- [x] a `void()` is zár alatt olvas, mint a `finalize()`
- [x] megőrzési szabály a futás naplójára (`retention.billing_run_log_days`)

### Második biztonsági kör (3 blokkoló + 8 SHOULD, mind javítva)

- [x] **minden lemondó vevő utolsó, már leszolgált hónapja elveszett.** A futás
      hátralékos, tehát a záruló periódus valódi árbevétel — és mind a három lemondási
      úton elveszett: a futás megírta a bizonylatot, majd a periódusgörgetés elutasított
      egy olyan előfizetést, ami épp nem gördül, és a kész számlát visszavitte magával;
      ha a seprés ment előbb, a kiválasztás az állapot alapján zárta ki, némán
- [x] **a gyökér: két különböző tény volt egy.** A `billed_through` mondja meg, meddig
      számláztunk; a periódus azt, mire jogosult a vevő. Amíg a görgetés volt az egyetlen
      jelölés, egy véget érő előfizetést nem lehetett „kiszámlázottnak" jelölni
- [x] az azonnal lemondó vevő a **leszolgált napokat** fizeti (31 000 × 15/31 = 15 000),
      `Money::allocate`-tel, nem a teljes hónapot és nem nullát
- [x] a futás nem gördíti el a periódust a lemondás alól — így a lemondási seprés a
      határon még megtalálja
- [x] **a `finalize()` a beolvasott összeget fagyasztotta és küldte ki.** Egy adósor — pont
      az, amit az M3 a draftba ír — a beolvasás és az írás közé esve olyan bizonylatot
      hagyott, ami 40 000-et fagyasztott be, miközben az M2 fizetési utasítása és az
      auditsor 31 000-et mondott. Az esemény mostantól a **befagyasztás utáni** sorból
      épül, amikor a trigger már semmit nem enged mozdulni
- [x] **három pénzt számoló ág mutációja túlélte a készletet**, mind megkapta a maga,
      összeggel mért tesztjét: az alapsor férőhelyszorzása (egy tízfős előfizetés
      tizedáron számlázódott volna), a periódus-feltétel a létezés-ellenőrzésben (minden
      előfizetés az ÉLETÉBEN egyetlen számlát kapott volna), és a nulla soros bizonylat
      hangos hibája
- [x] az arányosítási sor adópontja a kalkulátorból jön, nem újraszámolva — az M3 pont
      ezt az oszlopot olvassa
- [x] a `billed_through` csak előre mozdulhat, DB-triggerrel: visszafelé egy periódust
      nyitna meg másodszori számlázásra

### Első biztonsági kör (4 blokkoló + 13 SHOULD, mind javítva)

- [x] **a véglegesített bizonylat törölhető volt** — a fagyasztó trigger csak UPDATE-re
      védett, a törlési jog megvolt, és a sorok kaszkádon mentek volna vele. Egy `delete`
      nyomtalanul eltüntetett volna egy kiállított pénzügyi bizonylatot. A jog elvéve,
      ahogy a ledger és az auditnapló is kapja a megváltoztathatatlanságot
- [x] **a futás a visszatekintő kérdést tette fel** (`hasDocumentForPeriod()`) a magáé
      helyett (`isBillable()`). A kettő a `past_due`-n tér el: a márciusban elutasított
      kártyájú vevő májusban kapott egy MÁSODIK bizonylatot, miközben a dunning még az
      elsőt kergette. A mutáció **mindkét irányban** túlélte a készletet — tehát nem rossz
      döntés született, hanem semmilyen
- [x] **eldőlt:** az előfizetés akkor kap új periódust, ha az előzőt kiszámláztuk. A nem
      számlázott állapotok periódusa **nem gördül** — különben ott maradna egy hónap, amit
      soha senki nem számlázott ki, és utólag nem is tudna
- [x] a `void()` a `paid` bizonylatot is elfogadta, és kiment az ellentételezési esemény
      ténylegesen beszedett pénzre. Csak `open`-ből lehet sztornózni
- [x] **a státuszgráf az adatbázisba került** — nyers UPDATE-tel eddig a `void → open`
      vissza-sztornózás is átcsúszott
- [x] a bizonylat kiállítása **auditsort hagy** (a platform blokkoló szabálya: minden
      domain-írás auditba). A `billing_run_items` üzemi napló, nem audit
- [x] `check (total = subtotal + discount + tax)` és `check (amount = unit × quantity)` —
      az arányosítási sorok `quantity`-je ezért 1, az egységár a teljes összeg: az
      arányosítás már fel van szorozva a férőhelyekkel, majd napokra vágva
- [x] a sor pénzneme a bizonylatéhoz kötve, összetett idegen kulccsal
- [x] a véglegesítés ellenőrzi, hogy a sorok kiadják-e a fejet — az utolsó pillanat, ahol
      ez egy összeadás áráért megtehető, és még az írás előtt
- [x] nulla soros bizonylat helyett hangos hiba: a 0 forintos dokumentumra az M2 fizetési
      kísérletet indítana
- [x] `Str::limit($e::class, 120)` — egy hosszabb osztálynév a hibakezelőből dobott volna,
      megölve a futást, amit a `catch` épp megelőzni hivatott
- [x] a zár garanciája a kibocsátott lekérdezésre állítva (valódi többfolyamatos versenyt
      tesztben nem lehet futtatni; a `for update` eltávolítása eddig semmit nem tört el)
- [x] a paraméterkorlát PR-on is őrizve: a nightly mérés megtalálta, de éjszaka

## M1.3 packet állapota

Ág: `feat/m1-proration`

- [x] félidei váltás → **két sor**: jóváírás a régire, terhelés az újra, soha nem nettó különbözet
- [x] a jóváírás adópontja az eredeti ügyleté (a periódus kezdete), a terhelésé a váltás napja
- [x] mindkét sor ugyanazt a `proration_date`-et hordozza
- [x] oda-vissza váltva ugyanazon a napon a nettó hatás **bitre nulla** (1000 véletlen eset)
- [x] napi arányosítás `Money::allocate`-tel: a részek összege maradék nélkül az egész
- [x] naptári napok a tenant zónájában — az óraátállítás nem mozdítja a napi díjat
- [x] a preview és a rögzített váltás **ugyanazt a kalkulátort** hívja, bitre azonos eredménnyel
- [x] `POST /v1/subscriptions/{id}/preview` és `/change`, scope-kapuval és idempotenciával
- [x] a preview semmit nem módosít (teszt bizonyítja)
- [x] a fázisok **átfedés** szerint jönnek, nem „ebben a periódusban kezdődtek" — a megújulás
      nem nyit fázist, tehát a szűrés az első periódus után mindig üreset adott
- [x] egy periódus **minden** váltása arányosítódik, nem csak az utolsó
- [x] a mennyiség szorozza az arányosítást, az allokáció **előtt**
- [x] nem számlázott periódusra (trial, incomplete) nincs jóváírás
- [x] a `/change` a **rögzített** arányosítást adja vissza, nem a végrehajtás előttit
- [x] a Billing kontraktusokon át olvas (`phasesIn`, `Tenants::timezone`) — és szerződéses teszt

### Harmadik biztonsági kör (3 blokkoló, mind javítva)

- [x] a saját váltás után felsepert ütemezés nem dátumozza vissza a fázisláncot —
      a `changeNow` visszavonja a függő ütemezést, a seprés őre pedig a fázis mögé
      eső ütemezést visszavonja, nem alkalmazza
- [x] `subscription_phases` CHECK: `ended_at >= started_at` — a visszafelé tartó
      intervallumot az átfedésszűrő némán kiejtette volna
- [x] a `prorates` a fázis **kezdő pillanatához** képest dől el, nem a késve
      billenő állapothoz: a próbaidő vége és az órás seprés közti váltás
      arányosítása nem vész el
- [x] a `changeNow` feltételes UPDATE-je az állapotot is restateli — közben
      befutó lemondásra nem nyílik fázis halott előfizetésen
- [x] ugyanez az `applySchedule` írásán
- [x] `forRecordedChange()` periódus-paramétere validált: csak az aktuális és az
      épp lezárult periódus fogadható el, kitalált ablakra `422`
- [x] a `prorates` szabálya **egy** helyen él (`SubscriptionRef::proratesAt`), és
      szerződéses teszt fogja, hogy a preview és a leírt fázis nem térhet el
- [x] a migráció expand → backfill → constraint sorrendben ír, a backfill a valódi
      szabályt tükrözi (nem blanket `true`)
- [x] `/v1` mezőnevek: `net` → `period_net`, `days` → `remaining_days`, és a két
      végpont bekerült az OpenAPI-ba a szemantikájával együtt

### Negyedik biztonsági kör (5 blokkoló, mind javítva)

- [x] **a rögzített váltás ára nem függ attól, mikor kérdezik** — a próbaidő lejárta
      és az órás seprés között az előfizetés még a próbaidő periódusát hordozta, így
      ugyanaz az egy leírt fázis 17 000-et és 31 000-et is adott, és az API a
      rosszabbikat mondta a vevőnek. A `changeNow()` mostantól lezárja a lejárt
      próbaidőt, mielőtt bármit eldöntene belőle — nem a seprésre vár
- [x] a `prorates` szabálya **kimondott allow-list** a `SubscriptionState`-en, minden
      ághoz indoklással. A korábbi „nem végállapot" megfogalmazás két olyan állapotot is
      átengedett, amiről senki nem döntött: `unpaid` (a dunning kimerült, a számla
      leírás felé megy) és `paused` (épp azért szünetel, hogy ne számlázzunk)
- [x] az `incomplete` **nem** arányosít: leértékelésnél nettó jóváírást termelt olyannak,
      aki egy fillért sem fizetett, és az `expireIncomplete()` nem vette vissza
- [x] a záruló periódus őre a periódust **levezeti** (`PeriodCalculator::preceding`,
      1000 esetes inverz property-teszttel), nem csak a végét hasonlítja: egy évre
      nyújtott ablak korábban átment, és tizedannyi pénzt adott hibátlan formában
- [x] az OpenAPI a `/change` válaszára rossz sémát írt (a preview alakját ígérte);
      új `SubscriptionChangeResult`, és szerződéses teszt köti a sémát a válaszhoz
- [x] zárolási sorrend: az `applySchedule()` a `subscriptions` sort veszi fel előbb,
      ahogy a `changeNow()` — fordítva tankönyvi deadlock volt, újrapróbálkozás nélkül
- [x] `subscription_phases_one_open` részleges unique index — a „pontosan egy nyitott
      fázis" invariáns eddig csak PHP-ban élt
- [x] a beragadt ütemezés **felad**: `attempts`, `last_attempt_at`, `last_error`, és a
      limit elérésekor `subscription.change_abandoned` auditsor. Eddig óránként, némán,
      örökre újrapróbálkozott
- [x] `revokeSchedule()` feltételes UPDATE-tel ír, nem PHP-ban ellenőriz
- [x] a `preview` végállapotú előfizetésre hibát ad, nem üres listát („ingyen van")
- [x] a migráció backfillje nem a MAI állapotból számol — egy ma lemondott előfizetés
      minden történelmi fázisát „soha nem számlázott"-ra állította volna
- [x] **`audit_logs.sequence`**: egy kérésen belül minden auditsor ugyanazt a
      `created_at`-et kapja, tehát „mi után mi történt" időbélyeg szerint véletlenszerű
      választ adott. Monoton sorszám, az alkalmazás nem írhatja felül

### Ötödik biztonsági kör (2 blokkoló + 6 SHOULD, mind javítva)

- [x] **a preview és a rögzített váltás ugyanabban a pillanatban 0 Ft-ot és +31 000-et mondott** —
      az előző kör javítása csak az ÍRÓ útra került. A normalizálás mostantól **levezetett**
      (`withTrialResolved()` a `toRef()`-ben): egy lejárt próbaidejű sor minden olvasáskor
      úgy látszik, mintha a seprés lefutott volna. Olvasás nem ír
- [x] **számlázható periódus nem kezdődhet a próbaidő vége előtt.** Két úton sérült: a
      publikus `transition($id, Active, …)` — amit a Payments hív az első fizetéskor —
      nem horgonyzott újra, és a próbaidő alatt lemondott előfizetés aktívvá vált egy
      olyan periódusra, ami az ingyenes napokat is tartalmazta. 14 000 Ft túlszámlázás
      egy 14 napos próbaidőn. Mindhárom kivezető út horgonyoz, a lemondott próbaidő pedig
      a próbaidő végén **véget ér**, és `subscriptions_billable_period_after_trial` CHECK
      zárja ki a negyedik utat
- [x] az újrahorgonyzás **csak** a próbaidőből kivezető úton jár — minden `→ active`
      átmenetre alkalmazva egy `past_due`-ból visszatérő, ciklus közepén lévő előfizetés
      periódusa visszaugrott volna a próbaidő utáni hónapra
- [x] elavult periódusra a `/change` is elutasít (`PeriodNotCurrent`), nem „ingyenez" ott,
      ahol a preview 409-et ad. A kivétel a Subscriptions modulba költözött, mert a
      periódus az ő fogalma
- [x] a feladott ütemezés `revoked_at`-et is kap — különben a részleges unique index miatt
      minden további `scheduleChange()` nyers 500 lett volna
- [x] a `sweep()` ígérete nem függ a hibanaplózás sikerétől
- [x] a próbaidő lezárása a **validáció után** fut és **rendszer-aktorral** — egy 400-zal
      végződő kérés nem zár le próbaidőt mellékhatásként, és nem ír ember nevét egy
      döntés mellé, amit az óra hozott
- [x] a válasz kimondja: `amount_basis: list_price_before_discounts` és `live_discounts`.
      Az arányosítás listaárból dolgozik (a spec 10.3 szerint a kedvezmény külön sor),
      de egy élő kuponnál a `period_net` nem a fizetendő összeg
- [x] OpenAPI: Problem séma a 409/422-re, `maximum: 100000` a quantityn, a path paraméter
      neve a route-éval egyezik (szerződéses teszttel), és ki van mondva, hogy egy
      újrahasznált idempotencia-kulcs elavult árat ad vissza
- [x] a `preceding` property-teszt a **lánc közepén** is állítja az inverzet, nem csak a
      horgonyra igazított első periódusra

### Hatodik biztonsági kör (4 blokkoló + 7 SHOULD, mind javítva)

- [x] **az általam hozott CHECK kényszer garantált 500-at csinált a `trialing → paused`
      átmenetből** — minden próbaidős előfizetésen, versenyhelyzet nélkül. A kényszer
      mentesített állapotokat sorolt fel, és kifelejtette a `paused`-ot. Mostantól azt a
      **két állapotot nevezi meg, amiről szól** (`active`, `past_due`), azaz pontosan a
      `hasDocumentForPeriod()` allow-listjét. Tagadásként megírt szabálynak minden jövőbeli
      állapotot előre ki kellene találnia
- [x] a lemondott próbaidő aktiválása `ForbiddenTransition` (409), nem DB-kivétel — ez a
      Payments útja, és eddig 500-zal esett el
- [x] **a `scheduleChange()` a tárolt periódusvégre ütemezett.** Lejárt, fel nem sepert
      próbaidőnél ez két héttel a periódus belsejébe esett: a vevőnek azt mondtuk, a váltás
      a fordulónapon történik és nem kerül külön semmibe, ehelyett korábban átkerült a
      drágább csomagra, és arányosítva ki is számláztuk
- [x] **az `advancePeriod()` a tárolt sorból számolt**, tehát olyan periódusra mozdított,
      amit egyetlen olvasó sem lát — és amit a próbaidő-seprés később visszafelé mozgatott
      volna. A `(subscription_id, period_start)` a számlázási futás idempotencia-kulcsa
- [x] **a packet pénzügyi ígérete teszt nélkül állt**: az `effective_at` helyett `now()`-val
      nyitva a fázist a teljes készlet zöld maradt, miközben 93 000 HUF keletkezett egy
      62 000-es csomag egy hónapjáért. Most összeggel mért teszt fogja
- [x] az elavult-periódus őr csak ott számít, ahol a periódust számlázzuk — egy a
      periódusnál hosszabb próbaidő alatt a vevő nem tudott csomagot váltani (`/preview`
      „ingyen", `/change` 409)
- [x] a `resume()` a levezetett állapotból dönt — eddig a válasz attól függött, futott-e
      már a seprés
- [x] az `endTrialIfOver()` és az `endOneTrial()` **egy** döntés lett; a levezetés ezt
      tükrözi
- [x] `live_discounts: int` → `discounts_apply: bool`. Egy szám arra bátorítja a klienst,
      hogy maga számoljon — miközben nincs végpont, ahonnan a helyes összeget megkaphatná,
      és a `/v1` befagy
- [x] rossz alakú azonosítóra **404**, nem 500 — a uuid-castra kapott `QueryException`
      a statementet a behelyettesített paraméterekkel vitte a logba
- [x] a fázisrendezés garanciáját a lekérdezésre írt teszt fogja (rossz sorrendet tesztből
      nem lehet megbízhatóan előidézni, mert ma az index adja a rendezést)
- [x] a próbaidő rendszer-aktoros lezárása mindhárom úton tesztelve

### Hetedik biztonsági kör (3 blokkoló + 6 SHOULD, mind javítva)

- [x] **az elhagyott `quantity` két különbözőt jelentett a két végponton** — a preview-n
      „amennyi most van", a `/change`-en „egy". Egy tízfős előfizetés Business-re
      váltásakor a preview +160 000 nettót mutatott, a `/change` −128 000-et rögzített
      (**288 000 HUF elmozdulás**), és a vevő kilenc licencet némán elvesztett. A
      kontraktusban `?int $quantity = null`, a null a nyitott fázis darabszáma
- [x] **a `trialing → paused → active` út minden ilyen előfizetést véglegesen beragasztott.**
      Az újrahorgonyzás a „honnan jövünk" állapotra volt kötve, tehát a visszaúton
      elmaradt, és a CHECK kényszer elutasította az írást — a próbaidő-seprés viszont csak
      `trialing` sorokat keres, tehát a sor soha többé nem lett volna aktiválható. Az
      újrahorgonyzást mostantól az dönti el, hogy a periódus **fedi-e még a próbaidőt**
- [x] **terméki döntés:** a szünetelésből visszatérő, próbaidős periódusú előfizetés
      **most** kezd fizetni (a periódus a visszatéréskor indul), nem a fél éve lejárt
      próbaidőnél — különben a szünetelés hónapjait is kiszámláznánk
- [x] **a próbaidő alatt ütemezett váltás a próbaidő vége után a periódus közepén nyílt.**
      A próbaidő vége elmozdítja a határt, de az ütemezés `effective_at`-jét nem vitte
      magával: −14 000 / +28 000 egy váltásért, amiről azt mondtuk, megújuláskor történik
      és nem kerül semmibe. A függő ütemezés mostantól követi a határt, auditsorral
- [x] a `scheduleChange()` volt az egyetlen író állapot-ellenőrzés nélkül: lemondott
      előfizetésre is ütemezett, elfoglalta az egyetlen függő slotot, és a seprés
      alkalmazta is
- [x] az `applySchedule()` terminál-őre a levezetett nézetből dönt — ez volt az utolsó író,
      ami a tárolt sorból
- [x] a `/change` válasza a **rögzítés** periódusáról felel: egy közbeeső periódusgördülés
      különben üres sorlistát adott volna egy épp pénzbe került váltásra
- [x] az OpenAPI kimondja, mit jelent az elhagyott `quantity`
- [x] hat pénzügyi állítás darabszámról **összegre** cserélve

### Nyolcadik biztonsági kör (2 blokkoló + 6 SHOULD, mind javítva)

- [x] **a próbaidőn BELÜL visszatérő, szüneteltetett előfizetés determinisztikus 500-at
      kapott** — az előző kör „MOST kezd fizetni" horgonya a próbaidő ELÉ tette a
      periódust, amit a saját CHECK kényszerünk elutasított, és a sor a próbaidő végéig
      beragadt. A horgony `max(now, trial_end)`: a hátralévő próbanapok megmaradnak
- [x] a ciklus közepén, hónapokig szünetelő előfizetés visszatéréskor **friss periódust**
      kap — eddig a lejárt periódus maradt, és az M1.4 számlázási futása egyesével
      végiggörgette volna a szünetelésben töltött hónapokat
- [x] **a preview beárazott egy tiszta darabszám-váltást, amit a `/change` elutasít** — a
      vevő kapott egy számot, amire nem tud rákattintani. A preview ugyanazzal a
      szabállyal utasít el; a férőhely-váltás külön packet
- [x] **az explicit `quantity` ág nulla lefedettségű volt** — sem a `changeNow()`, sem a
      `scheduleChange()` nem volt hívva darabszámmal. Most a kontraktuson át, összeggel
      mérve (3 → 5 fő, Pro → Business: −48 000 / +160 000)
- [x] a darabszám alsó korlátja a **domainbe és az adatbázisba** került — eddig csak a
      HTTP-validátorban élt, tehát egy szkript nulla férőhelyes fázist írhatott
- [x] a `/change` válasza a **leírt fázis** pillanatából dolgozik, nem a kontroller írás
      előtti óraállásából — élesben a kettő nem azonos, és a közéjük eső periódushatár
      üres sorlistát adott volna
- [x] az OpenAPI **most már tényleg** kimondja az elhagyott `quantity` jelentését (az
      előző köri szerkesztésem nem landolt)
- [x] az ár-teszt az összeget, a devizát és az intervallumot is állítja — a
      verzióazonosító önmagában zöld maradt volna egy éves árra is

**Amit nem javítottam, mert a védelem nem védett volna:** az `assertRealPeriod()` a
szünetelésben töltött hónapot „valódi záruló periódusnak" fogadja el. Írtam rá őrt, majd
visszavettem: a fázis a szünetelésen át nyitva marad, tehát az ablak nem üres, és az
összegek fázispárokból jönnek — egy át nem élt hónapban nincs pár, tehát hibás összeg sem.
A szüneteltetés és a számlázható periódusok viszonya M1.4-es döntés, a BACKLOG hordozza.

### Kilencedik biztonsági kör (2 blokkoló + 6 SHOULD, mind javítva)

- [x] **a használatalapú árat periodikus díjként áraztam.** A kapu azt kérdezte, van-e
      TÁROLT összeg — ami csak a sávos árat fogta meg. A `metered` és a `package` is tárol
      összeget, csak az EGYSÉGÁR: naponta felosztva ez egy teljes havi flat díj
      jóváírását adta **huszonhat forint** terhelés ellenében. Nettó ~16 000 HUF kifolyás
      egy olyan csomagra váltásért, aminek soha nem volt havidíja. A kérdés mostantól a
      **modellről** szól (`PricingModel::isProratableByDay()`, allow-list indoklással)
- [x] **tulajdonosi döntés kimondva:** a `per_unit` periodikus **férőhelydíj**, tehát
      arányosítható; a `metered`, a `package` és a sávos nem
- [x] **a `/change` végrehajtotta a váltást, majd 400-at adott rá.** A kivétel a commit
      UTÁNI visszaolvasásban keletkezett: a hívó elutasítást kapott, miközben a plan
      elmozdult, az item kicserélődött, fázis nyílt és az outboxra került az esemény. A
      kérdés mostantól **minden írás előtt** hangzik el, mind a három úton
- [x] a periódushatár pillanatában a preview és a `/change` ugyanúgy dönt — eddig a
      kalkulátor `greaterThan`-je és a `changeNow()` `lessThanOrEqualTo`-ja között a
      preview „ingyen"-t adott, a `/change` 409-et
- [x] **a `preceding` property-tesztje tautológia volt**: a horgonynap-csonkolást kivéve a
      teljes készlet zöld maradt, miközben a február–márciusi ablak 28 nap helyett 31-re
      nőtt. Most a másik irányt is állítja (`preceding(following(P)) == P`), és külön
      tesztet kapott a hónapvégi horgony
- [x] a jóváírás sorának darabszáma mérve: a régit hordozza, a terhelés az újat
- [x] az ütemezett fázis `prorates` jelzése mérve — tárolt jelzés, amit az M1.4
      tekintélyként olvas
- [x] **a seprések tenant-izolációja mérve** (három packet óta hordozott tétel): az
      izolációt kizárólag az RLS tartja, és ez eddig állítás volt, nem mérés

### Tizedik biztonsági kör (1 blokkoló + 4 SHOULD, mind javítva)

- [x] **a kapu csak a CÉL csomag árát kérdezte, a régiét nem.** A jóváírás a megelőző
      fázis árából jön: egy `metered` csomagról flatre váltásnál a `/change` végigírta a
      váltást — plan, item, fázis, outbox esemény —, és csak utána, a visszaolvasásban
      utasított el 422-vel. Elutasított kérés, ami megtörtént; és a rögzített fázispár
      utána **örökre árazhatatlan**, tehát az M1.4 azt a periódust soha nem tudta volna
      kiszámlázni. Mindkét oldal ellenőrizve, minden írás előtt
- [x] **visszavont döntés:** a kilencedik körben az ütemezést is elutasítottam
      használatalapú árra. Ez túl szigorú volt: a határra ütemezett váltás soha nem
      arányosít (a fázis ott nyílik, ahol a periódus), tehát nincs mit kiszámolni — és ez
      az egyetlen út, amin egy használatalapú csomagra váltás ma végigmehet
- [x] ugyanezen az alapon a **határra ütemezett férőhely-váltás megengedett**, a félidei
      nem — ez mostantól kimondott szabály, nem véletlen
- [x] az elutasított váltás nem zárja le a próbaidőt: a mennyiség- és árazás-ellenőrzés a
      próbaidő-felzárkóztatás ELÉ került
- [x] a rögzítés utáni visszaolvasás hibája nem jöhet vissza 4xx-ként — az „elutasítottuk"
      jelentést hordozna egy már megtörtént váltásra
- [x] a preview duplikált őre **kikerült**: az `amountOf()` mindkét oldalt elkapja, és a
      teljes blokk halott kód volt. Egy helyen élő kérdés jobb, mint két helyen
- [x] a két ma elérhetetlen fázis-őr kommentje kimondja, hogy védekező redundancia — a
      teszt nem tud rájuk harapni, és ezt jobb leírni, mint tesztet színlelni

### Tizenegyedik biztonsági kör (1 blokkoló + 4 SHOULD, mind javítva)

- [x] **visszavontam a tizedik körös „halott kód" mérésemet.** A preview árazás-ellenőrzését
      arra vettem ki, hogy a kivétele egy tesztet sem mozdít. A mérés nem a kód halottságát
      mutatta, hanem a **teszt hiányát**: az `amountOf()` csak azt a párt látja, ameddig a
      ciklus eljut, a ciklus pedig a nem arányosító fázisnál — **minden próbaidőnél** —
      korábban kilép. Próbaidőben a preview 200-at adott üres listával („ingyen"), a
      `/change` ugyanarra 422-t. Visszatéve, mindkét irányra teszttel
- [x] a `proratesAt()` próbaidő-ága pénzt döntött el, és semmi nem mérte: `return true`-ra
      cserélve a teljes készlet zöld maradt. Az ág elérhető — korán beeső első fizetésnél
      az állapot már `active`, a `trial_end` még a jövőben
- [x] a `ProrationPlanner` Domain-kontraktus, tehát modulhatár: a darabszám alsó korlátját
      a preview-n is kikényszeríti. Nulla férőhelyre 16 000 jóváírást adott nulla terhelés
      ellenében, negatívra 176 000 kitalált jóváírást
- [x] **az előfizetés születése előtti ablakot nem fogadja el záruló periódusnak.** A
      horgony mozog: a próbaidő vége a saját végére horgonyoz, tehát az „első fizetett
      periódus előtti" ablak két hét, amit az előfizetés nem élt meg — és az M1.4 futása
      ezt kapta volna meg. Új kontraktus-lekérdezés: `Subscriptions::existedAt()`
- [x] az OpenAPI dokumentálja a 400-at és a 422 mindkét okát, és kimondja: az elutasítás
      **garantáltan** azt jelenti, hogy a váltás nem történt meg
- [x] a kontroller visszaesési ága és az `amount === null` ág **védekező redundanciának
      jelölve** — mérés szerint egyik sem érhető el ma, és jobb ezt leírni, mint tesztet
      színlelni rájuk

### Tizenkettedik biztonsági kör — **blokkoló nincs**

- [x] a `changeNow()` állapot-őrére is van teszt (a testvérének, az `applySchedule()`-nek
      volt, neki nem — a tagot kivéve a teljes készlet zöld maradt)
- [x] a preview és a `/change` az elutasítások **sorrendjében** is egyezik: használatalapú
      áron álló előfizetés a saját verziójára ugyanazt a hibát kapja mindkét végponton.
      Eddig a preview azt tanácsolta, „ütemezd a határra", a `/change` azt, „már ezen vagy"
- [x] a kalkulátor felső korlátja (periódus vége utáni váltási időpont) unit teszttel

A reviewer a saját első mérését is visszavonta: elavult másolaton futtatta a mutánsokat,
és a friss példányon más jött ki. Ugyanaz a tanulság, mint a tizenegyedik körben — a mérés
érvényessége maga is bizonyítást kíván.

**Eldőlt kérdés:** a `past_due` **arányosít** — a bizonylat kiállt, csak nincs
kifizetve; egy lemondott kártya nem jelentheti egyben azt is, hogy a vevő ingyen
marad a drágább planen. Az `incomplete` **nem**: ott még nem érkezett pénz, amit
jóváírni lehetne. Az `unpaid` és a `paused` szintén nem. A trial az egyetlen
periódus, amire soha nem áll ki bizonylat.

**Az M1.4 szerződése, tesztbe írva:** az alapsor a periódus **eleji** fázis planjéé,
és a váltásokat az arányosítás igazítja hozzá (31 000 − 16 000 + 32 000 = 47 000).
Ha az M1.4 az alapsort a mai planből venné, minden itteni összeg duplán számolna.
Tesztek: 970.

## M1.2 packet állapota

Ág: `feat/m1-subscriptions`

- [x] `Customer`, `Address`, `TaxIdentity`, `BillingProfile` — mind tenant-scoped, összetett
      idegen kulcsokkal (a hivatkozás nem léphet tenanthatárt)
- [x] `SubscriptionStateMachine`: a spec 9.1 diagramja **táblázatként**, a teljes mátrix
      tesztelve — nem mintavétel
- [x] önmagába nem lép át, a végállapotokból nincs kiút, indok nélkül nincs átmenet
- [x] minden átmenet `subscription_events` sort ír — **append-only granttel**
- [x] az állapotoszlopon CHECK: a nyolc állapoton kívül semmi nem tárolható
- [x] `PeriodCalculator`: hónapvég-szabály (jan 31 → feb 28 → **vissza** márc 31),
      a tenant időzónája szerint számol, UTC-ben tárol, property-teszttel hézagmentesen
- [x] próbaidő vége → aktív; 24 órán túli incomplete → lejárt
- [x] lemondás periódusvégre (jogosultság marad) és azonnal; visszavonás a határig
- [x] ütemezett változás a periódushatáron, addig visszavonható, egyszerre egy függő
- [x] domain események **az outboxon**, nem közvetlen dispatch-csel
- [x] szerződéses teszt: ez a modul pénzt nem mozgat, levelet nem küld
- [x] a periódusvégi lemondás a határon **végre is hajtódik** (sweep + gördítés tiltása)
- [x] az állapotváltozás DB-trigger **baleset-védője** (a hozzá tartozó eseménysort követeli meg;
      nem kontroll — az app role tud eseményt írni, a nyers állapotírást viszont megfogja)
- [x] a katalógust kontraktuson át kérdezi, az intervallumot megnevezve
- [x] az ütemezett váltás az itemet is átviszi, és kétszer futtatva egyszer hajt végre
- [x] a sweep elemenként hibatűrő, és a ténylegesen végrehajtottak számát adja vissza
- [x] Customers: cím, adóazonosító, számlázási profil írók + 11 teszt
- [x] `venture-reviewer` (9 blokkoló) és `venture-security` (4 blokkoló) — mind javítva
- [x] a versenyhelyzetek feltételes UPDATE-tel zárva: elavult állapotra nem ír, lemondott
      előfizetés periódusa nem gördül, lemondás visszavonja a függő ütemezést
- [x] a próbaidő vége lesz az első fizetős periódus horgonya

Tesztek: 916.

## M1.1 packet állapota

Ág: `feat/m1-catalog`

- [x] `Product` → `Plan` → `PlanVersion` → `Price`/`PriceTier`/`PlanFeature` hierarchia
- [x] a kiadott verzió **DB-szinten** befagy: trigger tiltja az UPDATE-et, a DELETE-et és az
      új sor felvételét is — a grandfathering nem ígéret, hanem kényszer
- [x] devizánként külön ársor; `(plan_version, currency, interval, interval_count)` egyedi
- [x] mind a hat árazási modell egyetlen `PriceCalculator`-ban, property-based tesztekkel
- [x] a graduated és a volume ugyanazon a sávtáblán bizonyítottan eltér (a hiba pénzben látszik)
- [x] kupon: percent/amount, once/repeating/forever, lejárat, limit, plan- és deviza-kötés
- [x] az alkalmazás **befagyasztja a feltételeket** — a kupon utólagos változása nem hat rá
- [x] halmozás alapból tilos; halmozásnál a sorrend rögzített (előbb összeg, aztán százalék)
- [x] Admin API `/v1/catalog`: tenant-scoped, idempotens, auditált, cursor-lapozás, RFC 7807
- [x] a domain-konfliktusok 409/422 választ adnak, nem 500-at (marker interfészek a Platformban)
- [x] **scope-kapu** minden `/v1` végponton + szerződéses teszt, ami a hiányzó őrt megfogja
- [x] az auditsor a hívó klienst nevezi meg, nem „system"-et (`CurrentActor`)
- [x] a kedvezmény periódusai a **periódushoz** kötve fogynak — újrafuttatás nem vesz el egyet
- [x] a kiadott verzió a `TRUNCATE`-et is elutasítja; a tulajdonos viszont le tud zárni egy tenantot
- [x] `venture-reviewer` (5 blokkoló) és `venture-security` (2 blokkoló) — mind javítva

Tesztek: 788.

## M0 zárás — a DoD végigfuttatva

Nem kipipálva: minden sor mellett az áll, ami tényleg lefutott.

| DoD | Bizonyíték |
|---|---|
| `make init` tiszta gépen, nulla titokkal | `.env` a példából, `ventpay:install`, `docker compose up -d --wait` — mind a 8 konténer healthy, `provision-db`, `migrate --seed`. A `/up` **200**. Szolgáltatói kulcs nulla darab. |
| `make check` zöld | pint + Larastan 6 + titok-szkenner + 670 teszt |
| a teljes tesztkészlet üres `.env`-vel | külön CI job (`Full suite with zero credentials`), Postgres trust-auth, nulla hitelesítő adat |
| RLS zár nyers SQL-re | `tests/Contract/RowLevelSecurityTest.php` + `tests/Feature/Tenancy/**`; az app role nem superuser, nincs BYPASSRLS, és a teszt a **kapcsolat** `current_user`/`session_user` értékét kérdezi, nem a konfigurációt |
| Money property-based tesztek | allokáció bitre, `netOf` független bcmath referenciával, ezer eset |
| a ledger DB-szinten kényszerít | halasztott trigger mindkét journal táblán, deklarált sor- és összegszám, append-only grantben **és** BEFORE DELETE/TRUNCATE triggerrel |
| `HUMAN-QUEUE.md` | 12 emberi kapu (a tervezett 9 + audit-megőrzés, éles role-topológia, titkosítatlan átmeneti archívum) + generált Null-driver szakasz |
| CI zöld, titok-szkenner zöld | 6 check, minden PR-on |
| `master` zöld, `m0` tag | ez a commit |

Fedettség (CI): globális 94%, **Ledger 100%**, Payments 97,18%, Invoicing 98,03% — a pénzt
számoló modulok küszöbét a `scripts/coverage-gate.php` külön kapuja hajtja be.

Ami az M0-ból tudatosan kimaradt: minden éles adapter (Stripe M2, Számlázz.hu és MNB M3),
az esemény → ledger tétel leképzés (M4), és a ventSSO élő OIDC-kötése (emberi kapu).

## M0.6 packet állapota

Ág: `feat/m0-null-drivers`

- [x] Null implementáció mind az öt külső kontraktusra, a `Domain/Contracts` mögé
- [x] `NullGateway`: determinisztikus, az azonosító az idempotencia-kulcsból, nincs hálózat
- [x] a Null gateway **soha nem hitelesít** webhookot — nincs aláírás-sémája
- [x] `NullInvoicer`: `NULL-INV-0001`, `isFiscal: false`, PDF fixture-ből, nincs NAV-hívás
- [x] `NullFxProvider`: fix tábla, sztring árfolyam (nem float), determinisztikus quote_date
- [x] `NullMailer`: log `TODO: ventMail` előtaggal, címzett nélkül, felvevővel
- [x] `NullFileStore`: lokális disk `ventvault-pending/` prefixen, útvonal-kitörés nélkül
- [x] gyárak: éles driver kapcsoló nélkül `LiveDriverDisabled`, kapcsolóval „még nincs adapter"
- [x] hat éles kapcsoló, mind hamis, mind boolean; kódból billenteni szerződéses teszt tiltja
- [x] `ventpay:human-queue` generátor, idempotens, `--check` a CI-ban
- [x] a teljes tesztkészlet nulla hitelesítő adattal zöld (külön CI job)
- [x] a Null azonosítók **tenant-scope-oltak** — egy idempotencia-kulcs csak tenanton belül egyedi
- [x] a fájltár hangosan bukik írási és olvasási hibán (a `local` disk `throw => false`)
- [x] modulonkénti fedettségi kapu (`scripts/coverage-gate.php`): a pénzt számoló modulok 95%
- [x] `venture-reviewer` (2 blokkoló) és `venture-security` (2 blokkoló) — mind javítva

Tesztek: 669.

## M0.5 packet állapota

Ág: `feat/m0-ledger`

- [x] számlatükör a spec 14.2 szerint, 14 számla, seedelve, nem tenant-scoped
- [x] `journal_entries` + `journal_lines`, egész minor unit, kötelező HUF ellenérték
- [x] a kiegyenlítettséget **DB-trigger** kényszeríti (deferrable), nem PHP
- [x] a poster a hiba helyén kényszeríti ki az ellenőrzést (`set constraints immediate`), majd visszaállít
- [x] append-only **grantben**: nincs UPDATE, DELETE, TRUNCATE — nyers SQL sem
- [x] egy tétel egy deviza (trigger), egy soron csak egy oldal, negatív összeg nincs
- [x] ellentételezés: az eredeti érintetlen, az oldalak tükrözve, egyenleg nulla, egyszer
- [x] kézi tétel négy szem elvvel — **sémaszintű** check, nem csak alkalmazáslogika
- [x] egyenleg = a tételek összegzése, 1000 véletlen tételre bizonyítva
- [x] devizás egyenleg és HUF ellenérték külön kérdezhető
- [x] `LEDGER_AUTHORITATIVE=false` → a ledger ír, de nem hivatalos forrás (HUMAN-QUEUE #1)
- [x] szerződéses teszt: nincs leképzés (M4), egyetlen belépési pont, éles kapcsolók boolean értékek
- [x] `ledger_balances` materializált nézet + frissítő parancs és ütemezés
- [x] a matview owner-only, az app role egy tenant-szűrő `security_barrier` nézeten olvas
      (RLS **nem** vonatkozik materializált nézetre — ADR 0002)
- [x] a frissítő leáll, ha a kapcsolat nem látja minden tenant tételét (a néma kiürítés ellen)
- [x] `LedgerBalances` read model: `Money`, `refreshed_at`, `isProvisional()`
- [x] a fejléc kimondja a tétel alakját (`line_count`, `total_minor`), és a halasztott
      ellenőrzés ehhez méri a sorokat — commitolt tételhez sort fűzni nem lehet
- [x] a törlés szerkezeti tilalom (BEFORE DELETE/TRUNCATE trigger, `session_user`), nem
      csak hiányzó grant — a kaszkádoló FK a jogosultság-ellenőrzést megkerüli
- [x] `venture-security` második reviewer: 1 blokkoló + 6 nem blokkoló találat javítva,
      újranézés **APPROVE**

Tesztek: 562.

## M0.4 packet állapota

Ág: `feat/m0-kernel`

- [x] `Idempotency-Key` nélkül **400**, RFC 7807 alakban; a GET nem kér kulcsot
- [x] ugyanaz a kulcs kétszer: a válasz **bitre azonos**, `Idempotent-Replay: true` fejléccel
- [x] a kezelő egyszer fut le, akárhányszor jön a kérés
- [x] eltérő body ugyanazzal a kulccsal **422**, nem néma felülírás
- [x] folyamatban lévő művelet **409**; a verseny a DB-n dől el, a tranzakció mérgezése nélkül
- [x] lejárt kulcs újrahasználható, a sor helyben íródik felül (nincs DELETE jog)
- [x] 5xx-et nem rögzít: a hívó újrapróbálhat
- [x] audit: aktor (típus, azonosító, **országkód**, nem IP), erőforrás, előtte-utána diff, trace_id
- [x] az append-only a **grantben** él: `update`/`delete`/`truncate` DB-hiba
- [x] outbox: az esemény és az állapotváltozás egy tranzakcióban; rollback mindkettőt visszagörgeti
- [x] a relay idempotens (kétszer futtatva egyszer küld), sorrendtartó (szekvencia), tenantonként
- [x] RFC 7807 hibaformázó `trace_id`-vel, egy helyen
- [x] cursor-lapozás; szerződéses teszt tiltja az offsetet és a közvetlen dispatchet

Tesztek: 419.

## M0.3 packet állapota

Ág: `feat/m0-money`

- [x] `Money`: két mező (int minor unit + `Currency`), immutábilis, privát konstruktor
- [x] float és string bemenet **TypeError** — a típusrendszer a kapu
- [x] eltérő deviza összeadása kivétel, implicit konverzió nincs
- [x] a kitevő a `currencies` táblából jön (HUF **0**), nem feltételezésből
- [x] allokáció largest remainder módszerrel: 1500 véletlen eset, a részek összege bitre az egész
- [x] `Percentage` bázispontban; a spec példái bitre kijönnek (27% a 33,33-ra = 9,00)
- [x] half_up nullától el: az előjel fordítása nem változtatja a nagyságot
- [x] bruttóból nettó: nettó + adó bitre a bruttó, 1000 véletlen esetre
- [x] JSON `{"amount_minor":12700,"currency":"EUR"}`, soha nem `"127.00"`
- [x] `MoneyCast`: két oszlop, oda-vissza veszteség nélkül, floatot elutasít
- [x] túlcsordulás **hangos hiba** (`AmountOutOfRange`), nem csendes float
- [x] a Money kernel minden osztálya **100% fedettségű**
- [x] devizakonverzió szándékosan nincs — az az Fx modul dolga (szerződéses teszt)

Tesztek: 333.

## M0.1 — kész

Mergelve: `d3face7`. 141 teszt, öt zöld CI job.

## Az M0.2 packet állapota

Ág: `feat/m0-identity`

- [x] tenants, workspace_members, service_clients — uuid, timestamptz, jsonb
- [x] RLS minden tenant-scoped táblán, **FORCE**-szal, `using` és `with check` policyvel
- [x] külön `ventpay_app` DB role: nincs BYPASSRLS, nem superuser, `ventpay:provision-db` hozza
- [x] bizonyítva: idegen tenant sora nyers SQL-lel sem látszik, nem módosítható, nem törölhető,
      és idegen `tenant_id`-vel beszúrni sem lehet
- [x] tenant kötés nélkül a lekérdezés **kivétel**, nem üres halmaz
- [x] idegen tenant erőforrása 404, nem 403
- [x] `tenant.scope` middleware: service token vagy session, kérés után elengedve
- [x] szerepkör-leképzés a `resource_access.<client>.roles` claimből, allowlisttel
- [x] workspace member felvétel idempotens `(tenant, sso_sub)` páron
- [x] service kliens scope-jai: a tokenben kért halmaz sosem több, mint amit a kliens kapott
- [x] PKCE (RFC 7636) authorizációs kérés: a verifier soha nem kerül URL-be
- [x] CI zöld a PR #2-n mind a hat checkkel (GitGuardian is)
- [x] fedettség 92,7% (kapu 85%)
- [x] a két review blokkolói javítva (lásd alább)
- [ ] ventSSO valódi bekötése (OIDC token-csere, JWKS) — `TODO ventSSO`, a tulajdonos később adja

### Amit a két review megfogott, és ami javítva van

| Találat | Javítás |
|---|---|
| `alter default privileges` minden jövőbeli táblára DML-t adott az app role-nak — a „policy nélküli tábla nem látszik" alapállítás fordítva | a default privilege visszavonva, a grant táblánként explicit; contract teszt a `pg_default_acl`-re |
| a `tenants` táblán `update`/`delete` — a kaszkád az RLS-t megkerülve töröl olyan sorokat, amiket a role el sem tud olvasni | `select, insert` maradt, teszt `has_table_privilege`-dzsel |
| a DB-jelszó beinterpolálva az SQL-be, és a hibaüzenet kiírta | a DDL szerveroldalon `format(%I, %L)`-lel, a jelszó kötött paraméter, a catch csak SQLSTATE-et ír |
| az IDOR-őr no-op volt route-model bindingnél | a bekötött modell kulcsát hasonlítja, nem csak stringet |
| a PKCE teszt tautológia volt | RFC 7636 B. függelék KAT-vektor |
| aláírás nélküli `tenant_id` claim → 500 SQL-lel | UUID-ellenőrzés a verifierben és a `bind()`-ban, 401 |
| a migráció élő configból olvasta a tábla­listát → az M1 első scoped táblája megdöntötte volna a `migrate:refresh`-t | a lista befagyasztva, a contract teszt a háló |
| a tesztadatbázis nevét nem védte semmi → `docker compose exec app pest` letörölhette a fejlesztői adatbázist | a séma-frissítés csak `_test` végű névre fut |
| a dev token-verifier allow-by-default volt | `local`/`testing` **és** `VENTPAY_DEV_TOKENS=true` **és** nincs issuer |
| singleton kontextus + worker → a tenant átszivárgott a következő jobra | `scoped` kötés, `Queue::looping` és `JobProcessed`/`JobFailed` elengedés, teszt |
| a contract teszt a konfigurált role nevét auditálta, nem a valóban csatlakozót | `current_user`-re kérdez, és a replikációt meg a role-tagságot is nézi |
| tagfelvétel find-then-create → párhuzamos bejelentkezésen 500 | `updateOrCreate` + unique-violation kezelés, teszt |
| PII szivárgás egy `response()->json($member)`-en | `$hidden` az `sso_sub`-ra és az e-mailre, teszt |
| az owner (superuser) hitelesítő adata ott volt a futó konténerekben | kivéve; a migráció a hostról vagy egy egyszeri konténerből fut |

Tesztek: 239.

### Régi M0.1 állapot

- [x] tizenhét `ModuleServiceProvider`, mind bekötve és bootol
- [x] `/up` 200-at ad Caddy mögül, noindex fejlécekkel
- [x] `docker compose up -d --wait`: app, horizon, postgres 17, redis, meilisearch, caddy — mind healthy
- [x] `php artisan migrate` és `migrate:refresh` zöld Postgres 17-en
- [x] `php artisan ventpay:install` generálja a fejlesztői titkokat, szolgáltatói kulcsot soha
- [x] Pint + Larastan level 6 zöld
- [x] `make init` tiszta checkouton, nulla hitelesítő adattal végigfutott
- [x] szerződéses tesztek: modulhatár, float-tilalom, nincs `users` tábla, infrastruktúra
- [x] titok- és kártyaadat-szkenner (`make secrets`), planted leakkel ellenőrizve
- [x] a teljes tesztkészlet zöld **`.env` nélkül is** (a CI quality job így fut)
- [x] `venture-reviewer`, `venture-contract-guard`, `venture-security` lefutott,
      a blokkoló találatok javítva
- [x] CI zöld a PR-on: quality (pint + larastan 6 + pest + fedettség),
      migrációk Postgres 17-en, teljes készlet nulla hitelesítő adattal,
      titok-szkenner, image build — mind zöld
- [ ] GitGuardian: a **fa tiszta**, a check a PR 12 commitjának *történetére* jelez

Fedettség: 95,6% (kapu 85%). Tesztek: 139.

### Tulajdonosi döntések — 2026-09-10

| Tétel | Döntés |
|---|---|
| `composer.json` platform-pin 8.3-ra, hat Symfony komponens 8.1 → 7.4 LTS | ✅ **jóváhagyva** |
| `aikido` + `nightvision` | ✅ **nem kell** — a CLAUDE.md 9. kapuból kivezetve |
| Auto-merge | ✅ **engedélyezve** 2026-09-10 — zöld CI mellett squash-merge, közvetlen push az alapágra továbbra is tilos |
| `coderabbit` | ✅ telepítve (CLI 0.7.6, Homebrew cask), `.coderabbit.yaml` a repóban, `make review`. Egyszeri `coderabbit auth login` böngészős belépés kell hozzá. |

### Ami még nyitott

| Tétel | Miért |
|---|---|
| `pestphp/pest-plugin-phpstan` felvétele | nélküle a `tests/` nem elemezhető Larastannal (a Pest `$this` kötése futásidejű), így a `phpstan.neon` szándékosan kihagyja |
| `laravel/sail` maradjon-e a require-dev-ben | saját `docker-compose.yml` van; a Sail a magáét publikálja, ütközési felület |
| ventSSO bekötése: JWKS-hez JWT könyvtár kell (`firebase/php-jwt` vagy hasonló) — függőség, tehát tulajdonosi döntés |
| a `workspace_members` személyes adatának megőrzési szabálya és törlési útja (GDPR): propagálódik-e a ventSSO fióktörlés |
| tenant-kötés ≠ jogosultság: a szerepkör/scope kikényszerítése az első `/v1` route-tal jön (M1) |
| GitGuardian történeti találatok lezárása | a dev Postgres-jelszó (`ventpay`) benne van a `4c556d1` commitban, ami **már az alapágon van** — ág-átírás nem oldja meg. Vagy dashboardon lezárni (eldobható konténer jelszava, éles soha nem volt), vagy az alapág történetét tisztítani. |

## Az M0 fázis Definition of Done-ja

- [x] `make init` tiszta gépen, nulla titokkal végigfut
- [x] `make check` zöld
- [x] a teljes tesztkészlet zöld **üres `.env`-vel is**
- [ ] RLS bizonyítottan zár nyers SQL-re
- [ ] a Money property-based tesztek zöldek
- [ ] a ledger DB-szinten kényszeríti a kiegyenlítettséget és az append-only-t
- [x] `HUMAN-QUEUE.md` tartalmazza a 9 emberi kaput
- [ ] CI zöld, titok-szkenner zöld — a szkenner zöld, a CI a PR-on fut
- [ ] alapág zöld, `m0` tag

## Emlékeztető a session elején

Az M0 lezárása előtt **nincs párhuzamos track**. A `--track` argumentum ilyenkor hibát ad.

---

## M6.0 packet — A képességlista teherhordóvá tétele ✅ KÉSZ (PR #32, 2026-09-17)

Ág: `feat/m6-second-gateway`. A fázisterv M6-ja a **második gateway adaptert**
nevezi a fázis lakmusztesztjének: *„Ha a felvételéhez a core-t módosítani kell,
az absztrakció rossz, és azt itt kell javítani, nem a harmadik adapternél."*

**Miért M6, ha az M5 nincs kész.** Az M5.1 (admin SPA) és az SDK a `@venture/design`,
`@venture/ui` és `@venture/sdk` csomagokon áll, amiket a szabály tiltja lokálisan
pótolni (#56); M5.2 és M5.3 és M5.4 kész. Az M6 család-integrációs packetjei
(ventSign, ventCookie, ventMail, ventVault) mind olyan appokra várnak, amik nem
élnek. Ami marad és **tisztán ventPay-en belüli**: a második gateway adapter és a
v2 csontváz. Ha a tulajdonos másképp sorolná, egy mondat visszafordítja.

**És a lakmuszteszt az első kérdésnél eredményt adott, adapter nélkül.**

- **A `capabilities()` deklaráció volt, amit éles kódban soha senki nem olvasott.**
  A spec 12.1 szerint ez mondja meg, mit tud egy szolgáltató; a `require()`-nek
  **nulla hívója volt** az `app/` alatt. Minden adapter deklarálta, csak a
  tesztek olvasták
- **És emiatt el is csúszott a kódtól.** A Stripe adapter listája
  `payout_reporting`-ot TAGADOTT — „a Stripe feature with no code here" —,
  miközben a `balanceTransactions()`-je lapoz, forrásobjektumot bont ki, és az
  **egész rekonciliáció rajta fut**. Egy képesség, amit az adapter tud, és a
  deklarációja letagad. A meglévő teszt ezt a tagadást rögzítette
- **A Null driver a másik irányba hazudott.** Üres oldalt adott vissza a
  kiegyenlítési riportra, holott a saját listája szerint nem tud ilyet — és a
  rekonciliáció ezt „a szolgáltató szerint nem történt semmi"-ként dolgozza fel.
  **„Nem tudom megmondani" és „nem történt semmi" a pénzügyben két különböző
  válasz.** Egybeejtve minden helyi fizetés `unknown_transaction` lesz, a hónap
  sosem zárható, és az operátor egyesével magyaráz olyan eltéréseket, amik nem
  eltérések — csak a szolgáltatónak nincs ilyen API-ja
- **A parancs bérlőnkénti tűrése itt ellene dolgozott.** Egy kiesés ellen helyes,
  hogy egy bérlő hibája nem állítja meg a többit — de az, hogy a szolgáltató tud-e
  főkönyvet jelenteni, a SZOLGÁLTATÓ tulajdonsága, minden bérlőre ugyanaz. Száz
  azonos log-sor temette volna el az egyetlen tényt, ami számít. Most egyszer
  mondja meg, és megáll

Ez a packet tehát nem az adapter, hanem **az adapter előfeltétele**: a második
gateway ott fog különbözni az elsőtől, ahol a képességlista különbözik, és egy
listát, amit senki nem olvas, nem lehet különbözésre használni. A Barion/SimplePay
adapter a következő packet.

---

## M6.1 packet — A második gateway adapter ✅ KÉSZ (PR #33, 2026-09-18)

Ág: `feat/m6-barion` → **SimplePay** lett. Fejlesztési terv M6: *„A második
gateway adapter a fázis lakmusztesztje. Ha a felvételéhez a core-t módosítani
kell, az absztrakció rossz, és azt itt kell javítani, nem a harmadik
adapternél."*

**A tiltás teljesült: egyetlen sor sem változott a `Payments/Domain` vagy a
`Billing` alatt.** Ami változott, az az M6.0-ban történt, ez előtt — és azt is
ez a packet találta meg.

**Miért SimplePay és nem Barion.** Mert **aláírja** a visszahívásait. Egy
szolgáltató, ami nem ír alá, a bejövő webhook biztonsági kapuját írná át: a
`WebhookVerification` ma pontosan két állapotot ismer — hiteles vagy
hamisítvány —, és a kontroller az elsőt kapunak használja. Egy harmadik állapot
(„hitelesítetlen, csak trigger") valódi tervezési döntés, biztonsági
következményekkel, és nem lehet egy adapter mellékhatása. A BACKLOG rögzíti az
esetet arra, amikor egy ilyen szolgáltató tényleg jön.

**Amiben az adapter valóban különbözik, és mibe kerül:**

- **Nincs főkönyvi export.** A `payout_reporting` nincs a listáján, tehát a
  rekonciliáció megtagadja magát — ez az M6.0 egésze, itt élesben. A hónap
  ezzel az adapterrel nem zárható a szolgáltató saját könyveiből
- **Nincs nulla összegű kártyatárolás.** A `createSetupIntent` elutasít, nem
  ad vissza kitalált hivatkozást. A kártya egy VALÓDI fizetés mellékhatásaként
  lesz újra terhelhető
- **Nincs szerverről indított lemondás.** A fizetőoldal a szolgáltató óráján
  jár le. Egy jelentett lemondás, ami nem történt meg, élve hagyja a kihívást:
  a vevő kifizethet egy bizonylatot, amit már leírtunk
- **Az aláírásban nincs időbélyeg**, tehát a visszajátszás elleni védelem az
  esemény-azonosító egyediségére csúszik, nem egy tűrési ablakra. Az ellenőrző
  ezt kimondja, mert a következő olvasó különben azt hinné, hogy a két adapter
  ugyanazt védi

**Amit a packet menet közben talált:**

- **A séma beégetve tartja a szolgáltatók listáját.** A
  `gateway_accounts_provider_known` CHECK `('stripe')`-ot enged, tehát egy
  második adapter MIGRÁCIÓT kíván. Nem a `Domain`, hanem a séma — és a
  konstrukció helyes: az eredeti migráció kommentje szerint egy új név ott
  szándékos aktus, ami miatt valaki odanéz. Most odanéztem
- **Két szerződéses őr azonnal harapott az új kódon**, és mindkettő jogosan: a
  `fromProvider(string|int|float …)` `float` típusjelölése a pénzt kezelő
  osztályban az első tiltás (a megoldás `mixed` + `is_float()` — ÉSZREVENNI
  kell egy float érkezését, nem meghívni rá), és egy beégetett `16`-os
  mélységkorlát a kliensben, aminek egy helyen kell élnie

**Ami nincs ellenőrizve: a drótforma.** A mezőnevek, állapotszavak és hibakódok
abból a megértésből származnak, ami az íráskor rendelkezésre állt. Ugyanaz a
kockázat, mint a Számlázz.hu adapternél, és ugyanaz a válasz: **HUMAN-QUEUE
#61**, a driver nem billenthető sandbox-menet nélkül. Egy rossz hibakód-leképzés
nem összeomlás, hanem rossz DÖNTÉS — egy `stolen_card`, amit `declined`-nak
olvasunk, újrapróbálja a behajtás.

### Az M6.1 első review-köre — az adapter kész volt, és a pénz sosem érkezett volna be

Öt blokkoló, és a legsúlyosabb nem az adapterben volt, hanem **a határán, ahol
egyetlen teszt sem járt.** Az adapter minden tesztje zöld volt, a kriptója
helyes, a KAT vektorai függetlenül reprodukálva — és a webhook **soha nem ért el
feldolgozásig.** Három független törés ugyanazon az úton:

1. a `/webhooks/{provider}` útvonal zárt listája csak `stripe`-ot ismert → 404;
2. a `RoutingEventProcessor` ismert típuslistája csak Stripe-neveket → a
   `simplepay.finished` „nem érdekel minket" ágra esett, **riadó nélkül** (ami a
   Stripe-nál helyes, és itt pont a fordítottja volt igaz);
3. a `parseEvent` a MEGRENDELÉS hivatkozását adta objektum-hivatkozásnak, a mag
   viszont a TRANZAKCIÓ azonosítóját claimeli → feloldatlan objektum, öt
   újrapróbálás, dead letter.

És mindez azon a szolgáltatón, ahol a fizetés a hosztolt oldalon fejeződik be —
az IPN az **egyetlen** értesítés —, és ahol `payout_reporting` híján
rekonciliáció sincs, ami utólag megtalálná. **Egy SimplePay-jel kifizetett
számla soha nem lett volna kiegyenlítve.**

A másik négy:

- **A válasz-aláírás visszatükrözéssel megkerülhető volt.** Mindkét irány
  ugyanazzal a kulccsal és konstrukcióval van aláírva, tehát egy érvényes
  (törzs, aláírás) pár az egyik irányban érvényes a másikban is — és aki a
  választ ki tudja cserélni, az pont az, aki a kérést látja. Mérve: a kérést
  válaszként visszajátszva egy visszatérítés, ami a szolgáltatóig el sem jutott,
  „elfogadva, folyamatban" lett. A só választja el a két irányt
- **Az esemény-azonosítónak két széthúzó munkája van**: stabilnak kell lennie
  (az újraküldés duplikátum), és értesítésenként egyedinek (a második valódi —
  a pénz beérkezése egy engedélyezés után — ne nyelődjön el). A `transactionId`
  önmagában csak az elsőt tudta. Most az értesítés saját tényeinek digestje
- **A visszatérítés idempotencia-kulcsa sehova nem ment el.** A `findRefund()`
  ezzel a kulccsal kérdez rá a szolgáltatóra, amit az sosem kapott meg: egy
  időtúllépéses visszatérítés **örökre `unknown`** maradt volna, és
  rekonciliáció sincs, ami feloldaná. Ez egyben a harmadik tiltás megsértése
- **Az `AUTHORIZED` kiegyenlítésnek számított**, miközben az adapter nem tud
  capture-t. Egy foglalás így rendezett bizonylatot és könyvelt bevételt adott
  volna, a zárolás pedig napokon belül lejár. A fájl mindenhol máshol
  visszautasítja a találgatást — itt a drága irányba találgatott

**És egy teszt, ami semmit nem mért.** A KAT vektorok elfogadását állító sor a
Pest `toContain`-jét `(tű, üzenet)` párnak használta, holott az **variadikus
tűlista** — tehát a második argumentum is tűként számított, és egy elutasított
aláírás is átment rajta. Négy vektorból egy volt valóban bizonyítva.

### Az M6.1 hét review-köre — amit a lakmuszteszt valójában megmért

Hét kör, tizenhárom blokkoló. A fázisterv azt ígérte, hogy a második adapter
megmutatja, jó-e az absztrakció. Megmutatta — de nem ott, ahol vártam.

**A `Payments/Domain` egyetlen sora sem változott.** Az absztrakció ebben az
értelemben állta a próbát. Ami nem állta: **a határ, ahol egyetlen teszt sem
járt.** Az adapter kész volt, minden tesztje zöld, a kriptója független
implementációval ellenőrizve — és a webhook soha nem ért el feldolgozásig. Három
független törés ugyanazon az úton (útvonal-lista, típuslista, objektum-hivatkozás
névtere), egyik sem látszott az adapter határán belülről. Ezen a szolgáltatón az
IPN az egyetlen értesítés, és `payout_reporting` híján rekonciliáció sincs: egy
SimplePay-jel kifizetett számla soha nem lett volna kiegyenlítve.

**A visszatérő minta, most már szabályként kimondva.** A tizenhárom blokkolóból
tizenegy az ELŐZŐ KÖR JAVÍTÁSÁBÓL jött, és a második felében már nem is a
kódból, hanem az ŐRÖKBŐL, amiket a javításokhoz írtam: egy őr, ami zöld azon a
mutáción, amit fogni hivatott. Háromszor egymás után. A szabály: *a javítással
egy lélegzetre írt őr saját mutációs mérést kíván, mielőtt elhinnénk neki.*

**Három tesztfajta-hiba, amit érdemes megjegyezni:**

- egy `foreach` hurokban írt teszt **ugyanazt az esetet mérte kétszer**, mert a
  Laravel `Http::fake()` ugyanarra az URL-mintára másodszor regisztrált stubot
  nem cseréli le. Datasetre írva derült ki
- egy időbélyeg szerint visszaolvasó helper **hét állapot helyett hármat járt**,
  mert a `received_at` másodperc-pontosságú
- egy szerződéses őr kivétele **az egész SORT mentette fel**, nem az
  összehasonlítást — így egy jelenlét-ellenőrzés felmentette a mellette álló,
  nem konstans idejű összehasonlítást is

**És egy szabályszintű eredmény:** a séma beégetve tartotta a szolgáltatók
listáját, tehát a második adapter migrációt kívánt. Ez helyes konstrukció — az
eredeti migráció szerint egy új név ott szándékos aktus, ami miatt valaki
odanéz.

## M6.2 packet — v2 séma-csontváz (2026-09-18)

Ág: `feat/m6-v2-stubs`. Spec 17.1, 23.3. **Szándékosan az alapok** — a
tulajdonosi döntés szerint ez most nem prioritás.

A spec 2.3 mondata a tét: *„a séma, a ledger és a KYC modul már most ezt
feltételezi, hogy a v2 ne migráció legyen, hanem KAPCSOLÓ."* A ledger fele M0 óta
kész (`1300 Bankszámla`, `2500 Merchant tartozás` inaktív sorként a
számlatükörben). Ez a séma fele.

**Három tábla, három különböző gazda** — és ez az, amit most érdemes eltalálni:

- `platform_accounts` a MIÉNK: a facilitator saját szolgáltatói fiókja,
  szolgáltatónként és devizánként egy. **Nincs bérlő-oszlopa**, mert senki
  bérlőjéhez nem tartozik — egy bérlő-oszlop itt annak a kezdete lenne, hogy
  minden bérlő a platform egyenlegének egy szeletét hiszi a magáénak
- `kyc_profiles` a bérlő SZEMÉLYAZONOSSÁGA, és a lehető legkevesebbet tartja,
  ami megválaszolja: **kifizethető-e ez a merchant**
- `payouts` a bérlő PÉNZE, útban hozzá

**Amit a KYC tábla szándékosan NEM tart:** okmányszám, okmánykép, születési
dátum, cím, adóazonosító. Az egy KYC-szolgáltató dolga, és ha másolat valaha
kell, a ventVaulté. Egy „majd a v2-ben kitöltjük" oszlop ugyanolyan adatvédelmi
teher, mint egy kitöltött — **a sémát olvassa el egy átvilágítás**, és annak azt
kell mondania, hogy ezt nem tartjuk. Szerződéses teszt őrzi, nyolc tiltott
oszlopnévvel.

**És a Null driver ELUTASÍT, nem üres listát ad.** Ez a packet egyetlen valódi
tervezési döntése. Minden más Null driver ebben a rendszerben válaszol — a null
gateway rendez, a null invoicer kiállít, a null mailer logol —, mert az a dolog,
amit helyettesítenek, LÉTEZIK, csak ki van kapcsolva. Ez olyan képességet
helyettesít, ami még nincs: a „mivel tartozol nekem" kérdésre egy pénzt nem tartó
rendszertől a becsületes válasz nem a nulla. A nulla az, amit egy működő
facilitator mond egy csendes napon, és a kettő nem nézhet ki egyformán — az M6.0
tanulsága egy réteggel odébb.

Egy apróság, ami magáért beszél: a pénzkernel szerződéses tesztje a
**kommentemben** lévő tiltott oszloptípus-példát fogta meg. Az őr szövegként
olvassa a migrációkat; szűkíteni, hogy a kommenteket kihagyja, gyengébbé tenné
annál a hibánál, amiért létezik. Átfogalmaztam.

### Az M6.2 review-ja — és ami a PII-őrömmel történt

Blokkoló nincs. Egy SHOULD-ot merge előtt javítottam, és ez a packet
legtanulságosabb sora: a KYC-oszlopokat **tiltó** listával őriztem, és a mérés
szerint átengedte a `tax_id`-t, az `iban`-t és a `birth_date`-et — pedig a
migráció és ez a napló épp azt ígéri, hogy adóazonosítót és születési dátumot
nem tartunk. **Egy átnevezés megkerülte az őrt.** A repóban van erre erősebb
minta ugyanebből a célból (a `RowLevelSecurityTest` engedélyező listája a
`gateway_object_owners`-re), és most ez is olyan: ha valaki oszlopot vesz fel a
`kyc_profiles`-ra, ezt a sort is átírja, tehát valaki elolvassa — ami pontosan a
packet saját érvelése arról, hogy a sémát egy adatvédelmi átvilágítás olvassa el.

Két séma-kényszer is bekerült, amit a review szerint **most ingyen** meg lehetett
tenni és utólag élő pénzen migrálna: egy kifizetés csak **azonos devizájú**
platform-egyenlegről mehet (kompozit idegen kulcs a `(platform_account_id,
currency)` páron), és ami úton van vagy megérkezett, annak meg kell mondania,
melyik egyenlegről ment. A migráció kommentje eddig ígérte ezt, a kényszer nem
tartotta.

## Emberi kapuk — a 2026-09-19-i végigjárás

A tulajdonossal végigmentünk az egész soron. **56 nyitottból 32 maradt tisztán
nyitott**, 16 döntött-de-épül, 13 lezárt.

**Három kapu a kódtól zárult le**, mert időközben megválaszolta őket: a ledger
`fx_rate_id`-je listát vesz át és hangosan elutasít egynél többet (#41); a
`feat/m3-fx` figyelmeztetés elavult (#43); a hivatkozás nélküli terhelés söprése
az M2.4 rekonciliációja (#24) — ott egy pontatlanságot is javítottunk, a metaadat
neve `ventpay_operation`.

**Kilenc kapu egyetlen csomaggá állt össze.** A #10, #12, #14, #15, #47, #48,
#50, #53 mind ugyanarról szólt: mi a törlési út, és mit tart vissza a nyolcéves
megőrzés. A döntés: **anonimizálás, a bizonylat marad** — és a törlési út **az
első valós adat előtt** épül meg, nem az első kérés harminc napos határideje
alatt, éles adaton. A #54 mellé került: a token-mozgások tömörítése
nyitóegyenleggel.

**A számlatükör öt kérdése is eldőlt** (#1), és kettő közülük kódot mozdít:

- **halasztott bevétel nem lesz** — a token és az előfizetés közti
  inkonzisztencia tudatos: a token meg nem szolgált egység, egy kifizetett
  előfizetési időszak megkötött szerződés
- **az ÁFA nem fordul vissza automatikusan behajthatatlanságkor.** A `2100
  tartozik` sor kikerül a leírás leképzéséből, és a visszafordítás külön, ember
  által jóváhagyott esemény lesz — az Áfa tv. 77. § (7) feltételei után. A
  helyesbítőnél ugyanaz a sor HELYES marad; a két eset szándékosan válik szét
- a lejárt token bevétel marad, a PSP-díj ÁFA-sor nélkül marad (a könyvelő
  kezeli a zárásban, kimondva, hogy a főkönyv ezen a ponton nem teljes), és a
  spec 14.3 mozdul, nem a leképzés

**Egy döntés, aminél kikötést tettem.** A #52-nél a token-lánc kezeli az ÁFÁ-t —
de a token-modul NEM számolhat adót. A bontást a Tax modul határozza meg, és az
esemény már kész nettót és ÁFÁ-t hordoz. Egy adókulcsot ismerő token-modul a
tizenegyedik tiltás felé vezető első lépés lenne.

**És egy teszt, ami eddig hiányzott.** A sávhatár-értelmezés (#13) a
property-teszt referencia-implementációjában élt, tehát a szabály megvolt, csak
nem mondta ki senki. *Egy üzleti megállapodás, ami csak egy másik teszt
belsejéből olvasható ki, nem megállapodás.*

### Ami ebből munka lett

| Packet | Mi |
|---|---|
| **M6.3** ✅ | #1/b ÁFA-visszafordítás külön eseményként · #55 helyesbítő kibocsátó |
| **M6.4** | #33 `ventpay:reopen-period` · #52 token-ÁFA (a Tax modul bontásával) |
| **M6.5** | #20 rövidített ablak arányosítása |
| **M6.6** | Törlési út: anonimizálás + token-tömörítés (#10, #12, #14, #15, #47, #48, #50, #53, #54) |
| **Tulajdonosi** | ✅ #56 privát registry — **lezárva 2026-09-21**, az M5.1 és az M5.2b indulhat |

A felosztás 2026-09-20-án lett négy packet: az eredeti öt tétel egy PR-ban
nagyobb lett volna, mint amit egy második reviewer végig tud olvasni.

---

---

## M6.3b packet — három tulajdonosi döntés becsatornázása (2026-09-20)

Ág: `feat/m6-owner-decisions`. A tulajdonos a merge után válaszolt arra a
három kérdésre, amit az M6.3 nyitva hagyott.

### #1/b — a NETTÓ kivezetés

A tulajdonos a (B) olvasatot választotta: a leírás a **nettót** viszi az
5300-ra, és a követelés ÁFA-része a bizonylaton **marad** a visszafordításig;
a `vat_reversed` a fizetendő adót és a maradék követelést egyszerre vezeti ki
(`2100 tartozik / 1200 követel`).

*Az indok, amit a döntés hordoz:* **egy követelés, aminek az adóját még nem
szereztük vissza, továbbra is követelés — nem veszteség.** A két olvasat
végállapota azonos volt; a KÖZTES nem, és a köztes az, amit egy havi zárás
lát.

Három aranyminta változott (10, 14, 15), külön indoklással a `source`
mezőkben — a tizennegyedik tiltás szerint ez üzleti szabály, nem kódhoz
igazítás. Új mapper-teszt mondja ki, hogy a két tétel EGYÜTT vezeti ki a
teljes követelést: ez az az állítás, ami a két olvasatot megkülönbözteti.

### #66 — új mező, nem átírt

`billing_document.paid` mostantól `outstanding_minor`-t is visz. A
`total_minor` jelentése nem mozdul — a `/v1` bővíthető, nem változtatható —,
és a fogyasztó app így meg tudja mondani, mennyit fizettek, nem csak azt, mit
mondott a bizonylat.

**És egy hetedik-tiltás-javítás útközben:** a `payment_reference`, vagyis a
PSP saját hivatkozása (`pi_3Oq1aB…`), eddig kiment a publikált alakban —
miközben a rögzített mezőlista soha nem említette. A `PublishedPayload` most
eldobja: ez azt hozza összhangba, ami KIMEGY, azzal, amit valaha ígértünk,
nem vesz el dokumentált mezőt.

### #62 — a fiskális helyesbítő, megírva

A tulajdonos utasítása: *„csinálj fiskális bizonylatot a Számlázz.hu
segítségével, ha most nem is működik, így írd meg a programot."*

A `correct()` eddig `LogicException`-t dobott, tehát a helyesbítő útja nem
hogy nem működött — **nem is létezett**, miközben a `credit()` leképzése az
adóalapot és a fizetendő adót is visszavitte. Élesben ez egy ÁFA-bevallási
tétel okirat nélkül.

Ami megépült:

- **valódi helyesbítő kérés** (`helyesbitoszamla`, `helyesbitettSzamlaszam`,
  a javítandó szám, a vevő, a teljesítés napja) és **NEGATÍV tétel**. Az
  előjel a tét: pozitív sorral ez egy MÁSODIK számla lenne ugyanarra a
  teljesítésre — megszámozva, a NAV felé bejelentve —, és a visszautasítási
  út soha nem próbálkozik újra, hogy elkapja. A kérő pozitív, visszaadandó
  összeget mond; a negálás egyszer történik, az adapterben
- a `correction` **képesség és a metódus együtt mozdult** — egy lista, ami
  olyat hirdet, ami híváskor elutasít, a legrosszabb pillanatban megszegett
  ígéret
- **`FiscalIssuance::correctFor()`**, ugyanazzal a gépezettel, mint a
  kiállítás: igénylés, lease, kísérletszámláló, kimaradás utáni újrapróbálás,
  „kérdezz vissza, mielőtt újra kérsz". Egy helyesbítő éppolyan valódi,
  megszámozott, bejelentett okirat, mint egy számla
- **egy hallgató a `billing_document.credited`-re**, ami jobot indít — a
  fiskális kiállítás soha nem blokkolja a műveletet, és fordítva
- **kiállított számla nélkül megtagadja magát**: fiskális sorszámot nem
  gyártunk (hatodik tiltás), tehát ha a szolgáltató még nem adott egyet,
  nincs őszinte okirat, amit el lehetne küldeni

**Amibe a bekötés belefutott, és amit érdemes kimondani:** a
`fiscal_documents` egyedisége `(bérlő, bizonylat, fajta)` volt, ami
**bizonylatonként EGY helyesbítőt** engedett — egy bizonylatot viszont
többször lehet helyesbíteni. A második ütközött volna, és az ütközés **egy
már elküldött szolgáltatói hívás után** érkezett volna meg. A migráció
kettévágja: négy fajta a bizonylathoz tartozik, a `correction` a
HELYESBÍTŐHÖZ.

*Ez pontosan az a kérdés, amit az M6.3 szabálya előír — „ki más olvassa ezt a
mezőt, és ugyanazt érti-e alatta?" —, csak most az INDEX volt az, ami mást
értett.*

Ettől a **#51 és a #3 ellenőrzési kapuvá vált**, nem meg nem írt munkává: az
elemneveket az élő Agent API ellen kell megnézni, mielőtt az `INVOICING_LIVE`
billen.

Hat ültetett defekt, mind piros. `make check`: 2652 passed, 55 602
assertions.

### Az M6.3b review-ja — két blokkoló, és EGYIK SEM a döntések tartalmában

A reviewer külön kiemelte, hogy a három döntés aritmetikája helyes: a nettó
kivezetés stimmel, az additív mező helyes, az előjel egyszer fordul. **A
blokkolók abban voltak, amit a bekötés MEGKERÜLT** — egy kimondott fiskális
szabály és egy modulhatár.

- **B1 — a teljes helyesbítő is helyesbítőt adott volna, nem sztornót.** A
  spec 13.3, a `.claude/rules/invoicing.md` és **az adapter saját kommentje**
  is azt mondja, hogy a választás a `StornoOrCorrection`-ben él — „and never
  by eye here". A `StornoOrCorrection` ott is volt, tesztelve, **nulla éles
  hívóval**, a `storno()` metódus és a `storno` képesség pedig holt kódként
  mellette. Egy teljes visszatérítésre kiadott helyesbítő megszámozott, NAV
  felé bejelentett, **jogilag más állítást** tevő okirat: a helyesbítő azt
  mondja, „másképp történt", a sztornó azt, hogy „nem történt meg"
- **B2 — a tizedik tiltás.** Az Invoicing közvetlenül olvasta a
  `billing_document_credits` táblát. Ugyanaz a hiba, amit **ez az osztály a
  saját kommentjében** ír le megjavítottként — és a `ModuleBoundariesTest`
  nem tudta elkapni, mert névtereket néz, **egy nyers táblanévnek pedig nincs
  névtere**

*A második pont a fontosabb, mert másodszor fordult elő ugyanott.* Ezért nem
csak a hívás javult: lett egy őr, ami a HASZNÁLATBÓL származtatja a
tulajdonost — egy tábla az első olvasójáé, és a MÁSODIK olvasó az, ami
megszólal. A kivétellista ma **üres**, és ez a lista legerősebb állapota.

A SHOULD-okból, amik szintén valódiak voltak:

- a `correctionRequest()` nem nézte az `is_fiscal`-t, tehát egy null driveres
  `NULL-INV-…` szám mehetett volna ki javítandó számként — elutasítás, amit
  **soha nem próbálunk újra**, és marad egy ÁFÁ-t visszavevő tétel okirat
  nélkül, tartósan
- a helyesbítő **visszakérdezésének nem volt tesztje** — pont a duplikátumot
  megakadályozó mechanizmusnak; a dubló most azt is feljegyzi, MILYEN
  hivatkozással kérdeztünk
- a **negatív összeg tizedes ága** (EUR) sosem futott: számlát pozitívval
  állítunk ki, tehát az előjelet visszarakó ág fedetlen volt. *Az előjel
  elvesztése ott egy második számla ugyanarra a teljesítésre*
- a `down()` **nem működik, amint a funkciót használták** — két helyesbítőnél
  a tágabb index nem tehető vissza. Nem javítottam „működőre": törölni fiskális
  történelmet azért, hogy egy rollback rendezett legyen, rosszabb. A `down()`
  most KIMONDJA, hogy elhasal és miért
- az operátor **szabadszövege NAV-os okiratra** került, korlát nélkül: egy
  bekezdésnyi indok átlépi a szolgáltató hosszkorlátját → elutasítás → soha
  nem próbáljuk újra

**És két állításomat vissza kellett vennem.** A #62-t ✅-re tettem, miközben a
benne feltett kérdés — előfeltétele-e a fiskális bizonylat a `credit()`-nek —
eldöntetlen maradt, és az implementáció csendben választott helyette. A #51-et
pedig „ellenőrzési kapunak" neveztem, holott a kérés egyetlen `<brutto>`-t
küld `afakulcs` nélkül: a papír ÁFÁ-ja és a főkönyvé eltérhet. Mindkettő
visszakerült 🟡-ra, a maradék kérdéssel kimondva.

*Ez pontosan az a hibafajta, amit az M6.3 szabálya megfog, csak magamra
alkalmazva: kimondtam egy szót — „ellenőrzési kapu" —, és nem néztem meg, hogy
ugyanazt érti-e alatta, aki utánam olvassa.*

Nyolc ültetett defekt, mind piros. `make check`: 2662 passed, 55 600
assertions.

### A HARMADIK kör — és a blokkoló megint a javításból jött

- **B3 — a sztornó örökölte a helyesbítő visszakérdezését, üresen.** A sztornó
  törzse `referenceBody()`-t használt, ami az agent kulcsot és a számlaszámot
  küldi, **semmi mást**: se `rendelesSzam`, se idempotencia-kulcs. Az
  időtúllépés utáni visszakérdezés tehát olyan hivatkozásra keresett, **amit a
  szolgáltató soha nem látott** — nem talált semmit, és a `?? askFor()`
  MÁSODSZOR sztornózott egy már érvénytelenített számlát.

  *A reviewer az időzítést is megmondta:* ma a not-found kódok listája üres,
  tehát minden elutasítás kimaradásnak olvasódik, és a hiba még nem éles. **Az
  `INVOICING_LIVE` előfeltétele viszont pont az a lista** — a defektus akkor
  kapcsolna be, amikor a kapu kinyílik.

  A törzs mostantól viszi a hivatkozást és a kulcsot, **és a bizonytalan
  kimenetelű sztornót nem küldjük el másodszor**: `storno_outcome_unknown`
  kóddal `failed`, ember kell hozzá. „Nem tudom megmondani" és „nem történt
  semmi" két különböző válasz — egy visszafordíthatatlan okiratnál a
  másodiknak hinni nem opció.

A SHOULD-okból:

- **S11** — az újrapróbáláson az `openCorrection()` nem fut le, tehát a kérés
  alakját a SOR fajtájának kell eldöntenie, nem egy friss számításnak.
  Különben egy régi `correction` sorra sztornó menne ki `fiscal:correction:…`
  kulccsal
- **S12** — kézzel kiadott sztornó + teljes helyesbítő: az egyediségi index
  elkapta volna, de nyers `QueryException`-ként, aminek a jobhoz csak az
  OSZTÁLYNEVE jut el. Most beszédes elutasítás
- **S14** — a null driveren minden számla nem-fiskális, tehát **minden**
  helyesbítő a „nincs mit korrigálni" ágon fut: a sor `pending`, `attempts=0`
  maradt volna, amit semmi nem visz tovább. A meg nem építhető kérés mostantól
  lezárja a sort. *(Az első javításom a kérést a sor megnyitása ELÉ vitte —
  ami viszont kivette az igénylés állapot-ellenőrzését a párhuzamos út alól.
  A `try/catch` a jobb: nem mozdít semmit, amit nem kell.)*
- **S13** — és egy kérdés, amit nem én oldok meg: a helyesbítő ÁFÁ-ja
  szándékosan nem kulcsból származik, hanem a maradékból arányosítva. **A
  szolgáltató ezt semmilyen `afakulcs`-ból nem tudja előállítani** — a
  bevallás a bizonylatokból, a könyvelés a ledgerből áll össze, és a kettő
  részleges helyesbítőnként eltérhet. A #62 hordozza
- **S15/N9/N10** — a határőr regexe `DB::table(` és `join(` alakot is lát, a
  doksija pedig kimondja, hogy a MÁSODIK olvasót méri (nem a tulajdonlást), és
  hogy az `app/Console` kizárása szándékos

Öt ültetett defekt, mind piros. `make check`: 2666 passed, 55 736 assertions.

### A NEGYEDIK kör — a javításom szemetet cserélt VESZTESÉGRE

- **B4 — a `request_not_buildable` VÉGLEG lezárt egy helyesbítőt egy ÁTMENETI
  előfeltétel miatt.** Az S14-re adott javításom `failed`-re állította a sort,
  ami visszafordíthatatlan: a `perform()` minden nem-`pending` állapotra korán
  kilép, és **semmi nem visz egy fiskális bizonylatot vissza `pending`-be**.

  És az előfeltétel — „legyen kiállított, fiskális számla" — nem állandó
  tulajdonság, hanem **állapot, amibe a számla időben ér bele**. Egy egyetlen
  időtúllépést elkapott számla `pending`, hatvan másodperces visszalépéssel; az
  abban az ablakban érkező helyesbítő örökre lezáródott volna, **egy perccel az
  előtt, hogy a számla kiáll**. Marad egy ledger-tétel, ami visszavette az
  ÁFÁ-t, okirat nélkül, tartósan — pontosan az az alak, aminek a
  megszüntetéséért ez a packet készült. A két job ráadásul **ugyanazon a soron
  fut, négy munkással**, tehát a sorrend nincs garantálva.

  *Amit a javításom valójában cserélt:* egy `pending`, `attempts=0` szemetet —
  ami csúnya, de a job nyolcszor visszajön, és a visszalépés pont az az ablak,
  amiben a számla kiáll — egy **első kísérleten végleges** lezárásra.

  Most a kimaradás-ág alakját veszi fel: a kísérlet elég, a hiba a
  `fiscal_document_attempts`-be kerül (az a tábla, amivel egy adóvita
  megválaszolható), és a sor a rendes plafonig újrapróbálható. Új teszt
  játssza végig a versenyt.

- **S17 — a kör KÉT új utat csinált a `failed`-be, és nullát kifelé.** A
  `retryOrRefuse()` saját üzenete azt ígéri, hogy „ember veszi kézbe" — és nem
  volt mivel. Lett `ventpay:reopen-fiscal-document`: kötelező indok és
  kimondott név, auditba írva, a kiállított bizonylatot elutasítva, és a
  **kísérletszámláló megtartásával** — hogy hányszor kérdeztük meg a
  szolgáltatót, az tény a bizonylatról, nem érdem. Az `InvoicerRejected` fix
  üzenete pedig hazudott erre a kódra („asking again unchanged would be
  refused again"), miközben a szolgáltató nem utasított el semmit: saját
  üzenetet kapott.

- **S18 — a sztornó törzse többet vitt, mint amennyi kellett.** A javításhoz
  két elem kell; én az `eszamla`-t és a `szamlaLetoltes`-t is bemásoltam a
  számla törzséből. Ezek a végpontok sémavalidáltak, **egy ismeretlen elem
  elutasítás**, és az elutasítást soha nem próbáljuk újra — a „javítás" tehát
  elronthatta volna azt, ami eddig működött. Vissza a minimumra, és a #3 most
  **név szerint** sorolja fel, mit kell ellenőrizni.

- **S19/S20** — a kérés alakja mindkét ágon a SOR fajtájából jön; a
  build-bukás kísérlet-sort ír, és a frissítése állapotra van védve.

Négy ültetett defekt piros, egy **szándékosan túléli**: az első kísérleten a
fajta újraszámolása ma nem különböztethető meg — mindkét bemenet
megváltoztathatatlan —, és ez a kommentben ki van mondva, nem lefedettségnek
álcázva.

`make check`: 2670 passed, 55 673 assertions.

### Az ÖTÖDIK kör — a parancs sikert írt ki, és nem történt semmi

- **B5 — a `reopen()` a SORT mozdította, a MUNKÁT nem.** A parancs azt írta ki,
  hogy „a következő kiállítási futás megkérdezi a szolgáltatót" — **nincs ilyen
  futás.** A két jobot egy-egy outbox-hallgató indítja, és azok az események
  nem tüzelnek újra; ütemezett feladat sincs rájuk. Az operátor elvégezte volna
  azt az ellenőrzést, amit a parancs megkövetel, **sikert kap**, és a bizonylat
  áll, amíg valaki fel nem fedezi, hogy nem történt semmi.

  *Külön súlyos, és a reviewer ezt mondta ki:* **az előző kör blokkolóját
  ennek a parancsnak a LÉTEZÉSÉRE hivatkozva zártuk le.** Egy fiskális
  helyreállítási úton a hamis sikerüzenet rosszabb a hiányánál — az elsőre
  senki nem néz rá többet.

- **S21** — a build-elutasítás kísérlet-sort írt az IGÉNYLÉS ELŐTT. Ez volt az
  osztályban az egyetlen ilyen hely, és a `fiscal_document_attempts` egyedi a
  (bizonylat, kísérletszám) páron: két munkás ugyanazon a `pending` soron
  mindkettő N-et számol, a vesztő **a `catch`-en BELÜL** kap unique
  violationt, ami felváltja az eredeti hibát. Pontosan az a nyers
  `QueryException`, amit két körrel korábban kivettem. Most előbb az
  igénylés, aztán a nyom
- **S22** — és egy adatvédelmi: a `catch` bármilyen kivétel üzenetét a
  `fiscal_document_attempts`-be írta, ami **nyolc évig áll**. Egy
  `QueryException` üzenete a teljes SQL a behelyettesített kötésekkel — egy
  vevő nevével. A fájl kétszer mondja ki, hogy ez nem mehet oda. Mostantól
  csak a SZÁNDÉKOS elutasítás szavai maradnak meg (új típus:
  `RequestNotBuildable`), minden más az osztálynevére csökken — a kettőt
  ugyanis csak típus választja el, a `QueryException` maga is
  `RuntimeException`
- **S23** — a `pending` soron a `reopen()` némán tért vissza: egy ember
  lefuttatott egy szándékos parancsot indokkal és névvel, és **nyom nem
  keletkezett**. Most az is auditba kerül, `was: pending`-gel
- **S24** — és egy teszt, ami egy fájlátrendezés közben kiesett: az, ami a
  kérés alakjának MÉRHETŐ ágát fedte. Visszatéve

Négy ültetett defekt piros; az S22 mindkét iránya (üzenet mindig / osztály
mindig) külön mérve. `make check`: 2676 passed, 55 688 assertions.

### A HATODIK kör — a visszanyitás pont arra nem működött, amiért megépült

- **B6 — a `reopen()` a `storno_outcome_unknown`-t nem tudta feloldani.** Az
  elutasítás üzenete szó szerint előírja az eljárást: *nézd meg a
  szolgáltatónál, hogy van-e sztornó, aztán nyisd vissza*. Aki követte,
  **hurokba futott**: a visszanyitás szándékosan megtartja az `attempts`-et,
  tehát a visszanyitott kísérlet mindig legalább a második, mindig a
  visszakérdezés ágára megy, mindig nem talál semmit — pontosan azt, amit az
  operátor épp megállapított —, és ugyanazzal a kóddal utasít el újra. Az
  egyetlen kimenet a plafon volt, ami nem feloldás, csak másik zsákutca.

  **A fogalmi hiba, amit a reviewer kimondott:** a `fiscal_documents.attempts`
  egy **újrapróbálkozási keret**, nem történet. A történet a
  `fiscal_document_attempts`, soronként, digesttel, nyolc évig. A kettő
  összekeverése tette a visszanyitást használhatatlanná.

  Amit az ember hozzáad, az egy **tény, amit a rendszer nem tudott megszerezni
  magának** — „megnéztem, a szolgáltatónál nincs semmi" —, és annak saját
  helye lett (`outcome_established_at`). **Egyetlen küldésre szól:** az
  igénylés elhasználja, mert miután egyszer kérdeztünk, az állapot megint
  ismeretlen. Egy állandó engedély sztornót újraküldeni pont az, amit ez az
  egész út megtiltani hivatott.

- **S25** — a proforma/nyugta-ág az AUDIT és az ÁLLAPOTÍRÁS UTÁN utasított el,
  tranzakció nélkül: az operátor hibát látott volna egy félig megtörtént
  művelet után. Az osztály a saját szabályát mondja ki máshol — *built before
  the claim, because building it can refuse* —, és most itt is követi
- **N21** — a szerződések `InvalidArgumentException`-e visszakerült a megtartott
  üzenetek közé: azok azonosítót és egy mondatot hordoznak, nem személyes
  adatot, és ez a leggyakoribb valódi ok

Négy ültetett defekt, mind piros. `make check`: 2678 passed, 55 719
assertions.

### A HETEDIK kör — tiszta, és amit a hét kör összességében mond

A reviewer verdiktje: *„nem találtam olyat, ami megállítaná"*, és a záró
képében végigment a PR egész biztonsági felületén — kripto (nincs), pénz (az
előjel pontosan egyszer fordul, DB-szintű pozitivitás-kényszerrel a
forráson), bérlői izoláció (a kompozit FK az, ami a bérlők közti hivatkozást
lehetetlenné teszi), PII és megőrzés (a nyolcéves nyom már csak szándékos
elutasítások szövegét tartja), audit és idempotencia.

**Hét kör, hat blokkoló, és ötöt közülük a SAJÁT előző javításom széle
termelt.** A reviewer zárómondata ezt így fogalmazta meg: *„nem a munka
minősége, hanem annak a jele, hogy egy visszafordíthatatlan okiratot kezelő
út minden javítása új élt csinál."*

Ez a packet tanulsága, és általánosabb, mint az M6.3-é. Ott azt tanultuk meg,
hogy egy új fogalom ott van kész, ahol a régit olvassák. Itt azt, hogy **egy
visszafordíthatatlan művelet körül minden javítás egy új, meg nem vizsgált
állapotot hoz létre** — mert a javítás maga is állapotot ír. A fiskális út
tele van ilyennel: megszámozott, NAV felé bejelentett okiratok, amiknek
nincs visszavonásuk, csak ellentételezésük.

*Amit legközelebb máshogy csinálok:* egy ilyen úton nem a javítást írom meg
először, hanem felsorolom, hány állapotot ismer a rendszer utána — és
melyikből hova lehet eljutni. A hat blokkolóból négy egy hiányzó él volt egy
állapotgráfban, amit senki nem rajzolt le.

A merge-höz nem tartozó, de az `INVOICING_LIVE` billentéséhez igen: a #3
(elemnevek, a not-found kódok kitöltése), a #51, a #62 (c) (melyik ÁFA-szám
nyer) és a #1 köztes állapota.

*És egy ismerős buktató: a két új teszt önmagában zöld volt, a teljes
készletben piros — `created_at` szerint kerestem „a legutóbbi" kísérletet,
miközben az óra áll. Ugyanaz a lecke, amit az outbox-eseményeknél már
megtanultam, más táblán.*

---

## M6.3c packet — a Számlázz.hu SÉMÁJA, olvasva (2026-09-21)

Ág: `feat/m6-szamlazz-schema`. Tulajdonosi utasítás: *„3 és 51: nézd meg a
számlázz.hu api dokumentációját hozzá · 62: a bevallás a bizonylatokból · 1:
ezt orvosold ahogy a legjobbnak látod."*

### #3 — és amit az olvasás talált, az nem részlet volt

A közzétett XSD szerint **a korábbi törzs minden számlát elutasított volna**:

- `<szamlaIdempotenciaKulcs>` néven **nincs elem a sémában**. Kitaláltuk. A
  külső azonosító `szamlaKulsoAzon`, a `beallitasok`-ban — amit a
  dokumentáció úgy ír le, hogy *a külső rendszer ezzel tudja később
  megkeresni a bizonylatot*, vagyis pontosan az, amire a kimaradás utáni
  visszakérdezésnek kell
- a tétel bruttója **`bruttoErtek`**, nem `brutto`
- és **hiányzott tizenegy kötelező elem**: a vevő irányítószáma, települése,
  utcája; a fizetési határidő, a fizetési mód, a bizonylat nyelve; a tétel
  mennyisége, egysége, nettója, ÁFÁ-ja és kulcsa

A sztornó saját sémája (`xmlszamlast`) pedig **nem ismer `rendelesSzam`-ot** —
`szamlaKulsoAzon` van benne —, viszont az `eszamla` és a `szamlaLetoltes`
**kötelező**: azt a kettőt az előző packet ötödik köre vette ki, jó
okfejtéssel a rossz tényeken.

*Ezek az endpointok XSD-validáltak, és egy elutasítást soha nem próbálunk
újra.* Vagyis minden számla véglegesen elhasalt volna, abban a pillanatban,
amikor az `INVOICING_LIVE` billen — és semmi nem tudott volna előre szólni.
**A kapu jogosan létezett, és jogosan olvasással dőlt el, nem találgatással.**

Mindhárom törzs újraírva, séma szerinti **elemsorrendben** (egy XSD sequence
rendezett). A `proforma` **kikerült a képességlistából**, mert a kérője nem
hordoz címet és adóbontást — a lista és a metódus együtt mozog.

Ehhez két új szerződés-olvasás kellett, mert az adat megvolt és nem volt
elérhető: `Customers::billingAddress()` és `TaxDeterminations::forDocument()`.
A rátát **nem** az összegekből vezetjük le: az arányszám-osztás egy döntést
helyettesítene, és a nulla kulcsra nincs is válasza — egy fordított adózású és
egy valóban nulla kulcsos teljesítés osztással ugyanaz, papíron két különböző
állítás.

### #62 (c) — a tulajdonos döntött, és kiderült, hogy nincs is ütközés

A bevallás a bizonylatokból áll össze. A dokumentáció viszont kimondja:
*„Számlázz.hu does not calculate amounts from item data, so all amounts shown
on the invoice must be provided explicitly."*

A szolgáltató tehát **semmit nem számol**: a `nettoErtek`, az `afaErtek` és a
`bruttoErtek` mind kötelező elem. A largest-remainder módszerrel arányosított
adó — amit semmilyen kulcs nem adna vissza — egyszerűen az, amit elküldünk. A
papír és a főkönyv **konstrukció szerint** egyezik. Az aggály valós volt, a
válasz jobb, mint amire számítottunk.

### #1 — a köztes állapot, orvosolva

A nettó kivezetés a követelésen hagyja a vissza nem fordított ÁFÁ-t, és semmi
nem mutatta meg, MELYIK bizonylatokon: nincs korosítási riport, a
rekonciliáció a bankszámlát nézi, és a parancs bizonylat-azonosítót kért.
**A visszafordítás arra várt, hogy valakinek eszébe jusson.**

A `ventpay:reverse-vat` bizonylat nélkül mostantól kilistázza a várakozókat,
**legrégebbivel kezdve** — annak zárul először az ablaka —, a még álló adóval
és a leírás dátumával. A nulla ÁFÁ-s és a már visszafordított bizonylatok nem
kerülnek rá: egy sor, ami soha nem ürül ki, nem lista.

*Ami nincs kilistázva, az nincs megcsinálva.*

### A második review-kör — és a packet szabálya

A reviewer **letöltötte az XSD-ket és `xmllint`-tel mért**. Én elolvastam
őket. A kettő nem ugyanaz, és a különbség négy blokkoló volt:

- **a névtér.** Mind a négy gyökér `targetNamespace`-szel és
  `elementFormDefault="qualified"`-del van deklarálva, **három különböző**
  névtérrel. Az elemneveket helyesen írtam át, a törzsek mégis egyetlen
  sémának sem feleltek meg
- **a két lekérdező gyökér LAPOS.** Az `xmlszamlaxml` és az `xmlszamlapdf`
  nem ismer `beallitasok`-at és `fejlec`-et; a megosztott törzs mindkettőbe
  becsomagolta őket. Az utóbbi ráadásul kötelező `valaszVerzio`-t kér — a
  PDF-archiválás tartósan bukott volna, a nyolcéves megőrzés mögött okirat
  nélkül
- **a belső enum-címke a bizonylatra ment.** A `TaxTreatment::reference()`
  szövege („reverse charge") a vevőnek kiküldött, NAV felé bejelentett
  okiraton jelent volna meg jogszabályhely helyett
- **a tört százalék némán csonkult.** Írország 13,5%-ából `intdiv`-vel „13"
  lett — egy olyan bizonylaton, aminek az ÁFA-összege 13,5%. És mivel a
  szolgáltató semmit nem számol, mindkettőt kiállította volna: **önmagával
  ellentmondó, adóhatóságnak beküldött okirat**

Ezért került a négy XSD **fixtúraként a repóba**, és ezért validál egy
szerződéses teszt igaziból, `xmllint`-tel. *Egy séma elolvasása nem ugyanaz,
mint a séma szerint mérni.*

A harmadik kör ugyanezt hozta vissza még egyszer, kisebb tétellel: a
**sztornó visszakérdezése** a `rendelesSzam`-ra keresett, amit az `xmlszamlast`
törzse nem is tud kitölteni. A lekérdezés érvényes, elmegy, és **mindig** üres
kézzel jön vissza — az „üres" pedig azt jelenti: nem történt meg. A lenti
elutasítás elkapta, de minden időtúllépéses sztornót elkapott, azt is, amit a
szolgáltatótól egy kérdéssel meg lehetett volna tudni. Két név, két mező:
`findByExternalKey()`.

**A packet szabálya: ami validálható, azt validálni kell, nem elolvasni.** Egy
kontraktus, amihez a másik fél gépi leírást ad — XSD, JSON Schema, OpenAPI —,
attól a pillanattól nem értelmezés kérdése. Az olvasás négyszer siklott át
azon, amit egy `xmllint` másodpercek alatt megmond.

### A negyedik kör: a séma nem az egész kontraktus

És a szabálynak van egy folytatása, amit a következő kör tanított meg. **A négy
XSD a KÉRÉS TÖRZSÉT írja le. A kontraktus ennél nagyobb**, és ami kimaradt
belőle, az súlyosabb volt mindennél, amit a sémák megfogtak:

- **a burok.** Az Agent API a művelet fajtáját a multipart MEZŐ NEVÉBŐL olvassa
  ki, nem a gyökérelemből. Mind a négy tökéletesen érvényes törzs a
  számlakészítő mezőn ment volna ki — a sztornó `xmlszamla`-ként validálódik,
  elutasítás, és egy elutasítást soha nem próbálunk újra
- **a válasz.** `valaszVerzio` nélkül a válasz TÖRZSE a PDF bájtsor, a
  számlaszám HTTP fejlécben. Az adapter XML-t olvas: **minden egyes számla**
  „olvashatatlan válasz" lett volna, vagyis kimaradás, nyolc újrapróbálás,
  `abandoned` — miközben a szolgáltatónál valódi, sorszámozott, NAV felé
  bejelentett számla áll, amiről a rendszer nem tud
- **a lekérdezés válasza egy MÁSIK dokumentum.** Találatra `<szamla>` jön,
  nem `xmlszamlavalasz`. A visszakérdezés így soha nem tudott „megtaláltam"-ot
  mondani — jó irányban tévedett, de a védelem, ami miatt az egész létezik,
  tétlen volt

Ugyanaz az alakzat, egy szinttel feljebb: **a séma megválaszolta, hogy MI megy
ki, és nem azt, hogy HOGYAN és mi jön vissza.** A válaszoldalnak ma sincs
fixtúrája a repóban — a #3 (xi) ezt viszi tovább.

És egy nyereség, ami nem javítás: a lekérdező dokumentáció kimondja a
„nincs ilyen bizonylat" kódját — **`7`** —, amire a `SZAMLAZZ_NOT_FOUND_CODES`
három packeten át üresen várt. *Üresen hagyva egyetlen időtúllépés a bizonylat
mind a nyolc kísérletét egy lekérdezésre égette volna el, ami soha nem tud
feloldódni.* A kapu nyitva marad a sandbox-megerősítésig; az nem marad nyitva,
hogy senki nem tudja az értéket.

### Mérés

Tizenhét ültetett defekt, mind piros — hat az első körből, négy a harmadikból
(a nyelv-értékkészlet, a sztornó keresési neve, a leírás pillanatának egyszeri
mozdulása, és a státuszához kötöttsége), hét a negyedikből (a művelet
mezőneve, a válaszverzió, a hibafejléc, a lekérdezés válaszalakja, a
vezérlőkarakterek, a szintetikus hibakód, és a migráció sorrendje éles adaton).
Az ötödik körből még öt (a sztornó fajtájának ellenőrzése, a meg nem nevezett
fajta, a 152-es kód feloldása, és az escapelés két fele: az `ENT_SUBSTITUTE`
és a bájtszintű szűrés). `make check`: 2720 passed, 55 880 assertions.

### Az ötödik kör: a kérdés, ami a legrosszabb választ adhatta

A jóváhagyó kör egy olyan rést nevezett meg, amit a sémából nem lehetett
kiolvasni, csak egy éles fiókon mért viselkedésleírásból: **a lekérdezés a
legfrissebb dokumentumot adja vissza, ami az azonosítót hordozza** — és
ugyanaz az azonosító ott lehet a számlán ÉS az érvénytelenítésén. Ha a számla
maga válaszol arra, hogy „megtörtént-e a sztornó", akkor a szolgáltatónál a
számla ÉLVE marad, miközben a ledger és a jóváírás azt mondja, hogy
érvénytelenítettük — **és soha semmi nem mond ellent hangosan.** A
visszakérdezés ezért mostantól csak akkor fogad el választ, ha az kimondja,
hogy érvénytelenítés (`alap/tipus = SS`); a hallgatás nem megerősítés, és a
szigorú olvasat ára az, hogy ilyenkor egy ember megy el megnézni — pontosan
úgy, ahogy a visszakérdezés előtt is tette.

Ugyanez a forrás cáfolt egy mondatot, ami három packeten át a kódban állt:
**a `szamlaKulsoAzon` nem idempotencia-kulcs a szolgáltatónál** — két
bizonylat viselheti ugyanazt, figyelmeztetés nélkül. A kulcs nem azt csinálja,
hogy a szolgáltató visszautasítja a duplikátumot; azt csinálja, hogy a
KÉRDÉS ugyanaz marad két kísérlet között. A védelem a válasz, nem a kulcs. A
szolgáltató saját duplikátum-őre a rendelésszám, és a hozzá tartozó `152`-es
elutasítás az EGYETLEN, ami azt jelenti, hogy a kérés SIKERÜLT — az adapter
mostantól visszakérdezéssel oldja fel, nem végleges bukással.

*Egy komment, ami erősebb garanciát állít, mint ami áll mögötte, rosszabb,
mint ha nem állna ott semmi: a következő olvasó rá fog támaszkodni.*

Egy teszt külön nevet érdemel: a `MigrationsRunOnADatabaseThatHasDataTest`
visszagördül egy lépést, betesz EGY leírt követelést, és újra előre migrál. A
`written_off_at` migrációja azért volt zöld, mert a tesztadatbázis üres —
éles adaton a saját backfilljét utasította vissza a fagyasztó trigger. *Egy
migrációnak nem az üres adatbázison kell működnie.*

**Amit a #3 nyitva hagy, és emberi döntés:** a fizetési mód szövege, a
fizetési határidő napszáma és a bizonylat nyelve konfigurációban áll,
alapértelmezéssel; a `megnevezes` hosszkorlátja tipp; a not-found kódok
listája üres; és **devizás bizonylat nem állítható ki**, mert az árfolyam
float lenne és a bizonylat nem hordozza az `fx_rate_id`-t.

### BACKLOG az M6.3b-ből — a karbantartó parancsok modulhatárt olvasnak

A `ModulesOnlyTouchTheirOwnTablesTest` szándékosan csak az `app/Modules`-t
nézi. Az `app/Console` alatt viszont a `ventpay:prune-kernel` **hét modul
tábláját** olvassa nyersen (`billing_runs`, `dunning_processes`,
`subscription_events`, `reconciliation_items`, `entitlement_snapshots`,
`usage_records`, `webhook_deliveries`), és a tax/gateway parancsok is
hasonlóan.

Hogy ez modulhatár-sértés-e, **döntés**: egy karbantartó parancs üzemeltetési
eszköz, nem üzleti logika. De a hallgatás most kimondott kizárás a teszt
doksijában, nem a bejárás mellékhatása — és ez a sor azért van, hogy a döntés
egyszer megszülessen.

### BACKLOG az M6.3-ból — a készlet SORRENDFÜGGŐ

A harmadik review-kör mellékes megfigyelése, és nem ehhez a packethez köthető:
`pest tests/Feature/Dunning tests/Feature/Billing` sorrendben **209 teszt bukik**
(`tenants_slug_unique`, „alpha already exists”), a bukások közvetlenül a
`BillingRunPerformanceTest` (tízezer előfizetés, ~104 s) után indulnak.
Önmagában mindkét könyvtár zöld, és a CI mai sorrendjében is zöld.

Nincs megvizsgálva. Ha a CI valaha átrendezi a futást, ez egy napot el fog
vinni — és a hibakép („egy másik teszt bérlője már létezik”) nem fogja
megmondani, hogy a tranzakció-kezelés hol szakadt el.

## M6.3 packet — A helyesbítő ága, és ami nem fordul vissza magától (2026-09-20)

Ág: `feat/m6-credit-note-ledger`. HUMAN-QUEUE #55 és #1/b, tulajdonosi
döntések 2026-09-19.

**Két tétel, egy ok.** Mindkettő ugyanarról szól: az ÁFA és a bevétel útja
visszafelé. Egy helyesbítőnél az adóalap is visszamegy; egy behajthatatlan
követelésnél NEM megy vissza magától. A két esetet eddig ugyanaz a
gondolkodásmód kezelte, és az egyik rossz volt.

### #55 — a kibocsátó, aminek a hiánya NULLA volt

A `billing_document.credited` leképzése az M4.1 óta a konfigurációban állt, és
soha nem sült el. A `finalized`, a `paid`, a `voided` és az `uncollectible`
mind ki van bocsátva — a `credited` az egyetlen, ami nem volt. **A bevétel
tehát bement és nem jött ki:** a 4100 és a 2100 minden valaha kiállított
helyesbítő összegével túl lett volna, és a `payment.refunded` leképzése egy
olyan 2400-as kötelezettséget terhelt volna, amit semmi nem hozott létre.

A `LedgerMappingsHaveProducersTest` mondta ki elsőként, és ez a packet az, ami
leveszi a halasztási listáról.

**Amit a gyártónak el kellett találnia:**

- **az ADÓ ARÁNYOSÍTÁSA a MARADÉKBÓL.** Egy részleges helyesbítő adótartalmát
  nem szabad adókulcsból újraszámolni: az a tizenegyedik tiltás felé vezet, és
  rossz is, mert a bizonylat adója a véglegesítéskor FAGYOTT. Az arányosítás a
  bizonylat saját befagyott számaiból megy, a platform largest-remainder
  allokátorával — és nem az eredetiből, hanem abból, ami MÉG nincs
  helyesbítve. Így a részek bitre kiadják az egészet, bárhogy vágják fel a
  bizonylatot; két független kerekítés az eredetihez képest eltévedne
- **a KÉT ELLENSZÁMLA.** Ami ki van fizetve, azt vissza kell adni (2400); ami
  nincs, az egyszerűen megszűnik követelésnek lenni (1200). A kettő összege a
  helyesbítő összege — és a mapper mérlegellenőrzése ezt ingyen megméri
- **az ÖSSZEG-HATÁR**, több lépésen át is: többet helyesbíteni, mint amennyi a
  bizonylaton áll, negatív követelést csinálna

### #1/b — a leírás a BRUTTÓT viszi, és az ÁFA külön eseményben fordul vissza

A `uncollectible` leképzéséből kikerült a `2100 tartozik` sor. Az Áfa tv.
77. § (7) szerint a fizetendő adó csökkentése feltételekhez kötött, és azokat
nem egy dunning-futás állapítja meg.

**Amit a döntés mondata nem mond ki, és a kiegyenlítettség eldönt:** ha a
`2100 tartozik` sor kimarad és a követelés egészében megszűnik, akkor a
veszteség a BRUTTÓ. A vevő az adót sem fogja megfizetni, nekünk viszont be kell
fizetnünk. Ez az egyetlen kiegyenlített olvasata a döntésnek, és számvitelileg
is ez a helyes — a behajthatatlan követelés leírása a bruttó összegen történik.
**Ha a tulajdonos vagy a könyvelő mást gondolt, ez az a sor, amit vissza kell
írni.**

A visszafordítás új esemény (`billing_document.vat_reversed`,
`2100 tartozik / 5300 követel`), kibocsátója a `ventpay:reverse-vat` parancs:
kötelező indokkal, auditba írva, bizonylatonként egyszer. Ugyanaz az érv, mint
a #33 zárás-visszanyitásánál — *egy adójogi lépés, amiről csak egy `psql`
history tud, ugyanaz a hiba, mint egy automatikus lépés, amiről senki nem
döntött: a nyom hiánya.*

**A 10-es aranyminta változott**, és ez a tizennegyedik tiltás esete: külön
commit, kimondott indoklás a fixture `source` mezőjében és a fixture-README-ben,
és a változás oka egy megváltozott ÜZLETI SZABÁLY, nem a kód. Új forgatókönyv:
`14-vat-reversed.json`.

### Amit a packet MELLÉKESEN talált — a fagyasztó trigger tiltólista volt

A `billing_documents` fagyasztó triggere a FAGYOTT oszlopokat sorolta fel.
Tehát **minden azóta hozzáadott oszlop némán mozgathatóvá vált** egy kiállított
bizonylaton — és a következő migráció oszlopa is az lett volna.

Ugyanaz a hibaosztály, amit az M6.2 review-ja talált egy adatvédelmi őrben:
ott egy ÁTNEVEZÉS sétált el a tiltólista mellett, itt egy HOZZÁADÁS. A trigger
mostantól ENGEDÉLYEZŐ lista (`to_jsonb(new) - movable`), és egy szerződéses
teszt a SÉMÁBÓL olvassa ki, mely oszlopokra kell a triggernek megszólalnia —
nem egy listát ismétel meg, tehát egy jövőbeli oszlop automatikusan mérve van.

*A tiltólista kétszer volt rossz válasz két hét alatt, két egymástól független
helyen. Ez már nem véletlen: alapértelmezésben engedélyező listát írunk.*

### Az M6.3 mérése

A mutációs futás nyolc defektet ültetett; hét azonnal elbukott, egy TÚLÉLT:
az ÁFA-visszafordítás alkalmazásszintű „már megtörtént" ellenőrzését egyedül
kivéve minden zöld maradt, mert a feltételes `UPDATE` és mögötte a trigger
ugyanazt fogja meg. Nem kártékony — rétegzett védelem —, de kimondva: az a sor
az OLVASHATÓ ELUTASÍTÁS, nem az őr. A komment ezt most megmondja.

### Az M6.3 review-ja — három blokkoló, és MIND a `credit()`-en KÍVÜL

A második reviewer verdiktje: *„a hiba nem a `credit()`-en BELÜL van, hanem a
`credit()` KÖRÜL."* És igaza lett. Az arányosítás, a felosztás, a határ, a
konkurencia, a trigger — mind kiállta a mérést. Amit egyikünk sem nézett meg:
hogy a bizonylaton MEGJELENT egy új futó összeg, amiről **rajta kívül senki nem
tudott**.

- **B1 — leírt bizonylat helyesbíthető volt.** A `credit()` a `draft`-ot és a
  `void`-ot utasította el, az `uncollectible`-t nem. Egy leírt bizonylat teljes
  bruttója már kikerült a követelésből; a helyesbítő másodszor vezette volna ki,
  az ÁFA-visszafordítással együtt pedig **másodszor csökkentette volna a
  fizetendő adót.** Megint tiltólista, ahol engedélyező kellett — ugyanabban a
  packetben, amelyik a triggert épp tiltólistáról engedélyezőre írta át
- **B2 — a leírás és a visszafordítás nem tudott a helyesbítésről.** Részlegesen
  helyesbített bizonylatot leírva a TELJES eredeti bruttó ment ráfordításba, a
  visszafordítás pedig a TELJES adót vitte. „Vevő reklamál, kap egy részleges
  helyesbítőt, a maradékot sosem fizeti ki, a dunning leírja" — a helyesbítő
  legtipikusabb élete
- **B3 — és a behajtás sem.** A `DocumentRef` nem hordozta a helyesbített
  összeget, tehát a `Payments` nem is tudhatta: egy 5000-es helyesbítő után a
  következő terhelés a teljes eredeti összeget vette volna le. Nem könyvelési
  kérdés — **vevőpénz**

**A közös gyökér egy mondatban:** bevezettem egy futó összeget, és nem néztem
végig, ki olvassa a mellette lévő oszlopot. A javítás ezért nem három folt: a
`DocumentRef` most maga mondja meg, mi a KINTLÉVŐSÉG, és mindhárom hívó azt
kérdezi. *Egy új oszlop nem az oszlop helyén van kész, hanem ott, ahol a régit
olvassák.*

Amit a reviewer ezen felül talált, és ami szintén javult:

- **a `credit()`-nek nem volt PRODUKCIÓS HÍVÓJA** — csak a saját tesztje. A
  leképzés levétele a halasztási listáról így ugyanaz a hibaosztály lett volna,
  amiért a lista létezik, egy réteggel feljebb: *a teszt abbahagyja a szólást, a
  bevétel meg ugyanúgy bemegy és nem jön ki.* Lett parancs
  (`ventpay:credit-document`)
- **a harmadik tiltás** — a `credit()` idempotencia-kulcs nélkül írt állapotot.
  Ebből lett a `billing_document_credits` tábla: a helyesbítő mostantól SOR, nem
  növekmény, és a kulcs egyedi indexe a tábla dolga
- **hiányzott az az aranyminta**, ami a helyesbítőt és a leírást EGY bizonylaton
  vezeti végig — pontosan ott, ahol a két blokkoló lakott.
  `15-credit-then-write-off.json`
- **a #1/b nem lett volna szabad, hogy lezártnak látsszon.** A tulajdonos
  mondatának van másik kiegyenlített olvasata is, csak más a KÖZTES állapota. A
  kapu sora most kimondja mindkettőt és a kérdést is
- két új kapu a reviewer nyomán: **#62** (a `credit()` ÁFÁ-t csökkent fiskális
  bizonylat nélkül, amíg a #51 nyitva) és **#63** (a részfizetés felosztása ma
  egy logikai értékből származik)
- a `ventpay:reverse-vat` mostantól `--operator`-t kér: a konzolon az audit
  aktora a rendszer, tehát kimondott név nélkül a nyom azt mondja meg, MIÉRT
  csökkent a fizetendő adó, azt nem, hogy KI döntött így. A mező neve
  `stated_operator`, mert állított és nem hitelesített

A javítás után hat új mutáció, mind piros. `make check`: 2619 passed,
55 494 assertions.

### A MÁSODIK review-kör — és a javítás két ÚJ hibát csinált

A reviewer megerősítette, hogy B1–B3 a főkönyv szintjén zárva van (a hat
mutációmat függetlenül megismételte, plusz kettőt talált, mind piros). **De a
javítás maga is termelt kettőt**, és mindkettő ugyanabból a gyökérből, amiről
egy bekezdéssel feljebb azt írtam, hogy megértettem:

- **B4 — a teljesen helyesbített bizonylatnak nincs végállapota.** A `writeOff()`
  mostantól elutasítja (helyesen: nincs mit ráfordításba vinni), csak épp SEMMI
  MÁS nem zárja le. A helyesbítő szándékosan nem mozdítja a státuszt, tehát
  `open` marad, és a `RunDunning::isSettled()` csak a `paid`/`void`/`uncollectible`
  hármat ismerte. A létra emiatt végigsétált a fokozatokon és **lemondta a vevő
  előfizetését egy olyan számla miatt, amiből nem tartozott semmivel** — miközben
  a leírás óránként elhasalt egy `Log::error`-ral egy bizonylatról, amivel nincs
  baj. A létra mostantól azt kérdezi, amit tényleg ért alatta: *tartozik-e még
  valamivel*
- **B5 — ugyanaz a kulcs más összeggel csendes siker volt.** Az operátor
  elgépeli az összeget, észreveszi, javítja, újraküldi ugyanazt az űrlapot —
  sikert lát, és az ELSŐ, rossz összeg áll. A ház saját szabványa ennek az
  ellenkezője: a `RequireIdempotencyKey` ujjlenyomatot tárol, és ugyanaz a kulcs
  más kéréssel 422. Most a `billing_document_credits` sor összege az ujjlenyomat

**A tanulság, másodszor ugyanabban a packetben:** egy új fogalom nem ott van
kész, ahol bevezettem. A *kintlévőség* bevezetése a `writeOff()`-ban új
ÁLLAPOTOT hozott létre — „kiállított, de nem tartozik semmivel" —, és a
`DocumentStatus` gráfja azt az állapotot nem ismeri. Ez most a **#65**-ös kapu.

Amit a második kör még hozott:

- **S-a**: a `collect()` az élő fizetést a kintlévőség kiszámítása ELŐTT adta
  vissza, tehát egy erős hitelesítésre váró fizetés a helyesbítés utáni napon is
  az eredeti összegen jött volna vissza. Nem csökkentjük némán (az utasítás már
  a szolgáltatónál van) és nem is engedjük át: `payment.exceeds_outstanding`
  riadó és elutasítás
- **S-b**: a `PublishedPayload` tiltólista, és ez most került valamibe — a
  helyesbítő két ellenszámla-összege kiment a fogyasztónak, mert senki nem
  nevezte meg őket. A mellette álló szerződéses teszt sem fogta: **az csak azt
  mérte, hogy minden kimenő eseményhez VAN-E mezőlista, azt soha, hogy a lista
  egy valódi payloaddal egyezik.** A két mező most nevesítve van, a valódi úton
  keletkezett payload mérve — az engedélyező listára átállás viszont `/v1`
  döntés, nem refaktor (#64)
- **S-c**: semmi nem mondta ki, hogy a denormalizált futó összegnek egyeznie kell
  a sorok összegével. *A reviewer szerint ez volt az egyetlen osztály, amit
  egyik mutáció sem fogott.* Most fogja
- a dunning-tesztek fixtúrái **nulla végösszegű bizonylatokon álltak** — egy
  behajtási teszthez amúgy is fikció. Most összegekkel

Hat új mutáció, mind piros. `make check`: 2625 passed, 55 509 assertions.

### A HARMADIK review-kör — a minta harmadszor is tartotta magát

A B4 és a B5 zárva; a reviewer mind a hat mutációmat megismételte. **És a
harmadik javítókör csinálta a harmadik hibát**, megint pont ott, ahol az
előzőt zártam:

- **B6 — a `collect()` új kivétele a behajtási létrában „elromlottunk"-ká vált.**
  RÉSZLEGES helyesbítőnél a kintlévőség pozitív marad, tehát a B4 új kilépője
  nem fog: a folyamat elmegy a terhelésig, ott az úton lévő fizetés miatt
  elutasítás jön, és a `catch (Throwable)` ezt halasztásnak könyveli. Tizenkét
  halasztás, tizenkét azonos riadósor, `deferred_exhausted`, és egy `Log::error`
  arról, hogy javítsuk meg a deploymentet — **szó szerint az a hamis riasztás,
  aminek a megszüntetése a B4 fele volt, egy másik ajtón visszajőve.** A kivétel
  most saját típus (`PaymentExceedsOutstanding`), a létra megkülönbözteti, a
  kísérlet KIHAGYOTT (nem ég el fok, a maradék behajtható marad), és a riadó
  `recordOnce`

És a legfontosabb, amit a reviewer önállóan talált:

- **S-g — az őr a rossz oldalon állt.** Az `exceeds_outstanding` azt az ágat
  őrizte, ahol NEM TÖRTÉNIK SEMMI (egy úton lévő fizetést visszaadunk). A
  `recordSettlement()`-nek három hívója van, és egyik sem nézte a
  kintlévőséget — **ahol a pénz TÉNYLEG leszáll, ott nem volt ellenőrzés.**
  A 3DS-t befejező vevő kifizeti a teljes számlát egy részleges helyesbítő
  után, a követelés negatívba fordul, és nincs visszajáró arra, ami jár neki.
  Most `payment.money_exceeds_outstanding` riadó szól — dönteni nem tudunk
  helyette, észrevenni igen
- **S-h — a B4 javítása feltételes volt.** Az `attempt()` új kilépője csak
  AKTÍV és esedékes folyamatot ér el; egy `awaiting_customer` sor — amibe egy
  `authentication_required` hiba teszi — soha nem záródott le. A létra most
  zárja
- **S-i — a fixtúra-átírásom megfelezte egy őr mérését**, és egy viselkedést
  csendben megváltoztatott: a nulla végösszegű bizonylat (a száz százalékos
  kupon) három helyen „teljesen helyesbítettként" jelent meg, holott soha senki
  nem helyesbítette. Külön ok (`nothing_outstanding`), külön teszt, és egy
  fixtúráktól független teszt a nullás leírásra
- **S-j — az idempotencia-ujjlenyomat deviza-fele mérés nélkül állt**: a
  reviewer kivette, és a teljes `Feature/Billing` zöld maradt
- **S-k — a `PUBLISHED_FIELDS` továbbra sem egyezett a valódi payloaddal.** A
  mezőlisták most a konfigurációban élnek, és a teszt a KULCSHALMAZ egyezését
  méri, nem néhány mező meglétét

**A három kör egy mondatban:** minden javítás új állapotot hozott létre, és
minden alkalommal egy réteggel odébb nem volt senki, aki tudott volna róla.
Harmadszorra a reviewer előre megmondta, hogy keresni fogja — és megtalálta.

Hét új mutáció, **kettő túlélte** és lett belőlük teszt (az S-g rendezési ága
és az S-i megkülönböztetése), majd mind piros. `make check`: 2632 passed,
55 544 assertions. Két új kapu: **#66** (a `paid` webhook végösszege eltérhet a
befolyt pénztől) és a BACKLOG sorrendfüggőség-sora.

### A NEGYEDIK kör — a negyedik hiba a VEVŐN csattant volna

A reviewer előre megmondta, hogy a B6 javításának a szélén fogja keresni, és
ott volt:

- **B7 — a `skipped` kimenet ebben a táblában NEM semleges.** A saját ága
  parkolja a folyamatot a vevőn, **e-mailt küld neki**, és kibocsátja a
  `dunning.customer_action_required` kézbesíthető `/v1` webhookot
  `failure_code: no_payment_method` értékkel. Egy helyesbítő-ütközésnél a vevő
  kártyája tökéletes: **azt üzentük volna neki, hogy javítsa meg azt, amivel
  semmi baj**, és egy hamis hibakódot vittünk volna át a bizalmi határon, ahol
  egy fogyasztó app képernyőt épít belőle. Lett saját kimenet: `conflicted`

**És amit a `conflicted` ezen felül megjavít (S-m):** a `skipped` parkolása
után **semmi nem élesztette volna újra** a folyamatot — az `awaiting_customer`
→ `active` átmenetet kizárólag egy új `payment.failed` váltja ki, egy fizetés
lemondása pedig nem ad ilyet. A még fennálló VALÓDI tartozást tehát soha többé
nem kértük volna. A `conflicted` aktívan hagyja, ütemezett újrapróbálással és
korláttal — saját okkal (`conflict_unresolved`, nem `deferred_exhausted`).

A többi ebből a körből:

- **S-l — a riadó a SZABÁLYOS eseten is elsült volna.** A `recordSettlement()`
  saját doc-blockja mondja ki, hogy a kétszeri belépés a normális eset; egy
  utólagos, teljesen rendes részleges visszatérítés után a visszajátszott
  szolgáltatói értesítés riadót adott volna. *Egy `alarms` sor, ami minden
  részlegesen visszatérített vevőnél elsül, három hónap alatt megtanítja az
  üzemeltetést, hogy ne nézze meg.* Az ellenőrzés most a tranzakción BELÜL van
  (S-p), és csak ott, ahol a pénz TÉNYLEG leszáll
- **S-n — mérhető lekérdezés-regresszió**: a létra minden passzban minden
  LEZÁRT folyamatra is meghívta a lezárást, két üres lekérdezéssel. Ötezer
  történelmi folyamatnál tízezer felesleges lekérdezés óránként
- **N-i — a tipizált kivétel HTTP-n 500 lett volna.** Ironikusan ugyanaz a
  hibaosztály, egy réteggel feljebb: „ember kell ide" → „elromlottunk". Most 409

**És egy tanulság a tesztjeimről.** Két mutáció túlélt, mert *a mért kódsor le
sem futott*: a riadó egyszeri voltát és a szabályos visszatérítés csendjét a
`payDocument()`-tel mértem, miközben a `recordSettlement()` ismételt belépése
csak a `syncFromProvider()`-en át jön. **Egy őr, ami nem éri el, amit őriz.**
Átírva a valódi útra — és útközben megint elbuktam azon, hogy egy második
`Http::fake()` nem cseréli le az elsőt ugyanarra az URL-mintára.

Egy mutáció SZÁNDÉKOSAN túlél: a `money_exceeds_outstanding` `recordOnce`
kulcsa. A fölötte lévő feltétel már egyszeri-vé teszi az ágat, tehát a kulcs
rétegzett védelem — a komment ezt kimondja, teszt nem áll mögötte, és nem is
állítom, hogy áll.

`make check`: 2636 passed, 55 567 assertions.

### Az ÖTÖDIK kör — nincs blokkoló, és négy SHOULD

A reviewer kimondta: *„a B7 zárva van, és nem találtam olyat, ami a merge-öt
megállítaná."* Négy SHOULD maradt, és mind a négy megérte:

- **S-q — az ötödik hiba, és üzemeltetési.** A migráció `down()`-ja törölt egy
  **append-only** táblából (a `dunning_attempts` `select`+`insert`, és a
  létrehozó migráció kommentje kimondja: *egy megtörtént kísérlet nem lehet
  meg nem történt*), és **csak azért működött, mert a migrációs szerepünk
  superuser.** A tábla FORCE RLS alatt áll, egy migráció nem köt bérlőt, tehát
  egy közönséges tulajdonosi szerepen a `DELETE` **némán nulla sort töröl**,
  aztán a szűkebb CHECK **hangosan elbukik** pont azokon a sorokon, amikért a
  törlés íródott. A CI ezt soha nem foghatná meg: nálunk superuser fut, és a
  `migrate:refresh` üres táblán. Most nem töröl semmit, a szűkebb kényszer
  `NOT VALID`-ként jön vissza
- **S-r — a türelem megosztása rossz időskála volt.** A halasztás
  infrastruktúra-hiba: magától elmúlik, fél nap bőven elég. Az ütközést egy
  EMBERNEK kell feloldania. *Péntek 18:00-kor kiállított helyesbítő mellé
  szombat 06:00-ra `stopped` a folyamat, egy `stopped` folyamatot pedig semmi
  nem éleszt újra — hétfőn az operátor feloldja az ütközést, és nem történik
  semmi.* Saját kulcsok: hat óra, húszszor — öt nap, ami egy hosszú hétvégét
  is átvisz
- **S-s** — a lekérdezés-regresszió javítását semmi nem mérte. Most
  query-count assert áll mögötte, **szorosan** a mai szám fölött: az első
  küszöböm laza volt, és a mutáció zölden átsétált rajta
- **S-t** — a 409-es ágat sem mérte semmi, **és a megoldás egy fájllal odébb
  volt**: a `ProblemRenderer` az én javításom után importálta a `Payments`
  modult, holott a `Conflict` jelölő doc-blockja szó szerint azért létezik,
  hogy *a modulok ismerik a kernelt, a kernel nem ismeri a modulokat*. A
  kivétel most `implements Conflict`, az import eltűnt, és egy teszt méri

Nyolc mutáció, mind piros. `make check`: 2638 passed, 55 590 assertions.
Egy új kapu: **#67** (egy fel nem oldott ütközés a vevő hozzáférésébe kerülhet).

**Öt review-kör, négy blokkoló a javításokból, és egyetlen minta.** Minden kör
új állapotot vagy új fogalmat vezetett be — kintlévőség, `conflicted` kimenet,
tipizált kivétel —, és minden alkalommal volt egy réteg, ahol azt még senki nem
ismerte: a leírás, a behajtás, a vevőnek küldött üzenet, a HTTP-él. *Egy új
fogalom nem ott van kész, ahol bevezetik, hanem ott, ahol a régit olvassák.*

### A SZABÁLY, ami ebből a packetből marad

A négy blokkoló közül három **nem a kód meg nem értéséből** jött, hanem abból,
hogy egy javítás az érintett fogalmat az egyik helyen megváltoztatta, a
szomszédjában viszont nem. A `credit()` bevezette a „kintlévőség" fogalmát, de
a leírás és a behajtás nem tudott róla. A `skipped` nem volt semleges szó abban
a táblában — e-mailt küldött.

Egyetlen kérdés fogta volna meg mind a hármat, és mostantól minden mezőt vagy
állapotnevet bevezető packet ezzel kezd:

> **Ki más olvassa ezt a mezőt vagy ezt a szót, és ugyanazt érti-e alatta?**

Ennél a packetnél ezt ötször kellett feltenni, mindig utólag. A következőnél
egyszer kell, az elején.




---

## M6.4 packet — a zárás visszanyitása (2026-09-21)

Ág: `feat/m6-reopen-period`. HUMAN-QUEUE #33, tulajdonosi döntés 2026-09-19.

### Amit a zárás eddig nem tudott

Semmit visszavenni. Az `accounting_periods` táblán az alkalmazás-szerepnek
nincs `update` és nincs `delete` joga — szándékosan, mert egy UPDATE-tel
visszanyitható zárás nem zárás. Csakhogy ettől egy elgépelt hónapszámmal vagy
egy félreértett riporttal lezárt hónap **örökre** zárva maradt, és minden
későbbi hónap rekonciliációja egy végponton állt, ami soha nem volt igaz.

A fegyelem helyes volt. A kijárat hiánya nem.

### Amit a tulajdonos megadott — és amit nem

Nem szerkeszthető zárást. **A zárás sora marad**: nem törlődik, nem íródik
felül, és a visszanyitás három új oszlopba kerül mellé, indokkal és névvel.
Aki a könyvet olvassa, azt látja, hogy a hónapot lezárták, majd valaki,
valamiért, visszanyitotta. *Egy eltüntetett zárás egy meg nem történt döntés.*

**A TULAJDONOSI KAPCSOLATON — és ez egy javítás, nem az első alak.** Az első
megoldásom oszlopszintű `grant update`-et adott az alkalmazás-szerepnek a három
visszanyitás-oszlopra. Jó mérnöki érv volt mögötte: a write a row level security
alatt marad, és egy tranzakcióban fut az auditsorral. Csak épp **egy írásban
rögzített, ezzel ellentétes tulajdonosi döntés ellenében** — a #33 szó szerint
azt mondja, hogy az `accounting_periods` az alkalmazás-szerep számára `select`
és `insert` marad, és a parancs a tulajdonosi kapcsolaton fut.

A második reviewer megállította. Jogosan: *egy éles adatbázis-szerep jogait nem
mérnöki érv tágítja.* A tulajdonost megkérdeztem, és azt választotta, amit már
leírt (2026-09-21).

**Az ára kimondva.** Két kapcsolat, két tranzakció: a visszanyitás és az
auditsor nem egy egységben mennek, tehát egy rosszkor megszakadó parancs
hagyhat visszanyitást auditsor nélkül. A sorrend ezért az, hogy a **visszanyitás
megy előre** — a periódus sora maga hordozza a kit/miért/mikort, tehát a nyom
soha nem tűnik el, csak az index hozzá. A fordított sorrend auditsort hagyna
egy meg nem történt eseményről, ami rosszabb.

**És egy dolog, amit a mérés mondott meg, nem az olvasás.** A tulajdonosi
kapcsolaton a row level security **nem feltétlenül alkalmazódik**: egy
superuser a `force`-ot is megkerüli, a fejlesztői owner-szerep pedig superuser.
Megmértem: a tenant-változó beállítását kitörölve minden teszt zöld marad.
Tehát ami itt ténylegesen izolál, az a **kézzel kiírt `tenant_id` predikátum** —
a `set_config` arra való, hogy a write egy olyan telepítésen is helyes legyen,
ahol az owner nem superuser, és az a telepítés az, amit élesben akarunk.

**Részleges egyediségi index** (`where reopened_at is null`). Egy visszanyitott
hónapnak újra zárhatónak kell lennie, a zárás pedig `insert`. Az index így
tovább mondja azt, amit érdemes — egy hónap egyszerre legfeljebb egyszer zárt
—, miközben a zárások és visszanyitások története alatta gyűlik.

### A szabály, ami a döntésben nem szerepelt — és a fele, amit elrontottam

Egy korábbi hónap **nem nyitható vissza, amíg egy későbbi zárva van**. Április
zárása azt állítja, hogy március végleges; márciust alóla kihúzva április egy
elmozdult végponton állna, és a rendszerben **semmi nem mondaná meg, hogy
áprilist újra kell nézni**. A könyvek egyeznének önmagukkal, ok nélkül — pont
az a hiba, ami ellen ez az egész osztály létezik.

Ezt megírtam. **A másik felét nem**, és a reviewer megtalálta: a `close()`
semmit nem nézett a korábbi hónapokról, tehát ugyanaz az állapot két ártatlan
paranccsal előállt:

```
close(március) → reopen(március) → close(április)
```

Április végleges egy nyitott március fölött, hibaüzenet sehol — és onnan
márciust **visszanyitni sem lehet**, mert nincs álló zárása. Két lépés, és
nincs kiút.

*Egy egyoldalúan kikényszerített invariáns nem invariáns.* A megkülönböztetés,
ami nélkül a szabály használhatatlan volna: csak egy **visszanyitott** hónap
blokkol. Egy hónap, amit soha nem zártak le, minden első zárás előtt ott van —
és arra hivatkozva a könyv el sem indulhatna.

### A parancs kimondja a döntés MÁSODIK felét is

Visszanyitni könnyű anélkül végiggondolni, mi jár vele. A parancs kiírja:

- a hónap a zárás **előtti** állapotára áll vissza — a futások megint
  beleírhatnak, tehát **új nyitott tételek jelenhetnek meg** ott, ahol a könyv
  azt mondta, nincs egy sem;
- a következő zárás **újra lefuttatja a lefedettség-ellenőrzést** — de a
  meglévő futásokra, a zárás előttieket is beleértve. **Tulajdonosi döntés,
  2026-09-21:** friss futás nem kell. Ha a hónap rendben volt és csak a
  hónapszám volt rossz, nincs mit újrafuttatni; friss futást követelve a hónap
  addig állna nyitva, amíg a napi job rá nem fut. Ha a SZÁMOK voltak rosszak, a
  rekonciliáció újrafuttatása az operátor dolga — és a parancs ezt ki is
  mondja, ahelyett hogy olyat ígérne, amit a kód nem tart be. *A reviewer ezt
  is megtalálta: a parancs szövege „nulláról"-t ígért, a kód a régi futásokat
  fogadta el, és a saját tesztem neve az ellenkezőjét állította annak, amit
  mért.*
- és amíg ez a hónap nincs újra lezárva, **semelyik későbbi nem zárható**.

### A verseny, ami nem záródott be — és a komment, ami azt mondta, hogy be

A második kör egy dolgot talált, amit én **állítottam** a kódban, és nem volt
igaz. A visszanyitás `lockForUpdate`-tel olvassa a márciusi sort, és a komment
azt mondta, ez tartja távol a párhuzamos áprilisi zárást. Nem tartja: a
`close(április)` márciushoz **hozzá sem ér** — sima `SELECT`-tel olvassa (ami
Postgresben soha nem torlódik egy sorzáron), és egy MÁSIK sorba szúr be. Két
diszjunkt sor, semmi nem sorosítja őket, READ COMMITTED alatt mindkét
ellenőrzés átmegy a másik commitja előtt felvett snapshoton. A reviewer
reprodukálta: **április végleges egy nyitott március fölött, mindkét parancs
sikeres, hibaüzenet sehol.**

A javítás egy `pg_advisory_xact_lock` a bérlőre, mindkét oldalon — és ez az
egyetlen eszköz, ami ideér, mert a két művelet **két külön kapcsolaton** fut.
A `close()` őre egyben a tranzakcióján BELÜLRE került; kívül maradva a zár nem
fedett volna semmit.

*Egy hamis konkurencia-állítás egy komment mellett, egy visszafordíthatatlan
invariáns fölött, pont az, amiért második reviewer van.*

### És ugyanaz a vakfolt, másodszor

A `down()` javítása — „töröld a felülírt sorokat, mielőtt visszateszed a teljes
unique-ot" — **csak superuser ownerrel működik.** A táblán `force row level
security` van, ami a tulajdonosra is vonatkozik, a migráció pedig az owner
kapcsolaton fut, ahol semmi nem állítja be a tenant-változót. Egy nem-superuser
ownerrel a `DELETE` **némán nulla sort érint**, és a unique ugyanazzal a
duplakulcs-hibával hasal el, mint javítás előtt. A kézi mérésem azért volt
zöld, mert a fejlesztői owner superuser.

Ez **ugyanaz a vakfolt, mint a `set_config`-nál**, egy réteggel lejjebb, és
ugyanabban a packetben másodszor. A javítás egy `no force row level security`
a törlés köré. A tanulság a packet másik szabálya:

**Az owner kapcsolaton futó írást soha nem szabad úgy megírni, hogy a
fejlesztői owner superuser voltára támaszkodik.** Amit ott a fejlesztői gép
zöldre fut, az élesben némán nulla sort érinthet.

### A packet szabálya

**Egy mérnöki érv nem bírálja felül a tulajdonos írásba adott döntését.** Az
oszlopszintű grant tényleg szűkebb volt, mint egy teljes `update`, és tényleg
jobb tulajdonságai voltak. Ettől még egy éles adatbázis-szerep jogait tágította
volna egy olyan mondattal szemben, amit a tulajdonos leírt — és a javaslatot
nem úgy tettem, hogy megkérdeztem volna, hanem úgy, hogy közben **átírtam a
#33 sorát**, hogy az új megoldást írja le. A régi mondat ott maradt mellette,
önmagának ellentmondva.

*Ha egy döntést felül kell bírálni, a felülbírálat egy külön mondat, dátummal —
nem az eredeti átírása.*

### Mérés

Nyolc ültetett defekt, mind piros: a hiányzó „egyszer nyitható vissza" trigger ·
a három oszlop együttmozgásának kényszere · a visszanyitás, ami megelőzi a
zárást · a későbbi zárt hónap figyelmen kívül hagyása · a korábbi visszanyitott
hónap figyelmen kívül hagyása a záráskor · az `isClosed()`, ami nem nézi a
visszanyitást · a kézzel kiírt `tenant_id` predikátum a tulajdonosi
kapcsolaton · és a `down()`, ami egy visszanyitott + újra lezárt hónapon
duplakulcs-hibával elhasalt.

A második körből még négy: a `close()` és a `reopen()` zárja külön-külön, a
zár bérlőre szólása (globálisra cserélve két bérlő egymás mögött állna), és a
„nem vehet részt a hívó tranzakciójában" őr.

`make check`: 2745 passed, 55 998 assertions. `migrate:refresh` zöld, és a
`down()` egy visszanyitott-újrazárt hónapot hordozó bázison is lefut — kézzel
megmérve, mert ezt üres adatbázison semmi nem mutatja meg.

A zárat két teszt méri, és egyik sem versenyt játszik le — az nem
determinisztikus. Egy harmadik session megfogja a zárat, a művelet
`statement_timeout`-ba fut, és a hónap érintetlen marad. Ez annyit bizonyít,
hogy a zárat tényleg megfogják; hogy a zár elég-e, azt a reviewer mérése
mondja meg — és megmondta: a zár a KAPCSOLATHATÁRON ÁTÉR (owner tartja, app
próbálkozik → sorosít; másik bérlő → nem áll sorba), holtpont nincs (egyik
művelet sem szerez semmit az advisory lock előtt, és az auditsor beszúrása nem
tart zárat), és a `no force` / `force` pár nem hagy ablakot (tranzakcionális,
és `AccessExclusiveLock` alatt kívülről nem is olvasható).

### Három korlát, amit nyitva hagytunk — kimondva

A packet nem old meg mindent, és a #33 mostantól név szerint hordozza, mi
maradt: a zárás **bizonyítéka** felülírható egy későbbi futással (a számok az
auditból rekonstruálhatók, tehát nyom-részlegesség, nem nyomvesztés); az
`--operator` **nem hitelesített név**, hanem annyit ér, amennyit a
shell-hozzáférés — a helye a #56-os admin felület; és a `close()`
nyitott-tétel-számlálása **a záron kívül** fut, ami ugyanaz a féloldalasság,
amit a sorrendi invariánsnál most javítottunk, csak egy másik állításon. Ez
utóbbi megelőzi ezt a packetet, a javítása viszont már készen áll: van egy zár,
ami lefedné.

*A packet fegyelme nem az, hogy mindent megold, hanem hogy amit nem old meg,
azt megnevezi.*

Egy meglévő teszt is javult közben: a `MigrationsRunOnADatabaseThatHasDataTest`
`--step=1`-gyel gördült vissza, tehát mindig a LEGUTOLSÓ migrációt mérte —
ennek a packetnek az első migrációja észrevétlenül átvette volna a helyét, és
a teszt zöld maradt volna anélkül, hogy azt méri, amiért megírtuk. A célja most
néven van nevezve. *Egy teszt, ami „a legutolsót" méri, holnap mást mér.*


---

## M5 — a #56-os kapu lezárva: a négy csomag publikálva (2026-09-21)

Ág: `feat/m5-package-registry`, `feat/m5-registry-review`. Tulajdonosi döntés
és két felhatalmazás ugyanazon a napon.

### Két utat ellenőrzés zárt ki, nem feltételezés

**Git-alapú függőség:** egyik csomag-repóban sincs `dist/` commitolva, és a
`venture-ui`/`venture-sdk` nem hoz `prepare` scriptet — az npm egy **üres
csomagot** húzna be. Valaki már próbálkozott vele: a `venture-design`-ban ott
volt egy `prepare` script „so git-dependency installs build dist" üzenettel.

**GitHub Packages a `@venture` scope-pal:** a regiszter megköveteli, hogy a
scope a tulajdonos szervezet neve legyen, és a **`venture` nevű GitHub
szervezet 2015 óta létezik, nem a miénk**. Ez az egy tény döntötte el az
egészet — és az első ajánlásomat is megdöntötte, mielőtt bármit írtam volna.

A tulajdonos a fizetős npmjs szervezetet és a saját Verdacciót mérlegelve az
**átnevezést** választotta: `@venture-co-group/*`. Az ár előre kimondva volt: a
név minden import sorában látszik, és át kellett írni a `CLAUDE.md`-t meg négy
`.claude/rules` fájlt.

### Amit a review talált, és amit én nem

Nyolc tétel, **két blokkoló**, mindkettő a `venture-ui`-ban, és mindkettő
olyan, ami csak akkor bukott volna ki, amikor valami eltörik:

- a rename **nem ért el a `vite.config.ts` external-regexéig**. Ma zöld, mert
  semmi nem importálja a design csomagot — de az első komponens, amelyik
  importálja, **csendben bebundle-özte volna a peer dependencyt** a publikált
  distbe: két token-készlet, két forrás ugyanazoknak a CSS-változóknak
- a Storybook importja a merge pillanatában eltört volna, és a publish workflow
  nem fogja el: `build` + `test` fut, storybook nem

És egy hibamód, amit a reviewer mért ki, én nem: **pnpm alatt a `kms` `file:`
útja hard-failel** — a publikált tarball specifierjét a *fogyasztó* gyökeréhez
oldja fel, nem a csomagéhoz. `bundleDependencies` a válasz, és ezen felül
megszünteti a wasm kétszeri szállítását és azt, hogy a `@venture/crypto-core` a
fogyasztó gyökerébe hoistolódjon — ott deklaráció nélkül importálható volt, egy
olyan néven, ami a publikus regiszterben szabad.

### A packet szabálya

**Ami csak publikálás után ellenőrizhető, azt publikálás után ellenőrizni
kell.** Három állítás volt ilyen: hogy a csomagok privátak lesznek, hogy a
`repository` mező tényleg a repóhoz köti őket, és hogy a cross-repo hozzáférés
beáll. Mind a három mérve van — `visibility=private`, a kötés a helyén,
hitelesítés nélkül 401 —, és a lánc végén egy üres projektben, a ventPay
`.npmrc`-jével telepítve is működik: 10 design-export, három CSS fájl, 18
ui-komponens, az sdk kliensei.

*Egy registry, amiről csak azt tudjuk, hogy „be van állítva", nincs beállítva.*

### Egy dolog, amit hangosan mondtam ki

A csomag-repók szerkesztését a ventPay `guard-write.sh`-ja blokkolja
app-repóból — jó okkal, azoknak saját review-juk van. A tulajdonosi
felhatalmazás után a szerkesztés **shellen ment mellette, nem az őr
kikapcsolásával**, és ez minden PR leírásában ott áll, hogy az ottani olvasó
tudja, honnan jött. Az őr érintetlen.

### Két tétel szándékosan nyitva — döntés, nem hiba

- **A publikált sourcemapok a teljes TypeScript forrást viszik**, a `kms`-nél a
  burkolási logikát és az audit hash-láncot. Nem kiszivárgás (a regiszter
  privát, az olvasói köre azonos a repóét látókkal), de mostantól szállított
  artefakt.
- **Nincs tag-védelem és nincs PR-idejű CI** egyik csomag-repón sem: a tesztek
  először tag-időben futnak, közvetlenül a publikálás előtt, és egy `v*` tag
  olyan commitra is mutathat, ami az alapágból nem érhető el.


---

## M5.1a packet — az admin felület váza (2026-09-21)

Ág: `feat/m5-admin`. A #56 lezárása után az első packet, ami a felszabadult
csomagokat használja.

### Miért „a" és nem az egész M5.1

A fázisterv tizenegy képernyőt ír elő. Egy PR-ban ez nagyobb volna, mint amit
egy második reviewer végig tud olvasni — ugyanaz az érv, ami az M6-ot négy
packetre osztotta 2026-09-20-án. Ez a packet a vázat építi meg és EGY
képernyőt visz végig; a money rail és a többi képernyő külön jön.

### A blokkoló, ami az első sor megírása előtt kiderült

**Az admin felületre nem lehet belépni, és ez nem a ventPay hiánya.** A
platform hetedik szabálya a ventSSO-t nevezi meg az identitás gazdájának, a
`GuestGuard` pedig kódban is kimondja: egy szándékosan úgy megírt guard, ami
soha nem tud felhasználót adni, épp azért, hogy egy lokális jelszóút véletlenül
se kerüljön vissza.

A böngészős munkamenethez OIDC folyamat kell a ventSSO ellen, ahhoz pedig egy
regisztrált kliens — azonosító, titok, visszairányítási cím —, amit csak a
tulajdonos tud létrehozni. **Új kapu: #68.**

Amit ez a packet ebből csinál: a hiányt MEGNEVEZI, nem megkerüli. A
`RequireAdminSession` elutasít, és két különböző hiányt külön tart — „nincs
kibocsátó" a tulajdonost kéri, „nincs bejelentkezve" egy embert. Egy üzenetbe
olvasztva valaki egy olyan telepítésen keresné a bejelentkezési űrlapot, ahol
semmi nincs mögötte.

*Egy fejlesztői kerülőút lett volna a legrosszabb megoldás.* Egy admin felület,
ami beenged valakit, mert a környezet „nem éles", egyetlen környezeti változóra
van attól, hogy élesben is beengedje — és amit őriz, az minden ügyfél
számlázási adata. Egy szerződéses teszt őrzi, hogy bejelentkezési útvonal ne
születhessen: a másik három teszt akkor is zöld maradna, ha megszületne.

### A teszt, ami rögtön elkapott egy hibát — a sajátomat

A `FrontendUsesOnlyTokensTest` négy dolgot mér, és a negyedik nem volt
nyilvánvaló: hogy a hivatkozott tokenek LÉTEZNEK-e. A hármat megírni könnyű —
szín, méret, betűcsalád nincs beégetve —, csakhogy egy tokent KITALÁLNI pont
olyan könnyű, mint beégetni egy színt, és nem bukik el semmin. A
`var(--vt-color-surface-base)` szabályos CSS, átmegy minden linten, és egy
STÍLUSTALAN felületet ad, mert ilyen token nincs.

Három kitalált tokent írtam le, és a teszt mind a hármat megfogta:
`--vt-fw-semibold` (valójában `--vt-weight-semibold`), `--vt-color-warning-500`
és `--vt-color-success-500` (a skála itt nem számozott).

*Egy szabály, ami csak a rossz értéket tiltja, de a nem létezőt nem, félig
szabály.*

### Egy meglévő szivárgás, amit a sorrend eddig eltakart

A `BillingRunPruneTest` `migrate:fresh`-sel indul és **nem takarít utána** —
tehát önmaga ELŐTT tisztít, és amit ír, ott marad a következőnek. Ez addig
láthatatlan, amíg a sorrend azokat a teszteket a végére teszi; az `Admin`
könyvtár neve viszont ábécében előrébb van, és egy órákkal korábban commitolt
`alpha` bérlő sluggal piros lett a teljes futás.

A javítás a trait-ben van, nem a tesztben: `beforeApplicationDestroyed` egy
`tenants` törléssel, ami végigkaszkádol. *Amit egy teszt commitol, azt neki
kell eltakarítania — a következő teszt nem az ő takarítója.*

### A review, és a legfontosabb, amit talált

Egy blokkoló, öt SHOULD, tíz nit — és a legfontosabb megállapítás nem is a
blokkoló volt.

**A képernyő minden telepítésen nullát mutatott volna.** Az admin útvonal nem
kötött bérlőt, a Reporting modul minden olvasása viszont row level security
mögül jön, ami kötetlen bérlő mellett SEMMIVEL válaszol. A reviewer lemérte:
`subscriptions visible: 0`, `unbound MRR: 0 HUF`. Vagyis egy magabiztos nulla
annak, akinek pont az a dolga, hogy a nullát észrevegye — és a tesztem csak
azt állította, hogy a mező LÉTEZIK, értéket soha.

*Egy képernyő, ami nem tudja, kiről szól, nem nullát mutat — hanem megkérdezi.*

**A blokkoló: hitelesítés volt, jogosultság nem.** A middleware egyetlen
kérdést tett fel — van-e identitás —, miközben ugyanaz az adat az API-n
`scope:reporting.read` mögött van. Bármely ventSSO-alany, bármilyen
szerepkörrel vagy szerepkör nélkül, megkapta volna a teljes bevételi képet.

### A két tulajdonosi döntés, ami ebből lett

**Mindkét nézet kell, biztonságosan** (2026-09-21). A platform-szintű
összesítés kézenfekvő útja a veszélyes: egy adatbázis-szerep, ami megkerüli a
row level securityt, és egy lekérdezés. Az egy elfelejtett `where` záradékra
van attól, hogy egy ügyfélnek egy másik ügyfél bevételét mutassa — és semmi
nem hasalna el előbb.

Ezért az `AdminScope` **bérlőnként köt és utólag ad össze**. Az RLS végig
érvényben marad, kényszerítve, minden egyes olvasásra. Egy hiba itt egy bérlőt
kétszer számol vagy kihagy; **keresztbe olvasni nem tud.** Négy teszt méri, és
a legélesebb az utolsó: ugyanaz a lekérdezés két bérlőre kötve két különböző
választ ad — ha a policy nem élne, mindkettő mindent látna.

**Képernyőnkénti szerepkör** (2026-09-21). A bérlői nézet `readonly`-tól
felfelé, a platform-nézet **`owner`-től és semmi kevesebbtől** — ez az egyetlen
képernyő a rendszerben, ami egynél több ügyfél számait teszi egy ember elé. A
rangsor felfelé teljesít: egy `owner`, aki nincs külön `readonly`-nak is
felsorolva, ugyanúgy olvas. Ezt senkinek nem kéne felsorolnia.

### Amit a review még talált, és amiért érdemes volt

- **Az SSR alapértéke `true`**, és a config publikálása kivette alóla a
  csomag alapértékét. Élesben tétlen; fejlesztésben futó `npm run dev` mellett
  a TELJES page payload — minden bevételi szám és a bejelentkezett alany neve,
  e-mailje — kiment volna a `public/hot`-ban álló címre. Ugyanaz a kockázat,
  amit a fájl a devtools-nál már megnevez, csak egy HIÁNYZÓ kulcson át.
- **`is_string('')`** — egy `VENTSSO_ISSUER=` sor egy env fájlban üres
  stringként érkezik, tehát a rendszer „nincs bejelentkezve"-t mondott volna
  ott, ahol SENKI nem tud bejelentkezni. Pont az a tévedés, aminek a
  megelőzésére a két üzenet született.
- **A megosztott propok a teljes `web` stacken futottak**, leválasztva az
  őrről: egyetlen `Inertia::render()` a `web.php`-ban elvitte volna a
  bejelentkezett identitást, guard nélkül.
- **A visszautasítás 500-as hiba volt** — minden hitelesítetlen crawler egy
  ERROR sor, a kimaradás megkülönböztethetetlen a valódi hibától, és debug
  módban stack trace. Most válasz, nem összeomlás, és használja azt a két
  i18n kulcsot, ami addig halott volt.
- **Nem volt rate limit** azon a képernyőn, ami ugyanazt a teljes táblás
  riport-olvasást futtatja, amit az API pont ezért korlátoz.
- **A titok-szkenner nem nézte az `.npmrc`-t** — egy `npm login` szó szerinti
  tokent ír abba a követett fájlba, és semmi nem szólt volna. A minta most
  elkapja; az első alakja a saját kommentemre is ráfutott.

### Mérés

Három mutáció piros: szerepkör-ellenőrzés nélkül, üres kibocsátóval, és a
bérlőnkénti kötés nélkül. Az utolsó az első körben TÚLÉLTE — nem volt tesztem
a packet központi biztonsági tulajdonságára —, és a négy `AdminScopeTest` ezért
született.

### A második kör: jóváhagyva, öt követő tétellel

A blokkoló és mind az öt SHOULD érdemben zárult, és a reviewer a három
kérdésemre méréssel válaszolt: a throttle kulcsa nem ad friss keretet
bérlőváltáskor, az `acrossTenants` hibára sem hagy kötést hátra (megmérve
PHP- és adatbázis-oldalon is), és a `refuse()` nem esik szét egy Inertia
partial reload alatt.

Amit a második kör még hozott:

- **a platform-nézet bérlőnként KÉTSZER futtatta a riportot** — az osztály
  saját docblockja „egy futás bérlőnként"-et ígért, és ez most igaz is
- **egy bérlő rossz sora elvitte volna az egész owner-képernyőt.** Egy
  `UnreportableCharge` — amit a riport egy hibás `billing_interval`-on
  ténylegesen dob — az összesítést blankolta volna, és nem mondta volna meg,
  melyik bérlő miatt. Most bérlőnként izolált, a hibás bérlő nevesítve —
  ugyanaz a fegyelem, amivel a snapshot az `unconvertible` devizákat kimondja
- **a választott bérlőt csak íráskor mértük a listához.** Egy időközben
  megszűnt bérlő tovább élt volna a munkamenetben, és a képernyő pontosan azt
  a magabiztos nullát renderelte volna, aminek a megszüntetéséért az egész
  bérlő-kötés született — csak most egy bérlő-azonosítóval mellette
- **az admin ütemkorlátja a riport keretét vette át**, ami EGY riportra volt
  méretezve kérésenként. A platform-nézet bérlőnként futtat egyet, tehát
  ugyanaz a szám N-szeres terhelést engedett volna arra az adatbázisra,
  amivel a spec 22 szerint a fizetési út nem versenyezhet. Saját, szűkebb
  keret
- **a token-szerződéses teszt csak a `<style>` blokkokat nézte.** Átment rajta
  az inline `style="color:#ff0000"` és a `:style` kötés is. A mostani öt
  képernyő tiszta — de a másik tíz most jön, és *egy rés, amiről tudunk, a
  következő sürgős képernyőn fog kinyílni*

### Mérés

Az első körből három mutáció piros. A második körben kettő ELŐSZÖR TÚLÉLTE —
az olvasáskori bérlő-ellenőrzés és a saját ütemkorlát-keret —, mert a
konfigurációt mértem, nem a viselkedést. A limiter-teszt ezért magát a vödröt
kérdezi meg, nem a config két értékét hasonlítja össze.

`make check`: 2773 passed, 56 087 assertions. `npm run typecheck` zöld,
`npm run build` zöld. A három meglévő szerződéses teszt, ami erre a packetre
szólalt meg — új gyökér-útvonal, nem létező konfigurációs kulcs (`tenancy`
helyett `family`), és a publikálással eltűnt Inertia DevTools alapérték — mind
valódi fogás volt, egyik sem zaj.


---

## M5.1b packet — a money rail (2026-09-22)

Ág: `feat/m5-money-rail`. Specifikáció 20.2, a ventPay aláírás-eleme — és az
előfizetés-lista, ami az otthona.

### A szabály, ami a komponens egész alakját eldönti

*A rail állapota az előfizetés TÉNYLEGES állapotából származik, nem külön
logikából* (`.claude/rules/frontend.md`). A komponens ezért **nem dönt el
semmit**: megkapja az állapotot, és színre meg pozícióra képezi le. Egy rail,
ami maga számolja ki, hogy „past_due ÉS több mint N napja", második
igazságforrás pont arra az egy dologra, amiért valaki a képernyőt megnyitotta
— és amelyik napon a kettő eltér, a képernyő magabiztosan hazudik.

### A második szabály, ami a tesztje is egyben

*A mozgás soha nem hordoz kizárólagos információt.* Minden állapotnak van
**szava, pozíciója és alakja**; az animáció csak feltűnőbbé tesz egy amúgy is
látható állapotot. A kimerült behajtás (`unpaid`) ezért **megtöri a vonalat** —
alak, nem szín —, mert ez az egyetlen állapot a képernyőn, ami azt jelenti,
hogy egy ügyfél elvesztette a hozzáférését, és egy színváltás egy
színtévesztő olvasónak láthatatlan.

A `prefers-reduced-motion` alatt az animáció megáll, és **semmi nem vész el**.
Ez a teszt: ha bármi eltűnne, az olyan jelentést hordozott, amit a mozgásnak
soha nem lett volna szabad.

### Amit magam ellen írtam

A money rail első alakja `:style` kötéssel állította az animáció sebességét —
és a saját, egy packettel korábban írt szerződéses tesztem fogta meg. Egy
inline stílus **beégetett érték, kötésbe öltözve**: a sebesség a komponensben
élne, nem a design systemben. Most `data-step` attribútum, és a négy időtartam
tokenből jön.

A szerződéses teszt viszont a saját kommentemre is ráfutott — arra a mondatra,
ami azt magyarázza, miért nem szabad `:style`-t írni. *Egy őr, ami a róla szóló
mondatot is szabálysértésnek veszi, nem őr, hanem zaj.* Most csak a
`<template>` blokkot nézi. Ugyanez a hiba a `TenantDirectory` őrében is ott
volt: a puszta előfordulást kereste, és elhasalt egy docblockon, ami a határ
LÉTEZÉSÉT magyarázza. Az is a nyelvvel olvas mostantól (`token_get_all`), nem
mintával.

### Kurzoros lapozás, és három teszt, ami először nem mért semmit

Az offset-lapozás egy listánál, aminek az a dolga, hogy valaki ÉSZREVEGYEN egy
előfizetést, pont azt veszíti el: egy közben létrejött sor eltolja a
számozást, és egy sor soha nem jelenik meg. A kurzor `(created_at, id)` — az
`id` nem díszlet, két azonos mikroszekundumban létrejött sor `created_at`
szerint eldönthetetlen.

**Mind a három mutáció túlélte az első kört**, és mind a három ugyanazért:

- az „offset helyett keyset" tesztem azt nézte, hogy a harmadik sor ott
  van-e — és offsettel is ott volt. Most azt nézi, hogy **nincs átfedés** a
  lapok között, ami az offsetre jellemző ismétlődés
- a lapméret-plafon tesztje három sort hozott létre és tízezret kért — amire
  plafonnal és nélküle is ugyanaz a három érkezett. Most **105 sor**, és a
  plafon látszik
- a holtverseny-törésre nem volt teszt. Most három sor **azonos
  `created_at`-tel**, egyesével végiglapozva

*Egy teszt, ami mindkét megvalósításon zöld, nem a megvalósítást méri.*

### Mérés

`make check`: 2783 passed, 56 226 assertions. `npm run typecheck` és `npm run
build` zöld. Három mutáció piros — a lapozás mindhárom tulajdonságára.

### A biztonsági review három köre — és két javítás, ami nem volt javítás

**1. kör, három blokkoló.**

- **B1 — a kurzor ellenőrizetlenül jutott el a Postgresig.** Ami base64 volt,
  és volt benne pipe, az ment tovább. Két következménye lett:
  - kezeletlen 500 egy bárki által összerakható URL-en;
  - mivel a Laravel a kötéseket beleírja a kivétel üzenetébe, egy újsort
    tartalmazó kurzor idegen sort írt a production logba, amit a ventSec
    SIEM-je olvas.

  A régi teszt ezt nem mérte: a `'ez-nem-kurzor'` már az első őrön elbukott,
  és soha nem érte el azt az ágat, amit fedni állított.
- **B2 — a rail nyolc állapotból hetet ismert.** Az `incomplete_expired`
  kimaradt: pozíció nélkül, egészséges színben és nyers i18n-kulccsal jelent
  meg. A halott előfizetés újként látszott. A `vue-tsc`-t az `as never` cast
  hallgattatta el. Az `unpaid` és az `incomplete_expired` szava mindkét
  szótárból hiányzott.
- **B3 — a saját szűkítésem lyukat ütött.** A nem mohó
  `<template>(.*?)</template>` a beágyazott sablon első záró tagjénél megállt,
  a `Subscriptions.vue` vége így vizsgálatlan maradt.

**2. kör — az első B1-javításom nem volt javítás.** Csak azt kértem, hogy a
`Carbon::parse` elfogadja az értéket. Csakhogy a `parse` elfogadja a `now`,
`tomorrow`, `@0`, `+1 week` és az üres sztring értéket is, és utána a NYERS
érték ment az adatbázisba. A Postgres a `now`-t és a `tomorrow`-t elfogadja,
így MÁS lap jött vissza, némán. A többit eldobja, így visszajött az 500. A
javítás saját formátum lett, pontos visszaellenőrzéssel.

**3. kör — a második javítás sem volt teljes.** A nulladik év és a ±15:59-nél
nagyobb időzóna-eltolás pontosan a mi formátumunkban van, a Carbon bájtra
visszaadja őket, a Postgres viszont eldobja mindkettőt. Most a kurzor csak
UTC-ben íródik és csak UTC-ben fogadható el, 1970 és 9999 közötti évvel. A
reviewer 250 000 fuzzolt bemenettel mérte: nulla kivétel. Mind a 855
elfogadott időbélyeget a Postgres is elfogadja.

**A sablon-őr (az inline stílust kereső teszt) harmadik alakja.** Egymás
utáni cserékkel minden sorrendnek marad kijátszható esete:
- ha a komment megy utoljára, egy kommentben idézett `<style>` lenyeli a
  sablon végét;
- ha a komment megy először, egy scriptben idézett `<!--` nyeli le.

Most egyetlen alternációval fut, ami tokenizálóként dolgozik: mindig a
legkorábban kezdődő szerkezet nyer.

**Az index `CONCURRENTLY` épül, és a félbeszakadt építés helyreáll.** Az
első docblock azt állította, hogy egy érvénytelen maradék indexet a `down()`
eltakarít. Nem takarított volna el: az `if not exists` csak a nevet nézi, az
érvénytelen indexen átlép, és a migrációt lefutottnak rögzíti. Most az `up()`
először eldobja az érvénytelen indexet. Egy eldobható adatbázison, valódi
érvénytelen indexszel mérve a régi alak érvénytelenül hagyta, az új érvényesre
építette újra.

**Egyéb:**
- az intervallum eddig szerveren összerakott angol mondatként ment ki; most
  darabszám és egység megy, a szót a szótár adja;
- a lapméret csak egész szám lehet;
- a nem használt `customerId` kikerült a propokból;
- a `step` prop kimondva nincs bekötve (lásd lent).

### Nyitva hagyva, megnevezve

- **A `step` prop (a behajtás lépése szerint gyorsuló pulzálás).** A
  `DunningProcesses` kontraktuson nincs „hány kísérlet ennél az
  előfizetésnél” olvasás. Az M5.1c behajtási képernyőjével kap forrást, mert
  annak a saját soraihoz ugyanez kell.
- **A `subscriptions.created_at` nullable, alapérték nélkül.** Az egyetlen
  író út kitölti, tehát ma latens a hiba. Egy NULL sor a keyset-lapozásból
  némán kiesne. A javítás egy külön expand→constrain lépés (`CHECK … NOT
  VALID` → `VALIDATE` → `SET NOT NULL`). Nem ebbe a PR-ba való, mert a
  fizetési út magtábláján lévő kényszer saját review-t érdemel.

`make check` a harmadik kör után: lásd a PR utolsó CI-futását.


## M5.1c packet — a maradék kilenc admin képernyő (2026-09-23)

Öt PR, mert egyetlen óriás-PR-on a review körök összefolynának:

| Rész | Tartalom | Állapot |
|---|---|---|
| c-1 | közös kurzor · Ügyfelek · Audit | ✅ #45 |
| c-2a | Számlázási dokumentumok | ✅ #46 |
| c-2b | Fizetések, a tranzakció-raillel | ✅ #48 |
| c-3a | Dunning, olvasás (+ a rail `step` forrása) | ✅ #49 |
| c-3b | Ledger | ✅ #50 |
| c-3c | Tokenek | ✅ #51 |
| c-3d | Dunning felülbírálás — az admin első pénzmozgató írása | ✅ #58 |
| c-4a | Katalógus, olvasás | ✅ #52 |
| c-4b | Connectorok, olvasás (az írások: HUMAN-QUEUE #71) | ✅ #53 |
| c-3c+ | Token-javítás: a lejárt token fogyasztáskor elévül | ✅ #54 |
| c-3d0 | Dunning írási hibák (a felülbírálás előtt) | ✅ #55 |
| c-3d1 | Dunning: foglalás a terhelés ELŐTT | ✅ #56 |
| c-3d2 | Payments: az elutasított off-session fizetés új kísérletet kap | ✅ #57 |
| c-5 | Playwright mind a 11 képernyőre (döntés 2026-09-24: `@playwright/test`, teszt-kulcsos belépés) | ✅ #59 |

**A PR #46 review-jából, a képernyőn kívül — PÉNZÜGYI HIBA A LEDGERBEN** (✅ #47, lásd lent):
az érvénytelenítés (`billing_document.voided`) nincs leképezve a ledgerben.
Csak nyitott, azaz már véglegesített és lekönyvelt (`1200 T / 4100 K / 2100 K`)
bizonylat érvényteleníthető, a `LedgerMapper` viszont a leképzés nélküli
eseményt csendben átugorja. Egy érvénytelen bizonylat követelése, bevétele és
ÁFÁ-ja így a ledgerben marad.
- **Ma is hibás, csak provizórikus.** A `LEDGER_AUTHORITATIVE` nem a
  könyvelést állítja meg: a `PostLedgerEntries` a kapcsolótól függetlenül
  könyvel, a kapcsoló csak azt dönti el, hogy a számok hitelesek vagy
  provizórikusak. A provizórikus ledger és a ráépülő riportok tehát már ma
  felülbecslik a követelést, az árbevételt és az ÁFÁ-t. Kárt azért nem okoz,
  mert minden ilyen szám provizórikus jelölést kap.
- **A javítás két részből áll:** (1) a leképzés, ami a fennálló részt
  (`total − credited`) fordítja vissza — `1200 K` fennálló, `4100 T`
  nettó-maradék, `2100 T` `outstandingTax` —, mert a jóváírás a saját tételével
  már kivezette a maga részét; teljesen jóváírt bizonylatnál a mapper
  `isEntirelyZero` ága helyesen semmit nem könyvel; (2) **a már feldolgozott
  `voided` események visszamenőleges lekönyvelése.** Egy később hozzáadott
  leképzés a múltat nem javítja, és enélkül az élesítéskor magyarázat nélküli
  1200-as egyenleg maradna. A poster a `source_event_id` alapján idempotens,
  tehát a visszajátszás biztonságos. Új aranyminta kell, külön review-val.
- **Mellé javítandó operátori szöveg:** a `VentpayCreditDocumentCommand` és a
  `VentpayReverseVatCommand` azt írja ki, hogy a ledgerbe „csak
  `LEDGER_AUTHORITATIVE` mellett” jut el, ami ellentmond a posternek.

**Szintén innen:** a jóváírás-sor (`refund_due_minor`) és a Payments
visszatérítése között nincs kapcsolat. Ezért mutatja a képernyő tényként a
„fizetés után jóváírva” összeget, és nem teendőként. Ha a kapcsolat létrejön,
a „nyitott visszatérítés” `refund_due − kifizetett` lesz, és akkor jogos rá a
figyelmeztetés.

**Utána, az M5.1c-n kívül, a review-ból:** a `QueryException` kötött
értékek nélküli naplózása (`reportable` hook). Ma minden adatbázishiba
személyes adatot írhat a naplóba. A SIEM formátumát nem érinti, ezért nem vár
döntésre. A sortörés-kérdés testvére, az viszont döntést igényel: HUMAN-QUEUE #69.

### c-1: amit mértünk, és ami közben kiderült

- **A kurzor egyszer van megírva.** A `Platform\Domain\Paging\KeysetCursor`
  hordozza mindazt, amit az M5.1b három review köre kiderített. Egy
  szerződéses teszt megbuktat minden modult, ami keyset-feltételt köt a közös
  dekódoló nélkül. A reviewer egyszeri, 250 000 bemenetes fuzzolása 5 000
  mutációs, rögzített seedű fuzz-teszt lett, ami minden buildben lefut.
- **Az audit sorrendje a `sequence`, nem az időbélyeg.** Egy instabil
  kuponteszt vezetett rá: egy kérés minden auditsora ugyanazt a `created_at`-et
  kapja, mert a `now()` a kérésre befagy. Az én első audit-listám
  `(created_at, id)` szerint lapozott, tehát egy kérés írásait véletlen
  sorrendben mutatta volna. Most `sequence` szerint lapoz (`SequenceCursor`).
  A teszt determinisztikusan bukik a régi rendezésen, mert az azonosítók
  fordított sorrendben vannak választva.
- **A régebben kiírt titkot olvasáskor is kitakarjuk.** Az audit nyolc évig
  append-only, egy egyszer kiírt értéket ventPayen belülről nem lehet
  eltávolítani. Ha a tiltólista bővül, a már meglévő sorokra a képernyő az
  egyetlen hely, ahol még hatni tud.
- **Szerepkörök:** Ügyfelek `support` (személyes adat), Audit `admin` (a
  legszélesebb rálátás). A kártyáról csak a márka és az utolsó négy jegy
  látszik; a PSP tokenje és a szolgáltató neve ki sem jön az adatbázisból.
- **404 minden nem-saját ügyfélre**, a nem-uuid azonosítóra is, mielőtt
  bármi az adatbázisig érne (spec 21.3). A 404-es tesztek megírásukkor
  implementáció nélkül is zöldek voltak; pozitív kontrollt kaptak.

### c-2a: számlázási dokumentumok

- **A „tartozás” állapotfüggő, és az első változatom nem volt az.**
  Minden állapotban a `total − credited`-et mutattam „Fennálló” címkével, és a
  tesztem csak nyitott bizonylatot mért. A review futtatva mutatta meg, mi
  következett ebből:
  - a „Fizetve” szűrőn minden sor a teljes végösszeggel állt;
  - az érvénytelen és a leírt bizonylat is tartozást mutatott;
  - egy fizetés után jóváírt bizonylat tartozást mutatott ott, ahol az
    ügyfélnek járt vissza pénz.

  Most a Billing Domain `DocumentBalance`-a olvassa állapotonként: tartozás,
  fizetés után jóváírt összeg (a jóváírás-sorok `refund_due_minor`-jából,
  nem a `credited`-ből), leírt nettó, és visszafordításra váró ÁFA. Mind az öt
  állapotra van teszt, a fizetés előtti és utáni jóváírásra is. A második
  review két pontosítást hozott: (1) a jóváírás TÉNY, nem teendő, mert egy
  már kifizetett visszatérítés is örökre „visszatérítendőként” állt volna;
  (2) leírt bizonylaton a tartozás nem nulla, hanem más kategória, mert az ÁFA
  visszafordításáig a ledger 1200-a nem nulla.
- **Kézi ellenőrzésre váró adónál nincs kulcs.** A sor ilyenkor 0-t tart, és
  a számlázási út már most megtagadja, hogy ezt kulcsként kiírja, mert az azt
  állítaná, hogy az ügylet nulla kulccsal adózik.
- **Az adó a rögzített döntés**, nem a sorok aránya. A kulcsot a
  `RecordedDetermination::rateLabel()` formázza egész aritmetikával; a
  property-teszt mind a 10 001 bázispontot visszaolvassa.
- **A NAV-státusz nincs a képernyőn.** A `fiscal_documents.nav_status`-t senki
  nem írja, így mindig `not_reported` marad, miközben a Számlázz.hu
  bejelenti a számlákat. Kiírva minden számlára azt állítaná, hogy nincs
  bejelentve.
- **A fiskális állapot enumot kapott** (`FiscalDocumentState`). Egy szerződéses
  teszt a séma CHECK kényszeréhez köti, és egy másik minden képernyőn kiírt
  enumot mindkét szótárhoz.
- **`VtTable`, nem kézi táblázat.** Az első változatom kézzel épített
  `<table>`-t, pedig a komponens megvan a design rendszerben. Közben egy
  kitalált `--vt-border-width` tokent is a token-őr fogott meg; szélesség-token
  nincs, a hajszálvonal a CSS `thin` kulcsszava.
- **Egyenértékű mutáns, kimondva:** a kontrollerben a `rateLabel()` helyett
  float-os `bps / 100` nem bukik el, mert a PHP 8 a legrövidebb visszaolvasható
  alakot írja ki. A domain-metódust a property-teszt méri.

## Ledger — az érvénytelenítés visszafordítása (2026-09-24)

Ág: `fix/ledger-void-reversal`. A PR #46 reviewere találta; a tulajdonosnak
javasolt sorrend: az M5.1c-2b előtt, mert a pénz helyessége előrébb való.

- **A leképzés:** `billing_document.voided` → `4100 T` fennálló nettó,
  `2100 T` fennálló ÁFA, `1200 K` fennálló. Csak a fennállót fordítja vissza,
  mert a helyesbítő a maga részét a saját tételével már kivezette.
- **A publikált szerződés változatlan.** A webhook `total_minor`-ja továbbra
  is a bizonylat végösszege. A ledger belső mezőkből dolgozik
  (`ledger_outstanding_minor`, `ledger_outstanding_tax_minor`,
  `ledger_fx_as_of`), és ezek a webhook tiltólistáján vannak.
- **Determinisztikus esemény-azonosító** (`VoidEvent::idFor`, UUIDv5 a
  bizonylat azonosítójából). A naplótétel nem hivatkozik a bizonylatra, tehát
  csak az azonosító akadályozhatja meg, hogy a visszajátszás kétszer fordítsa
  vissza, amit a relay már visszafordított. Egy bizonylat csak egyszer
  érvényteleníthető, így bizonylatonként egy azonosító pontosan helyes. Az
  outbox mostantól a termelő által megadott azonosítót használja, ha van
  (eddig mindenre véletlent adott).
- **Visszajátszás:** `ventpay:ledger-backfill-voids`. Idempotens, az
  érvénytelenítés napjára könyvel (az átváltás az eredeti jegyzésen), és a
  lezárt hónapba eső tételt elutasítja és jelenti; a hónap újranyitása ember
  döntése.
- **Régi formátumú, még továbbítatlan esemény** (belső mezők nélkül) a
  leképezőn hangosan bukik, dead-letterbe kerül, és a visszajátszás könyveli
  le. Éles telepítés még nincs, ez csak fejlesztői adatbázist érinthet.
- **A biztonsági review három blokkolója — mind a saját javításomban:**
  (1) a devizás visszafordítás az érvénytelenítés napjának árfolyamán váltott
  át, és a forint-oszlopban maradvány maradt (127 EUR, 400→410:
  1200 = −1270). Most az eredeti véglegesítés jegyzésén vált át
  (`ledger_fx_as_of`), az időszak az érvénytelenítés napja marad; a 18-as
  aranyminta méri. Az aranyminta-futtató „nettó nulla” tesztje eddig nem töltött
  be árfolyamot, és csak a tétel-pénznem oszlopát nézte — most a forint-oszlopot
  is. (2) A „belső” mezők kimentek a webhookon, mert a publikált payload
  TILTÓlista; most `ledger_` előtaggal a tiltólistán vannak. (3) A visszajátszás
  lezárt hónapba is könyvelt, holott a leírás az ellenkezőjét állította; most
  elutasítja, és a dead-letterben ragadt véglegesítésű bizonylatot is.
- **Nyitva, megnevezve:** a relay késve lezárt hónapba könyvelhet, és a
  helyesbítő a saját napjának árfolyamán vált át (HUMAN-QUEUE #70,
  könyvelői döntés). Az érvénytelenítés mögött nincs fiskális sztornó: az
  Invoicing csak a `finalized` és a `credited` eseményre figyel. Ma a `void()`
  hívója csak teszt, de mielőtt bárki élesben hívná, kell egy voided → storno
  útvonal. Egy régi formátumú, továbbítatlan voided esemény ledger-hibája a
  webhook-kiküldést is elnyeli, mert a listenerek sorban futnak (fejlesztői
  adatbázison lehet csak ilyen esemény).
- **Egy leképező-hiba is előkerült:** a „minden összeg nulla” vizsgálat a
  payload minden összegét nézte, a publikáltat is, így a teljesen jóváírt,
  majd érvénytelenített bizonylat „két sor kell” hibára futott. Most csak a
  leképzés által hivatkozott szerepeket nézi. A hivatkozott, de hiányzó szerep
  továbbra is hangos hiba.
- **Két új aranyminta**, meglévő nem változott: `16-void-open`,
  `17-credit-then-void`. **Külön review-t kér (14. tiltás szelleme).**
- A két operátori üzenet (`ventpay:credit-document`, `ventpay:reverse-vat`)
  már nem állítja, hogy a ledgerbe „csak `LEDGER_AUTHORITATIVE` mellett” jut el.

### c-2b: fizetések, a tranzakció-raillel

- **A rail táblázat lett, nem `switch`.** `Record<Állapot, Jelölés>`, két
  életciklusra (előfizetés, fizetés). A TypeScript fordításkor megtagad egy
  állapotot pozíció és szín nélkül. A PHP-enumhoz a szerződéses teszt köti.
- **A typecheck bekerült a `make check`-be.** A szabály szerint a
  `npm run typecheck` zöldje nélkül nincs kész semmi, de eddig sem a
  `make check`, sem a CI nem futtatta. A CI-ban továbbra sem tud futni, mert a
  privát csomagokhoz `NPM_TOKEN` kell; helyben lefut, és hangosan kiírja, ha
  kimaradt.
- **Három szám, nem egy.** A review mérte: egy 10 000 Ft-os fizetés, rajta
  4 000 Ft ismeretlen kimenetelű visszatérítés és 6 000 Ft elvesztett vita,
  egészségesnek és „0 Ft visszautalva”-nak látszott, miközben az írási oldal
  (`committedOutflow`) már mindet elkötelezettnek számolta. Most
  `PaymentOutflow`: visszautalt (sikeres), folyamatban (feldolgozás, teendő,
  ismeretlen), vita miatt visszatartott. A szabály a Domainben él, és az írási
  oldal is onnan olvas; egy mutáns mindkét oldal tesztjeit egyszerre buktatja
  el. A lista és a bizonylat jelzi, ha a pénz egy része nincs a helyén.
- **A vita oka nem megy ki**, amíg a #28 nem képezi le domain-okra: ma a
  szolgáltató saját szókészlete lenne (`fraudulent`). A vita összege mellett
  látszik, hogy most visszatartott-e (`isWithheld()`).
- **A bizonylat részletnézete mutatja a hozzá tartozó fizetéseket és a
  visszautalt összeget.** Ez zárja le a c-2a nyitott kérdését: a „fizetés után
  jóváírva” mellett ott áll, mi ment vissza ténylegesen.
- **Szolgáltatói azonosító sehol.** A `pi_…`, `re_…`, `dp_…` és az
  idempotencia-kulcsok nem hagyják el a szervert; a leképezők a
  `PaymentRows`-ba kerültek, a 351 fizetési teszt változatlanul zöld.

### c-3a: dunning — olvasás, és a rail lépése

- **A rail dunning-lépése végre forrást kap.** M5.1b óta nyitott volt: a
  pulzus a behajtási lépéssel gyorsul (spec 20.2), de semmi nem mondta meg,
  hányadik kísérletnél tart egy előfizetés. `DunningBrowse::openStepsFor()`
  csak NYITOTT folyamatra ad lépést, így a rail nem pulzál egy lezárt
  behajtásra.
- **Az ütemterv azt mutatja, amit a rendszer TESZ — és ezt az első változat
  csak állította.** Minden lépést felsorolt, és csak azt jelölte, kész-e; a
  review futtatva mutatta meg, hogy egy lopott kártya miatt leállított
  folyamat hátralévő három lépése „tervezett”-ként állt, az ügyfélre váró
  folyamat jövőbeli időpontokat mutatott, és az elhalasztott kísérlet valódi
  időpontja sehol nem látszott. Most minden lépés állapotot kap
  (`ScheduleStepStatus`): kész (a tényleges kísérlet időpontjával), következő
  (a valódi `next_attempt_at`-tel), tervezett, ügyfélre vár, elmarad.
- **A rail lépése a haladóbb nyitott folyamaté** (több dokumentum, több
  folyamat — egy csupasz `pluck` véletlenszerűen választott), és **csak lejárt
  előfizetésnél megy ki**: a lista a `readonly` szerepkörnek is látszik, a
  szám csak ott kerül ki, ahol a rail használja. Ez tudatos kitétel.
- **Hatókörön kívüli, meglévő hiba, vizsgálandó (író oldal):** ha egy
  `awaiting_customer` folyamatra új `payment.failed` érkezik, a
  `recordFailure` az `attemptAt(attempts + 1, started_at)` időpontot számolja,
  ami egy régi folyamatnál múltbeli — a következő futás azonnal terhel, akár
  hétvégén is, megkerülve a `business_hours_only`-t. **És még egy:** a
  `recordAttempt` a kísérlet-sort és az `attempts`/`next_attempt_at` frissítést
  nem egy tranzakcióban írja; ha a kettő között megszakad, a következő futás
  újra esedékesnek látja a folyamatot — hogy ebből dupla terhelés lesz-e, az a
  Payments idempotencia-kulcsán (`payment:{uuid}:{ordinal}`) múlik, nincs mérve.
  **Mindkettőt a c-3d (felülbírálás) előtt kell megnézni**: ugyanazt a kódot
  érinti.
- **Két szókészlet enumot kapott** (`DunningState`, `DunningAttemptOutcome`),
  szerződéses teszttel a séma CHECK-jeihez kötve.
- **A felülbírálás külön csomag (c-3d).** A spec kéri, de ez írás
  pénzügyi következménnyel — leállít vagy újraindít egy terhelést —, és az
  admin felület első ilyenje: idempotencia-kulcs, audit, indok és
  szerepkör-döntés kell hozzá.

### c-3b: ledger — olvasás

- **Újrahasznosított olvasók.** A tételek a meglévő `Journal`-on jönnek (a
  reporting API is ezt használja), az időhatárt egyszer olvasva, hogy a lap és
  a teljesség-jelző ugyanazt a halmazt írja le; az egyenlegek a
  `LedgerBalances`-on. Új olvasó csak a számlatükörhöz és a lezárt hónapokhoz
  kellett (`LedgerBrowse`).
- **A képernyő kimondja**, ha a számok provizórikusak, és ha a napló
  visszatartott tételt jelez — egy hiányos lista, ami teljesnek látszik, pont
  az, amit a jelző megelőz.
- **A számlatípus enumot kapott** (`LedgerAccountType`), a CHECK-hez kötve.
- **Könyvelői kérdés, felvéve a HUMAN-QUEUE #1-be:** a leírás a `5300`-ra
  könyvel, a `5300` neve viszont „Árfolyam-különbözet”.
- A rekonciliációs tételek megmagyarázása írás, a felülbírálással együtt
  külön csomag.

### c-3c: tokenek — olvasás

- **Pénztárcák és mozgások**, `finance` szerepkörtől, mert a token-egyenleg a
  2300-as kötelezettség. A tokenek egységek, nem pénz: egész számként mennek ki.
- **A nyitott tételek abban a sorrendben állnak, amiben a rendszer fogyasztja
  őket**, vagyis a `sequence` szerint, ahogy a FIFO. A `created_at` egy kérésen
  belül egyezik, és a véletlen azonosító döntene; a régi rendezés négy futásból
  négyszer bukott a teszten.
- **A fogyasztó alkalmazás szövegei nem mennek ki** (`reference`,
  `consumption_key`): harmadik fél szövege, amibe a jelentők felhasználóneveket
  és címeket írnak.
- **Csomagok nincsenek a képernyőn**, mert token-csomag entitás nem létezik —
  a vásárlás egy tranzakció, a `token_package.purchased` egy ledger-esemény. A
  token-ÁFA csomag (M6.4b, #52) nyúl ide.
- **A review után (SHOULD-ok):** a mozgások lapozva jönnek, a legújabb elöl
  (`sequence` szerinti kulcs; egy pénztárcán aláírásonként egy mozgás van, tehát
  százezres lista is lehet). A lejárt, de még le nem söpört tétel `expired`
  jelzést kap és „Lejárt — leírásra vár" felirattal látszik. A tételek maradéka
  tételenkénti korrelált összeg, mint az írási oldalon, nem a bérlő összes
  allokációjának csoportosítása. Az „alacsony egyenleg" a backendtől jön
  (`TokenWallet::isLow()`, ugyanaz a `<=`, mint a bejelentésé). Rögzített
  invariáns: a nyitott tételek maradékának összege = `max(egyenleg, 0)`.
- **Talált hiba az írási oldalon, még nincs javítva:** a lejárt, de még le nem
  söpört tétel **elkölthető** — a `DatabaseTokenWallets::openLots()` nem szűr
  `expires_at`-ra, a spec 16.2 szerint a lejárt token elvész. Ha a söprés késik
  vagy elbukik, a fogyasztás lejárt tokent von le, és a 2300 → 4200 átvezetés
  rossz jogcímen történik. **✅ Javítva külön PR-ban (M5.1c-3c+), lásd lent.**

### c-4a: katalógus — olvasás

- **Planok, verziók, árak, feature-ök, kuponok**, `finance` szerepkörtől: árak
  és kuponkódok — egy élő kuponkód beváltható kedvezmény, nem puszta szám.
  Csak olvasás; a katalógus írása az API-n megy.
- **„Árusított verzió" = az utolsó KÖZZÉTETT**, ugyanaz a definíció, mint a
  `Catalogue::currentVersion()`-é. Közzétett verzió nélkül a plan „még nem
  árusítható" jelzést kap, és a `currentVersion` null, nem nulla.
- **Minden összeg formázva megy ki, a százalék is.** A bázispontból százalékot
  osztani számolás, tehát a `Percentage::formatted()` teszi, egész
  aritmetikával; property-teszt méri, hogy a formázott alakból a bázispont
  bitre visszaáll. A sáv fix díja null, ha nincs, hogy a képernyőnek ne kelljen
  pénzt nullához hasonlítania.
- **A feature kerete null = korlátlan**, nem nulla — a nulla keret tiltás.
- A `pricingModel` és a `couponDuration` szótárblokkot a szótár-szerződés az
  enumhoz köti. A c-4 kettévált: a connectorok titkot cserélnek és éles
  kapcsolót mutatnak, az külön review-kört érdemel.
- **A review-ból, későbbre:** a `plans.product_id` egyszerű FK, nincs
  `(tenant_id, product_id)` összetett FK, mint a többi katalógus-hivatkozáson.
  Ma nem szivárog (az inner join RLS alatt elrejti), de a megerősítés a
  katalógus-írások csomagjába tartozik.

### c-4b: connectorok — olvasás

- **Gateway-fiókok, invoicer-fiókok, éles kapcsolók, driverek**, `owner`
  szerepkörtől (a spec super_admin-ja). Csak olvasás; teszt méri, hogy a
  `/admin/connectors` alatt nincs író útvonal.
- **Titok nincs a képernyőn, mert nincs tárolva:** a hitelesítők env-ből
  jönnek, amíg a kms nem él (#22). A képernyő a hitelesítő FORRÁSÁT mutatja, és
  kimondja, hogy nincs mit cserélni. A szolgáltató azonosítói (`acct_…`,
  `we_…`) sem mennek ki — a webhook-végpontból csak annyi, hogy be van-e állítva.
- **Az éles kapcsoló „be” csak pontosan `true`-ra**, ugyanazzal a próbával,
  amit a `LiveSwitch` a live adapter építése előtt alkalmaz. A driver mellette
  látszik: egy bekapcsolt kapcsoló null driverrel semmit nem mozgat.
- **A spec három írása (titokcsere, gateway-kapcsoló, invoicer-rádiógomb)
  a HUMAN-QUEUE #71-re került:** az első a #22-n áll, a második séma és
  szemantika, a harmadik fiskális sorszámtartományt vált.

### c-3c+: a lejárt token fogyasztáskor elévül (írási oldal)

- **A hiba:** a fogyasztás a lejárt, de még le nem söpört tételből is levont —
  a `openLots()` nem szűrt lejáratra, és a fedezet a teljes egyenleget
  számolta. Késő vagy elbukott söprés mellett a vevő olyan tokent költött el,
  ami a spec 16.2 szerint már nem az övé, és a 2300 → 4200 átvezetés
  fogyasztásként ment elévülés helyett.
- **A javítás:** a fogyasztás a pénztárca zárja alatt ELŐBB leírja a tárca
  lejárt tételeit (a söprés saját, kiemelt `expireLot()`-jával: `expiry`
  mozgás, `token_wallet.expired` esemény, audit, küszöb-jelzés), és csak utána
  nézi a fedezetet. A határ ugyanaz, mint a söprésé: a lejárat pillanatában
  lejárt.
- **Az elutasítás nem gurítja vissza az elévülést:** a fedezethiányt a
  tranzakció VISSZAADJA, és csak utána dobja — különben a leírás visszagurulna,
  és a lejárt token a söprésig a tárcán ülne.
- **Ha egy leírást az adatbázis megtagad** (lecsökkentett overdraft-keret),
  az savepointban bukik, logol, a fogyasztás nem 500, és a le nem írt maradék
  nem számít fedezetnek; a `openLots()` lejárt tételt akkor sem ad allokációra.
- **Egy meglévő versenyteszt tartalmát át kellett írni:** a „közben elköltött
  tétel” esete egy lejárt tétel elköltésével idézte elő a versenyt — pont azzal,
  amit a spec tilt. A teszt célja (a zár alatti újraolvasás) megmaradt: most a
  párhuzamos fogyasztás lapse-e írja le a tételt, és a söprés nem írhatja le
  másodszor.
- **Aranyminta-fixture nem változott**; a ledger a meglévő
  `token_wallet.expired` leképzést kapja.
- **A két review MUST-ja, javítva:** az elévülés és az allokáció két külön
  `now()`-t olvasott; másodpercváltáskor egy pont akkor lejáró tétel a
  fedezetbe még beleszámított, az allokációból már kiesett — fedezetlen
  fogyasztás 0-s keret mellett, és később ugyanazok a tokenek elévülésként
  másodszor is bevétellé váltak volna. Most a fogyasztás EGYSZER olvassa az
  órát. Védőháló is került mögé: az allokáció nem hagyhat több fedezetlen
  részt, mint amennyit a tételek nem fedhetnek — ha mégis, az egész
  visszagurul (500 a dupla bevétel helyett).
- **A review SHOULD-jai:** a fogyasztáskori elévülés aktora a RENDSZER, a
  kiváltó fogyasztás kulcsa a `changes`-ben áll; a versenyben ütköző kulcs
  (`ConsumptionKeyReused`) szintén visszaadva, nem dobva, hogy az elévülés
  megmaradjon; a savepointban keletkező holtpont/szerializációs hiba
  továbbmegy (a külső tranzakció már abortált); a küszöb-jelzés a
  költhető egyenlegből dönt; a 409 elérhető mennyisége nem lehet negatív.
- **Nyitva, follow-up:** az olvasási oldal (`balance()`, `balance_after`, az
  admin képernyő) a le nem söpört lejárt tokent még egyenlegként mutatja —
  az admin képernyő jelöli (`expired`), az API nem.

### c-3d0: a dunning két írási hibája (a felülbírálás előtt)

- **Múltbeli következő kísérlet.** Egy `awaiting_customer` folyamatra érkező
  új, újrapróbálható hiba a `started_at`-tól számolt fokot kapta; egy régi
  folyamatnál ez múltbeli, és a következő futás azonnal terhelt — hétvégén
  is, a `business_hours_only`-t megkerülve. Most `DunningSchedule::notBefore()`:
  ha a fok elmúlt, a következő kísérleti óra jön (ma, ha még előttünk van,
  különben holnap), munkanapra tolva, ha a bérlő csak munkanapon terhel.
- **Nem tranzakciós kísérlet-rögzítés.** A `recordAttempt` a kísérlet-sort és
  az `attempts`/`next_attempt_at` frissítést külön írta. Megmérve, mi múlt
  rajta: egy sikertelen fizetést a `collect()` soha nem használ újra, tehát a
  megszakadás utáni újrafutás ÚJ fizetési sort nyit, új kulccsal — a
  szolgáltató nem ismeri fel ismétlésként. Dupla pénzt nem terhelt (a sikeres
  fizetést a bizonylat állapota, az élőt a `payments_one_live_per_document`
  index fogja meg), de egy elutasított kártyát ütemen kívül újra megkérdezett.
  Most egy tranzakció, a folyamat sorának zárja alatt.
- **A review MUST-ja:** a sikertelen kísérlet UTÁNI fok is a `started_at`-tól
  számolódott, tehát egy felélesztett régi folyamat a második, harmadik,
  negyedik fokot is a múltba kapta — óránként egy terhelés, az ütemterv egy
  délután alatt elfogyott. A `notBefore()` itt is fut.
- **Átfedő futás:** a zár sorba állítja a két futást, és a második egy újabb
  fokot égetett volna el. Most a hívó átadja, milyen időpontra látta
  esedékesnek a folyamatot (`scheduledFor`), és a zár után akkor áll félre,
  ha ARRA a pillanatra már van kísérlet-sor. Nem a `next_attempt_at`
  elmozdulásán múlik: azt a `payment.failed` listener is mozdítja, és ha
  előbb ér oda, egy megtörtént kísérlet rögzítetlen maradna (ezt a második
  review fogta meg az első változatban). Az átfedő futás a kártyát ettől még
  megkérdezi — az őr a terhelés UTÁN van; az (a) pont oldja meg.
- **A kártya leválasztása a commit UTÁN** fut: a `detachPaymentMethod`
  szolgáltatót hív, és helyben ELŐBB választ le; tranzakción belül egy
  szolgáltatói hiba a helyi leválasztást is visszagurítaná. Ez az ág normál
  úton elérhetetlen (a `settle()` már leválasztotta), ezért teszt nem méri —
  kimondott rés.
- **Nyitva, a c-3d elé:** (a) ✅ *a c-3d1-ben lezárva, más formában: nem „folyamatban” kísérlet-sor, hanem foglalás a folyamat során, lásd lent* — a szolgáltatói hívás és a `recordAttempt`
  közötti rés — ott egy összeomlás után a következő futás újra kérdez; a
  valódi megoldás egy „folyamatban” kísérlet-sor a terhelés ELŐTT, amit a
  `due()` kihagy. (b) A `deferred`/`conflicted` újraütemezés (`now + N s`)
  nem nézi a `business_hours_only`-t: egy pénteki szolgáltatói kiesés után
  szombaton is próbálkozik. (c) Egy `schedule_days` 0 (azonnali első fok)
  most a következő kísérleti órára kerül, ha a folyamat az óra után nyílik —
  az alapértelmezés `[1,3,5,7]`, ma hatása nincs.
- **És a levél a commit UTÁN megy** (`afterCommit`): a tranzakción belül
  küldve egy visszagurult állapotról is szólt volna az ügyfélnek. Ma a null
  mailer logol, de a ventMail bekötésekor ez már valódi levél lenne. Egy
  commit utáni levélhiba logol, és nem állítja meg a bérlő futását.

## Tulajdonosi döntések (2026-09-24)

A sor minden további tétele döntésen állt; a tulajdonos mind a négyben az
ajánlott utat választotta:

| Tétel | Döntés |
|---|---|
| c-3d dunning felülbírálás | `finance` szerepkör, kötelező szöveges indoklás, audit, idempotencia-kulcs; előtte a terhelés előtti foglalás (c-3d1) |
| c-5 Playwright | a `@playwright/test` dev-függőség felvehető; belépés csak `APP_ENV=testing` alatt regisztrált, aláírt, rövid életű munkamenet-útvonallal, ami élesben nem is létezik (szerződéses teszt méri) |
| M5.2b SDK | a ventPay generál: artisan parancs a `ventpay-v1.yaml`-ból TypeScript típusokat ír a repóba, szerződéses teszt bukik eltérésnél; az SDK-repó ezt a fájlt veszi át. Új függőség nincs, CI-ben `NPM_TOKEN` nélkül is fut |
| M6.4b token-ÁFA | először TERV a teljes láncról (token-csomag katalógustétel, árazás, Tax-bontás, bizonylat és fiskális számla, 2300/4200 tételenkénti értékelés), jóváhagyás után építés |

Sorrend: c-3d1 → c-3d → c-5 → M5.2b → M6.4b terv.

### c-3d1: foglalás a terhelés ELŐTT

- **A hiba:** minden őr a terhelés UTÁN volt (egyedi index, majd sorzár):
  eldöntötték, ki RÖGZÍTI a kísérletet, de egy átfedő futás — a scheduler csak
  harminc percig tartja szét őket, egy kézi `--tenant` futás bármikor átfed —
  a kártyát ettől még megkérdezte.
- **A javítás:** `DunningProcesses::claim()` a folyamat sorának zárja alatt
  lefoglalja az esedékes pillanatot (`attempt_claimed_at`,
  `attempt_claimed_for`, lejárat: `claim_lease_seconds`, alapból két óra), és
  a `RunDunning` csak foglalással terhel. A rögzítés a foglalást feloldja.
- **A terhelés és a rögzítés közötti rés is zárva:** ha egy futás foglalt,
  majd meghalt, a lejárt foglalást átvevő futás ELŐBB megkérdezi a Payments-t
  (`latestOffSessionFor(dokumentum, foglalás óta)`), és ha született fizetés,
  azt rögzíti a foglalás pillanatára — sikeresként, sikertelenként, vagy
  függőben lévőnél halasztásként —, nem terhel újra. Lemondott fizetés nem
  válasz: akkor a kártyát kérdezi.
- **A két review után:** (1) BÁRMELY lejárt foglalás elhagyott, nem csak az
  azonos pillanatra szóló — a `payment.failed` listener a halott futás után
  elmozdíthatja a `next_attempt_at`-et, és akkor ugyanarra a fokra másodszor
  terhelt volna; a talált fizetés a foglalás SAJÁT pillanatára rögzül. (2) A
  Payments-kérdés csak OFF-SESSION fizetést talál (`latestOffSessionFor`): az
  ügyfél saját portálfizetése nem dunning-kísérlet, és egy rossz kódja nem
  választhatja le a portálon használt kártyát. (3) A függőben lévő (in-doubt)
  fizetés — `requires_confirmation`, `processing`, `unknown` — HALASZTÁS, nem
  bukás: korábban hibakód nélküli „failed”-ként egy fokot égetett, és egy
  szolgáltatóig el sem jutott kérés az összes fokot, majd a létra a tartozást
  leírta. A halasztási plafon a soha fel nem oldódó fizetést operatív
  riasztássá teszi. (4) A foglalás a terhelés ELŐTTI kivételnél feloldódik,
  a terhelés UTÁNI kivételnél (a rögzítés bukik) BENT MARAD — ez az egyetlen
  nyoma, hogy a kártyát megkérdezték, és a lejárata után a Payments-t kérdezik
  meg (a harmadik review-kör fogta meg, hogy az első változat ekkor is
  feloldotta); a feloldás a foglalás idejére is szűr; az ügyfélre várva
  parkoló folyamat nem tart foglalást; a rögzítés csak a SAJÁT pillanata foglalását oldja fel (egy
  `scheduledFor` nélküli hívás — a c-3d felülbírálása — egy másik futás élő
  foglalását nem törli); a lezárt folyamat nem tart foglalást; a lejárat
  alsó korlátja tíz perc.
- **A harmadik kör MUST-ja:** egy elhagyott foglalás átvétele a foglalás
  idejét a saját idejére írta, így két egymást követő rögzítési hiba után a
  „mióta” a halott futás fizetése mögé csúszott, és a kártyát újra
  megkérdezték. Most a lánc EREDETE (`attempt_claim_origin_at`/`_for`) minden
  átvételen megmarad, és a keresés onnan indul, a rögzítés arra a pillanatra.
- **Nyitva a c-3d0-ból:** (b) a `deferred`/`conflicted` újraütemezés
  hétvégéje; (c) a `schedule_days` 0 viselkedése.
- **Új, régi hiba a Payments-ben, KÖVETKEZŐ CSOMAG (c-3d2), a c-3d előtt:** a
  Stripe egy off-session elutasításnál az intentet `requires_payment_method`
  állapotban hagyja, amit a `collect()` ÉLŐ fizetésnek tekint, és a következő
  fokon szolgáltatói hívás nélkül visszaadja — a dunning ezt bukásként
  rögzíti, és az ütemterv kártyakérdezés nélkül fogy el. A javítás iránya: a
  dunning-terhelés egy `requires_payment_method` fizetésen új kísérletet
  indít (`retryWith` útja, növekvő ordinal), nem a régi választ adja vissza.
- **Apró, nyitva:** a `recovered` számláló túlszámol, ha az elhagyott fizetés
  rögzítése a félreállási ágra fut — csak riportszám.
- **A c-3d kötelező feltétele:** a felülbírálás `scheduledFor` nélkül rögzít,
  tehát egy futás élő foglalását érintetlenül hagyja — és NEM terhelhet
  foglalás nélkül: ha a felülbírálás terhelést indít, maga is `claim()`-mel
  kell hogy kezdje.

### c-3d2: az elutasított off-session fizetés új kísérletet kap

- **A hiba (régi, a #56 biztonsági review-ja találta):** a Stripe egy
  off-session elutasításnál az intentet `requires_payment_method` állapotban
  hagyja, és a `collect()` ezt ÉLŐ fizetésnek tekintette: a következő
  dunning-fokon szolgáltatói hívás nélkül visszaadta. Egyetlen elutasítás után
  az egész ütemterv kártyakérdezés nélkül fogyott el.
- **A javítás:** egy off-session terhelés egy `requires_payment_method`
  fizetésen ÚJ KÍSÉRLET — a `retryWith` útján, amit az ügyfél is használ egy
  másik kártyával: új ordinal, új idempotencia-kulcs, egy fizetés a
  történetével. Nem próbál újra: a `requires_action` (az ügyfélre vár) és a
  függőben lévő állapotok (a pénz már mozoghat). A jóváírás-ütközés őre a
  retry ELŐTT fut.
- **A foglalás-helyreállítás igazítva:** a `latestOffSessionFor` mostantól a
  KÍSÉRLET idejére szűr (`payment_attempts.attempted_at`), nem a fizetési
  sor keletkezésére — egy órája kérdezett újrapróbálás egy napokkal korábbi
  soron ül.
- **A két review után (JAVÍTANDÓ → javítva):**
  - (biztonsági MUST) egy félbeszakadt retry — a szolgáltató már terhelt, a
    rögzítés meghalt — a fizetést `requires_payment_method`-ban hagyta, és a
    következő fok új kulccsal másodszor is terhelt volna. A `retryWith` most
    a szolgáltatói hívás ELŐTT feltételes UPDATE-tel `requires_confirmation`-be
    viszi a fizetést (két versenyző retry közül csak egy jut át), és nem
    próbál újra, amíg bármely kísérlet függőben van. Egy félbeszakadt retry
    így függőben marad (a dunning halaszt), nem terhel újra.
  - (MUST) csak mandátumos, eleve off-session fizetést próbál újra: egy
    portálon indított fizetés retryje ügyfél által indítottként ment volna ki
    mandátum nélkül.
  - (MUST) csak újrapróbálható okra (`isRetryable`): `authentication_required`
    és a használhatatlan kártya nem.
  - (SHOULD) csak nyitott dokumentumon; a jóváírás-ütközés őre a retry előtt.
- **Nyitva:** a retry új PaymentIntentet nyit, a régit nem vonja vissza a
  szolgáltatónál; egy on-session kliensnél maradt régi `client_secret`-tel a
  régi intent is megerősíthető volna. És nincs dunning-szintű
  végponttól-végpontig teszt a két fokon két kérésre (a Payments-szintű teszt
  a szerződést méri).

### c-3d: a dunning felülbírálása — az admin első pénzmozgató írása

- **A tulajdonos döntése szerint (2026-09-24):** `finance` szerepkör, kötelező
  szöveges indoklás (legalább tíz karakter), audit, idempotencia-kulcs.
- **Két művelet, egyik sem terhel közvetlenül.** *Átütemezés*: a következő
  kísérlet most vagy legfeljebb harminc nappal később — a terhelést a
  szokásos futás végzi, a foglalással (c-3d1) és minden őrével. *Leállítás*:
  a folyamat `stopped`, `admin_override` okkal; aktív és ügyfélre váró
  folyamaton. Ügyfélre váró folyamat nem ütemezhető át — ott az ügyfél lépése
  kell.
- **Élő foglalás alatt mindkettő 409:** egy futás épp a szolgáltatónál van, és
  a felülbírálás azzal versenyezne. (A c-3d1 kötelező feltétele: a
  felülbírálás nem terhel foglalás nélkül — itt egyáltalán nem terhel.)
- **Az audit aktora a személy**, a ventSSO pszeudonim alanyával
  (`AuditActor::member`), soha nem az e-mail-címmel; a `changes` az indoklást
  és azt, hogy miből mire.
- **Idempotencia:** a meglévő `idempotency` middleware, elé egy
  `admin.tenant` middleware köti a munkamenet bérlőjét (a kulcs bérlőnkénti).
  Ugyanaz a kulcs kétszer: egy írás, ugyanaz a válasz; más kéréssel: 422. A
  képernyő szándékonként egy kulcsot generál, és csak sikeres írás után újít.
- **A képernyő** a backendtől kapja, melyik művelet elérhető (`overrides`),
  ugyanazokkal az állapotokkal, amiket az írás kikényszerít.
- **A két review után (mindkettő JAVÍTANDÓ → javítva):**
  - (MUST) egy validációs hiba után a kulcs beragadt: a webes űrlap hibája
    302-es átirányítás, amit az idempotencia-middleware sikernek vett és
    eltárolt, így a javított újraküldés 422-t kapott. A middleware most
    elengedi a kulcsot, ha az átirányítás EBBEN a kérésben villantott hibát.
  - (MUST) az eltolás nélküli időpont (a `datetime-local` mező alakja) UTC-ként
    értelmeződött: „péntek 23:00” Budapesten szombat 01:00 lett. Most a
    bérlő zónájában értendő, és a határokat is ebből méri.
  - (biztonsági SHOULD) a bérlő hétvége-szabálya a személy választására is
    áll (a következő munkanap kísérleti órájára tol, az audit rögzíti a kért
    és a beállított időpontot is); és minimális szünet a kártya legutóbbi
    válasza óta (`override_min_interval_hours`, alapból 4) — különben a
    „most” minden bukás után órák alatt elégetné az ütemtervet.
  - Az elutasítás (élő foglalás, lezárt folyamat, túl korai) nem nyers
    hibaoldal, hanem az űrlap saját hibazsákjában lefordított üzenet; a két
    űrlapnak külön hibazsákja van; a leállítás megerősítést kér; a siker
    visszajelzést kap; az „elérhető-e” szabály a Dunning Domainben él
    (`DunningProcess::canBeRescheduled/canBeStopped`), az írás és a képernyő
    is azt hívja.
  - Az indoklás személyesadat-kockázata: HUMAN-QUEUE #72.
- **Nyitva:** a szerver validációs üzenetei angolul jönnek (nincs `lang/`).
- **A második kör után:** (MUST) a minimális szünet a BEÁLLÍTOTT időponthoz
  mér, nem a kattintáshoz — a fizetésnapra tolás a biztonságos irány, és
  sosem tiltható (az első változat egy hat nappal későbbi átütemezést is
  tiltott; a tesztje az `assertRedirect` miatt a hibás átirányításra is
  átment, most `assertSessionHasNoErrors` is ellenőrzi). A függőben lévő,
  fizetéssel rögzített kísérlet is kérdezésnek számít. Az időpont szigorú
  formátumú (`tomorrow`, `+2 hours` nem). A képernyő a TÉNYLEGESEN beállított
  időpontot mondja ki, a bérlő zónájában, és azt is, ha a hétvége-szabály
  tolta; a leállítás visszajelzése a panelen kívül van, mert a panel
  leállítás után eltűnik.
- **Tudatosan elfogadva:** a hétvége-tolás a 30 napos plafonon legfeljebb két
  nappal túlvihet (30. nap szombat → 32. nap hétfő). A plafon a kért
  időpontra vonatkozik; a tolás az audit `requested`/`to` mezőjéből látszik.

### c-5: Playwright mind a 11 képernyőre

- **`make e2e`**: build, a SAJÁT `ventpay_e2e` adatbázis újraépítése
  (`ventpay:e2e-prepare`: létrehozás, `migrate:fresh`, `E2eSeeder` példa-
  adatokkal), majd `playwright test` egy valódi `artisan serve` ellen. A
  parancs megtagadja a futást, ha nem `testing` a környezet, nincs bekapcsolva
  az e2e-kapcsoló, vagy az adatbázis neve nem `_e2e`-re végződik — mert az
  első lépése `migrate:fresh`.
- **A belépés** (`/__e2e/login`) csak `APP_ENV=testing` ÉS `VENTPAY_E2E=true`
  mellett regisztrálódik; bármelyik egymagában kevés, élesben az útvonal nem
  is létezik. Szerződéses teszt méri (`E2eLoginIsTestingOnlyTest`). Az alany
  `e2e-<szerepkör>`, egy auditsorban is azonnal felismerhető.
- **Amit mér (17 teszt):** mind a 11 képernyő (plusz a kupon- és a
  platform-nézet) renderel, a bérlő adatát mutatja, és nincs konzolhiba vagy
  szerverhiba egyetlen kérésen sem; minden listáról megnyílik a részletnézet;
  a money rail ott van, és szóban is kimondja az állapotot; a `readonly` a
  személyes és pénzügyi képernyőkön 403-at kap; a dunning felülbírálás egy
  valódi átütemezéssel, a képernyő visszajelzésével. Ellenőrizve, hogy egy
  eltört oldalon bukik.
- **Az e2e-szerver környezete** a `playwright.config.ts`-ben: futásonként
  eldobható `APP_KEY`, fájl-munkamenet és -gyorsítótár (Redis nélkül),
  `.invalid` ventSSO-kibocsátó, megemelt admin-ütemkorlát. Titok nem kerül a
  repóba.
- **Nincs a CI-ben és a `make check`-ben:** a privát design-csomagokhoz
  `NPM_TOKEN` kell (tulajdonosi lépés), és böngésző. A `make e2e` ezt
  hangosan kimondja, ha a csomagok hiányoznak, nem csendben lép tovább.
- **A biztonsági review után:** (MUST) az előkészítő a konfigurációs kulcsot
  nézte, nem azt az adatbázist, amit a `migrate:fresh` töröl — egy
  `DB_OWNER_URL` vagy egy eltérő nevű tulajdonosi kapcsolat mellett a dev
  adatbázis ürült volna ki. (A javítás közben egy teszt élőben meg is mutatta:
  csak az alapértelmezett kapcsolat nevét átírva a parancs továbbment.) Most
  megtagadja a futást, ha URL-alapú beállítás van, ha nem a `pgsql` az
  alapértelmezett, vagy ha a két kapcsolat neve eltér — és a `migrate:fresh`
  előtt mindkettőn lekérdezi a `current_database()`-t. (SHOULD) A belépő
  útvonal futásidőben is ellenőrzi a kaput, így egy e2e alatt épített
  útvonal-cache sem nyitja meg máshol; a `to=` csak helyi útvonal lehet; a
  munkamenet teljesen újraindul.
- **Tudatosan elfogadva:** a `ventpay:provision-db` a klaszter-szintű
  alkalmazás-szerepkör jelszavát állítja — ugyanígy tesz minden `make test`
  futás is a Pest-készletben, tehát az e2e ezen nem változtat.
- **Az általános review után:** (MUST) a „részletnézet megnyílik” teszt a
  katalógusnál a kupon-fülre kattintott, és egy 4xx-es részletnézetet sem
  vett volna észre (az Inertia modalban mutatja, az URL nem vált). Most
  listánként külön teszt: a REKORD linkje, az URL-nek a rekordra kell váltania,
  a részletre jellemző szövegnek látszania kell, és a navigáció 4xx-e is
  hiba. A főkönyv és az audit is adatot ellenőriz (a seeder a Ledger saját
  `post()` útján könyveli a nyitott számlát, és a prepare felépíti az
  egyenleg-nézetet); kísérlet-sorok is kerültek a seederbe. A seedernek saját
  kapuja van. A `make e2e` csomagok nélkül nem nullával lép ki, és maga
  telepíti a böngészőt; a szerver `--no-reload`-dal fut (különben egyes
  gépeken nem kapja meg az e2e-környezetet). Az átütemezés-teszt a teljes
  falióra-időpontot méri, nem csak a napot. 22 teszt.

## M5.2b — az SDK típusai az OpenAPI-ból (2026-09-25)

A tulajdonos döntése szerint (2026-09-24) a ventPay generál, az SDK-repó
átveszi.

- **`make sdk-types`** a `docs/openapi/ventpay-v1.yaml`-ból írja a
  `sdk/ventpay-v1.ts`-t: minden séma típusként (objektum, kötelező mezők,
  nullable, enum, tömb, hivatkozás, `allOf`, térkép), a leírások JSDoc-ként, és
  egy `operations` térkép (`operationId` → metódus, útvonal). A fejléc és egy
  exportált konstans (`VENTPAY_OPENAPI_SHA256`) a leírás hash-ét hordozza —
  az SDK-repó ebből látja, melyik változatot vette át.
- **Új függőség nincs:** a generátor fejlesztői eszköz (`tests/Support/Sdk`,
  a szerződéses tesztek YAML-olvasójával), nem alkalmazáskód, és a CI-ben
  `NPM_TOKEN` nélkül is fut.
- **A szerződéses teszt** (`SdkTypesInSyncTest`) bitre összeveti a commitolt
  fájlt a generálttal: egy `/v1`-változás a típusfájl nélkül, vagy a
  generált fájl kézi átírása, piros. Ismeretlen séma-szerkezetre (pl.
  `oneOf`) a generátor megáll, nem talál ki típust.
- **A TypeScript-fordító elfogadja** a kimenetet (`tsc --strict`), és a
  `make types` ezt minden futáskor újra ellenőrzi, ha a csomagok telepítve
  vannak.
- **A szerződés-őr review-ja után:** az első változat csak a
  `components.schemas`-t járta be, a végpontok INLINE kérés- és
  válasz-törzseit nem — a 18 műveletből 9 típus nélkül maradt, és egy
  `/v1`-mezőátnevezés (a reviewer kipróbálta) bájtra azonos kimenetet adott,
  vagyis a drift-teszt zöld maradt volna. Most minden művelet kap paraméter-
  (`…Params`), kérés- (`…Request`) és válasz-típust (`…Response`), és egy
  teszt méri, hogy egy inline mező átnevezése megváltoztatja a kimenetet. A
  fejléc kimondja: az `amount_minor` a `Number.MAX_SAFE_INTEGER`-ig pontos, és
  a kliens nem számol vele. A második körben: a `$ref`-fel megosztott
  útvonal-paraméterek (`SubscriptionId`, `PlanVersionId`) szűrés előtt nem
  oldódtak fel, és hat művelet paraméter-típusa csendben kiesett — most
  feloldódnak (az útvonal-szintű paraméterek is), a feloldhatatlan hivatkozásra
  a generátor megáll. A generált fájl `tsc`-ellenőrzése nem függ a privát
  csomagoktól, ezért bárhol fut, ahol TypeScript van.
- **Hátravan (másik repó):** a `venture-sdk` `pay` kliensét a generált
  típusokra kell cserélni — ma kitalált alakot hordoz (`amount: number`,
  nincs minor unit), ami a `/v1`-gyel ellentmondásban van. A csere a
  `venture-sdk` repóban külön PR; a kiadás (tag) a tulajdonosé. **Az app-repó
  őre a `venture-sdk` szerkesztését tiltja** — a teendő pontos leírása:
  HUMAN-QUEUE #74.

## M6.4b — a token-ÁFA terve (2026-09-25)

A tulajdonos döntése szerint (2026-09-24) előbb terv, jóváhagyás után építés.
A terv: `docs/m6-4b-token-afa-terv.md` — a teljes lánc (token-csomag a
katalógusban, egyszeri bizonylat, adómotor, fiskális számla, fizetés után
jóváírt tétel, tételenkénti érték a 2300 → 4200 felszabadításhoz, főkönyvi
leképzések, aranyminták, API, migrációk), hét kérdéssel és nyolc PR-ra
bontva. **A feltárás egy nagyobb hiányt is talált:** ma egyetlen bizonylat
sem kap adót (HUMAN-QUEUE #73).

## Tulajdonosi döntések (2026-09-26) — a zárás előtti sor

A tulajdonos sorrendje: **#73** (az adó bekötése; a #45 kulcsairól ventPay
dönt) → **M6.6** törlési út → **#69** → a dunning maradék rései → **M6.4b** →
**M6.5** → nyitott tételek (#58, #64, #65, #63, #28, #35, #37, #70, magyar
szerveroldali validációs üzenetek) → **#71 (b), (c)** és **#62 (a), (c)** →
dokumentumok (alap számlatükör #1, PCI SAQ-A #9, vita-képviselet #7) → a
fejlesztés zárása. Utána a tulajdonos végzi a tulajdonosi lépéseket és az M6
családi integrációkat.

| Tétel | Döntés |
|---|---|
| sorrend | először az adó bekötése, utána M6.4b |
| M6.4b | a terv jóváhagyva; a token **egycélú utalvány**: ÁFA a vásárláskor |
| #72 | az indoklás nyolc évig maradhat az auditban |
| #71 / #62 | a #71 és a #62 (a), (c) megépül (a #71 (a) titokcsere a KMS nélkül nem építhető, #22) |
| adótanácsadó (#4, #45) | ventPay dönt — `docs/adodontesek.md`, szakmai vélemény nélkül, kimondva |
| számlatükör (#1) | ventPay alap számlatükröt hoz létre |
| PCI SAQ-A (#9), vita-képviselet (#7) | ventPay határozza meg a folyamatot |
| adatkezelési tájékoztató (#6) | a tulajdonos teszi be később |

## #73 (1/2) — az adó a bizonylaton (2026-09-27)

Ág: `feat/m6-tax-wiring`.

- [x] **a futás a Tax modult kérdezi**, a Domain-szerződéseken át
      (`TaxEngine`, `TaxRates`, `TaxDeterminations`, valamint a Customers és a Payments
      egy-egy új lekérdezése: `billingTaxIdentity`, `mandateCountryFor`). A
      Billing nem dönt semmit: nincs kulcs, nincs alapértelmezés
- [x] **egy kerekítés**: az adó a bizonylat nettójára kerekedik, a sorok
      ennek a felosztását kapják (`LineTax`: largest remainder módszer padló-osztással, mert
      az arányosítás negatív sort is hoz, amit az `Allocator` nem fogad).
      Property-teszt: a sorok összege bitre a fej, és minden sor a pontos
      része padlója vagy +1
- [x] **az adópont a bérlő napja**: budapesti éjfél UTC-ben még az előző nap,
      és egy elsejétől érvényes kulcsot pont az a bizonylat kerülné el, amire
      szól. Ha a sorok más-más kulcs alá esnek: felülvizsgálat
- [x] **a nem eldönthető bizonylat draft marad**, a `tax_review_reason`-nel
      (cím nélkül, hiányzó kulccsal, ellentmondó vagy kevés bizonyítékkal,
      nem közösségi formátumú külföldi azonosítóval). Döntés nem rögzül, mert
      bizonylatonként egy lehet, és az a döntés legyen, ne az elutasítás. A
      véglegesítést a `finalize()` ÉS egy CHECK is megtagadja
- [x] **a #45 kulcsai**: a betöltő forrásszövege kimondja, hogy ventPay-döntés,
      nem szakmai vélemény; a kulcsok ellenőrizve 2026-09-27-én
- [x] **a fordított adózás számlaszövege rossz jogalapra hivatkozott**
      (Áfa tv. 142. §, ami a belföldi fordított adózás). Javítva
- [x] a meglévő tesztek, amelyekben nem az adó a tárgy, harmadik országbeli
      címet kapnak (`untaxed_customer()`), így az összegeik nem változnak, és
      ez ki is van mondva. Cím nélküli vevő bizonylata ma jogosan nem
      véglegesíthető
- [x] **a két review nyomán**: a teljesítés napja EGY nap (`SupplyDate`), amit
      a kulcs és a számla is olvas — az első változat a sor adópontjára kérdezte
      a kulcsot, a számla az időszak végét írta ki (blokkoló, javítva); a
      `finalize()` eldöntött döntést és sor=fej adót követel; az azonosító-ág
      javítva; a teljesítménykapu a valódi adóúton méri (10 000 → 169 mp)

## #73 (2/2) — a számlázási lánc (2026-09-27)

Ág: `feat/m6-billing-pipeline`.

- [x] **`ventpay:bill`**, óránként, bérlőnként, saját hibahatárral: futás →
      felülvizsgálat-újraértékelés → véglegesítés → első terhelés
      (`RunBillingCycle`, Billing Application; a táblák kérdései a
      `BillingCycleDocuments` szerződés mögött)
- [x] **a futás az órára kulcsolva**: egy újraindított vagy átfedő óra
      ugyanahhoz a futáshoz csatlakozik
- [x] **az újraértékelés HELYBEN írja az adót** (fej, sorok, döntés, audit
      `billing_document.tax_decided`), nem új bizonylatot: az időszak a draft
      létrejöttekor lezárult. Zár alatt, újraellenőrzéssel
- [x] **terhelés csak `PAYMENTS_LIVE` mellett**: a null gateway minden
      terhelésre sikert felel, és a lánc pénz nélkül jelölne fizetettnek
- [x] **egy első terhelés**: amin volt bármilyen fizetés, azt nem terheli —
      egy bukott kísérlet után a dunningé. Csak a 7 napos ablakon belül
      véglegesítettet, hogy az élesítés ne söpörje végig a régi bizonylatokat
- [x] a „futásból született” a `subscription_id`-ből olvasva, nem a
      `billing_run_id`-ből: a futásnapló metszhető, és a hivatkozás vele nullázódik
- [x] **a két review nyomán**: az ok változása is auditba kerül
      (`billing_document.tax_review_changed`), a `tax_decided` a korábbi
      összegeket is viszi; az értékelés a sorzár ELŐTT fut (VIES), a zár alatt
      csak újraellenőrzés és írás; a #73 előtti, döntés nélküli draftokat a kör
      értékeli, ahelyett hogy óránként elbukna rajtuk; `onOneServer`, 120 perces
      zár; bérlőhiba a logba is; az ablakon kívüli, soha nem terhelt bizonylatok
      számlálója; tesztek az ablak szélére és a két hibahatárra
- [ ] a lánc nyitott szélei — HUMAN-QUEUE #76 (kártya nélküli ügyfél
      értesítése, csak törölt fizetéses bizonylat, élesítési lépés)

## M6.6a — a vevő elfelejtése (2026-09-27)

Ág: `feat/m6-forget-customer`. HUMAN-QUEUE #10, #15, #47, #53. A modell a
2026-09-19-i döntés: a személyt anonimizáljuk, a bizonylat marad.

- [x] **`Customers::forget()`**: a sor marad (a bizonylatok, fizetések és
      dunning-folyamatok RESTRICT-tel mutatnak rá), a név `[forgotten]`, az
      e-mail és a külső hivatkozás törlődik, a címek és adóazonosítók törlődnek,
      a számlázási e-mail kiürül, `forgotten_at`. Utána a címet, azonosítót,
      profilt író metódusok megtagadják. Idempotens, auditált személyes adat nélkül
- [x] **`ForgetCustomer`** (Customers Application): élő előfizetéssel vagy
      rendezetlen (draft/open) bizonylattal megtagad (`CustomerNotForgettable`).
      Előbb a kártyák (`Payments::forgetPaymentMethods`: leválasztás, márka és
      utolsó négy számjegy törlése), aztán a személy — fordítva egy
      szolgáltatói hiba névtelen vevőt hagyna terhelhető kártyával
- [x] **`ventpay:forget-customer`**: az owner kapcsolaton, bérlőre szűkítve,
      ami az alkalmazás role-jának append-only: a változások szabad szövege, a
      külső hivatkozás a vevő auditsoraiban, a jogosultsági pillanatképek, a
      vevő adószámainak döntésre NEM hivatkozó VIES-ellenőrzései, a számlázott
      használati hivatkozások (`[retention]`). Megerősítést kér
- [x] a bizonylat, a fizetés, az adódöntés, a főkönyv és a fiskális dokumentum
      érintetlen: az a számviteli nyilvántartás (8 év)
- [x] **a két review nyomán**: az elfelejtés a vevő sorát kizárólagosan
      zárja, és minden új írás (előfizetés, kártya, cím, azonosító, profil) a
      saját tranzakciójában megosztottan — egymás közé nem csúszhatnak, és utána
      semmi nem írható rá; ki nem állított számlával megtagad; a számla vevője
      `fiscal_buyers`-be kerül, a helyesbítő abból épül; a kártya márkája és
      utolsó négy számjegye az auditból is kikerül; minden owner-lekérdezés
      explicit bérlőre szűr; a VIES-törlés kanonikus számra, és nem érinti más
      vevő azonos számát; `maintenance_runs` nyom; csak szolgáltatói hibát nyel el
- [ ] ami marad és miért — HUMAN-QUEUE #77; a vevő adószáma a számlán — #78
- [ ] M6.6b megőrzési takarítások, M6.6c bérlő-megszűnés, M6.6d token-tömörítés

## M6.6b — megőrzési takarítások (2026-09-27)

Ág: `feat/m6-retention`. HUMAN-QUEUE #10, #12, #47, #50.

- [x] **`ventpay:prune-fiscal`** (havonta): a `fiscal_years` (8) most olvasott;
      a bérlő naptára szerinti kilencedik év január 1-jétől törli az audit
      sorait és az archivált számla-PDF-eket. A fiskális sor (szám, állapot)
      marad, a PDF-hivatkozás `[retention]` — különben a kibocsátás újra
      archiválná. Nyolcnál rövidebb beállítást megtagad; próbafuttatás van
- [x] **`DocumentArchive::discard()`**: csak a saját, bérlőre szóló, `..`
      nélküli hivatkozását törli
- [x] **a döntésre nem hivatkozó VIES-ellenőrzés** 90 nap után törlődik
      (`ventpay:prune-kernel`); a hivatkozott adóbizonyíték, marad
- [x] **a két review nyomán**: minden törlés `maintenance_runs` sort hagy
      (az audité a törlés tranzakciójában), minden PDF-törlés bérlői auditot;
      a sikertelen fájltörlés hibát dob, a hivatkozás marad; egy év biztonsági
      ráhagyás (HUMAN-QUEUE #79); egy újabb, megőrzendő helyesbítő megtartja
      az eredeti számla PDF-jét; a PDF nélküli, horizonton túli sor is jelölést
      kap; `finally` a session-változóra; hibás időzónájú bérlő kimarad és
      számolódik; a VIES-takarítás nem fut, ha a cache tovább tart
- [x] a `fiscal_buyers` (M6.6a) a vevő utolsó számlájának horizontjával megy

## M6.6c — a bérlő megszűnése (2026-09-27)

Ág: `feat/m6-offboarding`. HUMAN-QUEUE #14, #48, #50.

- [x] **`tenants_keep_accounting_records`**: amíg a bérlőnek van bizonylata,
      fiskális dokumentuma, fizetése, főkönyvi tétele vagy adódöntése, a
      törlést az owner sem hajthatja végre — a kaszkád nyolc év nyilvántartást
      vitt volna egy utasítással. A trigger maga állítja a bérlő
      munkamenet-változóját (FORCE RLS alatt különben semmit nem látna).
      Egyetlen kifejezett út: `ventpay.retention_purge = on`
- [x] **`ventpay:offboard-tenant`**: élő előfizetéssel megtagad; megjelöl,
      visszavonja a klienseket, leállítja a webhookokat (`maintenance_runs`
      nyom), és vevőnként elfelejt; a számlázó- és gateway-fiók marad
- [x] a tesztek takarítása kimondja a purge-ot
- [x] **a két review nyomán**: a trigger visszaállítja a hívó bérlő-változóját,
      az `audit_logs`-ot, a `kyc_profiles`-t és a `payouts`-ot is nézi, és egy
      statement-trigger a `TRUNCATE`-et is megtagadja; a kivezetés a bérlő sorát
      zárja, előbb visszavon, utána a tranzakción belül ellenőriz (élő előfizetésre
      mindent visszagördít); a munkatársak (`workspace_members`) törlődnek, és
      kivezetett bérlőbe nem lehet belépni; bérlői audit (`tenant.offboarded`)
      azonosítókkal; vevőnkénti hibahatár, a meg nem felejthető vevők
      azonosítói kiírva; a terminális állapotok az enumból
- [ ] behajtás kivezetett bérlőnél, nem-superuser trigger-teszt, ventSSO
      verifier — HUMAN-QUEUE #80
- [ ] a megőrzés utáni purge parancs (2035+)

## M6.6d — token-tömörítés nyitóegyenleggel (2026-09-27)

Ág: `feat/m6-token-compaction`. HUMAN-QUEUE #54.

- [x] **`ventpay:compact-tokens`** (havonta, owner kapcsolaton): a
      `token_detail_days`-nél (400) régebbi mozgásokból csak a zárt, nullára
      kijövő halmaz megy — kimerült tételek és a pontosan belőlük húzó, teljesen
      allokált levonások; helyükre `opening` sor. Az egyenleg = mozgások összege
      a commit előtt ellenőrizve; a tárca zárja alatt; második futásra semmi
- [x] **tombstone**: a törölt fogyasztási kulcsok kulcsolt digestje
      (`token_compacted_keys`, a használati hivatkozások HMAC-je külön
      hatókörrel); a fogyasztás előtte és a tárca zárja alatt is ellenőrzi
- [x] tesztek: összevonás, tombstone, részben elhasznált tétel, vegyes húzás,
      idempotencia, véletlen történet invariánsa, minimum egy év
- [x] **a két review nyomán**: az `opening` bekerült az enumba és a
      fordításokba (a tárca adminoldala különben elszállt volna), a CHECK
      nulla összeget követel; **kikapcsolt kapcsoló mögött** (#52 és a nyom
      hossza döntésre vár); tárcánkénti hibahatár; paraméterkorlát nélküli
      allokáció-lekérdezés, darabolt törlés; a fogyasztás tombstone nélküli
      bérlőnél nem kér digestet; a telepítési ellenőrzés a tombstone-kulcsokat
      is számolja; kulcsforgatás-, admin-lista-, kikapcsolás- és KAT-teszt;
      a véletlen történet hat seeddel, a nyitott tételek maradékával
- [ ] bekapcsolás — HUMAN-QUEUE #54 (#52 könyvelése és a nyom hossza)

## #69 — a napló nem enged idegen sort (2026-09-27)

Ág: `fix/69-log-injection`.

- [x] **döntés (a tulajdonos megbízásából): JSON-formázó + sortörés-processzor**
      (`SafeLogTap`, `EscapeLineBreaks`) minden fájl-, stderr-, syslog- és
      errorlog-csatornán: soronként egy rekord; CR, LF, NEL, U+2028, U+2029
      látható formára az üzenetben, a contextben és az extrában, mélyen is
- [x] **a `QueryException` bejelentése** kötött értékek és illesztőprogram-
      üzenet nélkül: SQLSTATE, sablon, kapcsolat, trace id
- [x] tesztek: kontextus-injektálás, Unicode-sorvégek, kivétel-PII, a
      csatornák bekötése
- [x] **a két review nyomán**: a hook a kivétel teljes láncát nézi (a
      `DeadlockException` PDOException, nem QueryException), helyet és trace-t is
      naplóz; `SafeReason::of()` a közvetlenül naplózott és tárolt okokra (13
      hely); a formázó a kész JSON-ban a NEL-t, a C1-et, az U+2028/2029-et és a
      bidi-override-ot is escape-eli; `papertrail` tap; a CI is
      `zend.exception_ignore_args=1`-gyel fut; minden csatorna tesztelve
- [x] `failed_jobs`/Horizon, vészhelyzeti logger — HUMAN-QUEUE #81

## A dunning maradék rései (2026-09-27)

Ág: `fix/dunning-gaps`. HUMAN-QUEUE #30, c-3d0 (b), (c), c-3d2 nyitott pontjai.

- [x] **#30 — a régi intent lemondva**: a `retryWith()` a foglalás UTÁN, az
      új kísérlet előtt lemondja a régit (két versengő retry közül csak a
      foglaló kérdez); közben sikerült → abból rendez, nincs második terhelés;
      nem mondható le → a foglalás visszaáll, nincs második élő intent
- [x] **a portálon elutasított fizetés nem éget fokot**: a dunning off-session
      terhelése a mandátum nélküli, `requires_payment_method` portálfizetést
      lemondja, és valódi, mandátumos kísérletet indít; ügyfél által indított
      retry mandátum nélkül továbbra sem
- [x] **c-3d0 (b)**: a halasztás és az ütközés újraütemezése munkanapra tolva,
      ha a bérlő csak munkanapon terhel
- [x] **c-3d0 (c)**: a `schedule_days` nemnegatív, szigorúan növekvő; a `0` a
      folyamat napja a kísérleti órában; minden más konfigurációs hiba
- [x] **a `recovered` túlszámolás**: a `recordAttempt` megmondja, ő írta-e a
      kísérletet; csak a saját rögzítése számít
- [x] a `ScaAndMitTest` Stripe-sorozatai a lemondási kéréssel; a portálos teszt
      most azt méri, hogy lemondás és mandátumos MIT megy ki (régen a
      kérés nélküli visszaadást — a fokégetést — rögzítette)
- [x] **a két review BLOKKOLÓJA (mindkettő ugyanazt találta)**: a foglalás a
      fizetést a régi intentről azonnal leveszi (`gateway_reference = null`),
      így a saját lemondásunk `payment_intent.canceled` webhookja az új kísérlet
      közben a felülírt KÍSÉRLET hírének számít, nem a fizetés lezárásának.
      Enélkül a fizetés `canceled` lett, az új terhelés sikere sehová nem
      érkezett, és a következő fok újra terhelt. Teszt a versenyre
- [x] a lemondás közben rendezett fizetés a régi kártyát és mandátumot kapja
      vissza, a régi kísérlet-sor is rendezve; a lemondás auditált
      (`payment.attempt_superseded`); egy szolgáltatói kivétel is visszaadja a
      foglalást; a kulcs a kísérlet sorszámát is viseli (egy cache-elt elutasítás
      nem mérgez egy napra); a portálos ág az újrapróbálhatóságot is nézi
- [x] **egy csendes hibaosztály**: a fájlból hiányzott a `use Throwable;`, és
      a `catch (Throwable $e)` egy nem létező osztályra illesztett — a kivétel
      szó nélkül átment. Új szerződéses teszt: minden `catch` típusa létező
      osztályra oldódik fel
- [x] a szállított ütemterv szerződéses tesztje; docblock-pontosítások

