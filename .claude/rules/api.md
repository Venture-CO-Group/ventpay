---
paths: ["app/Modules/*/Http/**", "routes/**", "docs/openapi/**"]
---

# API szabályok

- Verziózás útvonalban (`/v1`). A `/v1`-en belüli breaking change **BLOCKING**.
- Minden állapotváltoztató kérés `Idempotency-Key` fejlécet **követel meg** (400 nélküle).
  Ismétlés bitre azonos válasz + `Idempotent-Replay: true`.
- Ugyanaz a kulcs eltérő body-val → 422, nem néma felülírás.
- Hibaformátum RFC 7807 `application/problem+json`, `trace_id`-vel.
- Lapozás **cursor** alapú, soha nem offset.
- Rate limit minden végponton, tenantonként és IP-nként.
- **PSP-specifikus mező nem szivároghat ki** a publikus API-ba.
- IDOR: idegen tenant azonosítójára **404**, nem 403 — a létezés ténye is információ.
- Az OpenAPI (`docs/openapi/ventpay-v1.yaml`) és a `@venture-co-group/sdk` szinkronját szerződéses
  teszt őrzi.
- A `preview` végpont ugyanazt a kalkulátort hívja, mint a valós számlázás. Külön "preview"
  kalkulátort írni tilos.
