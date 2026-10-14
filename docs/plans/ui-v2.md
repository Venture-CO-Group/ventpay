# UI v2 és funkcióbővítés — jóváhagyott terv (2026-10-14)

Forrás: `docs/prompts/ventpay-ui-v2-prompt.md`. A PLAN-t a tulajdonos 2026-10-14-én jóváhagyta,
az alábbi döntésekkel. Packetenként saját ág (`feat/ui2-<név>`), teszt előbb, `make check`,
venture-reviewer + a packetnél előírt reviewer, PR, **megállás és jelentés, merge csak
jóváhagyás után**. (A coderabbit a tulajdonos döntése szerint kimarad (2026-10-12, HUMAN-QUEUE #122), helyette venture-reviewer.)

## Tulajdonosi döntések (2026-10-14)

| # | Kérdés | Döntés |
|---|---|---|
| D1 | Kártya-lejárat tárolása | **Igen** — a PSP-től kapott lejárati hó/év (PAN nélkül) tárolható; a CLAUDE.md 2. tiltása ennek megfelelően módosul. SAQ-A változatlan. |
| D2 | Szerepkörök | **A meglévő öt marad**, a prompt hármát leképezzük: `super_admin` = `owner`, `billing_admin` = `admin` és `finance`, `billing_viewer` = `support` és `readonly`. A specifikáció igazodik. |
| D3 | U2 (livemode) | **Most**, M6-bővítésként, a többi UI-packet előtt. |
| D4 | Kereső | Postgres-alapú, tenant- és mód-scoped végpont (RLS automatikusan érvényes); a **Meilisearch M7 BACKLOG** packet. |
| D5 | Új függőségek | **Jóváhagyva:** `openspout/openspout` (XLSX) a ventPay-ben, `@playwright/experimental-ct-vue` a `venture-ui`-ban. |
| D6 | Step-up küszöb és szerepkör-limit | **100 000 Ft ellenérték** (MNB-vel) tranzakciónként, mindenkinek, **kivéve az `owner`-t**: rá összeghatár nincs. A step-up a küszöb felett az `owner`-nél is kötelező. A napi limit értéke: lásd HQ. |
| D7 | Ügyféloldali tokenes oldalak helye | `pay.ventureco.app` aloldalai (pl. `/p/card/{token}`, `/p/invoice/{token}`). |
| D8 | Reverb és Meilisearch a trust boxon | Jóváhagyva, a #115 szerver-átméretezéssel együtt. |
| D9 | Bruttó árazás (P6), ország-felülírás (P4) | Jóváhagyott irány; adótanácsadói megerősítésig M7 BACKLOG packet. |
| D10 | ventSSO step-up, ventSSO tagkezelő API, ventMail sablonkulcsok | Később (HUMAN-QUEUE); addig: step-up fail-closed, taglista read-only, küldés `log + TODO: ventMail`. |
| D11 | Vészút a step-up élesedéséig | **Nincs** — 100 000 Ft feletti admin visszatérítés egyelőre tiltva (fail-closed). ventSSO-feladat: `ventsso/docs/handoff/ventpay-step-up.md`. |
| D12 | Env vagy DB titok (M7.8) | A DB-ben tárolt titok az érvényes, az env tartalék. |
| D13 | Bizonylatlink lejárata (M7.7) | Igen, **90 nap** a kiállítástól. |
| D14 | Limit és step-up a `/v1` gépi visszatérítéseire | **Nem** — csak az admin felület emberi műveleteire. |

## Packetek

| # | Most (implementálódik) | M7 BACKLOG |
|---|---|---|
| U0 | Spec-sync: spec, fejlesztési terv, BACKLOG (M6 tábla javítva + M7), HUMAN-QUEUE, ADR 0004–0010, mockup a `v1.4.0` shellre és minden új képernyőre | — |
| U1 | `venture-ui` 0.3.0: `VtMenu` (legördülő, túlcsordulás-javítással), `VtCommandPalette`, `VtFilterBar`, `VtSavedViews`, `VtDataTable`, `VtDayGroupedList`, `VtTimeline`, `VtMetadataEditor`, `VtWizard`, `VtSparkline`, `VtBarChart`, `VtFunnel`, `VtKpiHero`, `VtQuickActions`, `VtCurrencyCard`, `VtModeBanner` (U2c óta várja az admin: addig a shell tokenes sávja jelzi a világot), `VtNotificationCenter`, `VtCardBrand`, `VtStatusButton`, `VtMoneyRail` (lépésidőkkel); Playwright komponensteszt | — |
| U2 | `livemode` minden pénzügyi táblán, mód a `TenantContext`-ben, RLS módra; UI kapcsoló és borostyán sáv | — |
| U3 | Shell: Revolut-sűrűség, Platform menüpont megszűnik, profilmenü + Rendszergazdai beállítások, `VtMenu`, Cmd+K (Postgres), értesítési központ (DB, lekérdezéssel), mód-sáv | Meilisearch; Reverb valós idő |
| U4 | Dashboard: hero, gyorsműveletek, devizakártyák, MRR-mozgás, sparkline, dunning tölcsér, FX-riasztás (elavult + mozgási küszöb), platform-szűrő | — |
| U5 | Listák: URL-szűrők, mentett nézetek, CSV/XLSX export (aszinkron nagy halmaznál), drawer `?open=`, idővonal, metadata | — |
| U6 | Ügyfél a sorban, következő számla (a futás saját kalkulátorával), money rail lépésidőkkel, napi csoportos fizetések, kártya márka + `•••• 4242` + lejárat, díjbontás, PDF státusz-gomb + `/v1` PDF, FX-átláthatóság | Várható payout-dátum (payout-motor: v2) |
| U7 | Katalógus-varázslók (plan, kupon, token-csomag) | P4 ország-felülírás, P6 bruttó/nettó |
| U8 | Connector-panelek csak olvashatóan + kapcsolat-teszt | Titok-bevitel a UI-ból (`@venture/kms`, #22) |
| U9 | `role_limits`, step-up (fail-closed), admin visszatérítés/jóváírás, taglista read-only, utolsó `owner` védelme | Meghívás/szerepkör-írás a ventSSO API-n |
| U10 | Értesítési mátrix, sablonváltozó-kontraktus, előnézet, ventMail deep link | ventMail sablonkulcsok |
| U11 | — | Lemondási flow, kártyafrissítő link, publikus bizonylatoldal |
| U12 | Kompakt audit, fejlesztői napló (redaktált API-napló 30 nap, webhook replay, gateway-események) | Könyvelési riport, devizás kimutatások (W5) |

## Megvalósítási sorrend az ADR-ek alapján (venture-architect, 2026-10-14)
1. U0: a hét ADR beírása `docs/adr/`-be; a spec 9.4, 14.4 (D2-terminológia) és 7.4 hivatkozásainak frissítése; a HUMAN-QUEUE #125/#126/#128/#131 tételeinek ADR-hivatkozása; handoff a ventSSO-nak az utolsó `owner` védelméről és a friss MFA garantálásáról: `docs/handoff/ventsso-ui-v2.md`.
2. U2 (0004), A release: `Mode` VO; a `TenantContext` szignatúrája; a GUC beállítása; az oszlopok, előfeltétel-ellenőrzéssel; a GUC-default; `service_clients.livemode`; a jobok és az ütemező módkötése; a `StripeKeyGuard` módonkénti általánosítása; a szerződéses tesztek (osztályozás, negatív kontrollok). Reviewer: venture-security és venture-db.
3. U2, B release: összetett uniqueok és FK-k (CONCURRENTLY / NOT VALID → VALIDATE); a restrictive `mode_isolation` policyk; a ledger snapshot és nézet újraépítése; az owner-parancsok `--livemode` opciója; a riportok `live` defaultja és az additív `/v1/reporting` paraméter (contract-guard); az admin kapcsoló és a mód-sáv.
4. U3 (0010): a modulonkénti kereső Query-k és indexek; `POST /admin/search`; a `VtCommandPalette` bekötése.
5. U9 (0006): a `ProvisionWorkspaceMember` bekötése a belépési útba; a read-only taglista; a `MembershipAdmin` null-implementációja, `TODO: ventSSO`-val.
6. U9 (0005): a `role_limits` és a `role_limit_usages`; az `AuthorizeSensitiveOperation`; a `step_up_challenges`; a `StepUpVerifier` (fail-closed); a problem-típusok; az idempotencia-tár kivétele; admin visszatérítés és jóváírás. Kötelező második reviewer: venture-security.
7. M7 BACKLOG: 0007 (token-infra, kártyalink, bizonylatoldal, naplóredakció a Caddyben) → 0009 (lemondás, a 0007 tokenjére építve) → 0008 (adótanácsadói megerősítés után) → 0010 Meilisearch (a #115 után).

## Nyitott, a tulajdonosra váró ADR-kérdések

Az ADR-ek „Nyitott kérdések” szakaszai (főleg 0004, 0005, 0006). A legfontosabb: a D6 szerint a
küszöb és a limit egyaránt 100 000 Ft, ezért amíg a ventSSO step-up nem él (#125), **100 000 Ft
feletti admin visszatérítés senkinek nem lehetséges** (az `owner`-nek sem, mert ott a step-up
fail-closed). Kell-e addig vészút? (ADR 0005, 3. kérdés)
