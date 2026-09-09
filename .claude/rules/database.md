---
paths: ["database/**", "app/Modules/*/Infrastructure/**"]
---

# Adatbázis-szabályok

- PostgreSQL 17. Multi-tenant izoláció **Row Level Security**-vel, adatbázis szinten.
  Alkalmazásszintű `where tenant_id = ?` önmagában **nem elég**.
- Az alkalmazás DB role-jának **nincs BYPASSRLS** joga.
- Zero-downtime minta: add column nullable → backfill → constraint.
- **Destruktív migráció** (`drop column`, `drop table`) review nélkül nem mehet.
- Minden migrációnak működő `down()`-ja van; `migrate:refresh` zöld.
- Append-only táblák (`journal_lines`, `audit_logs`, `gateway_events`) grant-tel védve,
  nem alkalmazáslogikával.
- Kötelező unique kényszerek: `(gateway_account_id, external_event_id)` ·
  `consumption_key` · `(subscription_id, period_start)` · `(tenant_id, idempotency_key, endpoint)`.
- Minden időbélyeg `TIMESTAMPTZ`, UTC-ben tárolva.
- Pénzoszlop `BIGINT` + `CHAR(3)` currency. `DECIMAL`/`FLOAT`/`REAL` pénzre tilos.
