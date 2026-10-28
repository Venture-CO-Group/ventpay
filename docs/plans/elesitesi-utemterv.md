# ventPay — élesítési ütemterv (időrendi, felelősökkel)

*Állapot: 2026-10-28 — a végleges élesítési döntések (#141) a 2. szakaszban; a kódrész `v1.20.0`. Korábban: 2026-10-14, `v1.4.1` a trust boxon, teszt módban. Ez a dokumentum a **sorrendet és a
felelősöket** adja. A kapcsolónkénti feltételek listája: `docs/elesitesi-lepesek.md`; a tételek
részletei: `HUMAN-QUEUE.md` (a számok onnan valók). Az időbecslések durvák és Claude-munkára
szólnak; ahol külső fél (hatóság, szolgáltató, könyvelő) a szűk keresztmetszet, ott „—".*

**Aranyszabály (BLOKKOLÓ):** a kapcsolókat a tulajdonos billenti (`.env` a szerveren +
`./deploy.sh <futó tag>`). Kódból, PR-ból, scriptből egyik sem billenthető (CLAUDE.md 6., 9. tiltás).

## 1. Hol tartunk

| Mi fut | Állapot |
|---|---|
| `https://pay.ventureco.app`, teszt mód | minden kapcsoló `false`; Stripe adapter csak test kulccsal; belépés ventSSO OIDC (#117 ✅) |
| Számlázó | `NullInvoicer` előnézettel; a Számlázz.hu adapter kész, élő szolgáltató ellen nem mérve |
| Checkout, portál | `POST /v1/checkout-sessions`, `/v1/billing-portal-sessions` (`v1.2.0`) |
| Kimenő webhook, `invoice.issued`, havi ledger-export | kész (#120, #114) |
| UI v2 | U0 spec-sync kész; **U2a (`livemode` oszlopok) munkában** (`feat/ui2-livemode-a`) |

**A Stripe teszt-módú E2E bizonyította (#109, `ventmail` bérlő):** checkout HUF/EUR/napi tervvel
(kártya + mandátum, `active`, `entitlement.changed`); előre fizetés az aktiváláskor; megújító
terhelés és kiegyensúlyozott főkönyv; `4000…0341` kártya → dunning → `past_due`; visszatérítés
webhook-visszakérdezéssel; lemondás.

**Amit NEM bizonyított:** élő kulcs; HUF×100 szabály (#2); vita pénzmozgása (#34); a Stripe
fixture-ök valódisága (#21); Számlázz.hu bármi (#3); MNB (#5); EUR-ban terhelt fizetés
rekonciliációja (#109 (b) hiba, nyitva); ventMail-küldés.

## 2. A döntött kapcsoló-sorrend (#116, 2026-10-12)

1. teszt mód + Stripe E2E (kész, a (b) hibával) → 2. box 4 vCPU / 16 GB (#115) →
3. `LEDGER_AUTHORITATIVE` → 4. `INVOICING_LIVE` → 5. `FX_LIVE` → 6. `PAYMENTS_LIVE` utoljára.

**MÓDOSÍTVA (tulajdonos, 2026-10-26, D1–D2, HUMAN-QUEUE #141) a Vemoa-előfizetéshez:** csak `INVOICING_LIVE`
(T−1 nap) → `PAYMENTS_LIVE` (T nap); `FX_LIVE` és `LEDGER_AUTHORITATIVE` `false`, csak HUF; a
`LEDGER_AUTHORITATIVE` az első éles hó végi zárás után, a könyvelővel. A lépések: `docs/elesitesi-lepesek.md` 0.2.

**VÉGLEGESEN MÓDOSÍTVA (tulajdonos, 2026-10-28, #141 végleges D1–D8 — a fentit felülírja):** MIND A NÉGY kapcsoló élesedik:
`LEDGER_AUTHORITATIVE` + `FX_LIVE` (a könyvelő megerősítette a könyvelési pontokat; FX-kapuk #4/#5/#38 zárva) →
`INVOICING_LIVE` (T−1 nap; kibocsátó a Venture CO Group Kft.) → `PAYMENTS_LIVE` (T nap; a Stripe éles kulcsot a tulajdonos
adja). A kódrész `v1.20.0`: ventSSO step-up a 100 000 Ft feletti admin-visszatérítéshez (#125), éles token-értékesítés
(#82 (a), #87, #88), dead letter riasztás és visszajátszás (#94 (c)), `booked_late_from` a `/v1` exportban (#94 (f)),
FX- és kibocsátó-kapu a `verify-deployment`-ben. A lépések és ami emberi marad: `docs/elesitesi-lepesek.md` 0.2.

**Miért így:** a pénzmozgás a visszafordíthatatlan lépés, ezért az jön utoljára; előtte a könyvelés
(append-only főkönyv, könyvelői jóváhagyás), a fiskális számlázás (sorszám, NAV) és az árfolyam
már megvan és ellenőrzött. A box átméretezése rövid leállás (a ventSSO-t is érinti), ezért az
első kapcsoló előtt, nem a PAYMENTS_LIVE napján.

**Kiegészítések, amiket a sorrend nem nevez meg, de a tételek kötnek:**
- `VENTMAIL_ENABLED` a `PAYMENTS_LIVE` előtt (#26: az öt riadó e-mailben megy, addig a `PAYMENTS_LIVE` nem).
- **U2b (módra szűrő RLS) a `PAYMENTS_LIVE` előtt** (#135); a `ventpay:verify-deployment` ki is kényszeríti.
- A `PAYMENTS_LIVE` előtti három kapcsoló jelentése az ADR 0004 10. pontja szerint **csak éles módra** értelmezett, és
  az éles mód `PAYMENTS_LIVE=false` mellett csak olvasható és üres. Lásd az 5. szakasz 1. pontját.

## 3. Ütemterv

Jelölések: **Ki** = Claude (kód) · tulajdonos · könyvelő · adótanácsadó · jogász · ventSSO/ventMail fejlesztés.

### A fázis — kódcsomagok (Claude), azonnal indulhatnak

| # | Mi | Ki | Zárja | Blokkolja | Erő |
|---|---|---|---|---|---|
| A1 | **U2a lezárása:** `livemode` oszlopok, `Mode`, `TenantContext`; PR, review, merge a tulajdonos jóváhagyásával | Claude, tulajdonos merge | — | A2 | folyamatban |
| A2 | ✅ (`v1.6.0`) **U2b:** GUC-default, `mode_isolation` policyk, összetett kulcsok, kötelező mód, job- és gateway-oldali módkezelés, owner-parancsok `--livemode` (ADR 0004). venture-security + venture-db review | Claude | #135 | mind a négy éles kapcsoló (tulajdonosi döntés, 2026-10-14) | ~3–5 nap + review |
| A3 | ✅ (`v1.6.0`; a kulcs: B2, #134) **Teszt módú számlázó:** Számlázz.hu teszt fiók módonként, `TEST-` bizonylatszám-sorozat (ADR 0004 nyitott kérdés 1. és 3., eldőlt) — packet-besorolás nincs, lásd 5/1 | Claude, a kulcs: tulajdonos (B2) | #134 | B-fázis sandbox-menet | ~1–2 nap |
| A4 | **Fixture-újrarögzítés és vita-menet Stripe teszt kulccsal:** `tests/Fixtures/stripe/`, HUF×100, idempotencia-hatókör, decline-kódok, vita megnyitás/megnyerés/elvesztés és `refund_failure` balance transaction-jei. A különbséget külön review nézi (14. tiltás szellemében) | Claude (script, review), tulajdonos (kulcs a szerveren) | #21, #34, #37 mérése, a #2 HUF-pontja | `PAYMENTS_LIVE` | ~1–2 nap |
| A5 | 🟡 (`v1.8.0`: #60 (b), #86 riasztás, #76 (a), #93 (a), #109 (b) EUR→HUF kész; #25/#90 és a #86 feloldása döntésre vár — BACKLOG) **K-PAY-1 (döntés nélkül építhető):** `ventpay:reconcile` ütemezése + scheduler szolgáltatás + hibariasztás (#60); rekonciliáció az elszámolási pénznemben (#109 (b)); `requires_confirmation`-ben ragadt fizetés riasztása/feloldása (#86); kártya nélküli ügyfél outbox-esemény és a 7 napos ablak (#76 (a)(c)(d)); visszajött visszatérítések operátori listája (#93 (a)); `action_url`/`client_secret` a kimenő webhookban: saját átirányító vagy rövidebb megőrzés (#25, #90) | Claude | #60, #109 (b), #86, #25, #90, #93 (a), #76 | `PAYMENTS_LIVE` | ~4–6 nap |
| A6 | **K-PAY-2 (a B6 döntései után):** fel nem oldott ütközés megállítja-e a létrát (#67); vita utáni `unpaid` kijárata (#105); void/leírt bizonylatra érkező pénz leképzése és runbook (#85, #91, #93 (b)); a #76 (b) `canceled` fizetés; a #26 öt riadójának e-mailes útja | Claude | #67, #105, #85, #91, #76 (b), #26 kódrésze | `PAYMENTS_LIVE` | ~3–5 nap |
| A7 | 🟡 (`v1.9.0`: #75, #107 (a)(b), #88, `adoszamEU` kész; #84 könyvelői, #119 (d) adótanácsadói kérdés — BACKLOG) **K-INV (INVOICING_LIVE előtt):** VIES név/cím egyeztetés (#75); független bizonyíték: Stripe `card.country` a domainbe és az `IpCountry` mint következetességi jelzés, `acceptMandate` szerződéses teszt (#107 (a)(b)); tételszöveg token-csomagra (#84); `paid_at` a bizonylaton és a token-jóváírás ablaka (#88); uniós `adoszamEU` mező (#78/#119); az előre számlázott időszak teljesítési dátuma (#119 (d), az adótanácsadói válasz után) | Claude | #75, #107, #84, #88 | `INVOICING_LIVE` | ~4–6 nap |
| A8 | **K-INV-2 (a Számlázz.hu sandbox-menet után):** a #3 (v)(vi)(xi)(xii) pontjai (`orszag`, `penznem`, `tipus`, multipart mezőnevek), a visszajelzett összegek elemnevei (#62, #51), idempotencia-igazolás (#49), `credit()` felhasználói útra engedése csak a #51 után | Claude | #3, #49, #51, #62 | `INVOICING_LIVE` | a menet leleteitől függ |
| A9 | **K-LEDGER:** a #94 devizás pontjai ((d) kumulatív átváltás aranymintával, (f) `booked_late_from` a `/v1` exportban, (h) leírás árfolyama); a #1 `5300` átnevezése vagy új számla (aranyminta-változás, külön review); a #106 és a #114 (c) a könyvelő válasza szerint | Claude | #94, #1 (átnevezés) | `LEDGER_AUTHORITATIVE` | ~3–4 nap, a B3 válaszától függően |
| A10 | **FX ellenőrzés:** az MNB hívási forma és a nem jegyzett deviza viselkedése (#5), a napi betöltés üzemi ellenőrzése (#38) | Claude | #5, #38 | `FX_LIVE` | ~0,5–1 nap |
| A11 | **Követheti az élesítést (nem kapcsolót blokkoló):** #31 (döntés: marad a szűrt tárolás), #32 visszatöltés-kérdése az első éles hónap előtt, #80 (b)–(e), #82 (a), #87 (a) chargeback token-rendelésen, #94 (b)(c)(e)(g)(i)(j), #95 (d), #96 (a)(d), #97 (c), #102, #108, a `PlanVersion` `display` hiányai (#98 élei) | Claude | — | — | — |

### B fázis — emberi előfeltételek (A-val párhuzamosan; **a hosszú átfutásúakat ma indítani**)

| # | Mi | Ki | Zárja | Blokkolja | Erő |
|---|---|---|---|---|---|
| B1 | Stripe céges ellenőrzés, élő kulcsok igénylése | tulajdonos | #2 | `PAYMENTS_LIVE` | — (hetek) |
| B2 | Számlázz.hu: éles agent kulcs (kiállítás **és** `xmlszamlaxml` lekérdezés jogú), **teszt fiók** és kulcsa; a fiókon a „Disable order number repetition" bekapcsolva; e-számla képesség; tisztázni, hogy a teszt fiók nem megy a NAV-hoz. Utána sandbox-menet Claude-dal (A8) | tulajdonos | #3, #110, #134 | `INVOICING_LIVE` | — (hetek az igénylés) |
| B3 | **Könyvelői egyeztetés** a `docs/szamlatukor.md` alapján: számlatükör átnézése és a `5300` elnevezés (#1); 8 éves megőrzés, a `billing_documents` exportja (#114 (c)); devizás helyesbítő árfolyama (#70 (b)); token-pontok (#82 (b)(c), #84, #89); leírt követelés utólagos megtérülése (#91); a PSP-átváltás könyvelése (#106); előre számlázott díj bevétele vs. elhatárolás (#119); a lezárt hónapra eső helyesbítő ÁFA-időszaka (#94 (g)); nyolc év kezdőpontja (#79) | könyvelő (a kérdéseket a tulajdonos viszi) | #1, #114, #70 (b), #82, #84, #89, #91, #106, #79 | `LEDGER_AUTHORITATIVE`, részben `INVOICING_LIVE` | — |
| B4 | **Adótanácsadó:** OSS-regisztráció és az 59c. cikk szerinti opció bejelentése a NAV-nál; kell-e előzetes bejelentés az MNB-árfolyamhoz (Áfa tv. 80. §) (#4); az előre számlázott időszak teljesítési dátuma (Áfa tv. 58. §, #119 (d)); VPN-nel hamisítható IP-ország elegendő-e (#107); a kulcstábla betöltése a tulajdonos kapcsolaton: `php artisan ventpay:load-tax-rates` (#45) | adótanácsadó, tulajdonos | #4, #45, #107 jogi kérdése, #119 (d) | `INVOICING_LIVE`, `FX_LIVE` | — |
| B5 | **Jogász:** ÁSZF átnézése (`docs/jog/aszf.md`, a 7.3 és a 29. § kockázata), közzététel, `VENTPAY_TERMS_URL`, Stripe Dashboard ToS mező (#113); adatkezelési tájékoztató a spec 21.4 alapján (#6) | jogász, tulajdonos | #113, #6 | `PAYMENTS_LIVE`, v1 launch | — |
| B6 | **Tulajdonosi döntések** (az A6 előfeltétele): #67 (megállítja-e a létrát egy fel nem oldott ütközés); #105 (a)(b)(c); #85/#91 irány; #93 (b) kifizetés módja; #26 az öt riadó címzettje; #22 egy telepítési kulcs elfogadása az első élesítésig; #97 (c); #80 (c)(d)(e) | tulajdonos | #67, #105, #85, #91, #93, #26, #22 | A6 | — |
| B7 | **Üzemeltetési és biztonsági lépések:** a vita-képviselet szerepei és határidő-emlékeztető (#7); a PCI incidens-terv jóváhagyása és kipróbálása (#96 (f)); SAQ-A önértékelés, verzió és TPSP-kérdés (#9, a `docs/pci-saq-a-eljaras.md` szerint); az éles DB-szerepek ellenőrzése, nem-BYPASSRLS owner mellett is (#11, #80 (b)); a #118 állapotának ellenőrzése (a release-ek lefutnak, a tétel lehet elavult) | tulajdonos, üzemeltetés | #7, #96 (f), #9, #11 | `PAYMENTS_LIVE` | — |
| B8 | **ventMail élesítése:** Postal MTA, hitelesített feladó-domain, `messages:send` API-kulcs, a `dunning.customer_action_required` sablon (#99 (a)–(d)) | ventMail fejlesztés, tulajdonos | #99 (a)–(d) | `VENTMAIL_ENABLED` → `PAYMENTS_LIVE` | — (a ventMail ütemén) |

### C fázis — a kapcsolók billentése (tulajdonos), a döntött sorrendben

Minden lépés előtt: `ventpay:verify-deployment`; minden lépés után: a RUNBOOK-trust ventPay-fejezet
szerinti ellenőrzés és 24–48 óra megfigyelés. Hibánál a kapcsoló visszaállítása a tulajdonos dolga.

| # | Mi | Feltétel | Megfigyelés |
|---|---|---|---|
| C1 | **Box 4 vCPU / 16 GB** (#115), a Horizon `maxProcesses` emelése (6/4/10) | ablak egyeztetve (ventSSO is leáll); A1 merge-elve | Horizon sorok, `/health` |
| C2 | `LEDGER_AUTHORITATIVE=true` | A9, B3 (#1, #114, #70 (b), #106) kész; A2 merge-elve (javaslat) | a főkönyv egyensúlya, a napi export |
| C3 | `INVOICING_LIVE=true` + `INVOICING_DRIVER=szamlazz` | A7, A8, B2, B4 kész; a #110 eladói adatai egyeznek a #111 kibocsátóéval; B3 előre számlázás-pontja | `ventpay:check-fiscal` (05:10) nulla riasztás |
| C4 | `FX_LIVE=true` + `FX_PROVIDER=mnb` | A10, B4 (MNB-bejelentés) kész | a napi betöltés, `FxRateTooOld` hiánya |
| C5 | `MAIL_DRIVER=ventmail` + `VENTMAIL_ENABLED=true` | B8 kész; a #26 riasztási út bekötve (A6) | az öt riadó teszt-kiküldése |
| C6 | **`PAYMENTS_LIVE=true`**, élő Stripe kulcs `set-secret.sh`-val, `ventpay:register-gateway-account <bérlő> --replace` (auditálva), `deploy/stripe-webhook-endpoint.sh`, `deploy/stripe-portal-configuration.sh`; a Stripe-ben csak a kártya mint fizetési mód (#119 (e)); a fogyasztó appoknak éles service client és webhook-végpont | A2, A4, A5, A6, B1, B5, B6, B7, B8 kész; `VENTPAY_TERMS_URL` beállítva; a #76 (c) darabszám megnézve (az elmúlt 7 napban véglegesített, soha nem terhelt bizonylatok) | az első éles rekonciliáció kézzel, tulajdonosi jelenléttel (#60 (a): a job addig soha nem futott élesben); az első éles hó végi zárás (#33) |

### D fázis — élesítés után

| # | Mi | Ki | Esemény |
|---|---|---|---|
| D1 | Éles hó végi zárás, a #32 visszatöltés-döntés, a #12/#100 ventVault-áttöltés, ha a ventVault él | tulajdonos, könyvelő, Claude | első éles hónap |
| D2 | UI v2 U3–U12 (shell, dashboard, listák, katalógus-varázsló, connector-panel, `role_limits` + step-up, értesítések, kompakt audit); nem blokkolnak kapcsolót | Claude | packetenként, jóváhagyással |
| D3 | M7 BACKLOG: tokenes oldalak, lemondási flow (#129 jogász), P4/P6 (#131 adótanácsadó), Meilisearch/Reverb (#132 + #115) | Claude, jogász, adótanácsadó | a BACKLOG sorrendje (ADR 0007 → 0009 → 0008 → 0010) |
| D4 | ventSSO: step-up (#125, handoff: `ventsso/docs/handoff/ventpay-step-up.md`), tagkezelő API (#126), `VentPayEntitlementProvider` (#124); ventMail: sablonkulcsok (#127), számla-értesítés (#124); ventOS: pénzügyi nézet (#121) | ventSSO/ventMail fejlesztés | a családi ütem szerint |
| D5 | `venture-sdk` `pay` kliens cseréje a generált típusokra (#74); a `venture-ui` hiányzó komponensei (#104) | tulajdonos nyit ágat, Claude | a következő SDK-kiadás |
| D6 | Eseményhez kötött tételek: #54 (token-tömörítés bekapcsolása), #59 (kulcsforgatás), #16, #36 (szabály), #39–#42 (FX-forrás), #61 (SimplePay), #101/#103 (második család-app), #102 (`WIZARD_ENABLED`), `FACILITATOR_LIVE` (PCI újraértékelés), #79 (2036-01-01) | — | lásd `docs/elesitesi-lepesek.md` 6. |

## 4. A tulajdonos következő 5 lépése

1. **Ma indítani a két hosszú átfutású igénylést:** Stripe céges ellenőrzés (#2) és a Számlázz.hu éles agent kulcs +
   **teszt fiók** (#134). Ezek nélkül az A3, A8 és a C3, C6 nem indulhat.
2. **Könyvelői és adótanácsadói egyeztetés kérése** egy csomaggal: `docs/szamlatukor.md`, `docs/adodontesek.md`, és a B3/B4 kérdéslistája
   (#1, #114 (c), #70 (b), #91, #106, #119 (d), OSS és az 59c. cikk bejelentése).
3. **A B6 döntések meghozása** (#67, #105, #85/#91, #93 (b), #26 címzettje, #22 elfogadása) — ezek nélkül az A6 csomag nem épülhet.
4. **ÁSZF a jogásznak** (`docs/jog/aszf.md`) és az adatkezelési tájékoztató megrendelése (#113, #6).
5. **A box-átméretezés ablakának egyeztetése** (#115, a ventSSO is leáll), és az U2a PR jóváhagyása/merge-elése (A1), hogy az A2 indulhasson.

## 5. Kockázatok és nyitott döntések (max 5)

1. **ELDŐLT (tulajdonos, 2026-10-14): az (a) változat.** A #116 sorrend marad „felkészítésként": a C2–C4
   ellenőrzése teszt módban, Számlázz.hu teszt fiókkal megy, és **az U2b mind a négy éles kapcsoló előtt kész**
   — a `ventpay:verify-deployment` ezt mind a négyre kikényszeríti (#135). *Az eredeti kérdés:*
   **A #116 sorrend és az ADR 0004 10. pontja feszül.** Az ADR szerint az `INVOICING_LIVE`, a `LEDGER_AUTHORITATIVE` és az `FX_LIVE`
   csak éles módra értelmezett, az éles mód pedig `PAYMENTS_LIVE=false` mellett üres. Így a C2–C4 lépés élesben addig nem tesztelhető:
   az első valódi bizonylat és főkönyvi sor a `PAYMENTS_LIVE` napján jön. **Döntés:** marad a sorrend „felkészítésként" (az ellenőrzés
   teszt módban, Számlázz.hu teszt fiókkal), vagy a három kapcsoló a `PAYMENTS_LIVE`-vel együtt, egy ablakban billen? Ide tartozik:
   az U2b-nek (javaslat) mind a négy élő kapcsoló előtt készen kell lennie, mert az append-only főkönyv `livemode`-címkéje utólag nem javítható
   (ma csak a `PAYMENTS_LIVE`-et őrzi a #135), és az A3 packet-besorolása (ADR nyitott kérdés 1. és 3.) nincs a `docs/plans/ui-v2.md`-ben.
2. **A ventMail a kritikus úton van, de nem a ventPay kezében.** A #26 miatt a `PAYMENTS_LIVE` a ventMail élesítésére vár (B8), és a
   `VENTMAIL_ENABLED` nincs a #116 sorrendben. Ha a ventMail csúszik, a go-live csúszik; a másik út (a #26 elengedése és ideiglenes riasztási
   cím) a tulajdonos döntése, a #26 jelenlegi szövege ezt kizárja.
3. **Az előre számlázás adójogi kérdése (#119 (d)).** Ha az adótanácsadó szerint a teljesítési dátum nem lehet a periódus vége, a számlázási
   időzítés és a fiskális kérés változik — késői kódmunka az `INVOICING_LIVE` előtt. Ugyanide: az ÁSZF 7.3 pontja (azonnali megszüntetés visszatérítés nélkül).
4. **Elfogadott korlátok az első élesítésnél, kimondva (tulajdonos, 2026-10-26 és 2026-10-28):** egy Stripe-fiók és egy telepítési kulcs (#22);
   a számla-PDF-ek titkosítatlanul a helyi köteten a ventVault-ig (#12, #100). A 100 000 Ft feletti admin-visszatérítés már NEM korlát:
   a ventSSO step-uppal megépült (`v1.20.0`, #125).
5. **Az élő szolgáltatók első érintkezése.** A Számlázz.hu adapter több pontja (#3: mezőnevek, `orszag`, `penznem`, a sztornó visszakérdezése)
   dokumentációból és harmadik feles kliensekből épült; a sandbox-menet új hibákat hozhat, és a #21 újrarögzítés eltérései külön review-t kérnek.
   Az A8 ezért nem becsülhető előre.
