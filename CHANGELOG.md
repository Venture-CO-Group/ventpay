# Changelog

All notable changes to ventPay. Dates are UTC. Earlier milestones (M0–M5, `m0`…`m5` tags) are
recorded in `PHASE.md`.

The date of a version is the date of its git tag; a tag starts `release.yml`, which
builds the release image. Only an entry without a tag is called "unreleased". Whether a version runs on a
server is not recorded here. There is no 1.50.0: the number was never tagged.

## [1.57.0] — 2027-01-02 — units bought in the entitlement answer

- `GET /v1/entitlements?product=<app>` also returns `quantity` (integer >= 1 or null): the units the answering subscription
  holds now (1 for a flat plan), so per-person limits such as `storage_gb.per_unit` can be computed. Null without a plan,
  for a revoked one and for a plan granted by ventSuite, where the headcount is `features['people.max']`. Consumer rule for
  seats of a per-person plan: `quantity ?? features['people.max']`. The exception is a flat-price plan for several people
  (ventPost `team`: `quantity` 1, `people.max` 3): there the headcount is `features['people.max']`. Several subscriptions of
  one product are not added up: only the answering one counts. This also closes ventCookie's open item that the number of
  domains is not returned.
- The product-scoped ETag now covers `quantity`: a seat change no longer answers 304, and every product-scoped ETag
  changes once with this release. The answer without `product`, its ETag, `entitlement.changed` and the history are
  unchanged. The entitlement cache key is bumped (`v5`). No migration.

## [1.56.0] — 2027-01-01 — ventSuite opens its apps

- `GET /v1/entitlements?product=<app>`: a customer with ventSuite now gets the app plan the suite contains (plan key and
  current limits; the suite's status and dates) instead of `revoked` (owner decision, 2027-01-01). The content is the table on
  ventureco.app/pricing, in `ventpay.entitlements.suites`. With an app's own paid subscription too, the larger plan is the answer. The answer without
  `product`, its bytes and its ETag are unchanged. No migration.

## [1.55.1] — 2027-01-01 — ventCookie plan limits

- **ventCookie's plans carry `sites.max` (unlimited) and `scans.monthly` (30 / 100 / 300).** ventCookie reads an
  absent key as 0, so a paying customer could neither add a site nor scan. Prices unchanged. Production gets them with
  `ventpay:seed-venthub-catalog --revise-limits --only=ventcookie` (`--only` is new: one product, no other plan is
  touched); afterwards ventHub's `BILLING_PLANS_JSON` and ventCookie's
  `VENTPAY_PLAN_*_VERSION_ID` have to be replaced.

## [1.55.0] — 2027-01-01 — M6 closing round

Every live switch stays as it is. Additive migrations only. Decisions: HUMAN-QUEUE #188–#193.
**No existing golden fixture changes**; two new ones (`40`, `41`), computed by hand.

- **Token packages in euro (M6.14).** A package has one price, in `HUF` or `EUR`; selling in both is two
  packages. `/v1`: `price.currency` accepts `EUR` (additive), and a package, an order and their amounts come back in
  the package's own currency. The admin wizard asks for the currency.
- The ledger keeps the token liability (2300) of a euro sale as a position per document, like 1200 and 2400.
  Tokens used or expired release the forints the sale was BOOKED at — no new conversion, no exchange difference,
  the parts add up to the sale to the forint — and wait for the sale to be booked. A credit note converts on its own
  day and realises the difference (4800/5400). The period-end revaluation leaves 2300 alone. Forint sales book exactly
  as before.
- Release order: create a euro package only once every worker runs this version, and do not roll back past it
  afterwards (older code reads forint prices only). A euro fiscal invoice still carries no exchange rate before M6.16 (below).
- **A paid token lot is released in step with its tokens (M6.17).** Used up in very small steps, every step's value
  rounded to nothing: a lot 96% spent still stood at its full price, earned no revenue, and would have been credited in
  full. The released total now stays within one minor unit of the exact part. Any lot whose price is not
  a whole number per token is affected once its roundings add up past a unit (golden fixture 24 does not reach that);
  a lot already behind catches up at its next use, as one larger revenue line.
- **A foreign-currency fiscal document states its exchange rate (M6.16).** Invoices and corrections — ventPay's own and
  the merchants' — carry the MNB quotation the ledger converts the same event at, and keep its id (`fx_rate_id`, one
  additive migration on both fiscal tables, frozen once stated). Without a usable quotation nothing is sent: the document is
  retried for about two hours, then abandoned for a person to reopen; `ventpay:verify-deployment` warns. Forint bodies are unchanged. With `INVOICING_LIVE` on, `FX_LIVE` is needed for any foreign-currency document.
- **A client bound to one product's tokens (M6.15).** `ventpay:register-service-client … --consumes=PRODUCT`: a companion
  on a prefix another app owns. It takes tokens from that product's wallets (`POST /v1/tokens/consume`), reads their balance
  and entitlements, and nothing else; another product answers 404 `token-wallet-not-found`. New scope `tokens.consume`, also accepted on the
  balance; `tokens.write` and `tokens.read` work as before. One additive migration (`service_clients.consumes_product`). Its consumption keys start
  with the product (`ventstudio:…`, else 422), and `entitlements.read` needs a plan list. Register one only once every container
  runs this version; do not roll back past it afterwards.
- `ventpay:seed-venthub-token-packages` (M6.11, M6.13): ventSign's signature packs at ventureco.app's prices and ventStudio's
  AI credits (HUMAN-QUEUE #193), net EUR, on the `venthub` tenant. `--dry-run`, one named product at a time, all or nothing, idempotent;
  an existing package that differs stops it before anything is written.
- M6 acceptance test: ventStudio, ventSign and ventCookie end to end on the Null drivers, from the seeded catalogue to the ledger.
- CI is green again: two tests carried a date that 2026-12-31 left behind, one left a quotation in the shared test
  database that is "yesterday's" to every later test, and four transitive packages had security advisories
  (`composer.lock` only, HUMAN-QUEUE #189).
- `GET /v1/entitlements`: additive, optional `product` parameter — only that product's subscriptions count, so an
  app sold beside others (ventWatch on the `venthub` tenant) reads its own plan and limits. A customer without one
  is 200 `revoked`; the answer then also carries `product` and `livemode`, and has its own ETag. A plan-listed
  service client may only ask about products on its list (404 otherwise). Without `product` the answer, its bytes
  and its ETag are unchanged. A product-scoped read records no snapshot and emits no `entitlement.changed`.
- `GET /v1/entitlements`: a `customer_ref` that is not UTF-8, or holds a NUL byte, is 422 instead of 500.
- `ventpay:seed-venthub-catalog`: the three ventWatch plans now carry the full limit set (15 keys, daily YouTube
  units 100 / 300 / 1 000), prices unchanged. Production ran the earlier definition (2026-12-27), so there the three are reported as `other limits`
  and left untouched until it is run with `--revise-limits`, which publishes a new version with the same prices and
  the reviewed limits (all plans or none; `--dry-run` lists the changes first; a plan with an unpublished draft
  newer than its current version is refused). The version ids change: ventHub's
  `BILLING_PLANS_JSON` has to be replaced. Existing subscriptions stay on their version.

## [1.54.0] — 2026-12-27 — ventHub's catalogue, one subscription per product

Every live switch stays as it is; no migration; the ledger is not touched.

- A plan change stays inside the subscription's product: `/preview`, `/change`, the seat-and-plan `PATCH` and a
  scheduled change answer 409 `plan-of-another-product`. Without it a change could leave a customer with two
  running subscriptions to one product, which the checkout refuses.
- `ventpay:seed-venthub-catalog`: ventHub's plans (ventSuite and ten single apps, 32 plans, monthly and yearly,
  net EUR; owner decision 2026-12-27) on the `venthub` tenant; prints ventHub's `BILLING_PLANS_JSON`.
- `POST /v1/checkout-sessions`: one running subscription per PRODUCT instead of per customer, so an
  organisation can hold ventMail and ventTask side by side. The same product still answers 409
  `subscription-already-held`; a tenant that sells one product sees no change.
- `GET /v1/customers/{customer}/licences`: additive `livemode`. ventSSO grants access only on `true`.

## [1.53.0] — 2026-12-27 — M7.11 per-currency statements

Every live switch stays `false`; the ledger is not written (all reads); **no existing golden fixture
changes** (one new: `tests/Golden/accounting/currency-statement-01.json`); `/v1`, OpenAPI and the SDK are
untouched (admin UI only); no new dependency. One additive migration (`report_exports.currency` + a
partial unique index + a format check). Decisions and open questions: HUMAN-QUEUE #187. HUMAN-QUEUE #178
(b) records the owner's 2026-12-26 decision: a country price takes effect at the next phase opening.

- Admin "Riportok": a "Devizánkénti kimutatások" section — per currency and month, per ledger account:
  opening + debits − credits = closing, in the currency the entries were BOOKED in (never converted; the
  forint equivalent is not part of it), formatted by the server. Opening and closing of a currency sum to
  zero; one period's closing is the next one's opening, bit for bit (one horizon, integer arithmetic,
  overflow throws).
- Async CSV and PDF (`POST /admin/reports/statements`, `finance`+, `Idempotency-Key`) on the `default` queue,
  never `payments`; saving is idempotent (the same asker, currency, month, format and language gets the
  YOUNG queued row back; a stuck one is failed and replaced, a finished file is never reused; a queue
  failure marks the row failed and answers 503); M7.10's signed, owner-bound, expiring download; file on the local
  disk with `TODO ventVault`; **IDEIGLENES / PROVISIONAL** on every output while `LEDGER_AUTHORITATIVE=false`.
- Ledger Domain: new read-only `CurrencyPositions` Query (`journal_lines` per currency and account).
  Reporting Domain: `CurrencyStatements`, `CurrencyStatementExports`.
- Property-based test over HUF (exponent 0), EUR, USD, GBP.
- `/health` and `/up` in the Venture family's health format (`application/health+json`, read by
  ventHub). `/health`: `status` `pass`/`warn`/`fail`, `version` (the release tag, `null` for a `dev`
  build) and `checks` per component — `database`, `cache` (Redis), plus `queue` (Horizon, when the
  queue runs on Redis) and `search` (when the driver is Meilisearch). Database or cache down → `fail`,
  HTTP 503; no Horizon master or Meilisearch unreachable → `warn`, HTTP 200 (the backlog waits, the
  Postgres search answers). No error message, host or driver in the body. The verdict is cached for
  10 s, so `/health` no longer needs a throttle (a Redis-backed limiter would have turned "Redis is
  down" into a 500). `mode` and `switches` stay (deploy-test-mode).
- `/up` stays the dependency-free liveness probe of the edge and the container healthcheck, now
  `{"status":"pass"}` as `application/health+json`. Both routes moved out of the `web` group: no
  session, no cookie (the old `/health` set one).
- Breaking for a reader of the old `/health` body: `status` was `ok`/`degraded`, `checks.database` was
  a boolean. Nothing in the family read either; ventHub reads the new format.

## [1.52.0] — 2026-12-26 — M7.10 accounting report

Every live switch stays `false`; the ledger is not written (all reads); no existing golden fixture
changes (one new: `tests/Golden/accounting/trial-balance-01.json`); `/v1` is untouched. One additive
migration (`report_exports`, tenant + mode policies). Owner decision 2026-12-26 (HUMAN-QUEUE #186):
the FULL report, which also answers the spec 23.2a tension.

- Admin "Riportok" (`/admin/reports`, `finance`+): trial balance, VAT analytics (rate / country / OSS /
  reverse charge, parts sum bit-exactly to the ledger total), fiscal document list (the invoicer's own
  numbers), provider fees and reconciliation runs, payouts reported as "not available".
- Async CSV / XLSX / PDF export on the `default` queue; signed, owner-bound, expiring download;
  **IDEIGLENES / PROVISIONAL** on every output while `LEDGER_AUTHORITATIVE=false`.
- Month close from the screen over the existing `Reconciliation::close` (audited, append-only).
- VAT base per ledger entry from the booking rules (token package sales in, token consumption / exchange gain as separate non-base lines); a VAT reversal on a written-off receivable takes the written-off net out of the base and the recovery puts it back; inexact cases are flagged "base not determinable".
- MRR, revenue and customer reports read the price pinned on the phase (#178 (g) + (e8)).
- New dependency: `openspout/openspout ^4.33` (MIT).

## [1.51.0] — 2026-12-26 — M7.12 expected payout date

Every live switch stays `false`; the ledger is not touched; no golden fixture changes; **`/v1`, OpenAPI
and the SDK are untouched** (admin UI only). The payout engine (v2) is NOT built and not touched. Owner
decision 2026-12-26 lifted the BACKLOG gate "payout-motor (v2)" for this item (HUMAN-QUEUE #185). No
migration.

### Added
- **`PayoutReporting` capability interface** (Payments Domain) and `ExpectedPayouts` reader: the
  `payout_reporting` declaration is now backed by an implemented, live-read contract. The Stripe adapter
  implements `expectedPayout()`: it reads the charge's `balance_transaction.available_on` and the
  account's `settings.payouts.schedule` back from the API (never a webhook payload) and returns the first
  payout day of the schedule on or after `available_on` (daily / weekly anchor / monthly anchor, short
  months clamped). A manual or unknown schedule, an unexpanded or failed read, or a contradicting object
  gives no date; `delay_days` is not added (it is already inside `available_on`).
- The `paid_out` step shows only for a `pending` balance transaction and a payout day of today or later; a past "expected" day is hidden. The two reads use a short, configurable timeout (`EXPECTED_PAYOUT_TIMEOUT_SECONDS`, `EXPECTED_PAYOUT_CONNECT_TIMEOUT_SECONDS`).
- **Money rail `paid_out` step** on the admin payment page: pending, with the expected day formatted by
  the server in the request locale; absent (hidden, not estimated) for an adapter without the
  capability. en + hu strings.
- `ventpay.payments.expected_payout_cache_seconds` (`EXPECTED_PAYOUT_CACHE_SECONDS`, default 3600); a
  failed read is remembered for 60 s.
- `PayoutReportingIsNotALieTest`: the declaration and the implementation go together, for every adapter.

## [1.49.0] — 2026-12-26 — M7.8b: connector secrets from the admin

Every live switch stays `false` and none is added. `/v1` is untouched (additive admin routes only). Without a usable key ring
the feature is inert: the fields are closed with a reason and everything keeps working from the environment. ADR 0014;
HUMAN-QUEUE #183, #155 (a) withdrawn.

### Added
- `gateway_account_secrets`, `invoicer_account_secrets` (tenant RLS, world CHECK, composite FK to the account),
  `invoicer_accounts.credential_source`; `GatewayCredentials` / `InvoicerCredentials` (Domain) and their resolvers:
  the stored key wins, the environment is the fallback for an account that never stored one, a stored key that will not
  open fails closed.
- The connectors screen: write-only key entry per account (owner only), "set / not set", last change and actor, removal;
  live key in test mode and a key of another world are refused at input; Stripe keys are checked with one identity read;
  the connection test runs after the write; audit `connector_secret.replaced|removed|rejected` without any value.
- `ventpay:secrets:import-env` and `ventpay:secrets:migrate-merchant-keys [--clear-legacy]`.
- `Idempotency-Key` mode `keyed-body`: the same key with another body is refused; also on `PUT /v1/merchants/{id}/invoicer` (behaviour unchanged for the caller).
- The secret entry shares the `ventpay-admin-connection-test` throttle bucket (each call reaches a provider).

### Changed
- Merchant invoicer agent keys are sealed by the KMS (`merchant_invoicer_accounts.key_sealed`) when the key ring is usable; while it is
  not (production before HUMAN-QUEUE #183 (c)) a write falls back to the old Encrypter form, as before. The old form is read for one more release.
  Rolling back after keys were written with a ring leaves those keys unopenable on the old image (fail-closed). ADR 0005: replacing a connector secret is no step-up operation.
- Environment keys stay as the fallback for ONE release after `import-env`; their removal is a later release.

### Upgrade note
- `PUT /v1/merchants/{id}/invoicer` now fingerprints its request with a keyed digest of the body (the key travels in it). An `Idempotency-Key`
  stored BEFORE the deploy that is retried identically within the idempotency window gets `422 idempotency-key-reused`, because the fingerprint
  formula changed. Nothing is written twice; the caller sends the request again with a fresh key.

## [1.48.0] — 2026-12-26 — per-tenant FX fallback price

Every live switch stays `false` (a tenant's `fx_fallback_enabled` is a per-tenant setting, not a live
switch, and defaults to off); the ledger is not touched; no golden fixture changes; `/v1` is untouched
(`PriceSource` is not exposed there). Two additive migrations. Owner decision 2026-12-26 on
HUMAN-QUEUE #178 (e): the price resolution's third step.

### Added
- **MNB-derived fallback price** (`DatabasePriceResolver`, ADR 0008 4.): for a tenant with
  `fx_fallback_enabled`, a plan version with no price in the requested currency is priced from its
  price in the tenant's base currency (`tenants.default_currency`) by the Fx module's `Fx::convert`
  (the rate valid today in Budapest, as the Fx module defines it — the day's quotation or the newest
  before it, refused past `ventpay.fx.max_stale_days`). One rounding, half up, in the target
  currency's minor unit, in bcmath (the existing converter; no float). Source `PriceSource::FxDerived`.
  Fixed-amount models only (flat, per_unit, package); tiered and metered, no rate, an unknown
  currency, the base currency itself and a result that rounds to zero are all `PriceNotAvailable`.
  A country override does not apply to a derived price.
- **Pinned on the phase** (`subscription_phases.price_source`, `price_amount_minor`,
  `price_currency`, `price_base_currency`, `price_fx_rate_ids`, `price_fx_quote_date`; all-or-nothing,
  NULL-safe CHECK; the pin carries the base currency it was converted from, so a later change of the
  tenant's base currency cannot re-read it): written when the phase opens
  (creation, immediate and scheduled change), inherited by a seat change, never rewritten — a rate
  move or the tenant switching the fallback off cannot change a running price. Every consumer (billing
  run in advance and in arrears, proration, change preview, cancellation page, customer account
  report, checkout) hands the phase's `FxPricePin` to `PriceResolver::resolve()` and gets exactly the
  pinned amount, asking no rate. A scheduled change derives at the rate of the day it takes effect
  (`PriceResolver::resolve(..., $onDate)`), not of a late sweep's day; a same-version scheduled seat
  change inherits the pin and needs neither a rate nor the switch. The audit rows of `subscription.created`, `.changed_now`,
  `.quantity_changed` and `.schedule_applied` carry the source, amount and rate ids.
- **`tenant_settings`** (tenant-scoped, FORCE RLS; no row reads as off) and the Platform contract
  `TenantSettings` (also `baseCurrency()`).
- **`ventpay:set-tenant-fx-fallback {tenant} {on|off}`** — audited (`tenant.fx_fallback_changed`),
  idempotent (setting the current state writes nothing). There is no tenant settings screen.

### Changed
- `PriceResolver::resolve()` takes an optional sixth argument (`?FxPricePin`), `ResolvedPrice` an
  optional `fxPin`; `SubscriptionPhaseRef` an optional `fxPin`; `Subscriptions` gained
  `fxPinForChange()`. All additive; `DatabaseSubscriptions`, `DatabaseCancellationFlow` and
  `CheckoutSessionController` take the `PriceResolver`.

## [1.47.0] — 2026-12-26 — a read-only companion client on an owned customer_ref prefix

Every live switch stays `false`; `/v1` is untouched (no route, no scope, no response shape changes); the ledger is not
touched; no golden fixture changes. One expand-only migration. Decisions and the human step: HUMAN-QUEUE #184.

### Added
- **`ventpay:register-service-client … --reader`**: a strictly read-only client on a prefix another client of the tenant
  already owns — ventSSO reading the licences of ventHub's `venthub:` customers (`GET /v1/customers/{ref}/licences`) to grant
  app access after a subscription webhook. A reader sees exactly what the owner sees on read endpoints and never writes.
  It may hold only `*.read` scopes (`ServiceScope::readOnly()`, derived from the names, so a new `*.write` scope is a write
  the moment it exists), needs a live (not revoked) owner of the same prefix at registration (the owner row is locked, so a
  concurrent revoke cannot slip between the check and the insert), and is audited like every registration
  (`service_client.registered`, now with `prefix_role`).
- **`service_clients.prefix_role`** (`owner` | `reader`, `not null default 'owner'`: every existing row is an owner) —
  migration `2027_01_02_100000`. `service_clients_tenant_customer_ref_prefix_unique` now counts owners only (rebuilt under a
  new name and swapped, same final name); CHECK constraints: a known role, a reader has a prefix, and every scope of a reader
  is a string ending in `.read`. `down()` refuses while a reader shares a live prefix with its owner, rather than turning it
  into a second owner.
- `PrefixRole` (Identity domain) with `ceiling()`; `ServiceClientRef::$prefixRole` and `isPrefixReader()`;
  `ServiceClients::register(…, PrefixRole $prefixRole = PrefixRole::Owner)`.

### Changed
- **Defence in depth, whatever a reader's row says:** `ServiceClientLookup` narrows a reader's granted scopes to the read ones
  on every request, so a write scope can never reach `RequireScope`; the prefix guards of `Customers` (create, the "pin") and
  `Merchants` refuse a reader as a writer (`external-ref-prefix-mismatch`).
- `ServiceClients::prefixIsLive()` answers for owners only, the same rows the unique index counts: a person may not write
  under a prefix only a reader still names, and the wizard may start a new owner on it.
- Two owners on one prefix are still refused (`customer-ref-prefix-taken`); revoking the owner never promotes a reader.

## [1.46.0] — 2026-12-26 — the gross period total in the change preview

Every live switch stays `false`; no migration; the ledger is not touched; no golden fixture changes.
`/v1` is extended, never changed: two additive fields on the plan-change preview. Owner decision
2026-12-26 on HUMAN-QUEUE #179 (f).

### Added
- **`period_total` and `period_total_determined` on the change preview** (`ProrationResult`, also
  under `proration` in the change response). `period_total` is the GROSS the customer pays for the
  period's proration lines: the document's net plus all of its tax, from the same calculator the
  billing run uses (one rounding per net/gross group) — a consumer never computes money. Same
  `Money` shape as `period_net`. When the tax cannot be decided yet (no billing address, ...) it is
  `null` and `period_total_determined` is `false`; unlike `period_net_determined` this also holds
  for net-priced lines, whose added tax is just as open. Like `period_net` it works from list
  price, so it is not the sum due while `discounts_apply` is true. `period_net` and
  `period_net_determined` are unchanged. OpenAPI and `sdk/ventpay-v1.ts` updated (generated).

### Changed
- `ProrationPlanner::periodNet()` became `periodFigures()` (internal Domain contract, one
  implementation, one caller), returning both figures from a single tax assessment.

## [1.45.1] — 2026-12-26 — link variables reach ventMail in t:variables

Every live switch stays `false` (`VENTMAIL_ENABLED` was `false`, so no customer was hit); `/v1` is untouched; no migration;
the ledger is not touched; no golden fixture changes.

### Fixed
- **Link-valued mail variables (`card_update_url`, M7.6; `document_url`, M7.7) now reach the rendered ventMail mail.**
  `SendVentMailMessage` sent each as its own `t:<name>` form field, but ventMail's intake
  (`MailgunPayload::parseRenderVariables`) reads exactly one `t:` field, `t:variables`, a JSON object of scalar values
  (Mailgun's convention) and silently drops any other. All link variables are now collected into that one field
  (`json_encode`, `JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`, string values, bool →
  `'true'`/`'false'` as before); non-link variables stay `v:<name>`; no link variable, no `t:variables` field. The JSON
  is never logged (the client logs no request fields) and the link still never appears in a `v:` field. Pinned by
  `tests/Contract/VentMailLinkVariablesFieldTest.php` and `VentMailMailerTest`. `docs/integration/ventmail-templates.json`
  and HUMAN-QUEUE #176 describe the new shape.

### Upgrade notes
- **Mails sent with ventMail on between v1.38.1 and v1.44.1 had no working link**: ventMail dropped the `t:card_update_url`
  field, and the dunning template fell back to its "sign in to your account" text. In production `VENTMAIL_ENABLED` was off, so
  no such mail went out there.
- **A `pending` mail row queued before this deploy and retried after it** carries the same `Idempotency-Key` with a different
  body; ventMail refuses that (`IdempotencyKeyReused`) and the row ends `failed`. With `VENTMAIL_ENABLED` off there are no such
  rows; where it was on, check `mail_dispatches` for `pending` rows before deploying and let them drain first.

## [1.45.0] — 2026-12-26 — M7.8a: the connector-secret KMS infrastructure (no UI yet)

Every live switch stays `false` and none is added. `/v1` is untouched; no migration, no table, no route. The whole suite and a
bare install need no credential and no native library: without them the Null sealer is bound and nothing is sealed. ADR 0014;
HUMAN-QUEUE #183. M7.8b (tables, resolvers, validation, the admin fields) follows.

### Fixed
- **The production image pins phpredis 6.3.0** (`redis-6.3.0` in `Dockerfile`): the 6.4.0 PECL release made
  `install-php-extensions` configure the `phpser` serializer, whose header the image lacks, and every fresh image build failed.

### Added
- **Dependencies (owner-approved, 2026-12-26):** `venture/crypto-core ^0.2.1` and `venture/kms` (Composer VCS repositories), `ext-ffi`.
  `venture/kms ^0.3.0` (the tag of venture-kms PR #6; the branch first carried a commit pin until the tag existed);
  `scripts/release-pins.php` fails a `v*` release (and says why) if any dev pin is ever present, and `release.yml` runs it before the build.
- **Image:** `ext-ffi`, crypto-core's pinned native library (`infra/crypto-core`: tag, commit and SHA-256 of every asset; the
  musl asset on the Alpine production image), `ffi.enable=preload` and an `opcache.preload` that loads the PHP binding only. The
  private package token is a BuildKit secret (`composer_auth`), never an ARG, ENV or layer. The dev image takes the same
  secret when given one and builds without the library otherwise.
- **CI:** the `quality` job fetches the glibc asset and runs the known-answer tests with `VENTPAY_REQUIRE_CRYPTO_CORE=1` (a missing
  library is a failure there, not a skip); every Composer install carries the token; `no-secrets-required` still has neither
  token-fetched library nor ring and runs the same suite.
- **Platform:** `Secret` (redacting, unserialisable), `SecretBinding`, `SealRefused`, the `SecretSealer` contract, `VentureKmsSecretSealer`
  (SealedSecret v2 on venture/kms, per-tenant HKDF KEK, AAD `ventpay:connector-secret:v1|…`, `test`/`live` in both the AAD and the KEK
  info), `NullSecretSealer`, `SecretSealerFactory`, and the `SealedColumns` registry. `ventpay.kms.{library,keys,active_kid}`.
- **Commands (run from `ops`, never scheduled, not part of `run-owner-maintenance`):** `ventpay:secrets:rewrap` (`--dry-run`; one tenant
  GUC per tenant under FORCE RLS; optimistic per-row write; a `connector_secret.rewrapped` audit row per batch, tenant and world,
  written as the run goes so an interrupted run has recorded what it moved — no value; an unbindable row is audited under its own
  world) and `ventpay:secrets:kek-status` (non-zero for a kid outside the ring). **Both refuse the application role's connection**
  (its restrictive mode policy hides every row, and "0 rows" would read as "this old kid may be removed").
- **A ring without a library is loud:** the factory logs `kms.library_unavailable_with_ring` once (no key material) instead of binding the
  Null sealer silently, and `ventpay:verify-deployment` FAILS when `VENTPAY_KMS_KEYS` is set but no sealer can be built (it also does a
  seal/open round trip), and checks the php-fpm half the CLI cannot show: `ffi.enable`, a readable `opcache.preload`, and a child PHP that
  preloads exactly that file and must find the binding class declared.
- **Deploy:** `set-secret.sh` accepts `VENTPAY_KMS_KEYS` (append-only; unique kids and keys; 32 bytes; no all-zero key) and
  `VENTPAY_KMS_ACTIVE_KID` (must be in the ring), and `--generate <kid>` makes a root key on the box from `/dev/urandom` and prints
  nothing secret. `init-env.sh` and the examples carry both, empty.
- **Guards:** `NoRawCryptoTest` (no `sodium_*`/`openssl_*` in `app/`), `SealedColumnsAreRegisteredTest`, `KmsConfigurationTest`,
  `CryptoCoreSupplyChainTest`, the KAT vector file copied verbatim from venture-kms, and a NOSUPERUSER probe-role test proving the rewrap
  is bound by FORCE RLS per tenant.
- `scripts/license-check.php` allows the family's own `venture/kms` and `venture/crypto-core` (an exact list) under their declared `proprietary` licence.

## [1.44.1] — 2026-12-26 — M7.2 review leftovers and the public-link revoke button

Every live switch stays `false`; `/v1` is untouched; no migration; the ledger is not touched; no golden fixture changes.
One additive Domain query (`DocumentLinks::hasLiveLink`), one admin page prop. HUMAN-QUEUE #181 (k) corrected.

### Fixed
- **The reverb role no longer logs a CRITICAL "running with null drivers in production" at every boot.** The relay
  container deliberately gets no payments, invoicing or fx environment, so the line was true by design and trained the
  reader to filter the one that matters. `PlatformServiceProvider::warnAboutNullDriversInProduction()` now stays silent when the
  process is `artisan reverb:start` (the entrypoint's own command); every other role and command still warns, once per process.
- **`REVERB_APP_RATE_LIMITING_ENABLED` now reaches the reverb container** (`deploy/compose.prod.yml`): it was in `init-env.sh`
  and `production.env.example` but not in the service's `environment:`, so the `.env` value had no effect. Passed as
  `${REVERB_APP_RATE_LIMITING_ENABLED:-true}`: rate limiting stays ON by default, and an empty value (the example file) is on too.
  The contract test's closed key list is extended and pins the default.
- **A typo in `REVERB_APP_RATE_LIMITING_ENABLED` no longer switches the rate limit off** (`config/reverb.php`): `FILTER_VALIDATE_BOOLEAN`
  turned `ture` or `enabled` into `false`; now only an explicit false (`false`, `0`, `off`, `no`) disables it (`FILTER_NULL_ON_FAILURE ?? true`).
- **`DocumentLinks::hasLiveLink()` counts the expiry second as live**, like the public page does (`expires_at >= now`).
- **nesbot/carbon 3.17.0** (GHSA-3hfg-7jjg-93f8, low; #191, lockfile only).
- **`RealtimeSettings::enabled()` requires a secret of at least 32 characters** (as `set-secret.sh` asks): a shorter one keeps
  realtime off (the bell polls), queues no broadcast and offers the shell no socket.
- **HUMAN-QUEUE #181 (k)**: the rollback note gave the wrong reason. The instruction stands (`BROADCAST_CONNECTION=null` before
  rolling back below v1.43.0); the reason is that the rollback runs with the NEW `deploy.sh` and `compose.prod.yml`, which would start
  the old image with the `reverb` command its entrypoint does not know.

### Added
- **Admin: "Revoke public link" on the document page** (`Document.vue`, M7.7, was HUMAN-QUEUE #177 (h)): a confirmation dialog,
  one Idempotency-Key per intention (renewed only after the write went through), a success toast (the redirect's flash,
  read once; "nothing live left" is a calm info toast, not an error) and an error toast per refusal status instead of Inertia's raw error
  modal; `@venture-co-group/ui` components and tokens only; strings in `en` and `hu`. Shown only while a link is live: new page props
  `publicLink.live` (not revoked, inside its 90 days — `DocumentLinks::hasLiveLink`) and `linkRevoked`. The page and the write are both
  `finance`, so no separate role prop is needed.

### Tests
- `RealtimeNotificationsTest`: the "queue is down at commit" test now keeps the REAL `BroadcastManager` and makes the queue
  push throw (a `Queue::extend` driver), asserts the push was attempted once and the warning logged. Reverting the broadcast into the
  old transaction/try, or out of `afterCommit`, turns it red (both mutations checked).
- New: the 32-character secret, the reverb-role warning, the compose rate-limit key, the revoke-button props, `tests/js/publicLinkRevoke.test.ts`, `ReverbRateLimitConfigTest` (a typo keeps the limit on).

## [1.44.0] — 2026-12-26 — the ventHub customer API

Every live switch stays `false`; `/v1` is only extended; no migration; the ledger is not touched; no golden fixture changes.
Decisions and the human steps: HUMAN-QUEUE #182.

### Added
- **`GET /v1/customers/{customer}/licences`** and **`GET /v1/customers/{customer}/spend?months=6`** (new scope
  `customers.read`, owner-only): one customer organisation's licences and monthly spend for ventHub, in forint at MNB rates
  (`Reporting\Domain\Contracts\CustomerAccountReport`, composed through the Subscriptions, Catalog (`PriceResolver`),
  Billing and Fx contracts). `{customer}` is the caller's own reference; a bare id gets the caller's prefix. Unknown,
  another app's or another tenant's customer: the same 404. `seats_used` is always `null` (ventPay does not know seat use);
  `monthly_huf` is rounded at most once (a foreign price on a non-monthly interval is `null`); a spend that cannot be
  converted is a 503 `fx-unavailable`, never a smaller number. `Cache-Control: no-store, private`.
- **`GET /changelog.json`**: ventPay's public release notes in the family changelog-feed shape, from
  `resources/changelog.json` (shipped empty — entries are written by a person). Cookie-free, `throttle:120,1`; malformed
  entries are dropped, markup is stripped, a link off ventPay's own domain is removed.
- Contracts: `Customers::qualifyExternalRef()`, `BillingDocumentBrowse::issuedFor()`, `Catalogue::productKeysOf()`.

### Changed
- **`POST /v1/checkout-sessions` (additive):** a bare `customer_ref` gets the caller's own prefix (ventHub sends the ventSSO
  organisation id); and when the tenant has a return-origin allow-list (`tenant_return_urls`), `success_url` and
  `cancel_url` must be on it (422 before anything is written). A tenant with no list keeps the old behaviour.
- OpenAPI and `sdk/ventpay-v1.ts` regenerated.

## [1.43.0] — 2026-12-26 — M7.2: Reverb realtime notifications (optional)

Every live switch stays `false` and none is added: realtime is a broadcast connection (`BROADCAST_CONNECTION`, default
`null`), not a money switch. `/v1` is untouched; one admin route is added; no migration. The whole suite and a bare install
need no credential, and without Reverb the notification centre polls exactly as before.

### Added
- **A private channel per tenant AND per world** (`Admin\Domain\Realtime\AdminChannel`): `private-ventpay.admin.{tenant}.{test|live}`.
  An alarm raised in the test world is announced on the test channel only, and the other way round; the parser accepts
  exactly the shape it writes (no wildcard, no public or presence name, no trailing newline).
- **`POST /admin/broadcasting/auth`** (`admin.session:readonly`): signs the shell socket's subscription — and only to the channel
  of THIS session's tenant and world. Another tenant's channel, the other world of the same tenant, a public/presence/
  malformed name: 403. Signed out: the admin session middleware's own 401; a role below `readonly`: 403; Reverb off: 404.
  The authorisation is the existing ventSSO admin session; there is no session or token handling of its own.
- **`NotificationBroadcast`** (`notification.raised`): an id, the alarm's kind (a name from the fixed alarm list) and a time —
  never the underlying event's payload, an amount, an address or a card. Dispatched from the raiser's own `afterCommit` callback (not Laravel's flag, whose queue push
  runs outside any guard of ours), queued on `default`, and wrapped in its own try/catch: a dead Reverb costs the live update, never the alarm.
- **Shell**: `shell.realtime` (`key`, `url`, `channel`, `authEndpoint`) — `null` while Reverb is off, so the bell polls. The key is
  public by the Pusher protocol; the secret never leaves the server. `ventpay.realtime.public_url` overrides the same-origin
  `ws(s)://host/app` for a browser that must connect elsewhere (development: `ws://127.0.0.1:8093/app`).
- **Frontend** (`@venture-co-group/ui` only): the shared `VtToast` queue shows a raised alarm; the bell refreshes list and
  unread counter at once; the dashboard re-reads its dunning and FX figures (a partial reload) and shows the live unread-alarm
  banner. A small Pusher-protocol client (`realtimeSocket.ts`, no new dependency) reconnects with a capped, jittered backoff and
  gives up for good only on a refusal. While the socket is up the poll slows from 30 s to 5 min as a safety net; the moment it
  drops the poll is back at 30 s.
- **Production, optional** (`deploy/compose.prod.yml`): a `reverb` service behind the `realtime` compose profile (256 MB, no host
  port). **It is an internet-facing WebSocket parser, so it is not a `*php` service:** no `env_file` (the application's `.env` —
  database, Redis, Stripe, signing and merchant-secrets keys — never reaches it), an explicit short environment (its own app
  triplet, `APP_URL` for the origin, the connection cap, `array` cache/session and `sync` queue), the default network only (no
  database, no Redis), and no `APP_KEY` at all (the server boots and relays without one; verified). `tests/Contract/DeployComposeTest.php`
  holds the list closed. `deploy.sh` derives the profile from `BROADCAST_CONNECTION=reverb` (one switch, like Meilisearch's) and
  brings every colour down with all profiles. A `reverb` role in the image entrypoint and health check, and an `/app` route in the
  web tier's Caddyfile: proxied to Reverb with realtime on, a plain 404 with it off. `init-env.sh` writes `BROADCAST_CONNECTION=null`,
  an empty `REVERB_*` triplet, `REVERB_APP_MAX_CONNECTIONS=200` and `REVERB_APP_RATE_LIMITING_ENABLED=true`; `set-secret.sh`
  accepts `REVERB_APP_ID`, `REVERB_APP_KEY` and `REVERB_APP_SECRET` (the secret: at least 32 letters and digits).
  `config/broadcasting.php` and `config/reverb.php`: clients may send no events (`accept_client_events_from = none`), a
  connection cap and rate limiting are on, and the allowed origin is `APP_URL`'s host — an empty list (refuse every origin)
  when there is none, never `*`.

### Changed
- `AdminNotifications::raise()` returns the new notification's id (or `null` for a repeat) instead of a bool.
- The socket address comes from configuration (`VENTPAY_REALTIME_PUBLIC_URL`, else `APP_URL`), never the request's Host header.
- The socket client treats only 401/403/404 from the auth endpoint as final; 419, 429, 5xx and the network back off and retry, and
  a success restarts the backoff at the minimum. The poll returns to 30 s the moment the socket drops. A 401 on the poll closes the socket.
- The web tier's draining answer for `/up` is now a `handle` block, so the new catch-all `handle` cannot swallow it.

### Tests
- `tests/Unit/Admin/AdminChannelTest.php`, `tests/Feature/Admin/RealtimeNotificationsTest.php` (channel isolation by tenant and
  by world, signed-out / role / malformed refusals, payload content, failure isolation, shell prop, polling without Reverb),
  `tests/js/realtimeSocket.test.ts` (the socket client with a fake socket), deploy contract and `deploy/tests/deploy_test.sh`.

### Not changed, on purpose
- No new live switch, nothing flipped from code. Enabling Reverb in production is the owner's server-capacity decision (D8,
  HUMAN-QUEUE #181).

## [1.42.1] — 2026-12-25 — M7.1.1: the reindex waits for the index

Every live switch stays `false`; `/v1` untouched; no migration; the ledger and the golden fixtures are not touched.
Follow-up to the M7.1 security review.

### Fixed
- **`ventpay:reindex-search` swept on a stale view.** Meilisearch answers a write 202 and applies it later, so the sweep
  could read the index before the last put had landed, and a document for a customer forgotten in between survived until
  the next daily reindex. The reindex now waits for its last write task (`GET /tasks/{uid}`, `task_poll_ms` 250,
  `task_wait_seconds` 30) before it sweeps. A task that failed, was cancelled or did not finish in time is a reindex
  failure: logged (ids and the exception class only), the new `search.reindex_failed` operator alert (mailed), a
  non-zero exit, and NO sweep for that tenant and world; the others still run.
- A tenant with no customers has no index; its search no longer logs the "did not answer" warning. `SearchIndexMissing`
  is logged at `debug` with its own message; the Postgres fallback and the (absent) breaker are unchanged.
- `NullInvoicer` reads its PDF fixture without the `@` operator (`is_readable` first).

### Changed
- The scoped key of `ventpay:create-search-key` also carries `tasks.get`. A key made with `v1.42.0` lacks it: rotate once
  (`--replace`, `set-secret.sh MEILISEARCH_KEY`, deploy — HUMAN-QUEUE #180). Until then the reindex fails loudly (403 on
  the task poll) instead of sweeping.
- `CustomerSearchIndex::put()` returns the last task id; new `awaitTask()`. ADR 0013 updated.

### Tests
- `FakeMeilisearch` has an async mode (`async($polls)`, `failTasks()`, `stallTasks()`, `settle()`): writes apply only when
  the task is polled enough. The race test (a customer forgotten while the put is queued) fails on `v1.42.0` and passes
  now; failed and timed-out tasks; the command's log and alert; the no-op of the command and the schedule filter without the
  Meilisearch driver (nothing is sent).

### Docs
- HUMAN-QUEUE #180: the key-rotation window (`--replace` deletes the old key at once: search falls back to Postgres and
  sync jobs get 401 until `set-secret.sh` and the redeploy; the daily reindex heals it). `docs/elesitesi-lepesek.md`
  2.1: the held merchant storno needs a person; BACKLOG: a command to release or discard it.

## [1.42.0] — 2026-12-25 — M7.1: the Meilisearch customer index

Every live switch stays `false` (the search driver is a driver choice, not a switch); `/v1` is untouched; no migration;
the ledger and the golden fixtures are not touched. With nothing configured the Postgres search answers, as before.

### Added
- **`SEARCH_DRIVER=postgres|meilisearch`** (`ventpay.search.*`, default `postgres`). Meilisearch answers only when it is
  selected AND `MEILISEARCH_HOST` and `MEILISEARCH_KEY` are set; unset, down or slow, the Postgres search answers (a
  warning without the query). The whole suite runs with zero credentials (`Http::preventStrayRequests`; the tests use
  `Tests\Support\FakeMeilisearch`, an in-memory server behind `Http::fake`, so the REAL adapter is what runs).
- **Isolation, three layers** (ADR 0013): one index per tenant and world (`<prefix>-customers-<tenant>-<test|live>`, named
  by the server from the bound context — no client parameter can name another); a mandatory server-built filter on
  `tenant_id` and `livemode` plus a per-hit check; and a read-back through the RLS-bound connection, so the index only
  FINDS ids and what is shown (and whether a customer is forgotten) comes from Postgres. Proved with a negative control: a
  fake that ignores both the index and the filter still yields no foreign tenant or other-world hit.
- **The indexer** follows the outbox: `customer.created`, `customer.forgotten`, `payment_method.stored`,
  `payment_method.detached` (ids only; not webhook-deliverable) → `SyncCustomerSearchDocument` on the new **`search`**
  queue (supervisor `ventpay-search`, in `worker-io`; never `payments`). The job reads the customer's current state, so a
  repeat or late delivery converges; a forgotten or deleted customer is removed.
- **`ventpay:reindex-search [--tenant=] [--mode=]`**: idempotent, upserts from Postgres and removes what Postgres does not
  have, never empties an index first, runs under RLS tenant by tenant and world by world.
- **No card data in the index**: `CustomerSearchDocument` has no field for a number, an expiry, a token or a country; a card
  is a brand and exactly four digits. The four digits are searched as a filter, not as text; a Luhn-valid number typed into
  the palette never leaves the system.
- **Deploy** (off by default): a `meilisearch` service in `deploy/compose.data.yml` behind the `search` profile
  (`getmeili/meilisearch:v1.11`, 512 MB, no published port, `MEILI_ENV=production`, empty key = does not start);
  `deploy.sh` adds the profile only with `SEARCH_DRIVER=meilisearch` in `.env`; `init-env.sh` and
  `production.env.example` carry `SEARCH_DRIVER=postgres`, `MEILISEARCH_HOST`, `MEILISEARCH_KEY=`;
  `set-secret.sh MEILISEARCH_KEY` is the only way the key arrives. Enabling it is an owner step (HUMAN-QUEUE #180).
- **ADR 0013** — the isolation choice (index per tenant and world, not tenant tokens), the indexing, GDPR removal, backup
  (derived data: reindex), deploy. ADR 0010's Meilisearch conditions are met by it.

- **Review round (PR #185):** the reindex sweeps against a fresh Postgres read AFTER its writes (a customer forgotten
  mid-reindex does not come back); the application runs on a RESTRICTED Meilisearch key created by
  `ventpay:create-search-key` with the master key (`meili.env`, ops and the meilisearch container only; `set-secret.sh
  MEILISEARCH_MASTER_KEY`); a missing index (404) falls back to Postgres with a warning, not an empty list; a cache
  circuit breaker (30 s) after a failure; the sync job's final failure raises `search.sync_failed`; a daily
  `ventpay:reindex-search` (03:40, only with the driver on, application connection); the Luhn guard covers a card number
  anywhere in the text. HUMAN-QUEUE #180 now carries the key steps and the rollback with the volume's removal.

### Changed
- `DatabaseCustomers` records `customer.created` / `customer.forgotten`, `DatabasePayments` `payment_method.stored` /
  `payment_method.detached` in the outbox (customer id only). The relay publishes them like any event; nothing but the
  search indexer listens, and only when Meilisearch is enabled.

## [1.41.0] — 2026-12-25 — M7.4: price `tax_behavior` (gross / net)

Every live switch stays `false`; `/v1` is only extended (a new optional field); one expand-only migration; the ledger is
not touched; **no existing golden fixture is modified** — two new ones await their own review. The tax advisor's
confirmation (D9, HUMAN-QUEUE #131) was re-stated by the owner on 2026-12-25 and is recorded in HUMAN-QUEUE #179.

### Added
- **`prices.tax_behavior`** (`exclusive` default | `inclusive`, ADR 0008 1.): `NOT NULL DEFAULT 'exclusive'` — one
  metadata-only step on PostgreSQL 17, so there is no rewrite and no backfill (a backfill run by the non-superuser owner
  under FORCE RLS would see empty tables and change nothing). The CHECK is `NOT VALID`, as for `price_country`. A published
  version's price is frozen by the existing trigger, so the behaviour is frozen with it.
- **One calculator, gross branch** (`Tax\Domain\InclusiveTax`, `TaxContext::$grossAmount`, `TaxDecision::$inclusiveTax`):
  `tax = round(gross × rate / (1 + rate))` on integers in basis points, ONE rounding (half up; mirrored for a credit),
  `net = gross − tax` by subtraction. The rate comes from the tax-rate table as ever — nothing is hardcoded. The billing run
  (advance and arrears), the proration (`ProrationLine::$taxBehavior`), the change preview, `previewNext` and the
  re-assessment of a parked draft all go through `DocumentTax`; the tax of the net lines and of the gross lines is each
  rounded once and shared out over its own lines by largest remainder, so the parts sum bit for bit to the whole. A document
  of net lines only is bit-identical to before.
- **`billing_document_lines.gross_amount_minor`** (nullable; only on a gross-priced line): the listed gross beside the line's
  net. CHECK `amount + tax = gross`. A line waiting for its tax decision is still its gross with tax 0; the decision turns it
  into `quantity 1, unit = amount = net` and writes the tax in the same statement.
- **An override inherits its base price's behaviour** (`PriceRef::withAmount` keeps every field): a gross base price with a
  country override stays gross, and the tax is never added twice.
- **Plan wizard:** a gross / net choice per price (`tax_behavior`, validated on the server, default net) and, per price, a
  net / tax / gross table for the home country and every country with its own amount, at the standard rate in force today
  (`Tax\Domain\TaxBreakdown`); a country with no rate on file shows no figures. Worked out and formatted by the backend;
  only `@venture-co-group/ui` and tokens; hu / en strings.
- **`/v1` (additive):** `tax_behavior` on the price (`POST /v1/plan-versions/{id}/prices` accepts it, optional, default
  `exclusive`; the price answers and the version read show it) and on every proration line of `/preview` and `/change`.
  OpenAPI and `sdk/ventpay-v1.ts` regenerated. No provider field.
- **Golden fixtures (new, separate review):** `tests/Golden/fixtures/39-gross-priced-document.json` (ledger) and
  `tests/Golden/billing/gross-priced-document.json` + `tests/Golden/GrossPricedDocumentTest.php` (the document), all numbers by hand.

### Changed
- **`period_net` on `/v1` stays the tax-free net** (review of the contract guard): on `/preview` and `/change` the tax inside
  gross proration lines is taken out of it with the document's own one-rounding calculator (`ProrationPlanner::periodNet`),
  so an exclusive-only preview is bit-identical to before. Additive `period_net_determined` (false only while a gross
  line's tax cannot be decided, e.g. no billing address; the net is then the lines as listed). `ExclusiveTax` is shared by
  the engine and the wizard's breakdown.
- A parked gross line is re-assessed from `gross_amount_minor`; a gross line whose amount differs from it throws a `LogicException`
  (no second extraction).
- `AssessedTax` carries the lines' nets (`lineNet()`, `subtotal()`); `NextInvoiceLine` has an optional `tax`.
- `MandateCountryIsServerSideTest` also catches spread arguments (`acceptMandate(...$args)`) and nullsafe calls
  (`?->acceptMandate`), with a test of the guard itself (M7.3 security review).

### Tests
- Property: net + tax = gross bit for bit and equal to an independent rational oracle (HUF exponent 0, EUR exponent 2);
  the shares across lines sum to the one rounded tax; preview ≡ invoice for gross prices (HUF, EUR; advance and arrears);
  proration preview ≡ applied change, and the document closes on the gross parts; a mixed net/gross document; an
  inclusive base price with an override stays inclusive and is taxed once; a parked document is re-assessed from its gross.

### Not changed, on purpose
- A token package's price and the merchant (Connect) side stay net; the reports still read the listed price (BACKLOG).
- **Known gap:** the MRR and revenue reports read the listed price, so for gross-priced subscriptions they count the VAT
  inside it as revenue until the reporting follow-up (BACKLOG, M7.4-utó).

## [1.40.0] — 2026-12-25 — M7.3: country-level price overrides

Every live switch stays `false`; `/v1` is untouched (no public endpoint in this packet); two expand-only migrations; the
ledger and the golden fixtures are not touched. The tax advisor's confirmation (D9, HUMAN-QUEUE #131) was re-stated by
the owner on 2026-12-25 — the prerequisite of the packet is met.

### Added
- **`price_country_overrides`** (Catalog; ADR 0008 3.): `(price_id, country)` unique, `country` upper-case ISO CHECK,
  `amount_minor` integer 0 … 10^15 in the price's own currency, tenant RLS (FORCE). **Mode-independent**, like the rest of
  the catalogue (ADR 0004) — see the deviation below. Frozen with its version by its own trigger
  (`ventpay_refuse_published_override_change`, SECURITY DEFINER, tenant-filtered lookups, no oracle), which also refuses
  an override on a tiered or metered price; the truncate guard is attached.
- **`PriceResolver`** (Catalog Domain, ADR 0008 4., 7.): THE price lookup — override for the confirmed country, then the
  currency's price (the MNB fallback is not built: `fx_fallback_enabled` does not exist, which reads as off →
  `PriceNotAvailable`). `ResolvedPrice` carries the price with the override's amount already in it, so every consumer
  keeps reading `amount` / `definition` unchanged. The billing run (advance and arrears lines), the proration planner
  and the change preview all resolve through it; there is no second path.
- **`PriceOverrides`** contract (`set` idempotent per price+country, `remove`, `forVersion`): drafts only
  (`PlanVersionPublished` otherwise), fixed-amount models only (flat, per unit, package — ADR 0008 open question 3),
  audited (`price_override.set` / `.removed`).
- **The pin** (ADR 0008 6.): `subscription_phases.price_country`, set when a phase OPENS — at creation, at an immediate
  plan change, at a scheduled change — and never rewritten. A seat-only change inherits the open phase's pin; a plain
  renewal opens no phase and re-prices nothing; the customer's evidence moving never re-prices a running subscription.
  `Subscriptions::priceCountryForChange()` is the one rule the change, the scheduled change and the change's preview ask.
- **The country** (ADR 0008 5.): `Tax\ConfirmedCustomerCountry` — the country only when at least two pieces of the SAME
  evidence the tax decision gathers (billing address, card country, mandate country) agree and none contradicts; else
  null (= no override). The gatherer moved out of `DocumentTax` into `CustomerEvidence` (Tax Domain contract) so the
  document's tax and the price's country read one source, in the same order.
- **Plan wizard step** (U7): country prices on the prices step — `POST …/versions/{version}/overrides` and
  `…/overrides/remove` (finance, `Idempotency-Key`, admin.tenant.active), validated on the server (amount by the
  currency's exponent, assigned ISO country, a price of THIS version, an overridable model). Only `@venture-co-group/ui`
  components and tokens; the amounts are formatted by the backend; hu / en strings.

### Changed
- `DocumentTax` takes a `CustomerEvidence` instead of `Payments`; what it gathers and the order are unchanged.
- `Catalogue::priceFor()` throws `PriceNotAvailable` (an `InvalidArgumentException`, same message) for a missing price.
- `PriceView` has an optional `id`; `CountryCode::assigned()` lists the codes for the wizard.

### Tests
- Property: preview ≡ invoice for an overridden country (EUR and HUF, random price, override and seats), proration
  preview ≡ applied change, the override's amount through the one calculator (`PriceDefinition::withAmount`),
  confirmed-country rule over random evidence. Contract lists (routes, tables, livemode categories) extended.

### Not changed, on purpose
- M7.4 (`tax_behavior`) slots in without rework: it adds a column on `prices` and a field on `PriceRef`; an override
  inherits its base price's behaviour (`PriceRef::withAmount()` keeps every other field), so neither the override table
  nor the resolver nor the pin changes.

## [1.39.0] — 2026-12-25 — M7.7: the public document page `/p/invoice/{token}`

Every live switch stays `false`; `/v1` is extended, nothing changed; one expand-only migration; the ledger and the
golden fixtures are not touched. ventPay still generates no fiscal number and calls no tax authority: the number and the
PDF on the page are the invoicer's.

### Added
- **The page** (ADR 0007, `kind = document`): `GET /p/invoice/{token}` and `GET /p/invoice/{token}/pdf` on the pay origin.
  Blade, no JavaScript, CSP `default-src 'none'` with `form-action 'none'`, `Cache-Control: no-store`, `X-Robots-Tag`
  and meta `noindex`, `Referrer-Policy: no-referrer`, no cookie. It shows the minimum: the issuer, the invoicer's number,
  issue and due dates, the lines net / VAT / gross, the status, and the issuer's own PDF — **not** the buyer's name,
  e-mail, address or payment method (those are in the PDF). Money and dates are formatted by the backend. Strings in
  hu / en / de / fr / it / es / ru (`lang/*/invoice.php`). A "TEST" banner in the test world.
- **The link** (`document_links`, one per document, `Billing` module): 256-bit token, only its SHA-256 stored (and in
  `public_link_routes`); **90 days** from its issue (owner decision D13, `ventpay.documents.link_days`); revocable; a
  new link revokes the live one, and that is also how a link is asked for again after the 90 days. Unknown, revoked and
  expired links answer the same 404. A document not issued yet shows its state ("being issued"), and the PDF answers
  409 — never 500 — until the invoicer's file is archived. Idempotent, audited (`document_link.created` / `.revoked`),
  the open is a counter, not an audit entry.
- **`POST /v1/invoices/{invoice}/document-links`** (new scope `invoices.write`, `Idempotency-Key`, additive): issues the
  link for an issued invoice the calling app may see; `url` only in the first answer; optional `locale` and `notify`.
- **Revocation:** `POST /admin/documents/{document}/public-link/revoke` (finance, Idempotency-Key, audited with the
  admin as actor); forget-customer and tenant offboarding revoke the live links too (`customer_forgotten`,
  `tenant_offboarded`).
- **Notification:** `invoice.document_ready` (ventMail template `ventpay.invoice.document_ready`; variables
  `billing_document_id`, `document_number`, `document_url`). `document_url` ends in `_url`, so ventMail gets it as a `t:`
  field (v1.38.1) and ventPay drops it from `mail_dispatches` once settled. Sent only on `notify: true`, to a known
  address, if the tenant's notification switch is on; `log + TODO: ventMail` until ventMail is live. New entry in
  `docs/integration/ventmail-templates.json`.
- **Edge:** web-tier Caddy log redaction for `/p/invoice/…` (every spelling, the `/pdf` sub-path too) in
  `docker/prod/caddy/Caddyfile.web` and `deploy/tests/deploy_test.sh`; the trust-box edge mirrors it.
- Rate limit per token and per address (HMAC-keyed, `ventpay.documents.rate_limit_per_minute`); no raw address anywhere.

### Changed
- `CustomerInvoices::invoiceOf()` (Invoicing, Domain): the issued invoice of a billing document.
- **Owner-connection maintenance leaves the in-app scheduler (HUMAN-QUEUE #174, found in prod).** The scheduler container
  has no `owner.env`, so every scheduled command on `pgsql_owner` failed with a connection error — hourly
  `prune-onboarding-return-urls` already does. `prune-kernel`, `prune-gateway-events`, `prune-failed-jobs`,
  `prune-mail-dispatches`, `prune-onboarding-return-urls`, `prune-invoice-previews`, `prune-document-links` and
  `compact-tokens` are removed from `routes/console.php`. New `ventpay:run-owner-maintenance` runs them in sequence, each
  step isolated (a failure is logged, alarmed by class name, and does not stop the others; non-zero exit if any failed;
  `compact-tokens` only on the 3rd of the month, as before). New `deploy/owner-maintenance.sh` runs it in the `ops`
  container from the host's cron, daily 03:20 UTC (`update-scripts.sh` now ships it; tested in `deploy_test.sh`).
  A contract test (`NoScheduledCommandUsesTheOwnerConnectionTest`) fails if a scheduled command is on the owner
  connection. A hosted onboarding's return address now lives up to ~25.5 h after expiry instead of ~1.5 h (the address is
  unusable by then). `prune-fiscal` and `prune-merchant-fiscal` stay manual. **Deploy: `update-scripts.sh v1.39.0`, then
  the crontab line in `docs/elesitesi-lepesek.md`.** The scheduled-prune tests (`MailDispatchPruneScheduleTest`,
  `FailedJobPruneScheduleTest`) now assert the command is a step of the owner maintenance and NOT scheduled.
- The issuer name is resolved before the invoicer is called (a configuration error can no longer leave a document
  issued at the provider but unrecorded here).
- **Review round (#182):** the page reads the issuer's name and the due date from the issued invoice itself — two new
  nullable `fiscal_documents` columns (`issuer_name`, `due_on`, one additive migration) written by the issuance — never
  from today's config; a row from before them shows neither. `DocumentLinks::issue()` refuses a forgotten customer
  itself (409), independent of the caller's visibility check. New daily `ventpay:prune-document-links` (30 days after a
  link expired or was revoked; `ventpay.retention.document_link_days`; the route index keeps a hash and ids only and is
  not pruned; it runs inside `ventpay:run-owner-maintenance`, see below). Tests: per-address rate limit and no raw address in the cache keys, the 409 PDF tests also check status,
  headers and body. `AdminSessionTest`'s admin route count went 99 → 100 (the new revoke route).
- `OpenAPI` + `sdk/ventpay-v1.ts` (`createDocumentLink`, `DocumentLink`).
- Test: `CustomerNotificationsScreenTest` counts two notifications (the catalogue grew by one).
- Decisions and open questions: HUMAN-QUEUE #177.

## [1.38.1] — 2026-12-25 — corrections of a settling final invoice, prune-fiscal unscheduled, link variables as ventMail `t:` fields

Every live switch stays `false`; `/v1` unchanged; one expand-only migration; the ledger and the existing golden fixtures
are not touched (one NEW Számlázz.hu golden body, for separate review). ventPay still generates no fiscal number and
calls no tax authority.

### Changed
- **After a settling final invoice** (`settles_deposit`, v1.35.0) — owner decision 2026-12-25, HUMAN-QUEUE #155 (6):
  - a later **balance payment** of the booking is a **correction (helyesbítő) of the final invoice that increases it**
    — the balance's gross, at the final invoice's rate (one net/VAT split of that gross), a positive line on the
    provider body (`CorrectionRequest::$increases`; the adapter negates every other correction as before). It is the
    payment's own document (`openForPayment` is idempotent on it, the reconciliation sweep counts it);
  - a **refund of the deposit**, or of such a balance, corrects the **final invoice** (no longer the advance invoice):
    full → **storno**, partial → **correction**, never a storno once the final invoice has been corrected — the V7b rule,
    measured on the final invoice as it stands (stated gross + increases − decreases, `SettledFinalInvoice`);
  - a balance after the final invoice was stornoed gets a plain invoice (a stornoed document is not corrected); more
    than one standing settlement or a settlement next to an open advance is `advance_invoice_ambiguous`, as before.
  The documents follow the existing pipeline: the row is the outbox, a correction waits for (or inherits the failure
  of) the final invoice, and when the final invoice issues its waiting increases are put back and tried, then the
  refunds of the deposit and of those balances get their documents. Race safety: the final invoice's row lock
  serializes a refund's storno/correction decision with a balance's increase (each reads the other's row after the
  lock); a balance that raced the settlement still recomputes on the advance's unique index. The
  `deposit-refund-exists` refusal (a refund BEFORE the settlement) is unchanged.
- Migration `2026_12_28_100000`: `merchant_fiscal_documents_reversal_check` lets a correction answer a payment (a
  parent, no refund); a storno still always answers a refund. `merchant_fiscal_documents_payment_own_unique` replaces
  `…_primary_payment_unique`: one own document per payment — a primary document OR the increasing correction. The
  `down()` refuses once such a correction exists.
- **`ventpay:prune-fiscal` is no longer scheduled** (HUMAN-QUEUE #174 (a), owner decision 2026-12-25): like
  `ventpay:prune-merchant-fiscal` it runs on the owner connection, whose password reaches only the `ops` container — a
  monthly run from the scheduler would fail every month. Run by hand from `ops` (`docs/elesitesi-lepesek.md` 6.).

### Review round (PR #181)
- **A balance's refund waits for that balance's increase** (security + venture-reviewer BLOCKING): the increasing
  correction is a dependency of the balance refund's decreasing correction, both when it is opened (pending/issued
  gate; otherwise `refund_without_invoice`, opened once the increase issues) and when it is sent (`prepare()`: waits
  while the increase is pending, inherits its failure). An issued increase opens its balance's waiting refunds and
  puts back the inherited ones.
- `lockedSettlement` counts only what cannot take the final invoice below zero: ISSUED increases; pending/issued
  decreases of the deposit, and a balance's decreases only once its increase has issued. Any correction row, in any
  state, still rules out a storno; a balance's refund is always a correction.
- A last floor before a decrease of a settling final invoice is sent: the final invoice's gross plus its ISSUED
  corrections must stay ≥ 0 after it — otherwise it waits (no attempt consumed) and logs a warning.
- A storno row in ANY state excludes the final invoice from a balance's increase: a failed or abandoned storno is
  put back by `requeue()` / `reopen()`, and a storno over a corrected invoice breaks V7b. A balance put on a plain
  invoice behind a storno that has not issued raises an alarm. Defence in depth: a storno is never sent while its
  parent carries a pending or issued correction — it waits, with an alarm.
- Operator alarms (outbox alarms, mailed; once per thing they are about, ids only, not published):
  `merchant_invoice.refund_blocked` (a balance's refund behind a failed / abandoned increase — the audit names the
  increase), `merchant_invoice.correction_held_below_zero`, `merchant_invoice.storno_held_over_correction`,
  `merchant_invoice.balance_behind_unissued_storno`.
- Tests: failed / pending increase then refund, the floor, a failed storno that is requeued (never a storno and a
  correction both issued), the held storno, the property test with failing increases
  (the issued total is never negative at any step), and a real two-process race (`CommitsToDatabase`, `pcntl_fork`):
  a full deposit refund and a balance against one final invoice never leave both a storno and an increase.

### Security
- **Link-valued mail variables go to ventMail as `t:<name>`** (ventMail review; HUMAN-QUEUE #176, a prerequisite of
  `VENTMAIL_ENABLED`): every `*_url` variable — today the dunning notice's `card_update_url` — is sent as a `t:` field,
  which ventMail keeps encrypted, wipes after the send and echoes into no event, log API or webhook; never as `v:`
  (stored in plaintext and echoed). Recorded in `docs/integration/ventmail-templates.json` (notes).

### Decisions (2026-12-25)
- Hungary's 5% / 18% rates are not loaded now: `ventpay:load-tax-rates --hu-reduced` is not to be run (#45, #155).
- The cancellation flow texts in every locale are approved by the owner (#175 (h), #129 closed).
- A failed ventMail dispatch has its `*_url` variables cleared: a manual resend goes without the link, and the dunning
  issues a fresh link on its next mail (#176).

### Added
- `tests/Golden/szamlazz/merchant-final-increase-correction.xml` — NEW golden body (the increasing correction of a final
  invoice), hand-written; needs its separate review (14th prohibition). No existing fixture changed.

## [1.38.0] — 2026-12-25 — M7.6: the hosted card update link

Every live switch stays `false`; `/v1` extended only (one new path; SDK types regenerated); one expand-only migration;
the ledger and the golden fixtures are not touched. No card data reaches ventPay (SAQ-A unchanged).

### Added
- **The hosted card update link** (ADR 0007, spec 15.1, 20.13, 21.1): `POST /v1/subscriptions/{id}/card-update-links`
  (`subscriptions.write`, `Idempotency-Key`, `no-store`) answers ventPay's own `/p/card/{token}` once — a 43-character
  token (256 random bits) kept only as its SHA-256 in `card_update_links` and `public_link_routes` (`kind =
  card_update`), bound to the customer and the subscription, valid 72 hours, spent by the first confirmed card; one live
  link per subscription (a partial unique index), a new one revokes the old. A replay under the same key answers the
  same link with `url: null`; another body under it is 422. Not for a subscription still waiting for its first card
  (409 `card-update-unavailable`). No provider field in the answer.
- **The page** (Blade, token CSS, no JavaScript, no provider script): the merchant's name, the plan and — for a dunning
  link — the amount due, formatted by the backend; one button that opens the provider's setup-mode Checkout through the
  existing hosted-checkout capability and ventPay's `/r/{token}` address (a 303). The checkout's idempotency key comes
  from the link (`card_update_link:{id}:{n}`), its return pages `/p/card/done` and `/p/card/canceled` carry no token,
  and at most `max_checkouts` (10) provider pages per link. Headers: `no-store`, `noindex`, `no-referrer`, a CSP without
  scripts whose `form-action` names only the page and the provider's page; throttled per token and per address
  (HMAC-keyed). Unknown, revoked, another tenant's route, or a live link while `PAYMENTS_LIVE` is off → 404; used or
  expired → 410.
- **Bound to the page:** the link stores the checkout it opened last (`setup_session_id`) and the provider customer it
  was opened for; `checkout_sessions` now records the provider customer at start and the one the read-back named at
  completion (`confirmed_customer_reference`). On the internal `checkout.completed`, the link is used only if the
  checkout is its own latest, of its customer, in its world, and the read-back's customer is the link's — atomically
  (`… where used_at is null`). Otherwise the card is still the checkout's and is saved, and the link stays.
- **Dunning:** the "action needed" notice (`ventpay.dunning.customer_action_required`) carries a new template variable,
  `card_update_url` — a link issued per ask, keyed by the mail's own key, so a replay never revokes the mailed one; in
  the body only, never the subject, the published `dunning.customer_action_required` event or a log line (sending is
  still `log + TODO: ventMail` until ventMail lives). A used link writes the internal outbox event
  `card_update_link.used`; Dunning then resumes the subscription's processes waiting on the customer (and pulls an
  active one forward) to today's next pass on the tenant's charging days — `DunningProcesses::resumeAfterCardUpdate()`,
  audited `dunning.resumed_after_card_update`.
- **GDPR:** `ventpay:forget-customer` revokes the customer's live links; `ventpay:offboard-tenant` revokes every live
  link of the tenant in both worlds. Created, revoked and used are audited; opening is a counter.
- Texts in `lang/{hu,en,de,fr,it,es,ru}/card.php` (written by Claude). Caddy log redaction for `/p/card/{token}` (plain
  and percent-encoded; `deploy/tests/deploy_test.sh`) — the trust-box edge needs the same rule.

### Review round (PR #180)
- Two quick presses whose provider answers arrive in reverse order: only the link's latest page binds (a conditional
  write on `checkout_count`); the overtaken press shows the card page again and hands out no provider address.
- A settled `mail_dispatches` row (sent, refused, suppressed) loses its link-valued variables (keys ending in `_url`):
  the card update link lives in ventPay's mail table only until the send.
- Tests: the dunning resume lands on today's pass exactly (and on Monday from a Saturday), skips a process a pass is
  claiming and one already due; the retry after a card update charges the new card. The lock order
  `dunning_processes → subscriptions → card_update_links` is documented.

### Decisions (HUMAN-QUEUE #176)
- A `/v1` endpoint for the consumer apps (ADR 0007 open question 2), each page press opens a fresh provider page bound
  to the link (the provider's URL is never stored), the link outlives no tenant and serves no live world while live
  payments are off, and no admin screen for issuing or revoking links yet.

## [1.37.0] — 2026-12-24 — M7.5: the cancellation flow with a save offer

Every live switch stays `false`; `/v1` extended only (three new paths, two optional fields on `/cancel`; SDK types
regenerated); one expand-only migration; the ledger and the golden fixtures are not touched.

### Added
- **The hosted cancellation page** (ADR 0009, ADR 0007, spec 9.4): `POST /v1/subscriptions/{id}/cancellation-sessions`
  (`subscriptions.write`, `Idempotency-Key`) answers ventPay's own `/p/cancel/{token}` once — a 43-character token kept
  only as its hash in `public_link_routes` (`kind = cancellation`), valid 60 minutes, spent on the first decision; a new
  session revokes the open one. The page is Blade and token CSS with no JavaScript: one screen, one form, an optional
  reason (seven codes + free text), at most one offer, and the cancel button next to the offer's — the same size and
  weight. It cancels at period end and the confirmation states the date and that the cancellation can be undone.
  Headers: `no-store`, `noindex`, `no-referrer`, a CSP without scripts; throttled per token and per address
  (HMAC-keyed). Unknown or revoked → 404, used or expired → 410.
- **The save offer** (`save_offers`, tenant-scoped, one active per plan or for every plan): `GET
  /v1/subscriptions/{id}/save-offer` (`subscriptions.read`) gives the one offer the subscription may be shown — never
  the coupon code, with a localized `description` and money in the `Money` shape with `display` — and `POST
  …/save-offer/accept` (`Idempotency-Key`) redeems the coupon through the existing coupon engine, at most once per
  subscription (a partial unique index); 409 `save-offer-unavailable` otherwise.
- **`reason_code` / `reason_text` on `POST /v1/subscriptions/{id}/cancel`** (optional, additive). Every cancellation is
  a `cancellation_requests` row (tenant + world RLS, channel `api` / `hosted` / `admin`, outcome). The free text goes to
  `reasons` (730 days, the existing prune) — never into the audit trail, the API request log (body not logged) or a
  webhook.
- **Admin `/admin/retention`** (finance): set or turn off the save offer (`Idempotency-Key`, audited
  `save_offer.created` / `save_offer.deactivated`), cancellations by reason, and by month and plan with offers shown,
  accepted, the acceptance rate (integer basis points, formatted on the backend) and abandoned sessions — per tenant and
  per world.
- **Texts** (HUMAN-QUEUE #129, written by Claude): `lang/{hu,en,de,fr,it,es,ru}/cancel.php`; Hungarian first, English
  the i18n base.
- Caddy log redaction for `/p/cancel/{token}` (plain and percent-encoded; `deploy/tests/deploy_test.sh`).
- Playwright `tests/e2e/cancellation.spec.ts`: one click skips the offer and the cancellation goes through.

### Review round (PR #179)
- The money sentence follows the billing timing: in `arrears` mode, and for a usage-based price in either mode, the page
  and the confirmation say that the current period is still invoiced at its end; only an advance-billed flat price reads
  "no further fees" — and only once the run has raised the current period's document. A usage-based price on ANY
  phase of the current period counts (the run decides by the phase that opened it). All seven locales.
- `openSession` and `/cancel` read the subscription under its lock, so concurrent requests cannot leave two live links or
  two statistics rows. `ventpay:forget-customer` also deletes the customer's cancellation feedback text.
- Statistics: offered and accepted count the hosted page only, without revoked sessions; offers accepted through `/v1`
  get their own column. Date only (no time) on the page; German button "Jetzt kündigen" (BGB §312k); CSP asserted.

### Decisions (HUMAN-QUEUE #175)
- Discount offers only (a pause offer needs an automatic resume that does not exist yet); the hosted page cancels at
  period end only; `reason_code` stays out of the outbound webhook; `save_offers` holds one plan per row instead of
  ADR 0009's `plan_ids jsonb`, so the database enforces one active offer per plan; the confirmation e-mail is
  `log + TODO: ventMail`.

## [1.36.0] — 2026-12-24 — Hungary's two reduced VAT rates, the merchant fiscal retention purge, a savepoint per reconciled payment

Every live switch stays `false`; `/v1` unchanged (one schema description widened); two expand-only migrations; the
ledger and the golden fixtures are not touched. ventPay still generates no fiscal number and calls no tax authority.

### Added
- **Rate codes inside a kind** (BACKLOG V7a-utó / V7b-utó (2), HUMAN-QUEUE #155 (1)): `tax_rates.code` (nullable,
  migration `2026_12_25_100000`) names one rate inside its kind — `reduced_5`, `reduced_18` for Hungary's two reduced
  rates. A check keeps the code a refinement of its own kind (`^<kind>_[a-z0-9]{1,12}$`); the exclusion constraint now
  runs over `coalesce(code, kind)`, so two codes of one kind may be in force together and everything it refused before
  it still refuses. `TaxRates::inForce()` resolves a kind to its uncoded row (every existing reference unchanged) and a
  code to exactly its row — no fallback either way; `StoredTaxRate::$code`. A merchant's tax profile
  (`default_vat_rate_code`) may cite a code; the document stores the row's id and basis points, and the Számlázz.hu
  `afakulcs` is the whole percentage of the row (`"5"`, `"18"`). The rates stay data: `ventpay:load-tax-rates
  --hu-reduced` loads the two Hungarian rows with the same source note (#45), only on request — and only after the
  v1.36.0 deploy has finished (older code reads `kind = 'reduced'` without the code filter). The home-rate assumption
  compares rates by `coalesce(code, kind)`, so a foreign uncoded `reduced` row does not block the load.
- **`ventpay:prune-merchant-fiscal`** (owner connection, run by hand from `ops` — NOT scheduled: the scheduler has no
  `owner.env`, HUMAN-QUEUE #174; dry run unless
  `--force`; `--batch`): past `retain_until` (ten years, owner decision) a merchant fiscal document's
  `buyer` snapshot is set to NULL and its PDF discarded through its own tenant's archive, the reference marked
  `[retention]`; the skeleton (number, kind, state, figures, rate) stays — the platform prune's shape. Not while a
  newer document that is still open or kept builds on it (`parent_document_id`, `advance_document_id`). A guest's
  `merchant_fiscal_buyers` row goes when it has not been given for ten years and none of their documents with the
  merchant still needs it. A document that never issued (`failed`, `abandoned`) loses its buyer snapshot ten years
  after its creation (conservative; the legal reading is open, BACKLOG V7b-utó (6)) and no longer pins the guest's
  row. Per tenant and world with the tenant session variable — tested under a NOSUPERUSER
  NOBYPASSRLS owner, as production runs; keyset batches; the fiscal archive lock; the trail is counts only
  (`maintenance_runs` per target, audit `merchant_fiscal_document.retention_purged`). A PDF that cannot be removed
  leaves its row as it was and the run fails as an alarm.

### Changed
- A merchant fiscal document whose PDF was discarded at the end of its retention (`[retention]`) reports
  `pdf_available: false`, and its download answers 409 without asking the archive.
- A never-issued merchant fiscal document older than the retention bound (ten years from creation) is never put back
  in the queue: `requeue` passes it over, `reopen` refuses it (`MerchantFiscalDocumentPastRetention`) — its buyer
  snapshot is forgotten, and the guest's current details must not stand in for it.
- The merchant fiscal document freeze trigger (migration `2026_12_25_100100`): an issued document's buyer snapshot may
  become NULL once `retain_until` has passed — and only then; `retain_until` itself is frozen once issued.
- `ventpay:reconcile-merchant-invoices` (from the v1.35.0 security review): each payment's opening runs in its own
  nested transaction — a savepoint inside a caller's transaction — so an SQL error rolls back that payment alone; the
  failure audit, the rest of the tenant and the cursor still go through.

## [1.35.0] — 2026-12-24 — the final invoice "after the appointment", the merchant invoice reconciliation sweep

Every live switch stays `false`; `/v1` only extended (one new operation); one expand-only migration; the ledger and the
golden fixtures are not touched. ventPay still generates no fiscal number and calls no tax authority.

### Added
- **`POST /v1/merchant-payments/{payment}/final-invoice`** (BACKLOG V7b-utó (1), HUMAN-QUEUE #152 (a)): the final
  invoice of a booking paid only as a deposit, whose remainder ventPay never charges. `merchant_payments.write`,
  `Idempotency-Key`. Body (all optional): `service_date` (Y-m-d, the merchant's day, not in the future; default today)
  and `remaining_amount` (`{amount_minor, currency}`; only `0` in this version — the deposit is the full price). It
  deducts the deposit's advance invoice, states the advance's gross (no arithmetic, no second rounding), names the
  deposit's payment, and goes through the existing V7b pipeline (the row is the outbox, the `invoicing` queue, retry
  with the query-back, `DocumentArchive`, `merchant_invoice.issued` / `.failed`, the test-world key guard). 201 with
  the `MerchantFiscalDocument`; 409 `payment-not-deposit`, `payment-not-succeeded`, `advance-invoice-missing`,
  `advance-invoice-failed`, `final-invoice-exists`, `balance-payment-exists`, `merchant-invoicer-not-configured`,
  `deposit-refund-exists` (any pending or completed refund of the deposit); 422 `service-date-in-future`,
  `service-date-before-advance` (before the advance invoice's fulfilment date), `remaining-amount-not-supported`,
  validation. OpenAPI + SDK regenerated.
- **`ventpay:reconcile-merchant-invoices`** (hourly at :40; BACKLOG V7b-utó (9), HUMAN-QUEUE #155 (3)): a merchant
  payment whose money arrived and that has no fiscal document after the grace window (30 min) lost its event; it is
  given its document through the same idempotent `openForPayment()` and queued. Per tenant and world under RLS; bounded
  (batch 100 documents, 5 000 payments read per run, a cursor that carries over); a payment whose opening throws is
  logged and audited by id and exception class (`merchant_fiscal_document.reconcile_failed`), skipped, and the run
  fails as an alarm — the rest of the tenant is not held up; audit
  `merchant_fiscal_document.reconciled`, a warning with ids and counts — never a guest. `INVOICING_MERCHANT_RECONCILE_*`.
- `MerchantPayments::settledBetween()` (Payments Domain contract): the settled payments of a time window, keyset-paged.

### Changed
- `merchant_fiscal_documents.settles_deposit` (migration `2026_12_24_100000`): a final invoice that settles a deposit
  is not the payment's own document; the one-primary-document-per-payment index excludes it, a sibling index allows one
  per deposit, the freeze trigger keeps the flag immutable. A later balance payment of a settled booking gets a plain
  invoice (the advance is deducted already); a refund of the deposit still corrects the advance invoice (both open
  accountant questions, HUMAN-QUEUE #155 (6)). The migration's `down()` refuses once settling rows exist.

## [1.34.2] — 2026-12-24 — dependency security updates (ships 1.34.1 too)

No feature change; every live switch stays `false`; `/v1` untouched; no migration; lockfiles only.

### Security
- The scheduled `composer audit` gate has failed on `master` since 2026-12-16 (32 advisories, 9 packages); the
  `npm audit` step behind it was failing too. Smallest update that clears every advisory, within the existing
  constraints (`composer update … --with-dependencies`, `npm update axios vite --package-lock-only`):
  - `symfony/error-handler`, `symfony/http-foundation`, `symfony/http-kernel`, `symfony/mailer`, `symfony/mime`,
    `symfony/routing` v7.4.26 → v7.4.27 (CVE-2026-149628, CVE-2026-149630, CVE-2026-150267, CVE-2026-151222,
    CVE-2026-151726 and the rest of the 2026-12-16 Symfony batch); `symfony/console`, `symfony/string` v7.4.26 → v7.4.27
    with them.
  - `guzzlehttp/guzzle` 7.18.0 → 7.19.1 (GHSA-jxpx-53gf-mvvw); `guzzlehttp/psr7` 2.13.7 → 2.13.8 with it.
  - `laravel/reverb` v1.11.1 → v1.15.0 (GHSA-86r2-wh6c-62v8, GHSA-qg34-wrrv-xfp2, GHSA-jg2j-vmc9-5m2p,
    GHSA-7h55-x58f-7jm7, GHSA-j4w9-pvrg-rwjp).
  - `league/commonmark` 2.10.12 → 2.11.3 (GHSA-3jp3-hwvj-8g9p).
  - npm: `axios` 1.20.0 → 1.23.0 (GHSA-6746-99mh-37fc, GHSA-26pv-57r2-4g6r; `proxy-from-env` drops out),
    `vite` 7.3.7 → 7.3.8 (GHSA-p4f5-76q4-ffq7).

## [1.34.1] — 2026-12-24 (released as v1.34.2) — a flat or metered price carries no seats on a plan change either (HUMAN-QUEUE #172)

Every live switch stays `false`; no migration; the ledger and the golden fixtures are not touched. `/v1` is tightened
by a bug fix the owner approved (2026-12-24, "reject"): no field, path or response shape changes.

### Fixed
- **`POST /v1/subscriptions/{id}/change` and `/preview` refuse a quantity above one onto a flat or metered price** —
  422 `quantity-not-applicable` (`pricing_model`, `quantity`), the same `SeatQuantity` rule (Catalog Domain) and the same
  problem the v1.33.0 paths (checkout `quantity`, `PATCH /v1/subscriptions/{id}`) already give. Asked for every change,
  not only a seat-only one, and of the resolved quantity: an omitted quantity inherits the seats the subscription has,
  so a three-seat per-unit subscription moving onto a flat plan sends `quantity: 1`. `changeNow()` and
  `scheduleChange()` (the boundary phase it opens is the next change's "previous" phase) ask the same rule before any
  write. **The root cause, corrected in review:** the billing run (`DatabaseBillingRun`, advance and arrears) bills
  `amount × phase quantity` for every non-metered price, flat included, and so does the proration — a flat price with
  N seats was billed N-fold, consistently on the invoice and in the proration. It is now refused on every path. The
  proration formula is unchanged (`amount × quantity`, identical to the billing run); legacy rows, if the data check
  finds any, keep their current billing until the owner decides. `CompositeMrrMovementReport` and
  `CompositeRevenueReport` also use `× quantity`, consistent with billing: not changed.
- Property-based test (`FlatQuantityProrationPropertyTest`, HUF and EUR): the proration lines of a mid-period change
  are exactly the calculator's split of the amounts the billing run put on the closing and the next document —
  proration and invoice agree, legacy flat phases with seats included.
- OpenAPI: the 422 descriptions of `/change` and `/preview` name the refusal (additive text only).

### Added
- **`php artisan ventpay:list-seat-quantity-mismatches [--tenant=] [--mode=]`** — read-only data check for #172: every
  subscription whose live phase or pending schedule carries a quantity above one on a flat or metered price (read against
  the price it is billed in). Ids, pricing model and quantity only — no customer, no name, no amount. Run on prod in the
  `ops` container (HUMAN-QUEUE #172 has the command line).

### Changed
- Tests that put seats on a flat price (`ProrationPreviewTest` ×4, `PreviewApiTest` ×1, `ScheduledChangeTest` ×1) now
  run on per-unit prices of the same amounts, so their figures are unchanged; a flat price with seats is no longer
  something a change can write. `ScheduledChangeTest` keeps the same-version seat change at the boundary (per-unit) and
  asserts the flat refusal separately.

## [1.34.0] — 2026-12-13 — the operator team through the ventSSO service member API

Every live switch stays `false`; `/v1` untouched; no migration; the ledger and the golden fixtures are not touched.
With none of the new env keys set the whole system boots on a null driver and the suite needs no credentials.

### Added
- **`VentSsoMembershipAdmin` (Identity module)** behind the `MembershipAdmin` Domain contract: ventSSO v1.15.0's service
  member API (`/api/admin/v1/service/organizations/{org}/members…`) — list (paged), invite, change role
  (`admin`/`member`, never `owner`), deactivate, reactivate. A `client_credentials` token (`members:read` /
  `members:write`, `resource` = `{issuer}/api/admin/v1`, client_secret_basic) from `VentSsoServiceTokens`: token endpoint
  from the same discovery the sign-in uses, cached encrypted for just under its 15 minutes, one retry with a fresh token
  on a 401. Every write sends `reason` (built from a closed code) and `on_behalf_of` (the signed-in administrator's
  ventSSO user id; a write whose actor has none does not go out), the POSTs an `Idempotency-Key`; a change is answered
  with the member read back from ventSSO. The user id is digits-only before it reaches a URL path.
- **Domain exceptions.** `MembershipRefused` (+ `MembershipRefusal`: `not_found`, `owner_protected`, `member_suspended`,
  `already_member`, `invitation_pending`, `organization_suspended`, `not_active`, `not_suspended`, `busy`, `conflict`,
  `actor_not_authorised`, `actor_unknown`, `last_owner`, `invalid`, `rate_limited`) for a refused change;
  `MembershipAdminUnavailable` when ventPay is not wired, ventSSO is unreachable or refuses ventPay's own credentials
  (401 after a fresh token, 403, 5xx). Messages never carry a body, an address, a token or a secret.
- **Null driver.** `NullMembershipAdmin` (replaces `UnavailableMembershipAdmin`): reads as an empty team, refuses every
  write after logging the intent (action, role, reason code — never an address). Chosen by `MembershipAdminFactory` unless
  the issuer, `VENTSSO_MEMBERS_ORGANIZATION_ID` (digits), `VENTSSO_MEMBERS_CLIENT_ID` and `VENTSSO_MEMBERS_CLIENT_SECRET` are
  all set. `VENTSSO_ADMIN_API_URL` optionally overrides `{issuer}/api/admin/v1`. Config: `ventpay.identity.membership`.
- **`/admin/team`** (admin and owner): the ventPay operator organization's members, read from ventSSO on every view (no
  local copy, no local user — the identity is still written by `SignInController` alone); invite, change role,
  deactivate, reactivate; owners are shown without actions (ventSSO refuses them: `owner_protected`). The reason is a
  CLOSED list (`MemberReason`), never free text: ventPay's audit is append-only, ventSSO gets a sentence built from the
  code. Refusals are codes in the `team` error bag for the page and RFC 7807 problems (`membership-*`, 503
  `membership-unavailable`) for JSON callers; en and hu. Writes need an `Idempotency-Key` (forwarded to ventSSO) and a
  selected tenant (`admin.tenant`: the key store and the audit trail are per tenant).
- **Audit.** Every accepted write is audited by `AuditedMembershipAdmin` (`operator_member.invited|role_changed|
  deactivated|reactivated`: actor = the ventSSO subject, target = ventSSO's user or invitation id, role, `reason_code`;
  never an address) — after ventSSO accepted it; a refused change leaves nothing. ventSSO keeps its own hash-chained audit
  of the same call (`admin_api.members.*`, `api_client_id`, `reason`, `on_behalf_of`).
- **`deploy/set-secret.sh`** accepts `VENTSSO_MEMBERS_CLIENT_ID`, `VENTSSO_MEMBERS_CLIENT_SECRET` and
  `VENTSSO_MEMBERS_ORGANIZATION_ID` (digits only); `init-env.sh` and `.env.example` carry the keys.
### Review fixes
- **The Idempotency-Key ventSSO sees is derived**, never the form's own: `sha256(tenant|actor|operation|canonical body|form key|refused tries)`, 64 hex. ventSSO caches 404/409/422 against a key for 24 hours; a corrected resubmission has another body, and a retry after a REFUSAL (a `busy` included; not after a timeout/5xx, where the same key makes ventSSO replay the original success) bumps a per-key counter, so neither is pinned to the old answer. `idempotency_key_reused` is its own refusal. `Team.vue` takes a new key after every answered request.
- **`VENTSSO_ADMIN_API_URL` must be on the issuer's origin** (scheme, host, port; no userinfo): otherwise the adapter is Unavailable and the factory falls back to the null driver with a logged warning. The token call and the API calls do not follow redirects. `client_secret_basic` is sent raw (ventSSO's league/oauth2-server does not urldecode); `set-secret.sh` accepts only `[A-Za-z0-9._~-]` for the members client id and secret.
- After a deactivation or a demotion `/admin/team` says the person's current ventPay admin session lasts up to `max_session_hours` (sessions cannot be found by ventSSO subject; BACKLOG). `#[\SensitiveParameter]` on the invited address; a distinct nav icon; ADR 0006 records the owner decisions of 2026-12-13: the audit stays per tenant (the selected tenant's log) and `/admin/team` writes need no step-up.
### Changed
- `MembershipAdmin`'s signature (it had no implementation, only a refusing one): `invite|changeRole|deactivate|reactivate`
  with value objects (`MemberRole`, `MemberChange`) and `members()`/`isConfigured()`. `MembersScreenTest`'s last test
  follows it (same assertion: the null driver refuses every write); `AdminRouteRolesTest`, `ApiRouteGuardTest` and
  `AdminMoneyGuardRoutesTest` list the five new routes.
- HUMAN-QUEUE #173 lists the server steps (M2M client, `clients:grant-organization`, `set-secret.sh`, env keys).

## [1.33.0] — 2026-12-13 — ventMail template key, ventPay-owned hosted links, seat quantity

Every live switch stays `false` (`VENTMAIL_ENABLED` included); `/v1` extended only; no migration; the ledger and the
golden fixtures are not touched.

### Changed
- **ventMail template alignment.** `DunningCustomerNotice::TEMPLATE` is `ventpay.dunning.customer_action_required` (the
  key ventMail v1.6.3 serves, bilingual HU then EN). ventPay no longer sends a subject for it: the template owns it (the
  `subject` field is left out of the ventMail request; `MailMessage::$subject` and `NotificationDefinition::$subject` are
  nullable, `mail_dispatches.subject` stores `''` for "the template's own", a subject given by a caller still wins). The
  variables are exactly `billing_document_id` and `failure_code`, as before — no personal data added. The webhook event
  name `dunning.customer_action_required` is unchanged. The notifications screen shows "set in the ventMail template".
### Added
- **`hosted_url` on `POST /v1/checkout-sessions` and `POST /v1/billing-portal-sessions`** (additive): ventPay's own
  `/r/{token}` link (the same `ActionLinks` mechanism as the merchant payments) that redirects (302, `no-store`,
  `no-referrer`) to the provider page. `data.url` is UNCHANGED — still the provider's address, same value — and is
  documented as **deprecated** in favour of `hosted_url`; removing it from `/v1` is an owner decision (v2 or a deprecation
  window, HUMAN-QUEUE #171). A checkout link lives until the provider page expires (at least a minute); the portal link
  for `PAYMENTS_PORTAL_LINK_MINUTES` (default 5, tied to the customer), then 410. Neither is kept in the idempotency
  store (both routes are `idempotency:no-store`; a test holds it). `/r/` is already redacted in the Caddy logs. Consumers
  move to `hosted_url`, and can then drop the provider hosts from their allow-lists (BACKLOG).
- `docs/integration/ventmail-templates.json`: the ventMail templates ventPay sends and their variables; a contract test
  (`VentMailTemplateManifestTest`) holds it equal to the template keys and variables in the code.
- **Seat quantity.** `POST /v1/checkout-sessions` accepts `quantity` (integer, >= 1, default 1, ceiling
  `VENTPAY_MAX_SEAT_QUANTITY`, default 10000) and answers with it. `PATCH /v1/subscriptions/{id}` `{quantity}` changes the
  seats of a running subscription on the same plan version, through the existing `changeNow()` and proration (credit for
  the old seats, charge for the new, remaining days, integer minor units); `Idempotency-Key` required. `/change` accepts
  the same plan version when the quantity differs (the preview agrees). `GET /v1/subscriptions/{id}` and the checkout
  answer carry `quantity`. The price's rule (`SeatQuantity`): `per_unit` and `package` take any positive count, tiered
  prices the counts their tiers can price, `flat` and `metered` only one — else 422 `quantity-not-applicable` /
  `quantity-above-price-tiers`; the same seats again is 422 `quantity-unchanged`. Event: the existing
  `subscription.changed` with `change: quantity` and a new additive `quantity` field (webhook-consumers 1.8, 3.0.14).
  The ceiling also applies to `/change` and `/preview` when they name the plan version the subscription is already on
  (a request onto another version keeps its older limit).
- Concurrency: every immediate change (`changeNow()`) now takes the subscription row's lock and re-reads the seats under
  it, and closes the open phase only if it still carries the seats the change decided from — two seat changes, or a seat
  change and a plan change that inherits the seats, can no longer overwrite each other (409 `ConcurrentStateChange`).
- Property-based tests for the seat-change proration (`SeatChangeProrationPropertyTest`).

## [1.32.0] — 2026-12-13 — Connect V6b: a guest's platform card on the merchant, after the mandate

**Owner decision, 2026-12-13 (HUMAN-QUEUE #169 (b), Tamás).** The guest's platform-level saved card is cloned onto the
merchant's account and attached to the guest's customer there — only after the guest accepted the merchant-addressed
mandate on ventPay's own page. The price the owner accepted: the merchant can charge the attached card from their own
Dashboard, outside the mandate. The required mitigation is built. Every live switch stays `false` (`CONNECT_LIVE`
untouched); `/v1` extended only; the ledger is not touched.

### Added
- `/m/pay/{token}` offers the guest's OWN platform cards (brand, last four, expiry — never a provider token or a name)
  when the link asked for it: `offer_saved_cards` (additive `/v1` field, default `false`, only with
  `save_payment_method_for: off_session` and a mandate). `POST /m/pay/{token}/card`: the mandate text's digest is the
  echo, the page's `attempt` the request key; customer on the merchant account, clone, attach, then a customer-present
  charge (`setup_future_usage=off_session`); a challenge opens ventPay's own `/r/` link. A refused or unanswered clone
  leaves no mandate, card or payment. ventPay never attaches the card itself: the mandate is PENDING and the first,
  customer-present charge (`setup_future_usage=off_session`, 3-D Secure requested) is what attaches it on success; a failed,
  canceled or abandoned first charge detaches the clone and revokes the mandate (sweeper deadline for abandoned challenges).
- Detection of charges made outside ventPay on a cloned card: the Connect `payment_intent.*` event is a trigger, the
  intent is read back, a charge on a ventPay clone with no ventPay payment is a `merchant_off_platform_charges`
  observation (no money mirror, no ledger entry), shown read-only on the merchant's admin page, and announced once as
  `merchant.off_platform_charge_detected` (webhook-consumers 1.7, 3.0.13). A merchant with no clone is never asked about.
- Clones are revoked with the platform card's detach, the customer's forget, and the merchant's offboarding (`rejected` / `disconnected`); a reused clone keeps its older mandate in force (the newer one waits as `pending_mandate_id`) until the new first charge succeeds, and `activate()` swaps them in one transaction (`merchant_mandate.revoked` audit); a failed or abandoned new attempt revokes only the new mandate and never detaches the attached card.
- Review round 4: `POST /m/pay/{token}/card` answers a challenge with a ventPay interstitial page (one plain link to `/r/`) instead of a redirect chain the CSP `form-action` would block; `/m/pay/done` and `/canceled` drop the provider's `payment_intent_client_secret` query with a 303 and the web-tier access log redacts the whole query of those two pages (a token page's query is kept, as before); the challenge host must be on `ventpay.connect.challenge_hosts` (`hooks.stripe.com`); the challenge link lives `pending_clone_minutes`; a live link is never minted twice; `abandonPending` cancels the open challenge only after the state decision; `sweepPending` counts only payments since the pending mandate; `pending_mandate_id` has a same-mode owner foreign key. The live 3-D Secure check waits for the #150 sandbox.
- 3-D Secure is the main path: the guest-present charge's challenge runs on the intent's own page (`next_action`, https only, `return_url` back to `/m/pay/done`) behind ventPay's `/r/` link — no intent cancel, no save-less recovery Checkout; the provider event (read back) activates and attaches. A guest-present first charge stuck in `processing` past 23 hours flags attention, and its text says the pending clone's fate is a person's decision too; a provider refusal to detach a never-attached clone is a `warning`, an attached one stays `critical`.
- Migration (expand-only): `merchant_payment_links.offer_saved_cards`, `merchant_payments.guest_present` (a guest-present
  payment is `off_session: false` in `/v1` and counts toward neither the daily limit nor the declined-attempt cap),
  `merchant_payment_methods.cloned_from_payment_method_id` / `provider_attached_at` / `pending_mandate_id`, `merchant_off_platform_charges`.
- The Stripe adapter: `StripeMerchantCards` (customer, clone, attach); the Stripe request/response shapes are
  documentation-derived until the sandbox (#150).

## [1.31.0] — 2026-12-13 — Connect V7b: invoices issued in the merchant's name

**Owner decisions, 2026-12-12 (HUMAN-QUEUE #152 (a)-(f), the tax advisor approved all).** Every live switch stays
`false` (`INVOICING_MERCHANT_LIVE` included); one expand-only migration; `/v1` extended only. The ledger is not
touched (zero entries); no fiscal number is generated by ventPay and NAV is never called directly.

### Added
- `merchant_fiscal_documents` and `merchant_fiscal_buyers` (tenant + world RLS, FORCE, no delete: retention is ten
  years): a document per succeeded merchant payment (`advance_invoice` for a deposit, `final_invoice` for a balance
  that deducts the booking's open advance, `invoice` for a full payment, a balance without an advance, or a `pass`
  fee — a service with VAT), a `storno` for a full refund and a `correction` for a partial one, advance invoices too.
  Opened idempotently from the `merchant_payment.succeeded` / `merchant_payment.refunded` events, issued on the
  `invoicing` queue from the merchant's own account (key opened per call), claim lease, a query-back before every
  repeat (a timeout may have died after the invoice was issued), a refusal final, `abandoned` after the attempts.
- `GET /v1/merchant-payments/{id}/fiscal-documents`, `GET /v1/merchant-fiscal-documents/{id}/pdf` (`DocumentArchive`,
  409 `invoice-pdf-not-ready`), `PUT /v1/merchants/{id}/customers/{id}/billing` (the guest's name and address from the
  consumer app; personal data: not echoed, not audited, not in the request log, not in an event).
- `merchant_invoice.issued` / `merchant_invoice.failed` outbound events (webhook-consumers 1.6, 3.0.12) with the closed
  `error_code` list and `retryable`.
- The VAT treatment: the merchant's rate kind resolved from the tax table on the day of supply (never from code);
  subject-exempt: the rate word and the mandatory text from configuration, no text means no document.
- THE TEST WORLD'S GUARD: the real invoicer issues in the test world only with a key whose SHA-256 is declared by the
  operator (`INVOICING_MERCHANT_TEST_KEY_FINGERPRINTS`); else `invoicer_key_not_test_account`, no provider call.
- `ventpay:sweep-merchant-invoices` (every five minutes), `ventpay:reopen-merchant-invoice` (reason and operator).
- Fixing the invoicer connection (`PUT`/successful `test`) or the guest's details re-queues what waited for them.

### Golden fixtures (separate review required)
- New hand-written `tests/Golden/szamlazz/merchant-{advance-invoice,final-invoice,exempt-invoice,advance-correction}.xml`,
  validated against the provider's XSDs; none of the existing fixtures changed.

## [1.30.0] — 2026-12-12 — Connect V7a: the merchant's own invoicer account, its key sealed

**Owner decision, 2026-12-11 (HUMAN-QUEUE #155 (a)): the framework `Encrypter` under a key of its own, until
`@venture/kms`.** `INVOICING_MERCHANT_LIVE` (new) and `CONNECT_LIVE` stay `false`; one expand-only migration;
`/v1` extended only. No document is issued yet (V7b, after #152); no fiscal number, no NAV call.

### Added
- `merchant_invoicer_accounts` (tenant + world RLS, FORCE; one row per merchant): the agent key only as
  `key_ciphertext` — AES-256-GCM through the Laravel `Encrypter` under `VENTPAY_MERCHANT_SECRETS_KEY` (never the
  `APP_KEY`), the plaintext bound to purpose, tenant, world and merchant and refused under any other binding;
  stored as `vpms1.<key id>.<payload>`. The last four characters as a hint; settings and tax profile; the test state.
- `PUT /v1/merchants/{id}/invoicer` (`merchants.invoicer.write`, `Idempotency-Key`): `api_key`, provider-neutral
  (Számlázz.hu's agent key; required the first time — 422 `api-key-required` — kept when omitted later), `settings`, `tax_profile` (`subject_exempt` without a rate code; `vat_registered`
  with a kind in force in the merchant's country in the ventPay tax-rate table — 422 `unknown-vat-rate-code`).
  Without a secrets key on the deployment: 409 `invoicer-key-storage-unavailable`. Closed merchant: 409.
- `DELETE /v1/merchants/{id}/invoicer`: the row and its ciphertext go, audited; 204 also when nothing was set.
- `POST /v1/merchants/{id}/invoicer/test`: one authenticated lookup with the merchant's key, no document;
  `verified`, or `failing` with `invoicer_key_invalid` / `invoicer_unavailable` / `invoicer_not_configured` (a key
  that cannot be opened). Driver `INVOICING_MERCHANT_DRIVER` (`null` default: always ok, zero credentials); the live
  world reaches the real one only with `INVOICING_MERCHANT_LIVE` — else 409 `invoicing-merchant-not-live`. The live
  world's Null driver proves nothing: `not_checked` (an additive status). A result is written only onto the key that
  was tested; a key replaced meanwhile stays `configured`, with no `tested` audit.
- The merchant response's `invoicing` block now real, extended with `key_hint` and `last_tested_at`.
- `INVOICING_MERCHANT_LIVE` (default false, never from code): config, `.env.example`, `phpunit.xml`, `init-env.sh`,
  the admin switch list; `verify-deployment`: the secrets key is set, 32 bytes, not the `APP_KEY`, the previous keys
  well formed; the switch only with `CONNECT_LIVE`.
- `ventpay:rotate-merchant-secrets`: every tenant and world, re-seals under the current key what a previous key
  (`VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS`) still opens; an unreadable key is left alone, named by merchant id, and
  fails the run. `ventpay:merchant-secrets-status`: counts per key id — current, previous, unknown — never a key;
  `verify-deployment` stops when any key is sealed under neither the current nor a previous key.
- `init-env.sh` generates `VENTPAY_MERCHANT_SECRETS_KEY`; `set-secret.sh` takes it (and the previous-key list) from
  a pipe, and refuses to replace a set key unless the old one is kept among the previous ones. The previous-key list
  is append-only; `set-secret.sh --clear VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS` empties it only when the deployed
  release's ops container reports `previous_rows=0`.
- Offboarding: a merchant reaching `rejected` / `disconnected` loses its invoicer key in the same transaction.
- The request log keeps no body for `/v1/merchants/{id}/invoicer`.

### Deploy
- Before `deploy.sh v1.30.0` on an existing box: `echo "base64:$(openssl rand -base64 32)" | ./set-secret.sh
  VENTPAY_MERCHANT_SECRETS_KEY` — otherwise `verify-deployment` stops (by design).

## [1.29.0] — 2026-12-12 — Connect V6a: the merchants in the admin, and the admin merchant refund

`CONNECT_LIVE` stays `false`; no migration; `/v1` unchanged (no OpenAPI or SDK change). The platform-card clone (V6b)
waits for the owner's decision on consent (HUMAN-QUEUE #169).

### Added
- Admin, `finance` and above, read-only: `/admin/merchants` (state, charges/payouts, requirement counts, a state
  filter), `/admin/merchants/{id}` (ventPay's requirement codes, the disabled reason, the deadline, the oldest 50
  payments), `/admin/merchant-payments` and `/admin/merchant-payments/{id}` (amounts, platform fee, purpose,
  off-session, dispute, the card's brand and last four, the refunds). The world switch is the livemode filter (RLS).
  No provider name, account id or reference anywhere.
- Both lists in the U5 frame: saved views, the side drawer, and the CSV export (`merchants`, `merchant_payments`) —
  audited request, signed short-lived link, money as formatted text and minor units, the guest by id only.
- `POST /admin/merchant-payments/{id}/refund`: through `AuthorizeSensitiveOperation` (role limit; above the
  100 000 Ft reference amount a step-up; another currency at the MNB rate, one rounding, fail-closed), executed by the
  V4b `MerchantRefunds::refund()` with the admin's Idempotency-Key bound as the refund's request key. Ceiling first
  (422 `refund_too_large`), the live world without `CONNECT_LIVE` a 409 `connect_not_live` before anything is asked;
  audit `admin.merchant_refund.performed` with the reason's reference, never its words.

## [1.28.2] — 2026-12-12 — a cap on declined attempts per mandate (HUMAN-QUEUE #168)

**Owner decision, 2026-12-12 (#168): yes, three declined attempts a day.** `CONNECT_LIVE` stays `false`; no migration;
`/v1` extended only.

### Added
- An off-session charge on a mandate that already has three `failed` off-session charges on the same Europe/Budapest
  day is refused: 422 `mandate-exceeded` with `reason: failed_attempts`, counted under the same mandate row lock as the
  daily charge limit, before any write or provider call (`ventpay.connect.mandate_failed_attempts_per_day`, 3). Not a
  request field. An attempt still in flight (`processing`, `requires_payment_method`) counts with the failed ones
  until it settles, so a concurrent burst at a declined card never takes more than three attempts to the provider;
  such a burst briefly blocks further attempts. The day is the attempt's `created_at` (started 23:59, declined
  00:01: the earlier day). The daily charge limit (#161) now answers with `reason: daily_charges`.
- The `Problem` schema's optional `reason` (`daily_charges`, `failed_attempts`), only on 422 `mandate-exceeded`.

## [1.28.1] — 2026-12-12 — a mandate's daily charge limit (HUMAN-QUEUE #161)

**Owner decision, 2026-12-12 (#161): (b) a daily count per mandate, default 1.** `CONNECT_LIVE` stays `false`; one
migration (three columns with a default, no backfill); `/v1` extended only.

### Added
- `mandate.max_charges_per_day` (integer 1–10, default 1) on `POST /v1/merchant-payments` and
  `POST /v1/merchant-payment-links`. Carried to the mandate the provider's read-back records
  (`merchant_mandates.max_charges_per_day`; the offer on `merchant_payments` / `merchant_payment_links`).
- An off-session charge (`off_session: true`) counts the mandate's charges of the **Europe/Budapest calendar day**
  that did not end without money (anything but `failed`, `canceled`, `expired`) under the mandate's row lock
  (`SELECT … FOR UPDATE`), and refuses one over the limit with **422 `mandate-exceeded`** — before any row is
  written or the provider is called. Two concurrent charges wait on the lock, so both cannot fit; under the lock the
  caller's `Idempotency-Key` is looked up once more, so a concurrent request with the same key gets the charge it
  made, never a `mandate-exceeded` for a charge that exists.
- The `/m/pay` page names the limit under the mandate text, and the sentence the hosted page shows in place of a
  long link mandate names it too — in all seven product languages. The consumer's own text (≤ 1200 characters)
  is shown and echoed unchanged: the limit protects the guest, it is not something they must consent to. The
  OpenAPI asks the consumer app to name the daily limit in its own mandate text — on the direct
  `POST /v1/merchant-payments` path that text is all the guest sees.

### Changed
- Existing mandates take the column default, **1** — the decision's own value. A merchant that charged one guest's
  card more than once a day before this release now gets 422 for the second charge of a day.
- `docker/prod/caddy/Caddyfile.web` and `deploy/onboard.caddy`: the token-path redaction matches the token segment
  anywhere in the path (`(?i)^[^?]*?` before it), so repeated slashes, dot segments and encoded dots
  (`//m/pay/…`, `/m//pay/…`, `/../m/pay/…`, `/x/../m/pay/…`, `/%2e/m/pay/…`) are redacted too; the segment still
  needs a separator after it (`/m/payments`, `/rx` untouched). `deploy/tests/deploy_test.sh` runs the patterns on a
  case list.
- HUMAN-QUEUE #168 (owner decides): a daily cap on failed off-session attempts per mandate.

## [1.28.0] — 2026-12-12 — Connect V5a: tenant return origins, the hosted onboarding page

ADR 0012 4., 5., 7., 14. (c)(h), ADR 0007, PLAN V5 (the ventPay side; the SDK components are V5b). **`CONNECT_LIVE`
stays `false`; two migrations (a new table `tenant_return_urls` with tenant + world RLS; columns on
`merchant_onboarding_sessions` and two new `public_link_routes` kinds); `/v1` extended, plus one owner-approved
tightening of `POST /v1/merchant-payments` (below). The hosted onboarding has its own origin, `onboard.ventureco.app`
(HUMAN-QUEUE #167 before it can be used).**

### Breaking (owner-approved, 2026-12-12) — operator step before deploying
- **`POST /v1/merchant-payments`: `success_url` and `cancel_url`** must now have their origin on the tenant's list
  (`tenant_return_urls`), else 422 on the field. An owner-approved exception to "/v1: extend, never change": Connect
  is behind `CONNECT_LIVE=false` with no live consumer, the tightening was announced since V2a, and it is #151's
  prerequisite (HUMAN-QUEUE #166).
- **`tenant_return_urls`: a tenant's allowed return origins, one list per world.** `POST /v1/merchant-payments`
  `success_url`/`cancel_url` and the hosted onboarding's `return_url` must have their origin (scheme, host, port) on
  the list, else 422 on the field. **An empty list refuses every address, in the test world too** — there is no "any
  https" fallback (ADR 0012 7.; V4a security review S2). Set with
  `php artisan ventpay:set-tenant-return-urls <tenant> --add=https://… [--add=com.app.scheme://…] [--live]`
  (`--remove`, `--list`; audited `tenant.return_urls_changed`; at most 20 per world). An entry is an origin only: no
  path, no wildcard, no plain http; a native app's own reverse-DNS scheme is allowed for the onboarding deep link. Addresses with
  user info, backslashes or control characters are refused (they read differently in a browser). HUMAN-QUEUE #165.

### Added
- `POST /v1/merchants/{merchant}/onboarding-sessions` `mode: hosted` with `return_url`: answers `hosted_url`, ventPay's
  own `/m/onboarding/{token}` (`OpaqueToken`, only its hash kept, single-use, 30 minutes; a repeat with the same key
  answers `hosted_url: null`). The response gains `hosted_url` (null for `embedded`) — additive.
- Optional `locale` on the session (one of the seven product languages): the hosted page's language, and `l` in the
  `client_bootstrap` blob (additive within v1) for the embedded component. Settles the V3a deviation 2.
- `/m/onboarding/{token}`: GET only shows (merchant name, a start button, the way back — no script, no cookie, no
  session; a link preview spends nothing); in an in-app web view it asks for the system browser and spends nothing.
  POST spends the token (once, atomically) and answers the page that loads the provider's component: a Vue page of
  `@venture-co-group/ui` components, with the one CSP exception of ADR 0012 7. — exactly the origins the adapter names
  (`ConnectGateway::embeddedComponentSources()`), `form-action 'none'`, `frame-ancestors 'none'`,
  `Cross-Origin-Opener-Policy: unsafe-none` (the provider's sign-in window). The page re-checks the return origin and
  the merchant before spending the token.
- `POST /m/onboarding/session` (`{"nonce"}` → `{"client_bootstrap"}`): the page's secret refresh, authenticated by a
  page-bound, merchant-scoped nonce (60 minutes, at most 20 secrets; ADR 0012 14. (c)); the provider key comes from the
  record (`merchant:<id>:hosted:<session>:<n>`). Closed merchant or live world without `CONNECT_LIVE` → 409 before any
  provider call. Throttled per token/nonce and per address (HMAC keys).
- `docs/connect-embedded-csp.md`: the blob format and the CSP domain list for the SDK (V5b) and consuming apps.

### Changed
- Caddy web tier: `/m/onboarding/…` redacted in the access log (canonical, percent-encoded, `/index.php` forms);
  `Cross-Origin-Opener-Policy` and `Referrer-Policy` are defaults (`?`) so the token pages' own values win (the deferred
  header block had overwritten the pages' `no-referrer`). The trust-box edge needs the same redaction (HUMAN-QUEUE #162).

### Hosted onboarding on its own origin (owner decision, 2026-12-12)
- `/m/onboarding/*` (landing, component page, the nonce refresh, message pages) is answered only on
  `ventpay.connect.hosted_onboarding_url`'s host (`VENTPAY_HOSTED_ONBOARDING_URL`; no default — `init-env.sh` writes
  `https://onboard.ventureco.app`; empty = closed: 404 everywhere and a hosted session request is 409
  `hosted-onboarding-unavailable`); the `hosted_url` is built from it. On that host the built assets come from its own
  origin (production forces every other URL onto `APP_URL`), so the page's `'self'` CSP holds. On the main host `/m/onboarding` is 404; on the
  onboarding host everything else (admin, `/v1`, `/m/pay`, `/r`, webhooks, `/up`) is 404 — a global middleware,
  before routing and sessions. The onboarding host sets no cookie; the session cookie stays host-only.
- `ventpay:verify-deployment`: FAIL when the onboarding URL's host is `app.url`'s host, when it is not https in
  production, when it is empty while `CONNECT_LIVE` is on, or when `SESSION_DOMAIN` would reach it. `init-env.sh` writes `VENTPAY_HOSTED_ONBOARDING_URL=https://onboard.ventureco.app`; the edge site block is
  `deploy/onboard.caddy` (fetched by `update-scripts.sh`). ADR 0012 4./7. amended; DNS and edge: HUMAN-QUEUE #167.

### Review fixes (V5a)
- Audit on the hosted path: `merchant.onboarding_page_opened` (session, return origin, world; system actor) in one
  transaction with the token's spending and the page nonce; `merchant.onboarding_secret_issued` (session, n) in one
  transaction with the refresh counter — an issue **attempt**: written before the provider is asked, so a row does not
  prove a secret was minted (a failed provider call leaves the row and spends the refresh). No secret, nonce, token or address in either.
- A refresh re-checks the return origin against the tenant's list (410 once withdrawn), refuses without a provider
  account before the provider is asked, and a missing merchant is 410, not 500; the counter's UPDATE names tenant and
  world.
- `ventpay:prune-onboarding-return-urls` (hourly): a hosted session's `return_url` is emptied once the link and its
  nonce can no longer use it (token + nonce minutes; GDPR). The CHECK now allows an emptied hosted session.
- Return origins: an app scheme must be reverse-DNS (has a dot); browser and store trampolines (`x-safari-*`,
  `googlechrome*`, `firefox*`, `microsoft-edge*`, `opera*`, `itms*`) are refused, in the value object and the table's
  CHECK. `ventpay:set-tenant-return-urls` writes the list and its audit row in one transaction.
- The hosted page: a failed provider script is removed and a retry loads it afresh; a tag already on the page counts
  only once its loader global exists; a retry reuses the unspent secret instead of spending a refresh. Node unit tests
  (`make js-test`, `npm run test:js`, in CI's frontend job).
- The landing's way back is a secondary `pay__button`; the SDK generator writes a nullable enum's `null` once.

## [1.27.2] — 2026-12-12 — Connect V4c: payment links, the dispute lifecycle

ADR 0012 7., 11., 13., 14. (d)(e)(h), spec 12.6, PLAN V4c. **`CONNECT_LIVE` stays `false`; two migrations (two new
tables — `merchant_payment_links` with RLS, `public_link_routes` with read-open/insert-scoped RLS —, nullable columns on
`merchant_payments` and `merchant_disputes`); `/v1` extended (two new endpoints); two new outbound events; no ledger
entry.**

### Added
- `POST /v1/merchant-payment-links` and `POST /v1/merchant-payment-links/{link}/revoke`: ventPay's own `/m/pay/{token}`
  page, at most 14 days (default 7), open until its first successful payment. The address comes back once (only the
  token's SHA-256 is kept; the response is not memoised, a repeat answers the same link with `url: null`).
- `/m/pay/{token}`: merchant name, amount and purpose only — no guest data; no script, no cookie, no session; CSP
  `default-src 'none'`, `frame-ancestors 'none'`, `noindex`, `no-referrer`, `no-store`; seven languages. The form's POST
  opens the hosted Checkout; under the link's row lock the previous one is expired first
  (`POST checkout/sessions/{id}/expire` on the merchant's account) and nothing new opens if the guest paid it or the
  provider does not answer. A second successful payment is refunded in full automatically (`reason: duplicate`).
- Mandate on `/m/pay`: the text (≤ 4000 characters, `MandatePageInput`) is shown in full and accepted by the guest
  there. The hosted page shows it beside its button too — in full up to 1200 characters, otherwise a versioned sentence
  naming the merchant — and the card is kept only if the read-back echoes exactly that (review B1). The `/r/` link of a
  mandate-bearing opening is good for one visit. `accepted_country` stays `null` for good (owner decision, HUMAN-QUEUE #164).
- Connect events `charge.dispute.created|updated|closed|funds_withdrawn|funds_reinstated`: read back from the merchant's
  account, tied to a payment only through the stored charge (B1), mirrored with the evidence deadline and whether money
  was withdrawn. `deploy/stripe-webhook-endpoint.sh --connect` subscribes to exactly these five more.
- Outbound events `merchant_payment.disputed` and `merchant_dispute.closed` (`docs/webhook-consumers.md` 1.5, 3.0.11).
  `merchant_payment.disputed` carries `inquiry`; an inquiry that escalates to a chargeback is announced once more with
  `inquiry: false` and the chargeback's deadline. `evidence_due_by` is UTC with `Z`.

### Review fixes (V4c)
- Disputes: `is_inquiry`; an open inquiry may become a chargeback under the same id; a chargeback never turns back and
  a closed dispute never reopens (failed, one alert); an unknown provider state (`prevented`) fails once with an alert.
- Payment links: per-attempt key for the checkout expiry; at most `payment_link_max_openings` (20) hosted pages per link;
  the token page throttled per token and per address (HMAC keys, no raw IP); hosted page expiry
  `max(now+30m, min(now+24h, link expiry))`; revoking an expired link with a live page ends it; the same
  Idempotency-Key with another body is 422 `idempotency-key-reused`; a revoked token is 404 like an unknown one and a
  used one 410 (ADR 0007); an automatic duplicate refund the payment no longer allows settles with a critical log;
  forgetting a customer erases the free text of their links; a foreign `customer_ref` prefix is refused before lookup.
- `public_link_routes` moved behind Platform's `PublicLinkRoutes` contract and `OpaqueToken` (also used by the `/r/`
  links); row-level security: read by token from anywhere, insert only for the bound tenant, no update or delete.
- The in-image Caddy redacts `/m/pay/{token}` and `/r/{token}` in its access log — percent-encoded and
  `/index.php`-prefixed forms included — and drops `Referer` and the response `Location`; the app answers only the
  canonical form of either address (404 otherwise).
- Re-review: the long-mandate checkout sentence names the purposes and the per-charge cap (in the opening request's
  language); the hosted page expires no sooner than now + 32 minutes; a link that used up its openings answers its own
  410 page; the throttle key is derived for its purpose; forgetting a customer also clears a payment description copied
  from their link (the provider's copy on the hosted page cannot be erased).

## [1.27.1] — 2026-12-12 — Connect V4b: off-session charges, refunds, saved cards

ADR 0012 2., 11., 12., 12.3, 13., 14., PLAN V4b. **`CONNECT_LIVE` stays `false`; two migrations (nullable columns on
`merchant_payments`, `merchant_refunds` and `merchant_payment_methods`, two partial unique indexes, CHECKs adjusted);
`/v1` extended (new fields, query parameters and endpoints only); two new outbound events; a new service scope; no ledger
entry.**

### Added
- Off-session charge: `POST /v1/merchant-payments` with `off_session: true` and `payment_method` (a card the guest
  saved at THIS merchant). One Stripe call on the merchant's account (`off_session=true`, `confirm=true`), keyed by the
  record (`merchant-payment:<id>:charge`). Only under the guest's own mandate at that merchant, within its purposes,
  currency and ceiling: 422 `mandate-required` / `mandate-exceeded`; a foreign, other-merchant or detached card 422
  `unknown-reference` — every refusal before any write. A declined card: 402 `payment-declined` with `failure_code`.
  `authentication_required`: `requires_action`, a new hosted Checkout on the merchant's account behind ventPay's
  `/r/{token}` link (`next_action.type: authenticate`), and `merchant_payment.requires_action`. No answer from the
  provider: 201 `processing`, the key memoised, the same provider key replayed by the sweeper.
- `POST /v1/merchant-payments/{id}/refunds` (new scope `merchant_refunds.write`, `Idempotency-Key`): full or partial,
  with an optional reason; the row first (`merchant-refund:<id>` is the provider key), the ceiling checked before the
  money moves. Refused: 409 `merchant-refund-refused`; no answer: 201 `pending`. The fee's share goes back via
  `PlatformFeeRefund` (0 while the fee is 0; `refund_application_fee` only sent for a non-zero fee).
- `GET /v1/merchants/{m}/customers/{c}/payment-methods` and `DELETE …/payment-methods/{id}`: the guest's chargeable
  cards (brand, last four, expiry), and the way out — the mandate is revoked here first, then the card is detached at
  the provider (`merchant-payment-method:<id>:detach`).
- Connect events `payment_intent.succeeded|payment_failed|requires_action|processing`, `charge.refunded`,
  `charge.refund.updated`, `refund.created|updated|failed`: the tenant through the merchant's account, the object only
  through ventPay's stored intent or charge reference, matched to the stored account, world and amount (B1). A refund
  given on the Dashboard on a charge of ours: `origin: provider`. The merchant's own sales: ignored, never imported.
  `deploy/stripe-webhook-endpoint.sh --connect` subscribes to them.
- `ventpay:sweep-merchant-payments` (every 15 minutes) and `ventpay:reconcile-merchant-payments` (daily, 30 days).
- Outbound events `merchant_payment.requires_action` (`action_url`) and `merchant_payment.refunded`
  (`docs/webhook-consumers.md` 1.4, 3.0.10).

- `GET /v1/merchant-payments/{id}/refunds` (`merchant_payments.read`): every refund of a payment, any status — a refused
  one too, which no event announces.
- `limit` / `cursor` paging on the saved-card list (`meta.next_cursor`, an unusable cursor 422).

### Changed
- The V4a 422 on `off_session` / `payment_method` is lifted (an extension of the request body); `payment_method` is a
  uuid.

### Fixed (review, before release)
- **No second charge or payout after a crash mid-call.** An off-session payment is written `processing` with its account
  and committed BEFORE the provider call, and the caller's `Idempotency-Key` (hashed with the caller, as #157's
  fingerprint) is bound to the payment or refund (`request_key`, unique per tenant and world; it outlives the 24-hour
  idempotency window): a retry after the process died finds the same record and the same
  provider key; the sweeper settles a record whose call never came back with that key.
- A stolen or fraudulent card: zero retries — the mandate is revoked and the card detached in one transaction, then at
  the provider. The public `failure_code` stays `card_declined`.
- A Stripe idempotency conflict is "no answer", never a refusal; only a request that never left
  (`GatewayRequestNotSent`) cancels the record. Anything thrown after the request left parks it (`processing` /
  `pending`) with a critical log.
- The sweeper replays on the account stored with the payment; a replay the mandate, card or merchant no longer covers, a
  non-card refusal of a replay, a charge past the key's memory, or a recovery page unopened for a day is flagged for a
  person once (`needs_attention_at`) and skipped after. The sweeper lock outlasts a run (`withoutOverlapping(60)`).
- The declined off-session PaymentIntent is canceled before the recovery Checkout opens; the Checkout, its link and the
  event are recorded in one transaction.
- An unanswered provider detach is retried by the sweeper with the same key (`provider_detached_at`); a definitive
  refusal (e.g. already detached) is alerted once and not retried.
- The daily reconciliation (charges and refunds) reads at most `ventpay.connect.reconcile_ceiling` (500) payments,
  newest first, and stops without failing on a rate limit.
- A refused refund replay, or a card detach that cannot be sent, is flagged for a person once (`needs_attention_at`),
  not alerted every 15 minutes. The Stripe client's own pre-send checks count as "not sent".
- A fresh intent event for an off-session charge still being recorded is retried, not dropped. A Dashboard refund is
  adopted onto a pending row of ours only if that row's call was sent; one over the ceiling only because of our pending
  row is audited and alerted, not thrown. `appointment_canceled_by_merchant` sends no reason to Stripe.
- Stored Connect money events drop `receipt_url`, `description` and `metadata`.

## [1.27.0] — 2026-12-12 — Connect V4a: a guest pays a merchant on the hosted page

ADR 0012 2., 7., 11., 12., 12.3, 13., 14., PLAN V4a. **`CONNECT_LIVE` stays `false`; one migration (five nullable
columns on `merchant_payments`); `/v1` extended (new endpoints only); two new outbound events; no ledger entry.**

### Added
- `POST /v1/merchant-payments` (`merchant_payments.write`, `Idempotency-Key`): records the payment, opens a Stripe
  Checkout Session on the merchant's connected account (direct charge, `Stripe-Account` header, the platform key) and
  answers with ventPay's own `/r/{token}` link — never the provider's address. The provider key is derived from the
  record (`merchant-payment:<id>:checkout:1`), not from the caller's. A failed provider call cancels the payment.
  The platform fee comes from the tenant's settings only and is 0 (HUMAN-QUEUE #153; `application_fee_amount` is
  not sent at zero). A merchant that cannot charge yet: 409 `merchant-cannot-charge`; live world without
  `CONNECT_LIVE`: 409 `connect-not-live`. Off-session charges (`off_session`, `payment_method`) are refused until V4b.
- Card saving (12.3): `save_payment_method_for: off_session` needs a `mandate` (text ≤ 1200 characters, version,
  purposes, a per-charge ceiling in the payment's currency) — 422 without it. The text is shown beside the hosted
  page's pay button (`custom_text[submit][message]`); the guest's customer is created on the merchant's account
  (`customer_creation=always`, or the one already known there). The mandate, the merchant customer and the card
  (brand, last four, expiry) are recorded only from the provider's read-back confirmation (`setup_future_usage =
  off_session`, the method attached to the session's customer, and — when echoed — the same text). No e-mail address
  in the mandate text or in `metadata.external_ref` (422).
- `GET /v1/merchant-payments` (prefix-filtered through the merchant's reference; `merchant`, `external_ref`,
  `customer_ref` filters; `meta.next_cursor`; a bad cursor is 422) and `GET /v1/merchant-payments/{id}` (404 for
  another app's or tenant's). OpenAPI merged from the draft; `sdk/ventpay-v1.ts` regenerated.
- Connect `checkout.session.completed`, `.expired`, `.async_payment_succeeded`, `.async_payment_failed`: the checkout
  is claimed in `gateway_object_owners` (`checkout_session`) when opened, and an event finds its tenant only through
  that claim (B1). The event's account must be the merchant's stored account; the read-back (on the merchant's
  account, expanding the PaymentIntent and its method) must match the world and the amount — otherwise nothing changes
  and the event fails loudly. A foreign merchant's event carrying our payment id in its metadata is ignored.
- `merchant_payment.succeeded` / `merchant_payment.failed` (`docs/webhook-consumers.md` 1.3, 3.0.9), in the
  transaction that settles the payment; both `merchant_ref` and `customer_ref` fall under the endpoint prefix filter.
- `stripe-webhook-endpoint.sh --connect` now subscribes the four checkout events as well
  (`RoutingEventProcessor::connectEvents()`); the redaction also drops `shipping_details`, `collected_information`
  and `custom_fields`.
- `merchant_payments.read` / `merchant_payments.write` service scopes.

### Changed (review round)
- No read-back echo of the mandate text → no mandate and no card (saving waits for V4c's `/m/pay`); every refusal
  runs before the first mandate write; recording a merchant customer is audited.
- `CONNECT_LIVE` and can-charge are checked before a new guest is created; a failed reference write after a
  successful provider call cancels the payment (and a failed cancel never hides the original error).
- The payment stores the account its checkout was opened on (`account_reference`), and events are held against it.
- The list's `customer_ref` filter answers 422 `unknown-reference` for a foreign or unknown reference; the cards of a
  page are loaded in two queries. The hosted page's URL must be on `checkout.stripe.com`.

### Notes
- The Checkout fixtures are documentation-derived until #150 (`tests/Fixtures/stripe/connect/README.md`).
- The mandate's `accepted_country` stays null: the guest's request country is not known on the Checkout path (no IP is
  ever read for it — 12th prohibition).

## [1.26.2] — 2026-12-12 — Connect V3b: the Connect webhook

ADR 0012 11., 13., 14. (g), PLAN V3b. **`CONNECT_LIVE` stays `false`; one migration (a CHECK widens); `/v1`
unchanged; one new outbound event.**

### Added
- `POST /webhooks/stripe-connect`: the connected accounts' endpoint, same throttle, body limits, storage and
  dedup as the platform's, with its own signing secrets (`STRIPE_CONNECT_WEBHOOK_SECRET` /
  `STRIPE_LIVE_CONNECT_WEBHOOK_SECRET`). A platform-signed event is refused there and vice versa. Every event must
  carry a well-formed top-level `account`; stored as provider `stripe-connect`.
- The connected account is claimed in `gateway_object_owners` (`connected_account`) in the transaction that
  creates the merchant — the only route from an event to a tenant; metadata is never read.
- `account.updated`, `capability.updated`, `account.application.deauthorized`: the account is read back and the
  merchant brought to it (`Merchants::syncAccount`), audited (`merchant.account_synced`) and announced
  (`merchant.updated`) only on an actual change. A transient failure retries; the platform key's
  `authentication_error` never disconnects. Live events
  wait for `CONNECT_LIVE` as well as `PAYMENTS_LIVE`. The V4 types (payments, refunds, disputes, checkout,
  application fees) are stored and ignored. Only the provider's own word disconnects (`permission_error`, or
  `invalid_request_error` with `account_invalid`); a non-JSON 4xx from a proxy or any other request error does not.
  One sync per account at a time (a lock around read-back and write; a busy account retries), so an older read never
  commits last. An unknown account retries for the creation race only (15 minutes by the event's own clock, or the
  job's attempts), then is ignored — no dead letter, no alert. A platform-endpoint event naming another account is
  ignored.
- `merchant.updated` (`merchant_id`, `status`, `charges_enabled`, `payouts_enabled`, `merchant_ref`); the endpoint
  prefix filter now covers `merchant_ref` too (`docs/webhook-consumers.md` 1.2, 3.0.8).
- Redaction of the account snapshot in `gateway_events`: `individual`, `company`, `external_accounts`,
  `business_profile`, `tos_acceptance`, `representative`, `person`, `settings`, requirement `errors`, and
  `account_holder_name` wherever it appears.
- Deploy: `set-secret.sh` takes the Connect secrets and the publishable keys (`pk_test_` / `pk_live_`, the live one
  only with `PAYMENTS_LIVE=true`); `stripe-webhook-endpoint.sh --connect` creates the `connect=true` endpoint with
  only the three account events (data minimisation; the ADR's full list is kept as `CONNECT_EVENTS_V4`, V4's target,
  both held to their sources by a contract test).
- `ventpay:verify-deployment` fails when the Connect and platform webhook secrets of one world are equal.
- `ventpay:process-held-live-events` leaves held Connect events alone while `CONNECT_LIVE` is off.
- The `connected_account` owner claim refuses (throws) a reference another tenant holds; the migration's `down()`
  refuses while such rows exist.

### Not yet verified against Stripe
- The event bodies and the shape of the read-back error after a deauthorization are documentation-derived, until
  #150 lets the sandbox show them (`tests/Fixtures/stripe/connect/README.md`).

## [1.26.1] — 2026-12-12 — ventMail template keys and the deep link (HUMAN-QUEUE #127)

### Changed
- The notifications screen's "edit in ventMail" link opens ventMail's stored-template screen with the template
  selected: `{VENTMAIL_TEMPLATES_URL}/stored-templates?template=<key>[&workspace=<VENTMAIL_WORKSPACE>]`. A ventPay template key is the ventMail stored
  template's name — unique per workspace, never renamed — so no separate key scheme is needed; a contract test holds
  every key to ventMail's name rule. `VENTMAIL_TEMPLATES_URL` is now ventMail's web address (was a placeholder
  `/templates/{key}` base); new installs get `https://app.ventmail.app` (ventMail's application host, not the landing).
  New `VENTMAIL_WORKSPACE` (ventPay's ventMail workspace uuid, not a secret).

## [1.26.0] — 2026-12-12 — Connect V3a: the Stripe Connect adapter

ADR 0012 3.–4., PLAN V3a. **`CONNECT_LIVE` stays `false`; no migration, no `/v1` change.**

### Added
- The Stripe adapter carries the `connect` capability and implements `ConnectGateway` (`StripeConnect`): a merchant's
  account is created with the owner's configuration (#147: `controller.requirement_collection=stripe`,
  `losses.payments=stripe`, `fees.payer=account`, full Dashboard, `card_payments` requested), prefilled from the
  merchant (company or individual; an egyéni vállalkozó is `individual`), updated (name, support contact, URL — an
  empty URL unsets it), read back, and the Account Session for the embedded onboarding, management and notification
  components; the session secret is returned, never stored. Every component is opened with `external_account_collection=true` and
  `disable_stripe_user_authentication=false`, sent explicitly (ADR 0012 14. (c)); the publishable key is checked
  before the provider is called, and a missing or wrong-world key is a configuration error (500), not the caller's.
- `StripeAccountStateMapper`: Stripe's requirement strings → ventPay `RequirementCode`s by field family (an unknown
  family is `other`, with a warning naming the requirement, never the account); `disabled_reason` → `DisabledReason`;
  `MerchantStatus` reads "verification pending" as pending, not restricted.
- `StripeMerchantCategory`: the closed business-category → MCC table.
- `STRIPE_PUBLISHABLE_KEY` / `STRIPE_LIVE_PUBLISHABLE_KEY` (public; each held to its world like the secret).

### Not yet verified against Stripe
- The Connect fixtures are **documentation-derived**: the platform account's sandbox refused account creation on
  2026-12-12 ("You can only create new accounts if you've signed up for Connect") — enabling Connect is the owner's
  step (HUMAN-QUEUE #150), and with it #148 (Hungarian connected accounts, HUF) stays open. After #150 the fixtures are
  re-recorded from the sandbox (`tests/Fixtures/stripe/connect/README.md`).

## [1.25.4] — 2026-12-12 — the ledger snapshot refreshes again in production (HUMAN-QUEUE #11)

Found while verifying the production DB roles (#11, 2026-12-11). One migration; no switch, no `/v1` change.

### Fixed
- `ventpay:refresh-ledger-balances` failed every 15 minutes in production since 2026-10-14 (the last snapshot is from
  that day): only the owner may refresh a materialized view, and the scheduler runs as the application role — the
  owner's password lives in the ops container only. The refresh now goes through
  `refresh_ledger_balances_snapshot(boolean)`, a `SECURITY DEFINER` function owned by the schema owner, with a fixed
  `search_path`, `EXECUTE` for the application role only, a refusal when the owner cannot see every tenant's lines,
  and only the refresh time as its answer; a blocking refresh is the owner's only, one refresh runs at a time. The
  command's default connection is now `pgsql`. `ventpay:verify-deployment` checks the function, and the CI's
  non-superuser-owner job runs the refresh with two tenants' lines, plus a negative control.
- The authoritative balance (`Ledger::balance()`, a sum over the journal) was never affected; the reports that read
  the snapshot showed its age (`refreshed_at`).

### Deploy note
- After the deploy: `ops artisan ventpay:refresh-ledger-balances` once (or wait 15 minutes) and check that
  `refreshed_at` is current.

## [1.25.3] — 2026-12-11 — module boundaries: the HTTP layer too (HUMAN-QUEUE #158)

Owner decision of 2026-12-11. No behaviour change, no migration, no `/v1` change.

### Changed
- `Problem` and `ProblemRenderer` moved out of the Platform module to `App\Http\Problem`: the RFC 7807 builder is the one
  HTTP piece every module shares, and no module now imports another module's `Http` layer.
- The admin session key moved to `App\Modules\Admin\Domain\AdminSessionKey` (Platform's rate limiters read it).
- `ModuleBoundariesTest` measures the `Http` layer as well; CLAUDE.md 3. records the decision. (`1.25.2` is Connect V2b, merged separately.)

## [1.25.2] — 2026-12-11 — Connect V2b: the merchant-money mirror, no ledger

ADR 0012 V2b. **No switch, no `/v1` change, nothing deployed.** One migration (six new tables).

### Added
- Tables `merchant_customers`, `merchant_mandates`, `merchant_payment_methods`, `merchant_payments`, `merchant_refunds`,
  `merchant_disputes`: tenant + world RLS, every child keyed to its parent WITH the world, money as BIGINT minor units +
  CHAR(3), check constraints for the closed lists and the money invariants (fee < amount, refunded ≤ amount). No card data
  (brand, last four, expiry only); the mandate keeps the accepted text and the request's country, never an IP.
- `PlatformFeeSchedule` (fixed + `percent_bps`, one rounding, down, strictly less than the charge) and `PlatformFeeRefund`
  (the fee not yet refunded, split by largest remainder between this refund and what is left; the shares sum to the fee bit
  for bit on a full refund, and a recorded share never changes). Property-based tests for both.
- `MerchantPayments` contract and its database mirror: record, state machine moves, refunds idempotent on the provider
  reference (a refund that comes back reopens the payment and takes its fee share with it), disputes upserted by reference.
  Every write audited; in the live world every write needs `CONNECT_LIVE` (409 `connect-not-live`).
- Golden fixture 38: a merchant payment, a partial refund and a lost dispute book **zero** ledger entries.
- API-origin refunds are opened pending, without a provider reference, BEFORE the provider call (`openRefund`, then
  `attachRefundReference`), so the refund id is the provider idempotency key and the ceiling is checked before money
  moves. A card belongs to its payment's merchant and guest, and so does its mandate (composite foreign keys).
- A provider read-back of an opened refund whose reference never got attached adopts that row (same payment,
  same amount, oldest first) instead of counting the refund twice.

## [1.25.1] — 2026-12-11 — idempotency keys belong to the caller (HUMAN-QUEUE #157)

Owner approval of 2026-12-11. No migration, no switch, no `/v1` shape change.

### Fixed
- `RequireIdempotencyKey` puts the caller (the bound actor: service client id, member ventSSO subject, or `system`) into the
  request fingerprint. A stored answer was replayed per (tenant, key) BEFORE the handler's prefix check, so another client of
  the same tenant sending the exact key and body received the first caller's response. Now that is `422 idempotency-key-reused`
  and the handler does not run.
- `complete()` and `release()` act only on the claim with the request's own fingerprint (security review S1): a request
  that outlived its lock no longer writes its answer under the request that took the key over, nor frees that request's
  claim. Its own caller still gets its answer; the store logs the takeover.
- Contract test: every route that runs `idempotency` runs `tenant.scope` or `admin.session` first, so the caller is bound.
- `/v1` documentation: the key belongs to the calling client within the tenant (`info.description`, token orders).

### Deploy note
- A retry whose first attempt was answered — or is still running — on the previous version, within the key's 24 hours,
  gets `422 idempotency-key-reused` instead of the replay (or the 409): the fingerprint changed. ventPay runs nothing twice,
  but a consumer that treats that 422 as "failed" and retries with a NEW key would. On this 422 a consumer must look the
  resource up, not mint a new key (`info.description` of the OpenAPI says so). Deploy outside a busy window.
- Two admins (two ventSSO subjects) sending one key now get 422 instead of a replay; admin keys are per form, so
  this is not expected in practice.

## [1.25.0] — 2026-12-11 — Connect V2a: merchants on the Null driver, `CONNECT_LIVE`

ADR 0012 V2a. **`CONNECT_LIVE` is new and `false`; nothing is deployed.** One migration (three new tables).

### Added
- `tests/Contract/PspNamesDoNotLeakTest.php` and `psp_leaks()`: no PSP name or provider-shaped id in `/v1`, the SDK types or
  merchant responses; `client_bootstrap` is the one `format: opaque` field.
- `/v1/merchants` (POST, GET), `/v1/merchants/{merchant}` (GET, PATCH contact fields only),
  `/v1/merchants/{merchant}/onboarding-sessions` (POST, `embedded` only; the secret is handed out once, a same-key repeat
  answers with `client_bootstrap: null`). Scopes `merchants.read`, `merchants.write`. Prefix-filtered like customers; a foreign
  merchant is a 404.
- Tables `merchants`, `merchant_gateway_accounts`, `merchant_onboarding_sessions` (tenant + world RLS, same-world FKs). No KYC
  column: the prefill goes to the provider and is kept nowhere in ventPay — the request log included.
- `connect` gateway capability, `ConnectGateway` contract, the Null Connect driver.
- `CONNECT_LIVE`: the live world refuses merchant writes with 409 `connect-not-live`; on without `PAYMENTS_LIVE` fails the boot
  and `ventpay:verify-deployment`.

### Changed
- `LogApiRequest` stores no request body for merchant writes; `ApiLogRedaction` redacts `client_bootstrap` by name.

## [Unreleased] — Connect-orchestration V0 (documents only)

Owner decisions of 2026-12-11. No code, no migration, no switch.

### Added
- `docs/adr/0012-connect-orchestracio.md` (proposed): the tenant's merchants on their own Stripe Connect accounts with
  direct charges; ventPay orchestrates accounts, onboarding sessions, charges, webhooks, state and the guest's invoice,
  without holding money, doing KYC or seeing card data. New switches proposed: `CONNECT_LIVE`, `INVOICING_MERCHANT_LIVE`.
- `docs/openapi/drafts/ventpay-v1-connect.yaml`: the `/v1` extension draft (`/merchants`, `/merchant-payments`,
  `/merchant-payment-links`, merchant invoicer, nine outbound events). Not part of the contract yet.
- `docs/plans/connect-orchestration.md`: decision table, every Stripe fact with its docs.stripe.com source, PR split.
- HUMAN-QUEUE #147–#156; #140 extended with the four new scopes.

## [1.24.0] — 2026-12-11 — The `vemoa` tenant back on Stripe; Elavon on standby

Owner decision of 2026-12-11 (Connect brief 0.3). **Every live switch stays `false`; nothing is deployed.** No migration.

### Changed
- `ventpay:poll-gateway-notifications` reads a provider's feed only for an account that is **active**, or that still holds a
  live object: an undetached card of that provider (renewals are charged where the card was saved), an open card page (a
  saved card is reported only through the feed), a payment or refund through one that is not final (at any age), or a payment
  younger than `ventpay.payments.elavon.poll_object_horizon_days` (`ELAVON_POLL_OBJECT_HORIZON_DAYS`, 180; below 120 the
  floor applies, logged). A registered, inactive, empty Elavon account is not called at all — no request, no alarm; the
  skipped round is printed. Every gate query names the tenant and the world beside RLS. The capture watchdog was already driven by
  payments and stays a no-op on an empty state (now tested).

### Documentation
- `docs/elesitesi-lepesek.md` 0.4: the owner's steps to move `vemoa` back to Stripe (test, then live) and what stays on
  Elavon; 0.3 marked suspended for `vemoa`.
- `docs/jog/aszf-vemoa-melleklet-1.2-tervezet.md`: the Vemoa annex 1.2 draft (Stripe as payment partner, Elavon/NOVOPAYMENT
  removed); 1.0 and 1.1 untouched. Publication and `set-tenant-terms` are the owner's (HUMAN-QUEUE #146).
- HUMAN-QUEUE #142–#145 marked suspended for `vemoa` (left open); #146 new. Spec 12.5a.

## [1.23.0] — 2026-11-06 — Elavon capture watchdog

Owner decision of 2026-11-05 (Tamás, option A). **Every live switch stays `false`; nothing is deployed.** No migration.

### Added
- **Capture watchdog** `ventpay:check-captures elavon` (scheduled daily at 05:45): a merchant-initiated Elavon renewal
  answered `authorized` + `isAuthorized` stays paid (1.22.0), and every payment of that provider recorded succeeded 3–14
  days ago is read back (a GET only, through the new provider-neutral Domain contract `CaptureReadback`, which the Elavon
  adapter implements; held to the payment's amount). Still `authorized` (or a state not final) → outbox alarm
  **`payment.mit_uncaptured`**; `voided`, `expired`, `declined`, `rejected`, or a contradiction (unknown to Elavon,
  another amount) → **`payment.mit_charge_lost`** — unless our own succeeded refunds gave the whole payment back. Both
  alarms are on the mailed list (`ventpay.alerts.mail_alarms`: ventMail `ventpay.operator_alert`), once per payment and
  alarm, and not deliverable to tenants' webhooks; the payment stays succeeded (its invoice exists — a credit note or a
  new charge is a person's decision). The whole window is read, oldest first. A charge that cannot be read, a window
  above the 5 000 ceiling, or live renewals in the window while live payments are off fail the run (the scheduled-job
  alert); the rest goes on. Admin bell texts (en, hu).

### Changed
- HUMAN-QUEUE #142: the accepted risk „an authorization never captured expires unseen — monthly manual check in the
  Elavon portal” is replaced by the watchdog; `docs/elesitesi-lepesek.md` 0.3 names it.

## [1.22.0] — 2026-11-01 — Gateway per tenant, Elavon adapter, ÁSZF 1.1

Owner decision of 2026-11-01. **Every live switch stays `false`; nothing is deployed.** Migrations:
`2026_12_01_100000_a_tenant_chooses_its_gateway` (expand-only: `gateway_accounts.active` + partial unique index),
`2026_12_01_100100_elavon_is_a_gateway_provider` (the closed provider CHECKs on `gateway_accounts` and
`platform_accounts` gain `elavon`).

### Added
- **Per-tenant gateway** (specifikáció 2.4): a tenant activates one gateway account per world; new charges and new cards
  go through its provider, existing objects stay with the gateway that made them (refunds, renewals of saved cards, the
  provider named by an event). No active account = the configured `PAYMENTS_DRIVER`, i.e. unchanged behaviour.
  `GatewayProviders` is the only reader of the driver setting (`tests/Contract/GatewayDriverIsReadInOnePlaceTest`).
  Owner-only switch: `ventpay:activate-gateway <tenant> <provider> --mode= --reason=` and the connectors screen,
  audited with the reason by reference. Webhooks are accepted from any adapter that is the driver or has an account
  on record for some tenant.
- **Elavon adapter** (`app/Modules/Payments/Infrastructure/Elavon/`): `PaymentGateway`, `HostedCheckoutGateway`
  (hosted card page `payment-method-sessions`, full-page redirect, 3-D Secure; the same page for card changes),
  `TestModeCapable` (sandbox vs production slot and closed host lists), `NotificationFeed`. Capabilities: recurring,
  mit, three_ds, partial_refund, hosted_checkout. Merchant-initiated renewals on the stored card; refund vs void by
  state; derived `customReference` with lookup-before-write instead of an idempotency header; Money ⇄ decimal string by
  currency exponent; GET retries on 429/5xx, timeouts, no response body in logs. Push verifier (SHA-512 over the
  decoded shared secret and the body, timing-safe, KAT vector from Elavon's documentation, 201 acknowledgement) and
  pull poller `ventpay:poll-gateway-notifications` (scheduled every five minutes), one pipeline, deduplicated by
  notification id, always synced from the provider. `ventpay:register-gateway-account <tenant> elavon` asks
  `GET /merchants` and refuses a merchant whose `isDemo` disagrees with the slot.
- `set-secret.sh` / `init-env.sh`: `ELAVON_MERCHANT_ALIAS`, `ELAVON_SECRET_KEY`, `ELAVON_WEBHOOK_SIGNER_ID`,
  `ELAVON_WEBHOOK_SECRET` and their `ELAVON_LIVE_*` counterparts (production slots only with `PAYMENTS_LIVE=true`).
- ÁSZF **1.1** and the Vemoa annex **1.1** published (`/aszf/1.1`, `/aszf/vemoa/1.1`) — payment partner per service:
  Stripe Payments Europe Ltd. or Elavon Financial Services DAC (NOVOPAYMENT Kft. as Elavon's sales agent in Hungary).
  **Not current**: `/aszf` and `/aszf/vemoa` still serve 1.0; `ventpay:set-tenant-terms vemoa --url=…/aszf/vemoa/1.1
  --terms-version=1.1` is the owner's act (HUMAN-QUEUE #144).

### Changed
- `docs/jog/aszf.md`, `docs/jog/aszf-vemoa-melleklet.md`, `docs/pci-saq-a-*.md`, `docs/pci-incidens-asztali-gyakorlat.md`:
  Elavon as TPSP/acquirer for the tenants on it, the redirect model, owner to-dos (AOC, portal MFA, incident contact).
- `PaymentMethodRef` carries the provider; `Payments::storePaymentMethod()`, `Payments/Checkouts::syncFromProvider()`
  and `GatewayObjectOwners::claim()` take an optional provider (Domain contracts extended, not changed).

### Security
- `follow-redirects` 1.16.1 → 1.16.2 (GHSA-mrwp-f3q8-3g9p; transitive, lockfile only) — the scheduled `npm audit` gate
  has failed on `master` since 2026-10-31.

### Changed before release (2026-11-02)
- ÁSZF 1.1 and the Vemoa annex 1.1 corrected **before their first release** (v1.22.0 was never tagged nor deployed, so
  no one could read or accept the earlier text): NOVOPAYMENT Kft. is „az Elavon magyarországi értékesítője” (Elavon's
  sales agent in Hungary), not its „viszonteladója”; annex C.3.3 — a fee change of the Vemoa subscription is announced
  at least **15 days** ahead (it departs from ÁSZF 4.3, whose 30 days stay for every other service; the annex prevails),
  matching Vemoa's provider terms. The pinned hashes moved with them; tag v1.22.0 at or after this change.

### Changed before release (2026-11-03) — NovoPayment's integration notes
- The Elavon **sandbox host is NovoPayment's EU UAT host** `https://uat.api.converge.eu.elavonaws.com` (default of
  `ELAVON_SANDBOX_BASE_URL`, and the only entry of the sandbox slot's closed host list); the earlier non-EU
  `api.sandbox.elavonpayments.com` is no longer accepted for the sandbox world — neither as base URL nor as the host a
  signed notification names. Production stays `https://api.eu.convergepay.com`.
- The hosted card page is followed only on its world's closed host list (`ElavonCredentials::HOSTED_SANDBOX_HOSTS` =
  `uat.hpp.converge.eu.elavonaws.com`, `HOSTED_LIVE_HOSTS` = `hpp.eu.convergepay.com`, `hpp.eu.elavonpayments.com`;
  the optional `ELAVON_HOSTED_HOSTS` can only narrow them), over https, without credentials, port or control
  characters, and never on a sandbox/UAT-looking host in the production world (it was https-only before).
- Docs: credential names as NovoPayment issues them (Merchant Alias + Private Key used; Public Key and Processor Id
  not), stored-card creation raises no notification (the pull feed reads the card pages), merchant liability on
  merchant-initiated renewals (as on Elavon's own subscriptions), payment links noted, back office and auto-settle,
  webhook registration (HUMAN-QUEUE #145). No migration.

### Changed before release (2026-11-05) — sandbox findings
- A merchant-initiated sale on the stored card (`doCapture: true`) is answered `authorized` + `isAuthorized: true`
  (issuer `00`) in the sandbox — never `captured` at once, for `unscheduled`, `recurring` and `subscription` alike. The
  adapter now reads that as **succeeded** (it was `processing` until a `saleCaptured`); `authorized` without
  `isAuthorized` stays in progress. A void's own `authorized` + `isAuthorized` already read as done. Accepted risk
  (owner): an authorization never captured expires unseen — auto-settle must be on (HUMAN-QUEUE #142/#144).
- Security patch releases (composer audit, 2026-11-05): `symfony/http-foundation`, `http-kernel`, `routing`, `yaml`
  7.4.18/7.4.21 → 7.4.23 (with `error-handler`, `var-dumper` 7.4.22, contracts 3.8.1, polyfills 1.43.0). No new package.
- Confirmed, no code change: HUF goes as `"31000"` and comes back as `"31000.00"` (read correctly); the hosted card page
  host `uat.hpp.converge.eu.elavonaws.com` (return address gets `&methodSessionId=…` appended); notifications carry
  `customReference: null` and `merchant` as a URL — routing is by the resource read back, as before; the merchant takes
  only its settlement currency (the `vemoa` tenant charges HUF on a HUF merchant). HUMAN-QUEUE #142 updated. No migration.

### Open (HUMAN-QUEUE)
- #142 sandbox confirmation of the wire format; #143 consent and terms cannot be shown on Elavon's page; #144 go-live
  steps; #145 push registration with NovoPayment and the domain verification.

## [1.21.0] — 2026-10-28 — Public ÁSZF pages, issuer facts complete, SAQ A filled in

Owner's answers of 2026-10-28 (HUMAN-QUEUE #111, #113, #87, #9, #96 (f)). **Every live switch stays `false`.**
No migration.

### Added
- **Public ÁSZF pages served by ventPay** (#113): `/aszf` (current ÁSZF), `/aszf/{version}` (permalink, e.g.
  `/aszf/1.0`), `/aszf/vemoa` and `/aszf/vemoa/{version}` (the Vemoa annex C with the full ÁSZF it belongs to, on one
  page). Plain Hungarian HTML, printable, no script, no cookie, no session (routes outside the `web` group,
  `routes/legal.php`), CSP `default-src 'none'`. Sources: `resources/legal/<document>/<version>.md`, listed in
  `config('ventpay.legal')`; a published version is immutable — its sha256 is pinned in
  `tests/Feature/Platform/PublicTermsPagesTest.php`, a correction is a new version.
- `docs/pci-incidens-asztali-gyakorlat.md` — a 30-minute incident tabletop script (#96 (f)), proposed for 2026-11-04.
- `ventpay:verify-deployment`: a non-empty `VENTPAY_TERMS_URL` must be the permalink of the terms version the mandate
  quotes (`https://pay.ventureco.app/aszf/1.0`).

### Changed
- `config/issuers/venture-co-group.php`: bank account `12072552-02017439-00100003` and EU VAT number `HU32687062`
  (owner, #111) — the `INVOICING_LIVE` issuer gate of `ventpay:verify-deployment` passes.
- The deployment-wide terms version is `1.0` (was the draft label `2026-10-13`); the English consent naming it is a new
  mandate text version, `hosted-card-setup-2026-10d` (mandates already accepted keep `-10b`).
- ÁSZF 1.0 and annex 1.0 filled in: provider Venture CO Group Kft., support `support@ventureco.group` (Vemoa:
  `support@vemoa.app`, new C.1.4), effective 2026-10-28, Vemoa provider terms `https://vemoa.app/aszf/szolgaltatoknak`,
  conciliation body: Budapesti Békéltető Testület (the seat is in Budapest).
- `docs/pci-saq-a-kitoltes.md` completed from code, infra and docs; SAQ A v4.0.1 r1 researched: 6.4.3/11.6.1 removed,
  the script criterion does not apply to redirect merchants (FAQ 1588) but does to Vemoa's embedded guest card setup on
  the platform Stripe account (evidenced by Vemoa's enforced CSP); ASV scans (11.3.2) apply (FAQ 1604); 8.3.7 (password
  history) is open in ventSSO.
- `.dockerignore` keeps `resources/legal/**` in the image.

### Security
- `symfony/mime` 7.4.18 → 7.4.22 (CVE-2026-45070, e-mail header injection via non-token characters; reported
  2026-10-28), with its polyfills.
- `vue-i18n` 11.4.12 → 11.4.16 (GHSA-8rc2-428q-7ww3, GHSA-83rm-6c8r-g728) and `qs` 6.17.0 (GHSA-6pq8-jhm2-2vcw), via
  `npm audit fix` (lockfile only).

### Decided
- #87: a PARTIAL lost chargeback on a token order keeps the operator alert and a manual human decision — closed.

## [1.20.0] — 2026-10-28 — Final go-live decisions: all four switches, ventSSO step-up, token sales, dead-letter alerts

Owner's FINAL go-live decisions of 2026-10-28 (HUMAN-QUEUE #141, superseding the D1–D8 of 2026-10-26): **all four
switches go live** — `PAYMENTS_LIVE`, `INVOICING_LIVE`, `FX_LIVE`, `LEDGER_AUTHORITATIVE`; the accountant confirmed the
accounting points; the issuer is Venture CO Group Kft. **Every live switch stays `false` in this release** — flipping
them is the owner's step (`docs/elesitesi-lepesek.md` 0.2). **Migration:** `step_up_challenges`.

### Added
- **ventSSO step-up for admin money actions above 100 000 Ft** (#125, ADR 0005; ventSSO v1.6.1): a refund or credit
  above the threshold answers `403 step_up_required` with `challenge_id`, `step_up_url`, `expires_at`; the admin opens
  `/admin/step-up/{id}` in a new window → ventSSO with `prompt=login`, `max_age=0`, `acr_values=urn:venture:acr:mfa`,
  `login_hint` → back through the existing `/auth/callback` (no new redirect URI) → `/admin/step-up/complete`, which
  verifies the ID token like a sign-in and requires the session's subject, `auth_time` ≤ 300 s, `amr ∋ mfa` and `acr` in
  {`urn:venture:acr:mfa`, `phr`}. The challenge is bound to one request (tenant, world, person, operation,
  Idempotency-Key digest, body hash), single-use, and spent before the money moves; the dialog resends the same request
  with the same key. Role limits still come first. `VENTPAY_STEP_UP_ENABLED=false` can only close the door.
- `ventpay:replay-outbox <tenant> [<event>] [--mode]` — lists the dead-lettered outbox events, or returns one to the
  relay (#94 c); every dead letter raises an operator alert (`outbox_dead_letter`: name and row, no payload), mailed
  for the live world.
- `booked_late_from` on `/v1` ledger entries (#94 f) — additive; OpenAPI and `sdk/ventpay-v1.ts` regenerated.
- `ventpay:verify-deployment`: with `FX_LIVE` on, `FX_PROVIDER=mnb` and an MNB quotation within `FX_MAX_STALE_DAYS`
  (#38); with `INVOICING_LIVE` on, every issuer company fact filled in (#111).
- Lost dispute on a token order (#87): for a WHOLE chargeback the unspent tokens are revoked and credited for exactly
  their value, keyed on the dispute, in a queued job (`TakeBackTokensOfLostDispute`; the listener never throws, so the
  chargeback's booking and the other listeners never wait on it); a partial chargeback raises an operator alert for a
  person. New golden fixture 37.
- `config/issuers/venture-co-group.php` — Venture CO Group Kft., the default issuer (D4); the bank account and the EU
  VAT number are `<KITÖLTENDŐ>` (the owner fills them in).
- Docs: `docs/jog/aszf-vemoa-melleklet.md` (Vemoa annex to the ventPay ÁSZF), `docs/pci-saq-a-kitoltes.md` (filled-in
  SAQ-A draft for the owner to sign).

### Changed
- A credit note's split is computed from the claim that still STANDS (total − paid + lost chargebacks
  (`Payments\DisputeLosses`) − earlier releases): identical to before without a lost dispute (property test); after
  one it relieves the re-opened claim and books no refund (2400) for money that already went back.
- A wallet that holds a paid lot takes no new overdraft (#82 a): `allowOverdraft` refuses a non-zero limit
  (`PaidWalletOverdraftRefused`), and the first paid lot closes an earlier limit down to what is still owed.
- The step-up binding includes the resource; at most one live challenge per request (partial unique index, `expired`
  state); a sign-in older than the challenge does not satisfy it; `ventpay:replay-outbox` is audited.
- `FX_MAX_STALE_DAYS` default 3 → 5 calendar days (#5): the longest Hungarian non-publishing gap (Easter, Christmas).
- Operator alert mails also go for `token_order.paid_not_credited` (#88).
- Step-up evidence: only `mfa` in `amr` counts (ventSSO's own guidance); `acr` must be the step-up level or `phr`.
- The ÁSZF names Venture CO Group Kft.; spec 12.5 says the webhook body is stored redacted (#31), 12.6 the token
  chargeback (#87), 7.3 the five-day threshold.

## [1.19.0] — 2026-10-26 — Go-live for the Vemoa subscription: live Stripe scripts, Vemoa catalogue, tenant terms, alert e-mail

Owner decisions of 2026-10-26 (HUMAN-QUEUE #141, D1–D8): only `INVOICING_LIVE` (a day early) and `PAYMENTS_LIVE`
go live for the Vemoa subscription; `FX_LIVE` and `LEDGER_AUTHORITATIVE` stay `false`, HUF only. **Every live switch
stays `false` in this release** — flipping them is the owner's step (`docs/elesitesi-lepesek.md` 0.2).
**This release changes `deploy/`: run `./update-scripts.sh v1.19.0` on the server before `./deploy.sh v1.19.0`.**

### Added
- `deploy/update-scripts.sh <tag>` — brings the deploy files on the box (scripts, compose files, `pay.caddy`) to a
  release, all or nothing (the tag is pinned to its commit first, every file downloaded at that commit,
  syntax-checked, then renamed into place; `.env` never touched), and records `.scripts-tag` and `.scripts-sha`. `deploy.sh` notes when the files are from another release (a note, not a stop —
  rollbacks run newer scripts on purpose).
- `--live` for `deploy/stripe-webhook-endpoint.sh` and `deploy/stripe-portal-configuration.sh`: the live world reads
  `STRIPE_LIVE_SECRET` and writes `STRIPE_LIVE_WEBHOOK_SECRET` / `STRIPE_LIVE_PORTAL_CONFIGURATION`, only with
  `PAYMENTS_LIVE=true` and a live key; without it the test world, as before. Both worlds run side by side.
- `STRIPE_LIVE_PORTAL_CONFIGURATION`: the live world's card page uses its own configuration; the test one never stands
  in for it (fail closed).
- `set-secret.sh VENTMAIL_API_KEY`.
- `ventpay:seed-vemoa-catalog` — the `vemoa` tenant (if missing) and `vemoa-start` 4 990, `vemoa-pro` 9 990,
  `vemoa-studio` 9 990 HUF per calendar (per unit), monthly, net, published, with spec 23.2's entitlement names;
  prints the tenant id and `VENTPAY_PLAN_VERSION_START/_PRO/_STUDIO=<uuid>`. Idempotent; an existing plan whose
  price, model or features differ from the reviewed ones (or a `vemoa` tenant not in HUF) is left alone and
  reported with a non-zero exit.
- Per-tenant Terms of Service on the hosted checkout (D5): `tenant_terms` (RLS), `ventpay:set-tenant-terms <slug>
  --url= --terms-version= [--text=] [--clear]` (audited). A tenant's own terms get the Hungarian acceptance sentence
  and a Hungarian mandate text (`hosted-card-setup-2026-10c`) naming its version; without them `VENTPAY_TERMS_URL`
  applies, unchanged. The address is https, at most 500 characters, without `()[]<>` or spaces (it sits in a
  markdown link; also a database check); the filled-in sentence at most 1200 characters (the provider's limit).
- `checkout_sessions.terms_version`, `mandate_text_version`, `mandate_text`: what the page showed, recorded when the
  checkout starts; the mandate and the `checkout.completed` audit quote it, so terms changed while a page is open
  do not rewrite the evidence (rows from before fall back to the settings).
- Operator alerts by e-mail through ventMail (D3; HUMAN-QUEUE #26, #60 (b)): the five alarms of #26 (live world) and
  every failed scheduled job go to `VENTPAY_ALERT_EMAIL` with the stored template `ventpay.operator_alert` —
  identifiers only (alarm, outbox row or exception class, tenant, world, time), never a payload or a message. Once
  per alert per `VENTPAY_ALERT_DEDUP_MINUTES` (60), at most `VENTPAY_ALERT_MAX_PER_HOUR` (20); a derived
  idempotency key. Empty address or ventMail off → the log only, as before. Never throws into the state change; a
  mail held back by the hourly cap or a failed queue push does not silence its window.

### Changed
- `stripe-portal-configuration.sh` no longer writes `STRIPE_PORTAL_CONFIGURATION_MODE` (one key per world now).
- D6 (fizmod bankkártya, due date = the supply day = the issue day under advance billing, `szamlaNyelve` hu) was
  already the configuration's default; a contract test now holds it.

## [1.18.0] — 2026-10-23 — Vemoa M3.4: service tokens, subscription cancel, invoices, signed event ids

Owner-approved 2026-10-23: the parts ventPay was missing for Vemoa's subscription. `/v1` is only extended.
Every live switch stays `false`.

### Added
- **Production service-token verification** (`VentSsoServiceTokenVerifier`, replaces the development stand-in
  wherever `VENTSSO_ISSUER` is set): ventSSO `client_credentials` access tokens, RS256 against ventSSO's JWK set
  (cached; an unknown `kid` refetches once — key rotation), `iss` exact, `aud` = this deployment's resource address
  (`VENTPAY_SERVICE_TOKEN_AUDIENCE`, default `APP_URL` — `https://pay.ventureco.app` in production), `exp`/`nbf` with a 30 s leeway, `sub` =
  the client id, a `tenant_id` claim naming the ventPay tenant, scopes as `ventpay:<scope>`. The client row stays the
  ceiling and is asked on every request (revoked / unattested → 401); a token asking for no scope gets none; agent
  tokens (`act`) are refused; a lifetime over an hour is refused; ventSSO unreachable → 401 (fail closed, logged);
  an unknown `kid` refetches the JWKS once per `kid` a minute, five a minute in all. Without an issuer only the development
  verifier exists, and it still refuses outside local/testing.
- `GET /v1/subscriptions/{id}`, `POST /v1/subscriptions/{id}/cancel` (`at_period_end`, default `true`) and
  `POST /v1/subscriptions/{id}/resume` (`subscriptions.read` / `subscriptions.write`, Idempotency-Key). A second
  boundary cancellation and a resume of a subscription that is not ending write nothing.
- `GET /v1/entitlements` and `entitlement.changed` carry `cancel_at_period_end` (additive): a boundary cancellation
  and taking it back each give a new etag, a version bump and one `entitlement.changed`; no other snapshot's etag
  moved.
- `GET /v1/invoices?customer_ref=` (issued fiscal documents, newest first, cursor-paged) and
  `GET /v1/invoices/{id}/pdf` (the invoicer's own PDF from the archive; 409 `invoice-pdf-not-ready` until archived),
  new scope `invoices.read`.
- **Webhook signature v2** (`docs/webhook-consumers.md` 1.1): `X-VentPay-Signature-V2: t=…,v2=…` over
  `"{t}\n{event_id}\n{event_type}\n{body}"`, beside the unchanged v1; the probe sends it on both legs. KAT vector
  computed outside the code.
- `ventpay:register-service-client` — records a family app's ventSSO client (scopes, pinned `customer_ref` prefix,
  optional `--attest`).

### Changed
- **`customer_ref` prefix closed on both gaps:** a service client without a pinned prefix writes no `customer_ref`
  and sees no customer that carries one (it used to see and write everything); a person (`member`) may write a
  reference only under a prefix a live service client of the tenant holds. No production client was affected — no
  service token passed in production before this release.
- `SubscriptionAccess` holds the by-id visibility rules of every `/v1/subscriptions/{id}…` endpoint.

## [1.17.1] — 2026-10-22 — PHP 8.3.36 (PHP2Shell)

### Security
- The production image runs on `php:8.3.36-fpm-alpine3.23` (was `8.3.28`): PHP 8.3.36 fixes PHP2Shell
  (CVE-2026-109618, CVE-2026-109619, CVSS 9.2, unauthenticated remote code execution).
- Build-time npm dependencies past new high advisories (`npm audit fix`, lockfile only): `vite` 7.3.6 → 7.3.7
  (GHSA-9jrq-w75r-8gcw, GHSA-rq7h-c2jc-7f22, launch-editor GHSA-r825-w8mm-5pxw and others) and `follow-redirects`
  1.16.0 → 1.16.1 (GHSA-q3jh-wrc6-jgq8, GHSA-8r9p-f939-6h3c). Nothing else changes.

## [1.17.0] — 2026-10-17 — Unified UI v2

### Changed

- **Unified UI v2** (Figma "Venture Apps — Unified UI v2", 11 · ventPay): the admin runs on the family AppShell —
  `@venture-co-group/design` 2.1 + `@venture-co-group/ui` 2.1.2: a sidebar (Home · Customers · Money · Configure ·
  Platform, the tenant switch in its workspace menu), a top bar (breadcrumb, ⌘K palette, the test/live world, the bell,
  language, account menu) under the `app/pay` glow line; every screen on the shared page header, cards, tables, KPIs,
  banners and fields (no more VtGlassPanel). The world in view still tops every screen (ADR 0004 §7).
- Forms, Idempotency-Keys, confirm dialogs and the read-only live switches are unchanged; amounts come formatted from
  the backend. Screens beside the Figma and the deviations: `docs/screenshots/unified-v2/README.md`.

## [1.16.0] — 2026-10-16 — UI v2 in one package, and the Stripe fixtures recorded (A4)

One release by the owner's request: the rest of UI v2 (U3–U10, U12) and A4 together. Every
switch stays `false`.

### Added
- **Shell (U3, ADR 0010):** denser layout, profile menu (admin settings, sign-out, version), the
  test-world `VtModeBanner`, a Cmd/Ctrl+K command palette on `POST /admin/search` (customers,
  payments, documents, fiscal numbers through each module's Domain query; tenant- and mode-scoped,
  role-filtered, 500 ms statement timeout, its own rate limit, the query never logged), and a
  notification centre fed by the outbox alarms (`admin_notifications`).
- **Dashboard (U4):** MRR hero with a 30-day revenue sparkline, quick actions by role, per-currency
  cards with the HUF equivalent and a stale-rate badge, MRR movement (new and churn), the dunning
  funnel, an exchange-rate alert on a daily move above 1.5% (`FX_ALERT_STEP_BASIS_POINTS`, owner
  2026-10-16; the rate guard is unchanged). Every figure from the backend, formatted; query count bounded.
- **Lists (U5):** URL-held filters, saved views per administrator (`admin_saved_views`), CSV export
  of the filtered list — streamed when small, queued above 2 000 rows (`admin_exports`, local disk
  until ventVault, expiring, requester-only), formula-escaped, amounts as text and minor units —
  and a deep-linkable drawer (`?open=`) with the resource's timeline.
- **Customer and payment detail (U6):** the next invoice from the billing run's own calculator
  (`BillingRun::previewNext`, no second calculator), payments grouped by day, the money rail with
  step times, card brand, last four and **expiry** (D1: only from the provider's queried-back
  object; `payment_methods.exp_month/exp_year`; never in logs, audit or outgoing events), fee
  breakdown, the fiscal PDF state, and the quotation the document was booked at. The preview never
  calls VIES from a page load: it answers from a check on file, or says the tax awaits one.
- **Catalogue wizards (U7):** plan (version, prices, publish), coupon, token package — on the
  existing Catalog contracts, decimal text parsed by the backend (`DecimalAmount`, property-tested).
- **Connector panels (U8):** read-only state per gateway, invoicer, FX source, ventMail and
  ventVault, and a connection test per connector (`GET /v1/account` on Stripe, a creating-nothing
  query on the invoicer, the latest quotation's age). Finance sees the page; the writes stay owner.
- **Role limits, step-up, money actions (U9, ADR 0005/0006):** `role_limits` and a locked daily
  reservation (`role_limit_usages`); the admin refund and credit note with a reason by reference;
  the step-up verifier refuses until ventSSO provides one (D11, fail-closed — above 100 000 Ft no
  admin refund); `/v1` is untouched (D14). Daily limit 500 000 Ft per non-owner role (#128, owner
  2026-10-16); a tenant created later has no row until the owner sets one, so only the owner
  refunds there. Amounts are typed as decimal text and read with the currency's exponent.
  Read-only member list, last-owner guard, and the owner's restore after a lost dispute
  (#105 (b)).
- **Customer notifications (U10):** which events notify the customer through which ventMail
  template, the variables ventPay sends (a contract test keeps the list equal to the payload), a
  payload preview, a ventMail deep link, and the owner's switch per notification
  (`notification_settings`).
- **Audit and developer log (U12):** the audit on a table with filters and a timeline; a redacted
  `/v1` request log kept 30 days (`api_request_logs`, no IP column), outbound webhook deliveries
  with the owner's resend, and the inbound gateway events of the tenant's own accounts.

### Changed
- **Stripe fixtures recorded from the test sandbox (A4, HUMAN-QUEUE #21):** 23 real responses
  (API `2025-08-27.basil`), redacted by the recorder (client secrets, every `pay.stripe.com` URL,
  query strings, fingerprints, dashboard links); `rate_limited.json` stays synthetic.
- **Two adapter fixes the recordings found:** a dispute id is `du_…` as well as `dp_…`; an
  off-session `authentication_required` leaves the intent in `requires_payment_method` and is now
  read as RequiresAction on both the confirm and the re-query.

### Security
- Review fixes before release: embedded IPv6 redacted (prohibition 12); expired export files swept
  by `ventpay:prune-kernel`; the request-log redaction closes card-ish keys inside JSON strings,
  camelCase capability URLs, PSP ids in text and the stored Idempotency-Key; the export download
  re-checks the list's role; the step-up evidence is claimed before money moves.

## [1.15.0] — 2026-10-15 — the rest of the owner's answers, in one release (go-live A14, A15, A13c)

One release by the owner's request: the A14, A15 and A13c packets together, with `@venture-co-group/ui` 0.4.0
(U1) beside it. v1.14.0 was never tagged.

### Added
- **Realised exchange differences** (ADR 0011, owner decisions 2026-10-15): a foreign-currency receivable (1200) or
  refund liability (2400) is a position per document and currency; an increase opens a FIFO lot with its own forints
  (`fx_lots`), a decrease takes the oldest lots, and the forint difference is booked on its own HUF entry against the
  new **4800 Árfolyamnyereség** / **5400 Árfolyamveszteség** (`journal_entries.realises_entry_id`,
  `realises_currency`) — the one-currency-per-entry rule stays whole. Property-tested (`FifoConsumption`); golden `36`.
- **The credit note converts at its own day's rate** (#70 (b), owner decision 2026-10-15, replacing 2026-09-28):
  revenue and VAT come off at the correction's rate; the receivable's difference is realised. Voids, write-offs and
  VAT reversals still convert at the finalisation's quotation.
- **Period-end revaluation** (`ventpay:revalue-fx`, yearly for the balance-sheet date; owner: "kell átértékelés"):
  open lots and the provider balance (1100) per foreign currency at the quotation of the day, citing it (`fx_rate_id`);
  lots carry the new value. Per-currency balances leave the forint adjustments out, so the provider reconciliation is
  unchanged; an entry that moved an exchange position is not reversed on its own.
- **Money on a written-off claim** (#91, B3): other income (new **4900 Egyéb bevétel**), the VAT restored where it was
  reversed or clearing the receivable where it stands, the excess owed back — recorded on the document under its lock
  (`recovered_minor`, `recovered_tax_minor`, `billing_document_recoveries` once per payment), split cumulatively
  (`RecoverySplit`, property-tested), and the VAT reversal takes off only what was not recovered. Goldens `34`, `35`.
  A refund of a recovered payment logs an error for a hand-booked offset; a recovery in another currency than the
  claim is not split, and says so.
- **A returned refund becomes customer credit** (#93 (b)): `customer_credits`, opened on `payment.refund_reversed`
  (which now publishes `customer_id`), applied oldest first to the customer's next document it covers WHOLE, which it
  then pays without a charge — `billing_document.credit_applied`, 2400 D / 1200 K, a settlement, not a discount (golden
  `33`). A part-settled open document is never made (A15 security review); a later credit note treats the credit as
  paid.
- **ventPay's own 3DS link** (#25/#90 (a)): `payment.requires_action` carries `/r/{token}`, never the provider's
  address (a capability); `payment_action_links` keeps the token as a hash and the address encrypted, for
  `PAYMENTS_ACTION_LINK_HOURS` (24). 302 / 410 / 404, nothing else.

### Changed
- **Live events are held, not refused, while live payments are off** (HUMAN-QUEUE #136 (b), owner decision 2026-10-15):
  the live webhook secret verifies whatever the switch says; the event is stored and answered, and neither the
  controller nor the processor acts on it. `ventpay:process-held-live-events` (hourly, a no-op while off) queues them
  once the switch is on, and the processor asks the provider for each object's state then. Before, a refund or a
  dispute sent while the switch was back off was lost after the provider's three days of retries.
- **The entitlement ladder waits for money in flight** (#67): no step against access and no write-off while a
  `processing` payment is out for the document (`Payments::hasMoneyInFlightFor`). `requires_action` is not in flight —
  the customer still has to act — and the ladder goes on.
- **A lost dispute's `unpaid` subscription has an end** (#105): (a) cancelled after `cancel_after_days` (30), on its own
  clock in `dunning_dispute_holds` — a paid document has no dunning process, so nothing moved it before; (b) restored
  only by an owner or finance person with a reason (`ventpay:restore-after-lost-dispute`, reason by reference in the
  audit; the admin button is a UI v2 packet); (c) a dispute on an earlier period's document no longer moves a
  subscription that is paid up today.

## [1.13.0] — 2026-10-15 — the old free-text columns dropped (go-live A13b)

### Removed
- **`gateway_accounts.new_charges_stopped_reason` and `usage_records.void_reason`** (HUMAN-QUEUE #108, DESTRUCTIVE,
  owner approval 2026-10-15): emptied and dropped. Their reasons live in `reasons` by reference since v1.10.0, and
  v1.12.0 is the first release that names neither column — it must be the one serving when this migrates. Each
  table's "has a reason" CHECK keeps the half that survives (a running account or a live record holds no reference);
  a stop or void from before the reference keeps its state and loses its text. `down()` brings the columns back empty.

## [1.12.0] — 2026-10-15 — money on closed documents booked; documents kept eight years (go-live A13)

### Added
- **Money on a voided or fully credited document is booked as owed back** (HUMAN-QUEUE #85, owner decision
  2026-10-15): `payment.received_on_closed_document`, 1100 D / 2400 K, beside the `payment.money_after_close` alarm —
  the runbook's refund then clears that same liability instead of leaving a dangling reversed line. Deterministic id (a replay after the outbox row is pruned books nothing twice) and the settlement's quotation. Golden `32`.
- **The monthly export keeps the documents too** (#114 (c), B3 #8 — everything eight years): `ventpay:export-ledger`
  writes `ventpay-documents-<month>.csv` + SHA-256 beside the ledger file — the documents finalised in the month, a row
  per line, and the credit notes raised in it. venture-infra `ledger-export.sh` packs it into the same archive.

### Fixed
- **v1.11.0 was not yet the release #108 needs**: the connectors screen still selected the old stop-reason column by
  name. It no longer does, and a contract test refuses any naming of the two columns; the drop follows in the next
  release.

## [1.11.0] — 2026-10-15 — the owner's answers, first batch (go-live A12)

### Changed
- **Card country corroborates, domestically and outside the Union** (owner decision 2026-10-15, HUMAN-QUEUE #107): a
  card issued in another country than the customer's (Revolut, Wise) is no longer a contradiction there — it counts
  where it agrees and is not weighed where it does not; the billing address decides. Across a Union border it still
  contradicts. The indication is recorded with the decision either way.
- **An invoice billed in advance is supplied on the day it is raised** (#119 (d), B4): `SupplyDate` is the earlier of
  the period's last day and the day the document was raised — unchanged in arrears; in advance the issue day, for the
  fulfilment date, the due date and the tax rate alike.
- **A token package's invoice names the package** (#84, #82 (c), B3): the line is the package's name, the note says
  "Egycélú utalvány (Áfa tv. 18/A. §)" (`SZAMLAZZ_VOUCHER_NOTE`), ahead of any tax reference.
- **MNB over plain HTTP** (#5): the default endpoint is `http://www.mnb.hu/arfolyamok.asmx` — the service answers
  every https POST with 404; the daily step guard is the mitigation.
- **The old free-text columns are neither read nor written** (#108, release A): a stop from before the reference
  shows no reason and is cleared on resume; the columns are dropped in the next release (owner approval).

### Docs
- Every answer of 2026-10-15 recorded in HUMAN-QUEUE (#1, #4, #5, #22, #45, #79, #84, #89, #106 closed) and the
  decided-but-unbuilt items in BACKLOG (A13 ledger, A14 payments and dunning).

## [1.10.0] — 2026-10-15 — outbound pinning and free text on a retention (go-live A11)

### Security
- **Outbound webhooks connect to the address that was checked** (HUMAN-QUEUE #102): the endpoint's name is resolved
  once, every address it gives is checked, and the connection is pinned to the first (`CURLOPT_RESOLVE`) — a name
  re-pointed at 127.0.0.1 between the check and the send (DNS rebinding) no longer reaches it. Delivery and the
  wizard's probe alike.

### Added
- **CI migrates the way production does** (HUMAN-QUEUE #80 (b)): a job with a NON-superuser schema owner, example rows,
  and the recent migrations walked back and forward over that data — the shape of every production deploy, and the
  one the superuser CI owner could never show (the v1.6.0 failure). Negative control: the v1.6.0 foreign-key
  migration fails in this job with the same 23503 it failed with in production.

### Changed
- **Free text on a retention** (#108 (a)(b)): a gateway account's stop reason and a usage record's void reason live
  in `reasons` — pruned on that table's retention, and a forget clears the customer's — and the rows keep only the
  reference. The old text columns are no longer written; dropping them is a separate, approved step.

## [1.9.0] — 2026-10-15 — invoicing and tax evidence before INVOICING_LIVE (go-live A7)

### Added
- **The EU buyer's VAT number goes in its own field** (`adoszamEU`), not the Hungarian `adoszam`: a domestic and a
  community number are printed in different places, and the community one in the domestic place is a wrong invoice
  (HUMAN-QUEUE #78/#119). Schema-validated against the Számlázz.hu XSD.
- **Reverse charge needs the right name too** (#75, 282/2011/EU vhr. 18. cikk (1) a)): the VIES answer's trader name is
  kept with the check, and a valid number whose name is not the buyer's sends the document to a person
  (`vies_name_mismatch`). Lenient on spelling, accents and legal form; strict on the words that remain. A member
  state that does not disclose the name is not a mismatch.
- **The card's issuing country is tax evidence** (#107 (a)): read from the provider's answer about the card (a
  country code — not card data), stored with the payment method, cleared on forget. Beside the billing address it
  gives a cross-border consumer the two agreeing pieces the rules ask for; a card from elsewhere is a contradiction a
  person looks at. A contract test holds `acceptMandate()`'s country to server-side sources (#107 (b)).
- **A paid document knows when** (`paid_at`, #88): a token lot's lifetime and the cycle's self-healing credit run from
  the payment, not from a late credit; a paid order still not credited past the look-back raises
  `token_order.paid_not_credited`, once. The freeze trigger writes `paid_at` once, on `open → paid`.

## [1.8.0] — 2026-10-14 — the payment chain's quiet edges made loud (go-live A5)

### Fixed
- **A charge in EUR settled in HUF reconciles.** Stripe books the converted amount to the fillér (20.32 EUR →
  739841, i.e. 7 398.41 Ft); the adapter read that as "not divisible" and dropped the whole balance transaction
  as unreadable, so the succeeded EUR payment stayed open as an `unknown_transaction` (E2E 2026-10-13). A
  converted movement now keeps its exact presentment amount — what the reconciliation compares — and rounds the
  settlement figure to whole forints once, as the fee already was; a same-currency movement stays strict.

### Added
- **A failed scheduled job reaches the error log** (HUMAN-QUEUE #60 (b)): a job that threw and a command that
  returned non-zero both, with the task's name — where the outbox alarms already go.
- **`ventpay:check-stuck-payments`** (hourly): a payment left in `requires_confirmation` past
  `PAYMENTS_STUCK_CONFIRMATION_MINUTES` (30) raises `payment.stuck_unconfirmed`, once per claim, on the alarm
  list (#86). Only the alarm — resolving it moves money and waits for its own decision.
- **`billing_document.awaiting_payment_method`**, once per document, when the billing cycle finds no usable
  card (#76 (a)): the first-charge window closes in a week, and somebody is now told.
- **`ventpay:list-reversed-refunds`** (#93 (a)): refunds the provider paid out and then reversed — each
  customer is owed that amount again.

## [1.7.0] — 2026-10-14 — the world in view (U2c)

### Added
- **The admin's world switch** (ADR 0004 §7): the mode badge in the top bar is a menu — test or live — kept in
  the session. A thin amber bar tops every screen while looking at the test world, a red one while real money
  moves. The live world can be looked at before payments are live (it is empty); writing to it then is
  refused (`409 live-mode-unavailable`). The shared admin prop `shell` gains `paymentsLive`; `shell.mode` is
  now the world in view.
- **`/v1/reporting/*` take `livemode`** (additive): without it a report reads the credential's own world — so
  no existing caller sees a change —, a live credential may ask for test with `livemode=false`, and a test
  credential asking for live gets `403` (a test key never reads real revenue). The answer names its world in
  the `Ventpay-Livemode` header. OpenAPI (header, 403, 422) and SDK types updated.
- Audit rows record the world they were written in (`audit_logs.livemode`).

### Changed
- **The test world never sends mail**, whatever `VENTMAIL_ENABLED` says: the mailer logs and drops it, and a
  test-world message already queued is marked `suppressed` by the sending job.
- The admin's gateway stop/resume reaches only the account of the world in view.
- `set-secret.sh` trims the space or carriage return a pasted value brings along (it refused such a paste as
  "characters a key cannot have").

## [1.6.1] — 2026-10-14 — the world-aware keys validate on production

### Fixed
- The `v1.6.0` migration that adds the world-aware foreign keys failed on production: `VALIDATE` reads as
  the schema owner, `FORCE ROW LEVEL SECURITY` binds a non-superuser owner, and with no tenant bound the
  parent table looked empty — every existing journal line "violated" the key. FORCE is now lifted on both
  tables for the length of the check and restored in the same transaction (the PR #101 / U2a pattern). Dev
  and CI never showed it: their owner is a superuser. The `v1.6.0` deploy stopped before switching, `v1.4.1`
  kept serving; the isolation migration was rolled back and `v1.5.0` deployed in between.

## [1.6.0] — 2026-10-14 — test and live kept apart; test-mode invoicing on the Számlázz.hu test account

### Added
- **Test/live isolation in the database (ADR 0004, U2b-1).** Every mode-scoped table takes its `livemode`
  from the session (`ventpay.livemode`, set with the tenant) and carries a restrictive `mode_isolation`
  policy for the application role: a test reader never sees a live row, and a row cannot be written into
  the other world. An insert with no world bound fails instead of landing in test. The ledger balance
  snapshot is keyed and filtered by world.
- **The mode is required** everywhere a tenant is bound (`TenantContext::bind/runFor`). `/v1` callers get
  their service client's world (`service_clients.livemode`); a live client may read but not write while
  `PAYMENTS_LIVE` is off (`409 live-mode-unavailable`). The admin session has a world of its own (test by
  default until payments are live; the switch is U2c). Queued jobs carry their world; the outbox relays both;
  sweeps (billing, dunning, reconciliation…) run per world — live only with `PAYMENTS_LIVE`; operator
  commands take `--mode` (required once payments are live). `ventpay:export-ledger` exports the live world by
  default, the test world with `--mode=test` into a `ventpay-ledger-test-…` file.
- **Stripe per world (U2b-2).** `STRIPE_SECRET` is the test world's key and accepts only test keys; the live
  world has `STRIPE_LIVE_SECRET` and `STRIPE_LIVE_WEBHOOK_SECRET`, allowed only with `PAYMENTS_LIVE=true` (the
  boot stops otherwise). The key is chosen and its prefix checked on every call. An inbound event's world is
  the world of the endpoint secret that verified it (`gateway_events.livemode`); an event whose `livemode`
  contradicts that secret is refused and alerted on. Gateway accounts are one per provider per world.
- Business keys are unique per world (customer external ref, idempotency key, gateway account), and the
  critical references (journal lines, subscriptions, payments, refunds, billing documents, payment methods)
  name their parent together with its world — a test row cannot point at a live parent, even past RLS.
- **Test-mode invoicing on the Számlázz.hu test account (A3, HUMAN-QUEUE #134).** With
  `SZAMLAZZ_TEST_AGENT_KEY` set, test-world documents are issued on the test account with its own key and the
  `TEST` number prefix (`SZAMLAZZ_TEST_INVOICE_PREFIX`); without it, the NullInvoicer as before. The live key
  is never used for the test world. One active invoicer per world; `ventpay:register-invoicer-account`
  records and activates it.
- `set-secret.sh` knows `STRIPE_LIVE_SECRET`, `STRIPE_LIVE_WEBHOOK_SECRET` and `SZAMLAZZ_TEST_AGENT_KEY`.

### Changed
- `ventpay:verify-deployment` lets a live switch through only with both halves of U2b in place.

## [1.5.0] — 2026-10-14 — test/live mode on the row (U2a)

### Added
- `livemode` on every financial table (a constant default, no row rewritten) and the mode in the tenant
  context, mirrored onto the database session (ADR 0004, release A). No behaviour change.

## [1.4.1] — 2026-10-14 — dunning.started once

### Fixed
- `dunning.started` went out again on every failed retry of the same dunning process, so a consumer app
  (ventMail) would mail "your payment failed" more than once. It is announced once, when the process opens.
  Found by the Stripe test-mode E2E (HUMAN-QUEUE #109 (b)).

## [1.4.0] — 2026-10-13 — the admin in the family's shape

### Changed
- **The admin shell is the family's** (ventSec, ventMail): a sticky glass top bar instead of the cramped
  sidebar — the screens in four groups (Overview, Customers, Money, Setup) with a line on each, the tenant
  in view with a switcher on every screen, a test/live badge (and a thin bar across the top while payments
  are live), a language picker (HU/EN, remembered per browser) and an avatar menu with sign-out and the
  build. The platform view is offered to owners only. Below a tablet width the groups fold into one menu.
- The family's typefaces (Inter, Space Grotesk, JetBrains Mono) are loaded — until now every screen fell
  back to the system font — **self-hosted** from `@venture-co-group/design` 0.4.0 (no third-party font
  host, so no visitor address goes to one; the CSP's Google hosts are gone). The page behind the app is
  never white. ventSSO's part: `docs/handoff/ventsso-fonts.md`.
- One title size for every screen.

### Added
- Shared admin prop `shell` (signed-in only): version, mode, the tenant in view and the selectable tenants.
- `tests/e2e/shell.spec.ts`: navigation through a group, the tenant switch, the mode badge, owner-only
  platform, and no sideways scroll on a phone.

## [1.3.3] — 2026-10-13 — admin rate limit

### Fixed
- Clicking through the admin answered **429 Too Many Requests** after a handful of pages: every screen
  shared the ten-a-minute ceiling sized for the platform view. Admin screens now allow 120 a minute per
  signed-in person (`VENTPAY_ADMIN_RATE_LIMIT`); the platform view keeps its own ten
  (`VENTPAY_ADMIN_PLATFORM_RATE_LIMIT`), because it runs a report per tenant.

## [1.3.2] — 2026-10-13 — ventSSO access token without a key id

### Fixed
- **Every ventSSO sign-in was still refused** ("\"kid\" empty"): ventSSO's access token (Laravel Passport)
  names no signing key. A token without a `kid` is now verified against the issuer's own published keys in
  turn — only a bad signature moves on; expiry and the rest are enforced as before, and a key outside the
  issuer's set is never accepted.

## [1.3.1] — 2026-10-13 — admin entry

### Fixed
- **Every ventSSO sign-in was refused** ("ID token rejected: no expiry"): ventSSO's tokens carry a
  fractional `exp` (a NumericDate, RFC 7519), and the check accepted only an integer.
- The refusal and integration screens were 128px wide (`--vt-space-32` alone), spilling their text and
  button out of the panel.

### Changed
- `/` redirects to `/admin`; a signed-out read of an admin page goes straight to the ventSSO sign-in
  (`/auth/login?to=…`; an Inertia visit gets a full-page location). A signed-out write still answers 401.
- A sign-out that cannot end ventSSO's own session stops on `/auth/signed-out` instead of `/`, which would
  now sign the person straight back in.

## [1.3.0] — 2026-10-13 — paid upfront, business buyers, terms (HUMAN-QUEUE #119 (a)(b)(f), #113)

### Added
- **Billing in advance** (`VENTPAY_BILLING_TIMING=advance`, the deployment's setting; `arrears` stays the
  default): a period's fee is billed when the period starts, so the first period is billed and charged
  right after checkout (the billing pass is queued on activation). The period end still closes and rolls
  the period; a plan change made mid-period is prorated onto the next period's document, exactly once —
  deduplicated on the documents, so a switch between the two modes never bills a change twice. Metered
  prices stay in arrears. Past-due, trialing and incomplete subscriptions are not billed ahead. A change in
  a final period with nothing after it is logged for a person to settle. New column
  `subscriptions.advance_billed_period_start` (expand-only).
- `POST /v1/checkout-sessions` accepts `billing.company_name`, `billing.tax_number` and
  `billing.eu_vat_number` (`venture:company` claims). A new customer with a company name is created under
  it; both tax numbers are recorded, and the billing profile points at the national one for a Hungarian
  buyer and at the community VAT number for anyone else. `billing_missing` lists `tax_number` for a
  company without one.
- The invoice states the buyer's tax number: a Hungarian buyer's adószám, or another EU buyer's community
  VAT number — never a number in the wrong field.
- Terms acceptance on the checkout page when `VENTPAY_TERMS_URL` is set (Stripe `consent_collection`),
  with the immediate-start request the 14-day withdrawal rule needs. The mandate text names the terms
  version (`hosted-card-setup-2026-10b`). Draft ÁSZF: `docs/jog/aszf.md`.

## [1.2.1] — 2026-10-13 — fixes from the test-mode E2E

### Fixed
- `entitlement.changed` was written only when somebody READ the entitlement: a subscription change
  invalidated the cache and nothing more, so an app relying on the webhook (ventMail) never heard that a
  customer subscribed or left. The invalidation now recomputes the entitlement; an unchanged one stays
  silent.
- A payment method saved on Stripe's card page is accepted only if it is a card. The page offers whatever
  the account has switched on (BLIK, wallets), and every charge here asks for `card`.

## [1.2.0] — 2026-10-13 — checkout (HUMAN-QUEUE #119)

### Added
- **Checkout on the gateway's hosted page**: `POST /v1/checkout-sessions` (scope `checkout.write`,
  `Idempotency-Key`) creates the customer if the reference is new, prefills an empty billing address from
  the `venture:billing` claims the app passes through, creates the subscription `incomplete` and returns
  Stripe Checkout in **setup mode** (card saved for off-session use, nothing charged, card data stays at
  Stripe — SAQ-A). When Stripe confirms the card — asked back, never taken from the webhook — the card and
  its mandate are stored and the subscription becomes `active`; the first charge is the billing cycle's,
  at the end of the period.
- `POST /v1/billing-portal-sessions`: Stripe's card-replacement page (payment method update only); a card
  saved there arrives through `setup_intent.succeeded`, with a mandate.
- `ventpay:checkout <tenant> <customer_ref> <plan_version>`: the same path from the console (support,
  test-mode E2E); prints the page's address once.
- `deploy/stripe-portal-configuration.sh`; `deploy/stripe-webhook-endpoint.sh` now also brings an existing
  endpoint's events up to the routed list (`checkout.session.completed`, `checkout.session.expired`,
  `setup_intent.succeeded` added).

### Fixed
- **Every Stripe charge would have been refused**: the charge path sent ventPay's own customer id where
  Stripe expects its customer (`cus_…`). Charges now quote the Stripe customer from `gateway_customers`
  (one per customer, provider and mode — a test-mode customer is never quoted with a live key), created on
  first use with an idempotency key derived from the customer.
- Off-session (MIT) charges quoted ventPay's own mandate id as Stripe's `mandate` parameter, which Stripe
  refuses for cards; only Stripe's own `mandate_…` references are sent now.

## [1.1.0] — 2026-10-13 — test-mode charging, `invoice.issued`, ledger export

### Added
- `ChargingPolicy`: in test mode the billing cycle and token orders charge through a test-mode gateway with
  a test key (HUMAN-QUEUE #109 b); never through the Null driver in production.
- `ventpay:register-gateway-account <tenant> [--replace]`: records the account behind the configured key.
- `invoice.issued` webhook event, additive (HUMAN-QUEUE #120).
- `ventpay:export-ledger --month`: monthly ledger CSV + SHA-256 for the 8-year archive (HUMAN-QUEUE #114).
- `ventpay:seed-ventmail-catalog`: ventMail's real plans and prices (HUMAN-QUEUE #112).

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
