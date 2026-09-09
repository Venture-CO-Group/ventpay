---
paths: ["tests/**"]
---

# Tesztelési szabályok

- „Teszt előbb" mindig: piros teszt → implementáció → zöld.
- Pénzt számoló kódra **property-based teszt kötelező** (allokáció, arányosítás, egyenleg).
- Ledger-leképzésre **aranyminta-fixture** (`tests/Golden/fixtures/`), bitre egyező elvárással.
- Külső hálózati hívás tesztben **tilos** — `Http::preventStrayRequests` globálisan.
- A teljes tesztkészletnek **üres `.env`-vel is zöldnek** kell lennie (Null driverek).
- Szerződéses tesztek: modulhatár, float-tilalom, OpenAPI ↔ SDK szinkron, „nincs fiskális
  sorszám-generálás", „nincs `users` tábla".
- Idempotencia-teszt minden állapotot író művelethez, párhuzamos esettel együtt.
- Fedettség: ≥ 85%, a pénzügyi modulokban ≥ 95%.
