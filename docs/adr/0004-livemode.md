# ADR 0004 — Teszt és éles mód (`livemode`)

**Állapot:** Elfogadva (2026-10-14)
**Kapcsolódó:** `docs/plans/ui-v2.md` D3, U2; prompt §2.1; ADR 0002; CLAUDE.md §6, §13; HUMAN-QUEUE #22, #119 (d)
**Érinti:** Platform, Identity, Payments, Invoicing, Ledger, Reporting, Webhooks, Admin és minden pénzügyi modul sémája

## Kontextus

A ventPay a `v1.0.0` (2026-10-12) óta **telepítés-szintű** teszt módban fut: minden kapcsoló
`false`, a Stripe adapter csak test kulccsal épül fel (`StripeKeyGuard`), a számlázó a
`NullInvoicer`. A mód ma a telepítés tulajdonsága, nem az adaté — egy sorról nem mondható meg,
hogy teszt-e.

Élesítés után a két világnak egymás mellett kell élnie (a Stripe-mintán): ugyanabban a tenantban
tesztel az operátor és a fogyasztó app, miközben valódi pénz mozog. Ha a sor nem hordozza a
módot, a teszt-terhelés bekerül az éles riportba, a ledger egyenlegébe és a ventOS pénzügyi
nézetébe.

Részben már van mód-adat: `gateway_accounts.livemode` (melyik Stripe-módhoz tartozik a fiók),
`gateway_customers.livemode`, `platform_accounts.livemode`. A D3 szerint a változás **most**
jön, M6-bővítésként, minden más UI-packet előtt, mert minden később írt sor erre épül.

Kényszer: a `journal_lines`, az `audit_logs` és a `reasons` grant szerint append-only. Egy
UPDATE-es backfill az app role-lal lehetetlen, a tulajdonossal pedig az 5. tiltás szellemét
sértené (sor-„javítás" ellentételezés nélkül).

## Döntés

1. **Oszlop, sorírás nélkül.** Minden mód-scoped táblára egyetlen
   `ALTER TABLE … ADD COLUMN livemode boolean NOT NULL DEFAULT false`. A PG11 óta az állandó
   default csak katalógusbejegyzés (`attmissingval`): nincs sorátírás, nincs UPDATE, trigger nem
   fut, a `journal_lines` egyetlen sora sem változik. A `false` minden meglévő sorra **igaz
   állítás**, mert a telepítés soha nem futott `PAYMENTS_LIVE=true`-val. Ezt a migráció
   előfeltételként ellenőrzi, és leáll, ha bármely `gateway_accounts.livemode`,
   `gateway_customers.livemode` vagy `platform_accounts.livemode` értéke `true`.
2. **Default-csere.** Közvetlenül utána
   `ALTER COLUMN livemode SET DEFAULT nullif(current_setting('ventpay.livemode', true), '')::boolean`.
   Ez csak a jövőbeli INSERT-ekre hat, a meglévő sorok `false`-a megmarad. Mód nélküli
   insert → NULL → NOT NULL-sértés: hangos hiba, nem csendes teszt sor. Az alkalmazáskódnak nem
   kell emlékeznie az oszlopra.
3. **Mód a `TenantContext`-ben.** Új `Platform\Domain` value object: `Mode` (`test` | `live`).
   `bind(string $tenantId, Mode $mode)`, `mode(): Mode`, `runFor($tenantId, Mode $mode, Closure)`.
   A mód **kötelező paraméter, default nélkül**, így minden hívási hely kénytelen dönteni. A
   `PostgresTenantContext` a tenant mellett a `ventpay.livemode` GUC-ot is beállítja
   (`set_config(…, false)`), a `forget()` mindkettőt törli.
4. **RLS a módra.** Táblánként új `mode_isolation` policy: `AS RESTRICTIVE`, `TO <app_role>`,
   `USING (livemode = nullif(current_setting('ventpay.livemode', true), '')::boolean)`,
   azonos `WITH CHECK`-kel. A restrictive policy ÉS-ként adódik a meglévő `tenant_isolation`-höz,
   így azt nem írjuk át. Kötés nélkül nulla sor jön vissza, és nyers SQL sem lát át a másik
   módba. A határ az app role (ADR 0002). Új helper `ModePolicy::apply()` a `TenantPolicy`
   mellett, új config-lista `ventpay.tenancy.mode_scoped_tables`.
5. **Kereszt-mód hivatkozás.** Az FK-ellenőrzés megkerüli az RLS-t, így egy teszt sor
   hivatkozhatna éles szülőre. A kritikus éleken összetett kulcs kell: a szülőn
   `unique (tenant_id, livemode, id)`, a gyereken FK `(tenant_id, livemode, parent_id)`. Első
   kör: `journal_lines→journal_entries`, `subscriptions→customers`, `payments→customers`,
   `refunds→payments`, `billing_documents→customers`, `payment_methods→customers`. A többi él
   szerződéses teszt listáján szerepel.
6. **Egyedi kulcsok.** Az üzleti azonosítót kifejező unique kulcsok `livemode`-dal bővülnek:
   - `customers` `external_ref`;
   - `idempotency_keys (tenant_id, idempotency_key, endpoint)` → `+ livemode`;
   - `gateway_accounts (tenant_id, provider)` → `(tenant_id, provider, livemode)`.

   A teljes lista az U2 packetben készül el, `venture-db` reviewval.
7. **Honnan jön a mód.**
   - **Admin UI:** a választás a sessionben él; kapcsoló + `VtModeBanner` borostyán sáv teszt
     módban. Kezdő érték `live`, ha `PAYMENTS_LIVE=true`, különben `test`.
   - **`/v1`:** a service client módja (`service_clients.livemode`), a Stripe-kulcs mintáján: a
     credential dönti el a módot, nem a kérés. A meglévő kliensek `false`-t kapnak.
   - **Bejövő gateway-esemény:** annak a `gateway_accounts` sornak a módja, amelynek a
     titkával az aláírás ellenőrződött — **soha nem** a payload `livemode` mezője (4. tiltás). A
     `gateway_events` módja a `gateway_account_id` joinból jön, nem a payloadból (az U12
     replay és a módra szűrt lista erre épül). Ha a payload `livemode` értéke eltér az
     aláíró fiók módjától, az esemény **elutasítva és riasztva**, nem csendben figyelmen
     kívül hagyva. A visszakérdezés ugyanannak a módnak a kulcsával megy.
   - **Queue job:** a tenant mellett a módot is szerializálja; mód nélkül a job nem indul.
   - **Ütemező:** tenantonként és módonként fut; a `live` mód csak `PAYMENTS_LIVE=true`
     mellett.
8. **Alapértelmezés: éles.** Riport, export, ventOS API (`/v1/reporting/*`), ledger-egyenleg és
   `ventpay:export-ledger`: explicit kérés nélkül `live`. A `/v1/reporting/*` additív
   `livemode` query paramétert kap (default `true`) — ez bővítés, nem törés. A teszt adat csak
   explicit kérésre jön, és a kimenet (fájlnév, fejléc) jelöli.
9. **Teszt mód.** Stripe test kulcs, módonkénti prefix-ellenőrzéssel: a `StripeKeyGuard`
   általánosul, a kulcs prefixének egyeznie kell a móddal. Az adapter a prefixet **minden
   hívásnál** ellenőrzi a `TenantContext::mode()` ellen, nem csak bootkor. `PAYMENTS_LIVE=false`
   mellett élő kulcs bármely slotban továbbra is megállítja a bootot (CLAUDE.md §13
   változatlan). Számlázó teszt módban a Számlázz.hu teszt fiókja (2026-10-14; addig `NullInvoicer`), a
   ledger soha nem authoritative, kimenő webhook csak teszt végpontra megy, ventMail-küldés
   sosincs (csak log).
10. **Éles mód és `PAYMENTS_LIVE`.** A kapcsoló jelentése változatlan: „valódi pénz
    mozoghat". `PAYMENTS_LIVE=false` mellett az éles mód csak olvasható és üres; bármely
    állapotváltoztató művelet 409 `live_mode_unavailable`. Az `INVOICING_LIVE`, a
    `LEDGER_AUTHORITATIVE` és az `FX_LIVE` csak éles módra értelmezett. Kapcsolót kód nem
    billent (9. tiltás). Élesítés után a telepítésen két Stripe-kulcs él (test és live),
    mindkettő `set-secret.sh`-val kerül fel.
11. **`gateway_accounts.livemode`.** A jelentése változatlan, de mostantól ez a feloldás
    kulcsa: M módban a Payments csak `livemode = M` fiókot old fel, tenantonként és módonként
    egyet. A tábla nem policy-szűrt (a connector-panel mindkét fiókot mutatja). Az
    `invoicer_accounts` ugyanígy viselkedik, a `gateway_account_stops` a fiókot követi.

## Modulhatárok

- **Platform (Domain):** `Mode`, a bővített `TenantContext`, `LiveModeUnavailable`.
  **Support/Database:** `ModePolicy`.
- **Identity:** `service_clients.livemode`; a hitelesítés ebből köti a módot.
- **Payments:** módonkénti gateway-feloldás és kulcs-prefix őr — a Stripe-specifikum az
  adapterben marad.
- **Ledger:** snapshot és nézet módra; **Reporting:** `live` default.
- **Admin:** kapcsoló és sáv; a kapcsoló a sessiont írja, domain-adatot nem.

## Adatmodell

**Mód-scoped** (oszlop + GUC-default + restrictive policy):
- ügyfél és előfizetés: `customers`, `addresses`, `tax_identities`, `customer_billing_profiles`,
  `fiscal_buyers`, `subscriptions`, `subscription_items`, `subscription_schedules`,
  `subscription_phases`, `subscription_events`, `discounts`;
- mérés és számlázás: `usage_records`, `usage_reference_digests`, `billing_runs`,
  `billing_run_items`, `billing_documents`, `billing_document_lines`,
  `billing_document_credits`, `invoice_previews`;
- fizetés: `payment_methods`, `mandates`, `payments`, `payment_attempts`, `refunds`,
  `disputes`, `gateway_customers` (meglévő oszlop), `checkout_sessions`;
- ledger és rekonciliáció: `reconciliation_runs`, `reconciliation_items`, `journal_entries`,
  `journal_lines`, `accounting_periods`;
- dunning, adó, fiskális: `dunning_processes`, `dunning_attempts`, `tax_determinations`,
  `tax_evidences`, `vies_checks`, `fiscal_documents`, `fiscal_document_attempts`;
- token és jogosultság: `token_wallets`, `token_transactions`, `token_allocations`,
  `token_compacted_keys`, `entitlement_snapshots`;
- egyéb: `payouts`, `webhook_endpoints`, `webhook_deliveries`, `outbox_events`,
  `idempotency_keys`, `mail_dispatches`.

**Mód-attribútum** (oszlop policy nélkül): `gateway_accounts`, `invoicer_accounts`,
`service_clients`, `audit_logs` (nullable; NULL = módfüggetlen művelet).

**Módfüggetlen:**
- katalógus: `products`, `plans`, `plan_versions`, `prices`, `price_tiers`, `features`,
  `plan_features`, `coupons`, `token_packages`, `token_package_prices`, `meters`;
- egyéb: `workspace_members`, `kyc_profiles`, `integration_setups`, `integration_probes`,
  `reasons`, `gateway_account_stops`.

Szerződéses teszt: minden `scoped_tables` tag pontosan egy kategóriában van. A mód-scoped
táblán az oszlop NOT NULL, a default a GUC, és a restrictive policy létezik. Mindez negatív
kontrollal, ahogy az ADR 0002 előírja.

Ledger: a `ledger_balances_snapshot` (owner-only, származtatott) újraépül `livemode`-dal,
`unique (tenant_id, livemode, account_code, currency)` kulccsal; a `ledger_balances` nézet
mindkét GUC-ra szűr. Indexek: általános újraépítés nincs. A forró listák indexei mérés alapján
`(tenant_id, livemode, created_at)`-ra bővülnek, `CREATE INDEX CONCURRENTLY`-vel.

## Megvalósítás: a tényleges A/B felosztás (U2a, 2026-10-14)

- **Release A (U2a):** `Mode`; a `TenantContext` `mode()`-ja, `bind(string $tenantId, ?Mode $mode = null)`
  és `runFor(string $tenantId, Closure $callback, ?Mode $mode = null)` — **ez a végleges
  paramétersorrend**, az U2b csak a `null` defaultot veszi el; a GUC egyetlen utasításban a tenanttal;
  az oszlopok **konstans `false` defaulttal** (a GUC-default még nem); a `gateway_customers` default
  nélkül marad; táblánként külön tranzakció, 2 s `lock_timeout`, korlátos újrapróbálás; befagyasztott
  táblalista a migrációban; az előfeltétel és a `down()`-őr az RLS-en át olvas (FORCE feloldva a
  beolvasás idejére); a `ventpay:verify-deployment` megtagadja a `PAYMENTS_LIVE=true`-t, amíg a
  `mode_isolation` policy (U2b) nincs a főkönyvön.
- **Release B (U2b, `v1.6.0`), két részben:**
  - **U2b-1:** a GUC-default (`nullif(current_setting('ventpay.livemode', true), '')::boolean`) és a
    restrictive `mode_isolation` policyk (`ModePolicy`, `2026_11_14_100000`); a ledger-pillanatkép és -nézet
    módonként; a `TenantContext` módja kötelező; a `/v1` a service client módját köti, éles kliens írása
    `PAYMENTS_LIVE` nélkül `409 live-mode-unavailable`; az admin session módja (`AdminScope::sessionMode()`);
    a jobok a módot szerializálják; az outbox mindkét világot üríti, az esemény hordozza a módot; a
    sweep-parancsok világonként (élő csak `PAYMENTS_LIVE` mellett), az operátori parancsok `--mode`-ot kapnak;
    a tulajdonosi parancsok a sor világát állítják be; az export alapból éles.
  - **U2b-2:** Stripe kulcshely világonként (`STRIPE_SECRET` csak teszt, `STRIPE_LIVE_SECRET` csak éles és
    csak `PAYMENTS_LIVE` mellett), a prefix minden hívásnál a kötött világ ellen ellenőrizve
    (`StripeKeyGuard::secretFor`); a webhook világa az aláíró titoké (`gateway_events.livemode`), a payload
    ellentmondó `livemode`-ja elutasítás + riasztás; a gateway-fiók világonként; az üzleti kulcsok és a
    kritikus élek FK-i világ-tudatosak (`2026_11_15_100000`, `CONCURRENTLY` + `NOT VALID` → `VALIDATE`).
  - **A3 (ugyanebben a kiadásban):** a teszt világ számlázója a Számlázz.hu teszt fiók
    (`SZAMLAZZ_TEST_AGENT_KEY`, `TEST` előtag), kulcs nélkül a `NullInvoicer`; világonként egy aktív
    számlázó (`2026_11_16_100000`); `ventpay:register-invoicer-account`.
  - **Eltérések:**
    - A problem-típus a kódbázis konvenciója szerint `live-mode-unavailable` (nem aláhúzással).
    - Az idempotencia-kulcs `(tenant_id, livemode, idempotency_key)` — a tábla kulcsa már korábban sem
      tartalmazta az `endpoint`-ot (§6 szövege ezt feltételezte).
    - A §6 „teljes lista": minden olyan egyedi kulcs megkapta a világot, ami naptárból vagy a hívó
      által küldött értékből áll (`2026_11_15_110000`: időszakzárás, számlázási ütemezés, rekonsziliációs
      ablak, fogyasztási kulcs, használati hivatkozás, tömörített kulcs, idempotencia-kulcsok, outbox
      dedupe). A szülő-azonosítón álló kulcsok világa a szülőé; a lista és az indok a
      `ModeIsolationTest` `WORLD_FREE_KEYS`-ében, a katalógusból ellenőrizve.
    - A világ-tudatos FK hat kritikus élen van (§5); a többi élt az RLS olvasási oldala és a szülő
      világához kötött beszúrás védi — a `disputes`, `payment_attempts`, `billing_document_lines`,
      `fiscal_documents` és `token_transactions` élek egy későbbi kör.
  - **U2c (`v1.7.0`):** az admin világ-váltója (session, `POST /admin/mode`) és a felső sáv
    (borostyán teszt módban, piros éles fizetés mellett); a `/v1/reporting/*` additív `livemode`
    paramétere (`Ventpay-Livemode` válaszfejléc); a ventMail teszt világban
    soha nem küld (a sorba állt teszt levél `suppressed`); az `audit_logs.livemode` a kötött világot
    rögzíti (minden audit-írás kötött bérlőben fut, így NULL új sorban nem fordul elő; a régi sorok
    NULL-ja „U2c előtti"). **Eltérés a §8-tól (review, biztonság):** a riport alapértelmezése a
    hitelesítő világa, nem fixen az éles — éles kliens alapból élest olvas, teszt kliens tesztet, és
    teszt kliens élest kérve 403-at kap (a §7 „a credential dönti el" elve; a teszt kulcs valódi számot
    nem olvas). Megerősítendő: BACKLOG. **Eltérés:** a `VtModeBanner`
    komponens az U1 (`venture-ui` 0.3.0) része és még nincs meg — addig a shell meglévő, tokenes sávja
    jelzi a világot; jelentve a `docs/plans/ui-v2.md` U1 sorában.
  - **Tulajdonosi döntésre vár:** a `PAYMENTS_LIVE` visszakapcsolása után az éles végpont eseményeit a
    ventPay aláírási hibával utasítja el (a Stripe három napig próbálkozik). HUMAN-QUEUE #136.
    A gateway-fiók a §11 szerint világonként egy; a `gateway_events` nem tenant-tábla, a világot oszlopként
    hordozza.

## Migráció és visszaállítás

Lépések, mind külön migráció. A `lock_timeout` 2 s, újrapróbálással, mert az ADD COLUMN rövid
ACCESS EXCLUSIVE zárat kér.
1. Előfeltétel-ellenőrzés (nincs éles fiók, `PAYMENTS_LIVE=false`).
2. **Release A:** oszlopok, GUC-default, és a kód, ami a GUC-ot beállítja. Egy ismeretlen GUC
   beállítása ártalmatlan, így a kód megelőzheti a policyt.
3. Összetett unique indexek `CONCURRENTLY`, majd `ADD CONSTRAINT … USING INDEX`. Az FK-k
   `NOT VALID`-ként jönnek létre, a `VALIDATE` külön lépés.
4. **Release B:** restrictive policyk, a ledger snapshot és nézet újraépítése.

**Visszaállítás:** a `down()` fordított sorrendben fut: policyk, constraint-ek, default,
oszlop. A `drop column` destruktív, ezért a `down()` csak akkor fut le, ha egyetlen mód-scoped
táblán sincs `livemode = true` sor; különben megtagadja. **Az első éles sor után nincs
visszaállítás, csak előre javítás.**

## Integrációk

Új horizontális szolgáltatás nincs. ventMail: teszt módban soha nem küld, a
`VENTMAIL_ENABLED`-től függetlenül; éles módban marad a `log + TODO: ventMail`. ventSSO,
ventVault: nem érintett.

## Következmények

- A `TenantContext` szignatúra-változása minden hívási helyet érint a monoliton belül
  (jobok, parancsok, middleware).
- Élesítéskor a fogyasztó appoknak éles service client és éles webhook-végpont kell; a teszt
  jogosultságok nem öröklődnek (vö. HUMAN-QUEUE #119 (d)).
- Élesítés után két Stripe-kulcs él egymás mellett.

## Kockázatok

- **Owner-kapcsolatos parancsok** (`export-ledger`, `verify-deployment`, `prune-*`,
  `forget-customer`, `offboard-tenant`, `compact-tokens`) kívül esnek a policyn, és keverhetik
  a módokat. Mindegyik explicit `--livemode` opciót kap, az export default `live`, és
  szerződéses teszt listázza ezeket a parancsokat.
- **Elfelejtett mód olvasáskor:** csendes nulla sor (az ADR 0002 tanulsága). A kötelező
  paraméter ezt fordításkor fogja meg; íráskor a hiányzó mód amúgy is hangos hiba.
- **Megosztott katalógus számlálói** (például kupon-beváltási limit) módok között
  szivároghatnak — a számlálót módonként kell számolni.
- **Belső bizonylatszám-sorozat:** a teszt bizonylat nem fogyaszthatja az éles sorozatot.

## Nyitott kérdések (a tulajdonos dönti el)

**Eldőlt (tulajdonos, 2026-10-14):**

1. **Igen** — teszt módban Számlázz.hu **teszt fiók** számláz a `NullInvoicer` helyett (a 9. pont
   ennek megfelelően módosul; a fiók és a kulcs HUMAN-QUEUE #134). Éles módban az éles fiók.
2. **Igen** — a katalógus módfüggetlen.
3. **Igen** — a teszt mód külön, `TEST-` előtagú belső bizonylatszám-sorozatot kap.
4. **Igen** — az integrációs wizard élesítéskor párban hoz létre teszt és éles klienst.
5. *(U2a)* A mód az U2a-ban még nem kötelező paraméter: mód nélkül a telepítés módja (`live`,
   ha `PAYMENTS_LIVE=true`, különben `test`). Az U2b teszi kötelezővé, amikor minden hívási
   hely átállt. A tulajdonos ezt az eltérést 2026-10-14-én jóváhagyta.

## Mérlegelt alternatívák

- **Nullable → backfill → NOT NULL (a prompt mintája):** a backfill UPDATE append-only táblán
  (a `journal_lines`-on nincs grant), teljes sorátírás WAL-lal és bloattal, a `SET NOT NULL`
  pedig táblaszkennelés. Ugyanezt az eredményt az állandó default sorírás nélkül adja. Elvetve.
- **A `tenant_isolation` policy átírása:** működne, de minden meglévő policyt újra kellene
  írni. A külön restrictive policy kisebb változás, és külön tesztelhető.
- **Külön teszt-tenant vagy külön adatbázis:** minden duplán látszana, és a Stripe
  egy-fiók–két-mód modellje nem képezhető le. Elvetve.
- **Csak alkalmazásszintű szűrés:** a `database.md` szerint nem elég. Elvetve.
