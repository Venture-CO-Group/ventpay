# ADR 0011 — Realizált árfolyam-különbözet és a leírt követelés megtérülése

**Állapot:** Elfogadva (2026-10-15) — a tulajdonos válaszaival (lent); megvalósítás: A13c
**Kapcsolódó:** HUMAN-QUEUE #70 (b), #91, #94, #106; ADR 0001 (egy kerekítés); aranyminták 14, 18, 28, 29
**Érinti:** Ledger, Billing, Payments

## Kontextus

A főkönyv tételenként egy devizát és egy jegyzést hordoz. Egy DB-trigger kényszeríti, hogy a sor devizája a
tételé legyen, és a `HufNormalisation` egyszer vált át, a forint-sorokat largest remainder módszerrel osztva.
Árfolyam-különbözet ma nem keletkezik, mert minden javítás a véglegesítés jegyzésén vált (`CORRECTIONS`,
`bookedEntryFor`).

A tulajdonos 2026-10-15-i döntései:

- **#70 (b):** a helyesbítő a saját napja szerinti árfolyamon vált.
- **Új számlák:** árfolyamnyereség és -veszteség kell (javaslat: 4800 Árfolyamnyereség, 5400 Árfolyamveszteség).
- **#91:** a leírt követelésre befolyó pénz egyéb bevétel (4900), és a visszafordított ÁFA visszaáll.
- **#106:** a PSP saját devizaátváltását nem könyveljük.

## Döntés

1. **Hol keletkezik különbözet.** Bizonylatonként, minden olyan tételnél, amely egy pénzügyi pozíciót csökkent.
   - Pozíció: az 1200 és a 2400 bizonylat- és devizánként, valamint a 2100 a visszaállított ÁFA-nál.
   - Könyv szerinti érték **FIFO** szerint (tulajdonosi döntés, 2026-10-15): minden pozíciót növelő tétel egy „lot”
     a saját forintértékével; a csökkenés a legrégebbi lotokból fogy, egy lot részleges fogyása arányosan, egy
     kerekítéssel. Ha a pozíció elfogy, a maradvány bitre nulla.
   - **Fordulónapi átértékelés is kell** (tulajdonosi döntés, 2026-10-15): a nyitott devizás 1200/2400 pozíciók és az
     EUR-ban álló 1100 a fordulónapi MNB-árfolyamon értékelődnek, a különbözet 4800/5400-ra (nem realizált); a
     fordulónap és a visszafordítás módja a megvalósítás része.
2. **Hogyan könyveljük.** A különbözet `d = sor_HUF − carrying`, külön HUF devizájú tételként, a kiváltó tétel
   tranzakciójában, determinisztikus azonosítóval:
   - 1200 jóváírásnál: `d > 0` esetén 1200 T / 4800 K; `d < 0` esetén 5400 T / 1200 K.
   - 2400 terhelésnél: `d > 0` esetén 5400 T / 2400 K; `d < 0` esetén 2400 T / 4800 K.
   - A tételenkénti egy-deviza trigger így érintetlen marad.
   - **Kiegészítés (M6.14, 2027-01-01, HUMAN-QUEUE #188 — javaslat szerint megvalósítva, felülírható):** a
     token-kötelezettség (2300) is bizonylatonkénti FIFO-pozíció.
     - A felhasználás és a lejárat (2300 T / 4200 K) NEM vált át: a lot könyvelt forintját szabadítja fel, és a
       vásárlás jegyzését idézi. A részek forintja bitre a vásárlásé, különbözet nincs.
     - A token-jóváírás a saját napján vált (#70 b), a 2300-on maradó különbözet a 2400 szabálya szerint realizálódik.
     - A fordulónapi átértékelés a 2300-at kihagyja: már kifizetett szolgáltatás, nem pénztartozás.
3. **Az 1100-at soha nem érinti** (#106). A `DatabaseReconciliation` nem változik.
4. **Helyesbítő (#70 b).** A `CORRECTIONS` két listára válik: `AWAIT_FINALISATION` és `CONVERT_AT_BOOKED_QUOTE`.
   - A helyesbítő továbbra is megvárja a véglegesítés lekönyvelését, de a saját pillanatán vált.
   - A void, az uncollectible és a vat_reversed marad a véglegesítés jegyzésén; a 14-es, 18-as és 29-es aranyminta
     nem változik.
   - A lezárt hónapot érintő helyesbítés a folyó időszakba kerül (mai viselkedés, #94 g megerősítve).

## Adatmodell

- **`journal_entries`** (expand, mind nullable):
  - `billing_document_id`, a payload `billing_document_id` vagy `ledger_billing_document_id` mezőjéből.
  - `realises_entry_id` FK.
  - `realises_currency`.
  - Index: `(tenant_id, billing_document_id, currency)`.
  - A `payment.refunded` és a `refund_reversed` `ledger_billing_document_id`-t kap; a mező a webhook-tiltólistán van.
  - A `payment.succeeded` `ledger_fx_as_of = settledAt`-ot kap.
- **`ledger_accounts`:** 4800 (bevétel), 5400 (ráfordítás), 4900 (bevétel).
- **`billing_documents`:** `recovered_minor` és `recovered_tax_minor`, `BIGINT NOT NULL DEFAULT 0`, CHECK a még álló
  végösszegre és adóra.
- **`billing_document_recoveries`** (RLS, csak insert):
  - Oszlopok: `kind` (`recovered` | `refunded`), a fizetés vagy a visszatérítés azonosítója, `amount`, `net`, `tax`,
    `excess`, `tax_target` (`receivable` | `restored`), `currency`, `ledger_fx_as_of`.
  - Részleges unique a fizetésre, illetve a visszatérítésre.

## #91 részletesen

- **Zár.** A `recordRecovery` és a `reverseVat` egyaránt `lockForUpdate`-tel zárja a `billing_documents` sort. A
  sorrend fizetés → bizonylat, ahogy a `markPaid`-nél; holtpont nincs.
- **Kumulatív felosztás.** `tax_cum = largestRemainder(recovered_cum, [net_out, tax_out]).tax`; ennek a fizetésnek az
  adórésze `tax_cum − recovered_tax_minor`. A plafon feletti rész `excess` (2400). Ha a `vat_reversed_at` üres,
  `receivable` (1200), különben `restored` (2100).
- **`reverseVat`.** Az `outstandingTax − recovered_tax_minor` összeget fordítja vissza; 0 esetén megtagadja.
- **Esemény.** `billing_document.recovered`, determinisztikus azonosítóval:
  - leképzés: 1100 T `amount`, 4900 K `recovered_net`, 1200 K `recovered_tax`, 2100 K `restored_tax`, 2400 K `excess`;
  - átváltás a rendezés pillanatán;
  - devizánál a 2100-as különbözet a fenti szabály szerint, 4800/5400 ellenszámlával.
- **Visszatérítés.** `billing_document.recovery_refunded`. Előbb a többlet fogy, utána arányosan a megtérülés:
  4900 T, 1200 T vagy 2100 T, 2400 K. Utána a meglévő `payment.refunded` (2400 T / 1100 K) vezeti ki.

## Következmények és kockázatok

- A HUF devizájú 1200-as egyenleg a különbözeti tételeket is tartalmazza, ezért a riportoknak `realises_currency`
  szerint kell bontaniuk.
- A mozgó átlag a könyvelési sorrendtől függ. A bizonylatonkénti zár és a relay bizonylaton belüli sorrendje ezt rögzíti.
- A `LedgerPoster::reverse()` egy különbözeti gyermekkel bíró tételre mindkettőt sztornózza, vagy megtagadja.
- A hivatkozás nélküli régi tételekre nem fut realizálás, csak figyelmeztetés. Élő devizás forgalom nincs.

## Tesztterv

- **Új aranyminták (33–41, a meglévők nem változnak):**
  - helyesbítő a saját napján;
  - fizetés nyereséggel és veszteséggel;
  - részfizetések;
  - helyesbítő visszajáróval, majd visszatérítés;
  - megtérülés az ÁFA-visszafordítás után és előtt;
  - a megtérülés visszatérítése;
  - HUF részmegtérülés, majd `reverseVat`.
- **Property:**
  - ha a deviza-pozíció 0, a HUF-pozíció is 0;
  - minden különbözeti tétel kiegyenlített;
  - `net + tax + excess = amount`.
- **Race:**
  - két megtérülés egyszerre;
  - megtérülés és `reverseVat` egyszerre;
  - visszajátszás az outbox-takarítás után;
  - két poszter ugyanarra a bizonylatra.

## Tulajdonosi válaszok (2026-10-15)

- A helyesbítő miatti különbözet **árfolyamnyereség/-veszteség** (4800/5400), nem árbevétel-korrekció.
- Részfizetésnél **FIFO**.
- **Kell fordulónapi átértékelés.**
- A **4800, 5400, 4900 kódok jók**; az **5300-at nem kell átnevezni**.

## Nyitott kérdések (könyvelő)

1. A visszaállított ÁFA melyik bevallási időszakba és milyen forintértéken kerül?
2. Visszaállított ÁFA melletti visszatérítésnél közvetlenül 2100 T könyvelhető-e a 77. § (7) vizsgálata nélkül?
3. A helyesbítő napi árfolyama összhangban van-e a Számlázz.hu helyesbítő forint-ÁFÁ-jával?
4. A leírás továbbra is a véglegesítés jegyzésén váltson-e (#94 h)?

## Megvalósítás (v1.15.0, 2026-10-15)

- **Séma:** `fx_lots` (FIFO, `seq` identity), `journal_entries.billing_document_id` / `realises_entry_id` /
  `realises_currency`, 4800/4900/5400, `billing_documents.recovered_minor` / `recovered_tax_minor`,
  `billing_document_recoveries` (migráció `2026_11_24_100000`).
- **Realizálás:** `LedgerPoster::realise()` a fő tétel tranzakciójában, `FifoConsumption` (property-teszt). Csak
  valódi (UUID) bizonylat-azonosítóra nyílik pozíció; a régi aranyminták `bd-…` azonosítói érintetlenek.
- **#70 (b):** `PostLedgerEntries::CONVERT_AT_BOOKED_QUOTE` — a helyesbítő kikerült belőle; a termelő a saját
  pillanatát küldi. A 28-as aranyminta nem változott (a payloadja a régi szabályt hordozza, és zöld).
- **#91:** `BillingDocuments::recordRecovery()` + `RecoverySplit` (property-teszt); a `reverseVat` levonja a megtérült
  adót. A megtérült pénz visszatérítése MA hibanaplót ad kézi könyvelésre (az ellentételező leképzés nyitva).
- **Átértékelés:** `ventpay:revalue-fx` (évente, január 3-án a mérlegfordulónapra), `LedgerRevaluation`.
- **Ismert korlát:** a vevői jóváírás (#93 b) 2400-as pozíciója nem bizonylathoz kötött, ezért annak a kiegyenlítésén
  nem realizálódik különbözet; a fordulónapi átértékelés ezt sem fogja (nincs lotja).
