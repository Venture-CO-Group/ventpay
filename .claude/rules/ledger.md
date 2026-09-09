---
paths: ["app/Modules/Ledger/**", "tests/Golden/**", "database/migrations/*ledger*"]
---

# Ledger szabályok

- **Append-only.** `journal_lines`-ra nincs UPDATE és DELETE. Javítás csak ellentételező
  tétellel, `reverses_entry_id` hivatkozással.
- A kiegyenlítettséget **adatbázis trigger** kényszeríti, nem alkalmazáslogika.
- Minden nem-HUF tételhez HUF ellenérték is könyvelődik, a felhasznált `fx_rate_id`-vel.
- A leképzés (domain esemény → tétel) **egy helyen** él: `LedgerMapper`. Szétszórni tilos.
- Kézi tétel csak négy szem elvvel: `created_by` ≠ `approved_by`.
- **Aranyminta-fixture** (`tests/Golden/fixtures/`) módosítása külön commit és külön review.
  Soha nem "igazítjuk a kódhoz".
- `LEDGER_AUTHORITATIVE=false` esetén a reporting API `"provisional": true` jelölést ad.
  A kapcsoló billentése emberi kapu (HUMAN-QUEUE #1).
- Ehhez a modulhoz tartozó PR-hoz **kötelező második biztonsági reviewer**.
