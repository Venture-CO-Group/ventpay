# Unified UI v2 — ventPay-képernyők a Figma mellett

Figma: „Venture Apps — Unified UI v2" (`71xORCWJErMdPRuKEqCznp`), **11 · ventPay** oldal, 13 frame
(1440 széles). `figma/` = a Figma-render, `app/` = a ventPay ugyanazon képernyője 1440 × 900-on, az
e2e-adatbázis seedjével (`tests/e2e/unified-v2-screenshots.spec.ts`,
`SCREENSHOTS=1 npx playwright test tests/e2e/unified-v2-screenshots.spec.ts` a `make e2e` előkészítése után).

A Figma minta-adattal készült (ventmail tenant, HUF + EUR); az app az e2e-seedet mutatja (`e2e-alfa`,
teszt mód) — a szám- és szövegkülönbség ebből jön, nem eltérés.

## Ami minden képernyőn a közös könyvtárból jön (1–5. szabály)

- **Keret:** `VtAppShell app="pay"` + `VtSidebar` (Home, majd Customers · Money · Configure · Platform a
  Figma sorrendjében és ikonjaival; a tenant-váltó a munkaterület-menüben) + `VtTopbar` (breadcrumb, ⌘K
  paletta, a test/live világ jelvény-menüként, csengő, nyelv, fiókmenü) + glow-line `app/pay`. 1024 px
  alatt drawer. A világ minden képernyő tetején (ADR 0004 §7): `VtModeBanner` teszt módban, vörös sáv élesben.
- **Oldalfej:** `VtPageHeader` — cím → egysoros leírás → jobbra igazított akciók.
- **Kártyák:** `VtCard` (a `VtGlassPanel` megszűnt); **táblák:** `VtDataTable`; **számok:** `VtKpiCard` /
  `VtKpiHero`; **kulcs–érték:** `VtKeyValue`; **bannerek:** `VtBanner`; **üres állapot:** `VtEmptyState`;
  **szűrők:** `VtChip`; **mezők:** `VtField` + társai.
- Pénzt a frontend nem számol; a kapcsolók csak olvashatók; a kártyából csak márka + utolsó négy + lejárat.
- A token-szerződés (`tests/Contract/FrontendUsesOnlyTokensTest.php`) zöld: nincs px/em, nincs szín-kulcsszó.

## Párosítás

| # | Figma frame | Útvonal |
|---|---|---|
| 01 | Pay · Home | `/admin` |
| 02 | Pay · Payments | `/admin/payments` |
| 03 | Pay · Subscriptions | `/admin/subscriptions` |
| 04 | Pay · Customers | `/admin/customers` |
| 05 | Pay · Customer detail | `/admin/customers/{id}` |
| 06 | Pay · Documents | `/admin/documents` |
| 07 | Pay · Dunning | `/admin/dunning` |
| 08 | Pay · Ledger | `/admin/ledger` |
| 09 | Pay · Token wallets | `/admin/tokens` |
| 10 | Pay · Catalogue | `/admin/catalog` |
| 11 | Pay · Connectors | `/admin/connectors` |
| 12 | Pay · Audit log | `/admin/audit` |
| 13 | Pay · Platform admin | `/admin/platform` |

## Eltérések (szándékos — tulajdonosi jóváhagyásra)

| Képernyő | Figma | ventPay | Miért |
|---|---|---|---|
| sidebar | 12 tétel | + Integrations, Notifications, Members, Role limits, Developer log a Configure végén | meglévő képernyők, nem tűnhetnek el |
| sidebar | — | a tételek összenyomódnak, amíg a venture-ui 2.1.2 nincs kiadva | ui-hiba, javítva a PR #16-ban (HUMAN-QUEUE #138) |
| 01 Home | tranzakció-lista, deviza-chipek, ikonos gyorsműveletek, retry-lépcső | per-deviza kártyák, a backend gyorsműveletei, dunning-tölcsér | nincs tranzakció-feed, chip-szűrés, `VtQuickAction` ikon; a tölcsér adatát kapjuk |
| 02 Payments | KPI-sor, napi csoportos lista, oldalsó részlet, Record payment | a meglévő lista + ListDrawer, a nyolc állapot chipként | nincs aggregátum a propokban; nincs funkció |
| 04 Customers | élettartam-érték, egyenleg, státusz, Import / Add customer | négy oszlop | a kontroller négy mezőt küld; nincs funkció |
| 05 Customer detail | élettartam-érték, gyorsműveletek, fülek | profil · számlázás · fizetési módok · előfizetések · fizetések | nincs mögöttük végpont |
| 03 Subscriptions | Figma-oszlopok | money-rail tábla | a rail az állapotból származik (frontend-szabály) |
| 06–08 | KPI-sorok, Export / New invoice / Close period, dokumentumszám-oszlop | nincs | nincs aggregátum és mező; nincs funkció |
| 10 Catalogue | ár a terv-kártyán, termék-ikonok, New product, keresés | nincs | a lista nem hordoz árat (a frontend nem számol); nincs leképezés / funkció |
| 11 Connectors | Add connector, Manage, kapcsoló-toggle | On/Off jelvény | nincs folyamat; kapcsolót a UI nem billent (CLAUDE.md §6) |
| 13 Platform admin | tenant-lista | a három szám | a képernyő szándékosan nem nevez meg tenantot |
| részletoldalak | breadcrumb-trail | „← vissza" link | a `VtTopbar`-nak nincs trail-bemenete (HUMAN-QUEUE #139) |
