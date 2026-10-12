# Changelog

All notable changes to ventPay. Dates are UTC. Earlier milestones (M0–M5, `m0`…`m5` tags) are
recorded in `PHASE.md`.

## [1.0.0] — 2026-10-12 — test mode on the trust box

First production deployment, in **test mode**: `https://pay.ventureco.app` on trust-fra-01, every live
switch off, payments and invoicing on the Null drivers (Stripe only with a test key). Plan and
decisions: `docs/plans/deploy-test-mode.md`.

### Added
- **ventSSO sign-in for the admin**: OIDC authorization code + PKCE (`/auth/login`, `/auth/callback`,
  `/auth/logout`); ID and access tokens verified against ventSSO's JWKS (RS256, issuer, audience/azp,
  expiry with 60 s leeway, nonce); roles from `resource_access.ventpay.roles` with the aliases
  `superadmin → owner`, `viewer → readonly`.
- `BillingProfile` from the `venture:billing` / `venture:company` claims.
- **Test mode**: the Stripe adapter runs with a test key while `PAYMENTS_LIVE=false`; a live key with the
  switch off refuses to boot.
- `/health`: database check, release version, `mode`, every live switch.
- Issuers from `config/issuers/` (Venture CO Scribers Kft. as the default; multi-company).
- Null invoicer preview (`invoice_previews`): issuer, VAT treatment, amounts — no buyer personal data.
- `ventpay:seed-test-catalog`: the TEST ventMail catalogue (Free/Pro/Business, fixed HUF/EUR/USD prices).
- Számlázz.hu request bodies pinned as golden snapshots.
- Production image (`Dockerfile`), blue/green deploy (`deploy/`), GHCR release workflow, CI jobs for
  deploy scripts, composer/npm audit, licences, frontend and the production image.
- `deploy/set-secret.sh`, `deploy/stripe-webhook-endpoint.sh`: secrets enter `.env` on the server only.

### Changed
- `VENTSSO_CLIENT_ID` is the OAuth client identifier (`aud`); the role key is `VENTSSO_CLIENT_NAME`
  (default `ventpay`).
- Horizon supervisors can be split across containers (`HORIZON_SUPERVISORS`); production process
  counts sized for the 2 vCPU / 8 GB box and configurable.
- `league/commonmark` 2.10.3 (security), npm dev tooling (`npm audit fix`).

### Not in this release
- Checkout (Stripe Checkout in setup mode, Customer Portal) — HUMAN-QUEUE #119.
