<?php

declare(strict_types=1);

return [

    // Addresses whose X-Forwarded-* headers are believed: in production the
    // trust box's edge Caddy (172.30.0.2/32). Empty trusts nobody.
    'trusted_proxies' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '')))
    )),

    // The release tag the image was built from (Dockerfile ARG VERSION).
    'version' => env('VENTPAY_VERSION', 'dev'),

    /*
     * Live switches. filter_var, not the raw env value: a switch arrives as
     * "false" from a .env file, as "" from PHPUnit and as a boolean from a
     * cached config, and a switch whose value is a non-empty string like
     * "off" must not read as on.
     */
    'live' => [
        'payments' => filter_var(env('PAYMENTS_LIVE', false), FILTER_VALIDATE_BOOLEAN),
        'invoicing' => filter_var(env('INVOICING_LIVE', false), FILTER_VALIDATE_BOOLEAN),
        'fx' => filter_var(env('FX_LIVE', false), FILTER_VALIDATE_BOOLEAN),
        'ledger_authoritative' => filter_var(env('LEDGER_AUTHORITATIVE', false), FILTER_VALIDATE_BOOLEAN),

        /*
         * Facilitator mode (specifikáció 2.3, 23.3) — the v2 switch.
         *
         * Today the money goes to the merchant's own provider account and
         * ventPay never holds it. In facilitator mode ventPay is the merchant
         * of record: it holds the money and owes it onward. That is the
         * difference between an orchestrator and a payment institution — so
         * not a configuration question but a licensed, human decision.
         */
        'facilitator' => filter_var(env('FACILITATOR_LIVE', false), FILTER_VALIDATE_BOOLEAN),

        /*
         * Connect (ADR 0012 10., owner decisions 2026-12-11): merchants' own
         * provider accounts and their guests' money, by direct charge — the
         * money never touches ventPay, so this is not FACILITATOR_LIVE. In the
         * live world every merchant operation needs it and is refused at run
         * time without it (`ConnectNotLive`, 409), not at boot: the platform's
         * live key is also the subscriptions' key. Only the contradiction —
         * on while PAYMENTS_LIVE is off — stops the boot.
         */
        'connect' => filter_var(env('CONNECT_LIVE', false), FILTER_VALIDATE_BOOLEAN),

        /*
         * The merchants' own invoicers, live (ADR 0012 8., 10.): the live
         * world's merchant invoicer calls reach the provider only with this.
         * Without it they are refused at run time (409
         * `invoicing-merchant-not-live`), not at boot. Only together with
         * CONNECT_LIVE — `verify-deployment` names the contradiction. A human
         * decision (HUMAN-QUEUE #155 (b)); never flipped from code.
         */
        'invoicing_merchant' => filter_var(env('INVOICING_MERCHANT_LIVE', false), FILTER_VALIDATE_BOOLEAN),

        /*
         * The self-service integration wizard (ADR 0003, owner decision
         * 2026-10-01) — false by default, like every other switch here. Off,
         * every `/admin/integrations*` route answers 404
         * (`RequireWizardEnabled`); the switch is never flipped from code
         * (ninth prohibition).
         */
        'wizard' => filter_var(env('WIZARD_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
     * The browser tests' switch. With APP_ENV=testing it registers the e2e
     * login route (routes/e2e.php); anywhere else it does nothing.
     */
    'e2e' => [
        'enabled' => filter_var(env('VENTPAY_E2E', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
     * The family KMS for connector secrets (ADR 0014): a secret a person types
     * into the admin is sealed with venture/kms on venture/crypto-core's native
     * library, under a key derived from a ROOT key per tenant and world.
     *
     * Nothing here has a default, and the ring is never in the repository:
     * deploy/set-secret.sh writes it on the box (`--generate <kid>` makes a key
     * there, from /dev/urandom, and prints nothing). Without the library or a
     * valid ring the Null sealer is bound and every secret keeps coming from
     * the environment, as before — the whole suite runs on neither.
     */
    'kms' => [
        // The crypto-core shared library the PHP FFI binding loads (set by the image).
        'library' => env('CRYPTO_CORE_LIBRARY'),
        // The root key ring: `kid:base64,kid:base64`, each key 32 bytes (a kid is 1-16 of a-z0-9).
        'keys' => env('VENTPAY_KMS_KEYS'),
        // The kid new secrets are sealed with; must be in the ring.
        'active_kid' => env('VENTPAY_KMS_ACTIVE_KID'),
    ],

    'family' => [
        'ventvault_enabled' => filter_var(env('VENTVAULT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'ventmail_enabled' => filter_var(env('VENTMAIL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'ventsso_issuer' => env('VENTSSO_ISSUER'),
    ],

    /*
     * The admin search (ADR 0010, ADR 0013).
     *
     * `driver` picks who answers the customer part of the palette: `postgres`
     * (the default, row level security does the scoping) or `meilisearch`.
     * It is a driver choice, not a live switch: with Meilisearch unset, down
     * or unreachable the Postgres search answers, so the whole suite and a
     * deployment run on zero credentials. Never changed from code.
     */
    'search' => [
        'driver' => env('SEARCH_DRIVER', 'postgres'),

        'meilisearch' => [
            'host' => env('MEILISEARCH_HOST'),
            // The application's key: RESTRICTED to `<prefix>-customers-*` and to search, documents
            // add/get/delete, indexes.create, settings.update and tasks.get (`ventpay:create-search-key`). Only from
            // the environment (set-secret.sh on the server).
            'key' => env('MEILISEARCH_KEY'),
            // The MASTER key. Present only in the ops container (meili.env), read by the one-off
            // `ventpay:create-search-key` and nothing else: it never reaches an app container.
            'master_key' => env('MEILISEARCH_MASTER_KEY'),
            // Seconds. The palette waits for this, then falls back to Postgres.
            'timeout' => (float) env('MEILISEARCH_TIMEOUT', 1.5),
            // Index uids are `<prefix>-customers-<tenant uuid>-<test|live>`.
            'index_prefix' => env('MEILISEARCH_INDEX_PREFIX', 'ventpay'),
            // Documents per request when (re)indexing.
            'batch' => 200,
            // The reindex waits for its last write task before it sweeps: poll every this many
            // milliseconds, give up (and fail the reindex) after this many seconds.
            'task_poll_ms' => 250,
            'task_wait_seconds' => 30,
        ],
    ],

    'tenancy' => [
        // Every table with a tenant_id belongs here; a contract test fails if
        // one is missing, because a table outside this list has no policy.
        'scoped_tables' => [
            'admin_notifications',
            'admin_saved_views',
            'admin_exports',
            'report_exports',
            'workspace_members',
            'kyc_profiles',
            'payouts',
            'billing_document_credits',
            'meters',
            'usage_records',
            'usage_reference_digests',
            'webhook_endpoints',
            'webhook_deliveries',
            'api_request_logs',
            'service_clients',
            'idempotency_keys',
            'audit_logs',
            'outbox_events',
            'mail_dispatches',
            'token_wallets',
            'token_transactions',
            'token_allocations',
            'entitlement_snapshots',
            'dunning_processes',
            'dunning_attempts',
            'journal_entries',
            'journal_lines',
            'products',
            'plans',
            'plan_versions',
            'prices',
            'price_tiers',
            'price_country_overrides',
            'features',
            'plan_features',
            'coupons',
            'discounts',
            'customers',
            'addresses',
            'tax_identities',
            'customer_billing_profiles',
            'subscriptions',
            'subscription_items',
            'subscription_schedules',
            'subscription_phases',
            'subscription_events',
            'billing_runs',
            'billing_documents',
            'billing_document_lines',
            'billing_run_items',
            'gateway_accounts',
            'gateway_account_stops',
            'payment_methods',
            'mandates',
            'payments',
            'payment_attempts',
            'refunds',
            'disputes',
            'dunning_dispute_holds',
            'notification_settings',
            'role_limits',
            'role_limit_usages',
            'tenant_terms',
            'tenant_settings',
            'customer_credits',
            'fx_lots',
            'billing_document_recoveries',
            'reconciliation_runs',
            'reconciliation_items',
            'accounting_periods',
            'vies_checks',
            'tax_determinations',
            'tax_evidences',
            'invoicer_accounts',
            'fiscal_documents',
            'fiscal_document_attempts',
            'fiscal_buyers',
            'token_compacted_keys',
            'token_packages',
            'token_package_prices',
            'integration_setups',
            'integration_probes',
            'reasons',
            'invoice_previews',
            'gateway_customers',
            'checkout_sessions',
            'step_up_challenges',
            // Connect V2a (ADR 0012).
            'merchants',
            'merchant_gateway_accounts',
            'merchant_onboarding_sessions',
            // Connect V2b (ADR 0012): the merchant-money mirror.
            'merchant_customers',
            'merchant_mandates',
            'merchant_payment_methods',
            'merchant_payments',
            'merchant_refunds',
            'merchant_disputes',
            // Connect V4c (ADR 0012 7.): the payment link.
            'merchant_payment_links',
            // Connect V6b (HUMAN-QUEUE #169 (b)): charges outside ventPay on a cloned card, observed.
            'merchant_off_platform_charges',
            // Connect V5a (ADR 0012 4., 7.): the tenant's allowed return origins.
            'tenant_return_urls',
            // Connect V7a (ADR 0012 8.): the merchants' own invoicer accounts.
            'merchant_invoicer_accounts',
            // Connect V7b (ADR 0012 8.): the merchants' fiscal documents and the guests' billing details.
            'merchant_fiscal_documents',
            'merchant_fiscal_buyers',
            // M7.5 (ADR 0009): the save-offer configuration and the cancellation requests.
            'save_offers',
            'cancellation_requests',
            // M7.6 (ADR 0007): the hosted card update links.
            'card_update_links',
            // M7.7 (ADR 0007): the public document links.
            'document_links',
            // M7.8b (ADR 0014): connector secrets, sealed.
            'gateway_account_secrets',
            'invoicer_account_secrets',
        ],
        'app_role' => env('DB_APP_ROLE', 'ventpay_app'),
        'session_variable' => 'ventpay.tenant_id',
        // The test/live world (ADR 0004): the session variable the mode is
        // mirrored onto, beside the tenant, and every scoped table in exactly
        // one of three categories — a contract test holds the partition.
        'mode_variable' => 'ventpay.livemode',
        // A row belongs to one world: `livemode boolean NOT NULL`; U2b filters by it.
        'mode_scoped_tables' => [
            'admin_notifications',
            'admin_saved_views',
            'admin_exports',
            'report_exports',
            'customers',
            'addresses',
            'tax_identities',
            'customer_billing_profiles',
            'fiscal_buyers',
            'subscriptions',
            'subscription_items',
            'subscription_schedules',
            'subscription_phases',
            'subscription_events',
            'discounts',
            'usage_records',
            'usage_reference_digests',
            'billing_runs',
            'billing_run_items',
            'billing_documents',
            'billing_document_lines',
            'billing_document_credits',
            'invoice_previews',
            'payment_methods',
            'mandates',
            'payments',
            'payment_attempts',
            'refunds',
            'disputes',
            'dunning_dispute_holds',
            'notification_settings',
            'role_limit_usages',
            'step_up_challenges',
            'merchants',
            'merchant_gateway_accounts',
            'merchant_onboarding_sessions',
            'merchant_customers',
            'merchant_mandates',
            'merchant_payment_methods',
            'merchant_payments',
            'merchant_refunds',
            'merchant_disputes',
            'merchant_payment_links',
            'merchant_off_platform_charges',
            'tenant_return_urls',
            'merchant_invoicer_accounts',
            'merchant_fiscal_documents',
            'merchant_fiscal_buyers',
            'cancellation_requests',
            'card_update_links',
            'document_links',
            'customer_credits',
            'fx_lots',
            'billing_document_recoveries',
            'api_request_logs',
            'gateway_customers',
            'checkout_sessions',
            'reconciliation_runs',
            'reconciliation_items',
            'journal_entries',
            'journal_lines',
            'accounting_periods',
            'dunning_processes',
            'dunning_attempts',
            'tax_determinations',
            'tax_evidences',
            'vies_checks',
            'fiscal_documents',
            'fiscal_document_attempts',
            'token_wallets',
            'token_transactions',
            'token_allocations',
            'token_compacted_keys',
            'entitlement_snapshots',
            'payouts',
            'webhook_endpoints',
            'webhook_deliveries',
            'outbox_events',
            'idempotency_keys',
            'mail_dispatches',
        ],
        // Says which world it is for, but both are listed (the connector panel shows both).
        'mode_attribute_tables' => [
            'gateway_accounts',
            'invoicer_accounts',
            'gateway_account_secrets',
            'invoicer_account_secrets',
            'service_clients',
            'audit_logs',
        ],
        // Shared by both worlds: the catalogue (owner decision, 2026-10-14), membership, setup.
        'mode_independent_tables' => [
            'products',
            'plans',
            'plan_versions',
            'prices',
            'price_tiers',
            'price_country_overrides',
            'features',
            'plan_features',
            'coupons',
            'token_packages',
            'token_package_prices',
            'meters',
            'workspace_members',
            'kyc_profiles',
            'integration_setups',
            'integration_probes',
            'reasons',
            'gateway_account_stops',
            'role_limits',
            'tenant_terms',
            'tenant_settings',
            'save_offers',
        ],
    ],

    'identity' => [
        // The ventSSO client whose roles count as ventPay roles.
        // ?: not the env() default: an empty VENTSSO_CLIENT_ID reaches config
        // as '' and would silently map every claim path to nothing.
        'client_role_key' => env('VENTSSO_CLIENT_NAME') ?: 'ventpay',
        // The signature-free development verifiers refuse to run without this.
        // filter_var, because a boolean arrives as "1" from PHPUnit, as "true"
        // from a .env file, and as true from a cached config.
        'dev_tokens' => filter_var(env('VENTPAY_DEV_TOKENS', false), FILTER_VALIDATE_BOOLEAN),
        'audience' => 'ventpay',
        // Ordered by decreasing authority; a role outside this list is ignored.
        'roles' => ['owner', 'admin', 'finance', 'support', 'readonly'],
        // ventSSO client-role names that mean a ventPay role. The ventpay
        // client in ventSSO issues superadmin / finance / viewer; the ranking
        // above stays the one source of what each may do.
        'role_aliases' => [
            'superadmin' => 'owner',
            'viewer' => 'readonly',
        ],

        /*
         * The step-up (ADR 0005): a fresh ventSSO second factor before an
         * admin money action above the threshold. ventSSO offers it since
         * v1.6.1 (`prompt=login`, `max_age`, `acr_values=urn:venture:acr:mfa`;
         * `ventsso/docs/integration/login-and-tokens.md` → Step-up), and the
         * owner asked for it on 2026-10-28 (D8, HUMAN-QUEUE #125).
         *
         * `enabled` can only CLOSE the door: false binds the verifier that
         * refuses everything above the threshold (no emergency path, D11). It
         * never opens anything — the evidence is checked either way.
         */
        'step_up' => [
            'enabled' => filter_var(env('VENTPAY_STEP_UP_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            // Strictly above this many minor units of HUF (100 000 Ft; HUF has
            // no minor part) a fresh step-up is required — the owner included.
            'threshold_minor' => 100_000,
            'reference_currency' => 'HUF',
            // `auth_time` must be at most this old (seconds); one challenge, one request.
            'max_age_seconds' => 300,
            // How long an opened challenge waits for the person to finish at ventSSO.
            'challenge_minutes' => 10,
            // RFC 8176: ventSSO puts `mfa` into `amr` after password + TOTP and
            // after a passkey, and never for an e-mailed code — check `amr ∋ mfa`.
            'mfa_amr' => ['mfa'],
            // What the request asks for (`acr_values`)…
            'acr_values' => env('VENTSSO_STEP_UP_ACR') ?: 'urn:venture:acr:mfa',
            // …and what the token's `acr` may say: the step-up level, or `phr`
            // after a passkey, which is stronger and satisfies it.
            'accepted_acr' => ['urn:venture:acr:mfa', 'phr'],
        ],

        /*
         * The browser sign-in (Authorization Code + PKCE, confidential client).
         * `client_id` is the OAuth client identifier ventSSO issued and the
         * `aud` every token must carry; `client_role_key` above is the client's
         * NAME, under which ventSSO puts its roles (resource_access.<name>).
         * The secret comes from the environment only.
         */
        'oidc' => [
            'client_id' => env('VENTSSO_CLIENT_ID') ?: null,
            'client_secret' => env('VENTSSO_CLIENT_SECRET') ?: null,
            'redirect_path' => '/auth/callback',
            'post_logout_path' => '/',
            // Clock skew between ventSSO and this box, in seconds.
            'leeway_seconds' => 60,
            // Discovery and JWKS are cached; an unknown `kid` refetches once.
            'cache_seconds' => 3600,
            'http_timeout_seconds' => 5,
            // An admin session ends this many hours after sign-in, however
            // active: roles are read at sign-in, and a role revoked in ventSSO
            // must not live on in a session that keeps being used.
            'max_session_hours' => 10,
        ],

        /*
         * The operator team in ventSSO (service member API, ventSSO v1.15.0,
         * HUMAN-QUEUE #126): the members of the ventPay operator organization
         * are listed, invited, re-roled and deactivated through ventSSO's
         * `/api/admin/v1/service/organizations/{org}/members`, with a
         * `client_credentials` token of an M2M client that holds
         * `members:read` and `members:write` and was granted that one
         * organization (`clients:grant-organization`).
         *
         * Not the sign-in client above: a second, machine client. All three of
         * organization, client and secret must be set, or ventPay runs on the
         * null driver (the team page reads "not connected", writes refuse).
         * The secret comes from the environment only (`set-secret.sh`).
         * `organization_id` is ventSSO's numeric organization id.
         */
        'membership' => [
            'organization_id' => env('VENTSSO_MEMBERS_ORGANIZATION_ID') ?: null,
            'client_id' => env('VENTSSO_MEMBERS_CLIENT_ID') ?: null,
            'client_secret' => env('VENTSSO_MEMBERS_CLIENT_SECRET') ?: null,
            // The Admin API's base address and the token's `resource`; empty:
            // `{VENTSSO_ISSUER}/api/admin/v1`. Optional, and it MUST be on the
            // issuer's origin (scheme, host, port): the bearer token and the client
            // secret are sent there. Any other origin → null driver, with a warning.
            'api_url' => env('VENTSSO_ADMIN_API_URL') ?: null,
            'http_timeout_seconds' => 5,
        ],

        /*
         * Family applications calling /v1 (Vemoa M3.4, 2026-10-23): ventSSO
         * `client_credentials` access tokens for the ventPay RESOURCE (RFC
         * 8707). ventSSO makes the requested `resource` the token's `aud`, and
         * a resource is an absolute URI — so the audience is this deployment's
         * own address, not the word "ventpay". Several, comma-separated, for a
         * move between addresses; an empty list refuses every token.
         *
         * Scopes travel in ventSSO's `namespace:action` form
         * (`ventpay:subscriptions.read`); the namespace is stripped and what
         * remains is checked against the client row, which stays the ceiling.
         */
        'service_tokens' => [
            'audiences' => array_values(array_filter(array_map(
                'trim',
                // Default: this deployment's own APP_URL — never a hard-coded
                // production address, so a dev or staging box sharing the
                // issuer does not accept production's tokens.
                explode(',', (string) (env('VENTPAY_SERVICE_TOKEN_AUDIENCE') ?: env('APP_URL', ''))),
            ))),
            'scope_namespace' => 'ventpay',
            // Smaller than the sign-in's: a machine token lives 15 minutes.
            'leeway_seconds' => 30,
        ],
    ],

    /*
     * Which adapter answers for each external capability. 'null' everywhere by
     * default: the system builds, boots and runs its whole test suite with
     * zero credentials (vezérelv 2.9). A non-null driver additionally needs
     * its live switch, which is a human decision.
     */
    /*
     * `?:` rather than an env() default: an empty PAYMENTS_DRIVER= line in a
     * .env file reaches config as '', which is neither 'null' nor a driver —
     * every payment request would then fail with a message about a switch.
     */
    /*
     * Connect (ADR 0012, owner decisions 2026-12-11): the countries and
     * currencies a merchant may have. Narrow on purpose until the sandbox
     * confirms them (HUMAN-QUEUE #148 (a): a Hungarian connected account and
     * HUF settlement are not yet verified against the provider).
     */
    // M7.5 (ADR 0009): the hosted cancellation page. A short life (ADR 0009:
    // "rövid lejárat"), one live address per subscription, one submit.
    'cancellation' => [
        'session_minutes' => 60,
        'rate_limit_per_minute' => 30,
    ],

    'connect' => [
        'countries' => ['HU'],
        'currencies' => ['HUF'],
        // Connect V4b: how old an unsettled off-session charge or opened
        // refund must be before the sweeper asks again (same key), and how
        // far back the daily reconciliation reads the merchants' charges.
        'sweep_after_minutes' => 10,
        'reconcile_days' => 30,
        // At most this many charges' refund lists a reconciliation run reads,
        // newest first: the provider's rate limit is shared with live calls.
        'reconcile_ceiling' => 500,
        // V4c (ADR 0012 7., 14. (d)): a payment link lives this long unless
        // the caller says otherwise, and never longer than the ceiling.
        'payment_link_default_days' => 7,
        'payment_link_max_days' => 14,
        // Review SHOULD 2: how many hosted pages one link may open, and the
        // page's per-token rate (per address: twice that).
        'payment_link_max_openings' => 20,
        // V6b: a cloned platform card whose first guest-present charge has not succeeded this
        // long after the guest agreed loses its mandate and is detached.
        'pending_clone_minutes' => 120,
        // V6b: the hosts a bank's 3-D Secure challenge page may be on, as named by the provider's
        // intent (the Stripe adapter keeps this list; anything else is no next step). Stripe's
        // documented redirect host is hooks.stripe.com. The live check is the #150 sandbox's.
        'challenge_hosts' => ['hooks.stripe.com'],
        'payment_link_rate_limit_per_minute' => 30,
        // The hosted page `/m/pay` sends the guest on to (through ventPay's
        // own `/r/` link): the one origin its form may lead to. CSP
        // `form-action` follows redirects, so it names the provider's page.
        'pay_page_form_action' => env('CONNECT_PAY_PAGE_FORM_ACTION', 'https://checkout.stripe.com'),
        // V5a (ADR 0012 4., 14. (c)): the hosted onboarding. Its link is
        // single-use and lives this long; the page's refresh nonce lives this
        // long from the moment the link is spent, and buys at most this many
        // secrets. The page's per-token and per-nonce rate (per address: twice).
        'hosted_onboarding_token_minutes' => 30,
        // Owner decision 2026-12-12 (ADR 0012 4., 7.): the hosted onboarding
        // has its own origin — a sibling of pay.ventureco.app, never the
        // admin's origin, because its page runs the provider's script. The
        // `hosted_url` is built from it; `/m/onboarding/*` is answered on its
        // host only, and that host answers nothing else.
        // No host baked in: `deploy/init-env.sh` writes https://onboard.ventureco.app.
        // Empty = the hosted onboarding is closed: /m/onboarding is 404 on every
        // host and no hosted session opens (409).
        'hosted_onboarding_url' => env('VENTPAY_HOSTED_ONBOARDING_URL', ''),
        // HUMAN-QUEUE #168 — owner decision 2026-12-12: at most this many
        // DECLINED off-session attempts per mandate per Europe/Budapest day;
        // the next attempt is refused (422 mandate-exceeded, failed_attempts)
        // before any write or provider call. Not a /v1 field.
        'mandate_failed_attempts_per_day' => 3,
        'hosted_onboarding_nonce_minutes' => 60,
        'hosted_onboarding_refresh_limit' => 20,
        'hosted_onboarding_rate_limit_per_minute' => 30,
    ],

    'payments' => [
        // How long a payment may sit in `requires_confirmation` before it is
        // no longer a confirmation in progress but a stuck claim (#86).
        'stuck_confirmation_minutes' => (int) env('PAYMENTS_STUCK_CONFIRMATION_MINUTES', 30),
        // The capture watchdog (owner decision 2026-11-05, option A): at most
        // this many payments per tenant and world a run; past it the run fails.
        'capture_watch_ceiling' => 5000,
        // How long ventPay's own challenge link (/r/{token}) leads to the
        // provider's challenge (HUMAN-QUEUE #25/#90 a). A day: an off-session
        // renewal's customer reads the email the next morning.
        'action_link_hours' => (int) env('PAYMENTS_ACTION_LINK_HOURS', 24),
        // How long the /r/{token} link a billing-portal session answers with
        // leads to the provider's portal page (v1.33.0). Short, because the
        // provider's portal session is short-lived: the consumer redirects the
        // customer at once. To be re-checked against the sandbox (#150).
        'portal_link_minutes' => (int) env('PAYMENTS_PORTAL_LINK_MINUTES', 5),
        // M7.6 (ADR 0007): the hosted card update link, /p/card/{token}.
        // 72 hours and single use (ADR 0007); throttled per token and per
        // address (HMAC-keyed); at most this many provider pages per link —
        // past it, a new link. The page's form may lead only to itself and to
        // the provider's hosted page (CSP `form-action` follows redirects).
        'card_update' => [
            'link_hours' => 72,
            'rate_limit_per_minute' => 30,
            'max_checkouts' => 10,
            'form_action' => env('CONNECT_PAY_PAGE_FORM_ACTION', 'https://checkout.stripe.com'),
        ],
        'driver' => env('PAYMENTS_DRIVER') ?: 'null',

        // M7.12: how long an expected payout day read from the gateway is
        // kept (seconds). The provider's schedule changes rarely.
        'expected_payout_cache_seconds' => (int) env('EXPECTED_PAYOUT_CACHE_SECONDS', 3600),
        // The read path only (never the money-moving calls): a short leash.
        'expected_payout_timeout_seconds' => (int) env('EXPECTED_PAYOUT_TIMEOUT_SECONDS', 3),
        'expected_payout_connect_timeout_seconds' => (int) env('EXPECTED_PAYOUT_CONNECT_TIMEOUT_SECONDS', 2),

        // The consent a card saved on the hosted checkout carries
        // (HUMAN-QUEUE #119, specifikáció 12.3): shown on the provider's page
        // above the button, word for word, and recorded as the mandate. A new wording is a new version, never an edit — a mandate
        // answers a dispute with the text the customer actually saw.
        // Two texts: the plain one while no terms are shown on the page, and
        // one naming the terms by version once the customer accepts them
        // there (HUMAN-QUEUE #113, #119 (f)) — recorded only when the
        // provider reports the acceptance. A new terms version is a new
        // `text_version`; mandates already accepted keep theirs.
        'checkout_mandate' => [
            'text_version' => 'hosted-card-setup-2026-10',
            'text' => 'By saving this card the customer allows the merchant to charge it for future '
                .'payments of the subscription in accordance with the merchant\'s terms, until the '
                .'subscription ends or the card is removed.',
            // `-10b` named the ÁSZF draft's version 2026-10-13; the published
            // ÁSZF is version 1.0 (owner, 2026-10-28) — a new wording, so a
            // new text version. Mandates already accepted keep `-10b`.
            'with_terms' => [
                'text_version' => 'hosted-card-setup-2026-10d',
                'text' => 'By saving this card you allow the merchant to charge it for the subscription\'s '
                    .'recurring fees, at the times and in the amounts set out in the merchant\'s Terms of '
                    .'Service (version 1.0), until the subscription ends or the card is removed.',
            ],
            // A tenant's OWN terms (owner decision D5, 2026-10-26): the same
            // consent in Hungarian, naming the tenant's version (`:version`,
            // filled in; the stored mandate keeps the text as shown).
            'with_tenant_terms' => [
                'text_version' => 'hosted-card-setup-2026-10c',
                'text' => 'A kártya mentésével hozzájárulsz, hogy a kereskedő az előfizetés ismétlődő díjait '
                    .'erről a kártyáról terhelje, az Általános Szerződési Feltételeiben (:version verzió) '
                    .'meghatározott időpontokban és összegekben, amíg az előfizetés meg nem szűnik vagy a '
                    .'kártyát el nem távolítod.',
            ],
        ],

        // The Terms of Service (ÁSZF) the customer accepts on the checkout
        // page. Published by ventPay itself since 2026-10-28 (`ventpay.legal`
        // below): https://pay.ventureco.app/aszf/1.0. Empty URL: no acceptance
        // is asked for. `version` must be the published version the URL names
        // (`ventpay.legal.documents.aszf.current`).
        'terms' => [
            'url' => env('VENTPAY_TERMS_URL', ''),
            'version' => '1.0',
            'acceptance_text' => 'I accept the [Terms of Service](:url) (version :version). I ask for the '
                .'service to start now, and I acknowledge that if I withdraw within 14 days I pay for '
                .'the part already provided.',
            // A tenant's own terms (`ventpay:set-tenant-terms`, D5) use this
            // Hungarian sentence unless the tenant set its own. Wording to
            // be confirmed with the ÁSZF (#113).
            'tenant_acceptance_text' => 'Elfogadom az [Általános Szerződési Feltételeket](:url) (:version verzió). '
                .'Kérem a szolgáltatás azonnali megkezdését, és tudomásul veszem, hogy ha 14 napon belül '
                .'elállok, az addig teljesített szolgáltatás arányos díját megfizetem.',
        ],

        'stripe' => [
            // Secrets come from the environment and nowhere else. There is no
            // per-tenant key yet: that needs @venture/kms envelope encryption
            // (specifikáció 21.2), which is not live — HUMAN-QUEUE #22.
            //
            // Two slots, one per world (ADR 0004 §9): the TEST slot takes only
            // sk_test_/rk_test_ keys, the LIVE slot only sk_live_/rk_live_
            // ones, and the live slot may be filled only with PAYMENTS_LIVE on
            // — otherwise the boot stops (CLAUDE.md §13). Each world has its
            // own webhook endpoint, so its own signing secret too.
            'secret' => env('STRIPE_SECRET', ''),
            'webhook_secret' => env('STRIPE_WEBHOOK_SECRET', ''),
            'live_secret' => env('STRIPE_LIVE_SECRET', ''),
            // Connect V3a: the embedded components load with the platform's
            // publishable key (public by design, not a secret).
            'publishable_key' => env('STRIPE_PUBLISHABLE_KEY', ''),
            'live_publishable_key' => env('STRIPE_LIVE_PUBLISHABLE_KEY', ''),
            // Connect V3b (ADR 0012 11.): the connected-accounts endpoint's own
            // signing secrets, one per world, set with set-secret.sh.
            'connect_webhook_secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET', ''),
            'live_connect_webhook_secret' => env('STRIPE_LIVE_CONNECT_WEBHOOK_SECRET', ''),
            'live_webhook_secret' => env('STRIPE_LIVE_WEBHOOK_SECRET', ''),
            // Pinned, not "whatever the account is set to": Stripe changes
            // response shapes between versions, and a dashboard click must not
            // change what the adapter parses.
            'api_version' => env('STRIPE_API_VERSION', '2025-08-27.basil'),
            // Specifikáció 12.5.
            'webhook_tolerance_seconds' => 300,
            // The card-replacement page's configuration (HUMAN-QUEUE #119),
            // the TEST world's. Empty: no card page (fail closed, never the
            // account's default); `deploy/stripe-portal-configuration.sh`
            // creates one that allows nothing but a card change.
            'portal_configuration' => env('STRIPE_PORTAL_CONFIGURATION', ''),
            // The live world's own (a configuration belongs to one Stripe
            // mode): `stripe-portal-configuration.sh --live`. Never falls
            // back to the test one.
            'live_portal_configuration' => env('STRIPE_LIVE_PORTAL_CONFIGURATION', ''),
        ],

        /*
         * A második gateway — a fázis lakmusztesztje (fejlesztési terv M6).
         *
         * Magyar szolgáltató, forintra és a család vevőkörére; és azért ő,
         * mert ALÁÍRJA a visszahívásait. Egy szolgáltató, ami nem ír alá,
         * a bejövő webhook biztonsági kapuját írná át — az a
         * `WebhookVerification` ma pontosan két állapotot ismer, hiteles vagy
         * hamisítvány —, és egy ilyen döntés nem lehet egy adapter
         * mellékhatása. Az esetet a BACKLOG rögzíti.
         */
        'simplepay' => [
            'merchant' => env('SIMPLEPAY_MERCHANT', ''),
            'secret' => env('SIMPLEPAY_SECRET_KEY', ''),
            // A sandbox és az éles URL külön kulcs, nem egy kapcsoló: egy
            // elgépelt logikai érték nem küldhet éles pénzt sandboxba vagy
            // fordítva.
            //
            // Az alapértelmezés a SANDBOX. Mivel az élesség ebből a hosztból
            // következik, egy éles alapérték azt jelentené, hogy a be nem
            // állított konfiguráció az éles világra mutat — a rossz irányba
            // tévedés.
            'endpoint' => env('SIMPLEPAY_ENDPOINT', 'https://sandbox.simplepay.hu/payment/v2'),
        ],

        /*
         * Elavon Payment Gateway (tulajdonosi döntés, 2026-11-01): bérlőnként
         * választható gateway (`ventpay:activate-gateway`); a Vemoa-előfizetés
         * ezen megy. A kulcs telepítésenként env-ből jön, mint a Stripe-é
         * (HUMAN-QUEUE #22), két résben: a SANDBOX és a PRODUCTION világé.
         * Az Elavon kulcsa nem hordozza a módját — a rés dönt, és a rés
         * hosztja zárt listáról jön (`ElavonCredentials`).
         */
        'elavon' => [
            'merchant_alias' => env('ELAVON_MERCHANT_ALIAS', ''),
            'secret_key' => env('ELAVON_SECRET_KEY', ''),
            'live_merchant_alias' => env('ELAVON_LIVE_MERCHANT_ALIAS', ''),
            'live_secret_key' => env('ELAVON_LIVE_SECRET_KEY', ''),
            // Not secrets; overridable only within the closed host lists.
            // The EU hosts NovoPayment's integration notes name (2026-11-03):
            // SANDBOX (UAT) and PRODUCTION.
            'sandbox_base_url' => env('ELAVON_SANDBOX_BASE_URL') ?: 'https://uat.api.converge.eu.elavonaws.com',
            'live_base_url' => env('ELAVON_LIVE_BASE_URL') ?: 'https://api.eu.convergepay.com',
            // Optional: narrows the hosted card page's closed per-world host
            // lists (`ElavonCredentials::HOSTED_*_HOSTS`; comma-separated). It
            // cannot add a host — a page elsewhere is a code change (#142 a).
            'hosted_hosts' => env('ELAVON_HOSTED_HOSTS', ''),
            // Push notifications (registered through NovoPayment, HUMAN-QUEUE
            // #145; Elavon issues the signer): the signer id names
            // the header (`signature-<id>`), the shared secret is base64.
            'webhook_signer_id' => env('ELAVON_WEBHOOK_SIGNER_ID', ''),
            'webhook_secret' => env('ELAVON_WEBHOOK_SECRET', ''),
            'live_webhook_signer_id' => env('ELAVON_LIVE_WEBHOOK_SIGNER_ID', ''),
            'live_webhook_secret' => env('ELAVON_LIVE_WEBHOOK_SECRET', ''),
            // The credential-on-file type of a merchant-initiated renewal.
            // `recurring` (variable amounts: proration, metered use) until
            // Elavon confirms otherwise — HUMAN-QUEUE (Elavon sandbox).
            'mit_credential_on_file_type' => env('ELAVON_MIT_COF_TYPE') ?: 'recurring',
            // How long a hosted card page stays open: before the subscription
            // stops waiting (24 h), as with Stripe.
            'checkout_hours' => 23,
            // The pull poller's first look back, and its overlap with the
            // previous run (dedup is by notification id).
            'poll_lookback_hours' => 48,
            'poll_overlap_minutes' => 15,
            // A registered but inactive account is read only while it still
            // holds a live object (owner decision, 2026-12-11): an undetached
            // card, an open card page, a payment or refund not yet final (at
            // any age), or a payment younger than this. The adapter reads no
            // disputes: the horizon is a margin for late settlement and refund
            // notifications. Below 120 the floor applies, logged.
            'poll_object_horizon_days' => (int) env('ELAVON_POLL_OBJECT_HORIZON_DAYS', 180),
        ],
    ],

    'webhooks' => [
        /*
         * How deep an inbound payload may nest, for everything that reads one.
         *
         * One value because three readers have to agree: the adapter that
         * parses the event, the verifier that lifts its id out, and the
         * redactor that strips it before storage. A redactor that allows more
         * than the parser never reports anything; one that allows less quietly
         * starts throwing payloads away the day somebody raises the parser.
         * A contract test holds the three to this number.
         */
        'max_payload_depth' => 16,

        /*
         * The HTTP status an inbound provider webhook is acknowledged with,
         * per provider; 200 for any provider not named. Elavon counts only a
         * 201 as delivered and disables the endpoint after four retries
         * (owner decision, 2026-11-01).
         */
        'acknowledge_with' => [
            'elavon' => 201,
        ],

        /*
         * The one platform secret every outbound signing key is derived from.
         *
         * Per endpoint the key is `hmac(endpoint_id:version, this)`, so the
         * database stores a version number and nothing worth stealing. Empty
         * by default and refused at signing time rather than silently
         * producing a signature anybody could compute.
         */
        'signing_secret' => env('VENTPAY_WEBHOOK_SIGNING_SECRET', ''),

        // How long we wait for a consumer. Short, because a delivery that
        // hangs holds a queue worker, and the retry ladder is the right answer
        // to a slow consumer — not patience.
        'timeout_seconds' => (int) env('VENTPAY_WEBHOOK_TIMEOUT', 10),

        /*
         * `WebhookProbe` (ADR 0003 §2 step 7, SHOULD #1 review): the wizard
         * screen is a person waiting on the other end, not a retry ladder, so
         * both legs get a shorter ceiling than a real delivery — a slow
         * consumer should fail the probe fast rather than hold the screen for
         * the ordinary ten-second delivery budget.
         */
        'probe_timeout_seconds' => (int) env('VENTPAY_WEBHOOK_PROBE_TIMEOUT', 5),
        'probe_connect_timeout_seconds' => (int) env('VENTPAY_WEBHOOK_PROBE_CONNECT_TIMEOUT', 3),

        // How many probes a tenant may run per minute. A probe is two live
        // HTTP requests to an address the caller names — without a ceiling it
        // is an SSRF-guarded but otherwise unlimited request generator handed
        // to anyone holding `admin`.
        'probe_rate_limit_per_minute' => (int) env('VENTPAY_WEBHOOK_PROBE_RATE_LIMIT', 5),

        // Specifikáció 19.2: 1 m, 5 m, 30 m, 2 h, 6 h, 24 h, then dead letter.
        // Its own key rather than the outbox's: the two ladders happen to
        // carry the same numbers today, and sharing the key would mean tuning
        // the internal relay silently retunes what consumers experience.
        'retry_minutes' => [1, 5, 30, 120, 360, 1440],

        // How long a claimed delivery stays claimed, past its own timeout.
        //
        // The lease has to outlast the HTTP call, or a second sweep picks the
        // row up mid-flight and sends a second copy. Long enough to cover a
        // slow call and the write after it; short enough that a worker killed
        // mid-call does not hold the delivery for a noticeable time.
        'lease_margin_seconds' => (int) env('VENTPAY_WEBHOOK_LEASE_MARGIN', 20),

        // How long the previous key stays acceptable after a rotation.
        //
        // With no overlap a rotation is a hard cut: the consumer has to swap
        // in the same instant we do, and everything in flight fails to the
        // dead letter. With an unbounded one the old key is not rotated, it is
        // duplicated. A day is long enough for a deploy and short enough that
        // a leaked key stops mattering quickly.
        'rotation_overlap_hours' => (int) env('VENTPAY_WEBHOOK_ROTATION_OVERLAP_HOURS', 24),

        // Deliveries attempted per sweep. Bounded together with the worker
        // timeout: batch × timeout_seconds must stay under the queue's own
        // limit, or a worker is killed mid-batch and the attempt it was in the
        // middle of is sent again.
        'batch' => (int) env('VENTPAY_WEBHOOK_BATCH', 10),

        /*
         * What may leave the building (specifikáció 19.1).
         *
         * An allow-list rather than "whatever the outbox carries". The outbox
         * is also the system's own nervous system: it carries alarms nobody
         * outside should see, and bookkeeping triggers that mean nothing to a
         * consumer app. Publishing everything would make every internal event
         * name part of the public contract by accident, and the first rename
         * would break somebody's integration.
         *
         * A name here is a PROMISE. Removing one is a breaking change for the
         * consumer that subscribed to it.
         */

        /*
         * What each published event carries, by field name.
         *
         * Recorded here rather than in the contract test because two things
         * need it: the test that refuses an undocumented deliverable event,
         * and the tests that measure a REAL payload's key set against the
         * contract. The second kind is what was missing when a credit note's
         * two ledger-internal amounts crossed the trust boundary unnoticed —
         * the contract test only ever checked that a list EXISTED.
         *
         * AND IT IS WHAT THE PUBLISHER ENFORCES (HUMAN-QUEUE #64, owner
         * decision 2026-09-28): `PublishedPayload` sends exactly these fields
         * and nothing else. A new field reaches a consumer when somebody adds
         * it here — a `/v1` addition made on purpose.
         */
        'published_fields' => [
            'subscription.created' => ['subscription_id', 'customer_id', 'plan_version_id', 'state', 'currency'],
            // `customer_ref` (M6 family-integration): the customer's OWN
            // reference (`customers.external_ref`), appended at the end —
            // key order is list order (spec 3.0.0). A webhook only ever
            // carries OUR `customer_id`, and a family app that queries
            // `/v1/entitlements?customer_ref=…` cannot tell which of its own
            // tenants changed without it. Null when the customer carries none.
            'subscription.changed' => ['subscription_id', 'customer_id', 'from', 'to', 'reason', 'change', 'plan_version_id', 'effective', 'customer_ref', 'quantity'],
            'subscription.canceled' => ['subscription_id', 'customer_id', 'from', 'to', 'reason', 'customer_ref'],
            'entitlement.changed' => ['customer_id', 'version', 'plan', 'status', 'access', 'etag', 'customer_ref', 'cancel_at_period_end'],
            // `source` (M6.4b): `subscription` or `token_package`. A token
            // package's document has no subscription — `subscription_id` is
            // null there — and a consumer should read which it is, not infer
            // it from the null.
            // The split of the total (HUMAN-QUEUE #64, owner decision
            // 2026-09-28): it went out before the allow-list, and a consumer
            // showing an invoice needs it.
            'billing_document.finalized' => ['billing_document_id', 'source', 'subscription_id', 'customer_id', 'subtotal_minor', 'discount_minor', 'tax_minor', 'total_minor', 'currency', 'occurred_at'],
            // The fiscal document exists (owner decision 2026-10-12, HUMAN-QUEUE
            // #120): its number, its kind (invoice / storno / correction …),
            // and whether a tax authority sees it — `is_fiscal` is false for the
            // Null invoicer's NULL-INV- labels in test mode.
            'invoice.issued' => ['fiscal_document_id', 'billing_document_id', 'customer_id', 'kind', 'number', 'is_fiscal', 'total_minor', 'currency', 'issued_at', 'customer_ref'],
            // `outstanding_minor` is the addition of HUMAN-QUEUE #66: after a
            // partial credit note the amount paid is not the document's total,
            // and `/v1` grows rather than changes.
            //
            // `subscription_id` LEAVES this line, and that is a correction to
            // the list rather than a removal from the contract: `markPaid()`
            // has never put one in the payload, so nothing was ever promised.
            // `payment_reference` leaves for the opposite reason — it WAS
            // going out, undocumented, and it is the provider's own name for a
            // charge (seventh prohibition). `PublishedPayload` drops it now.
            'billing_document.paid' => ['billing_document_id', 'source', 'customer_id', 'total_minor', 'outstanding_minor', 'currency'],
            'billing_document.voided' => ['billing_document_id', 'source', 'subscription_id', 'reason', 'total_minor', 'currency'],
            // A credit note: the consumer app has to know something came off
            // a document. The TWO COUNTER-ACCOUNT amounts are not here —
            // those are bookkeeping internals, and `PublishedPayload` drops
            // them by name.
            'billing_document.credited' => ['credit_id', 'billing_document_id', 'source', 'subscription_id', 'customer_id', 'reason', 'total_minor', 'tax_minor', 'currency', 'occurred_at'],
            'payment.succeeded' => ['payment_id', 'billing_document_id', 'customer_id', 'amount_minor', 'currency'],
            'payment.failed' => ['payment_id', 'billing_document_id', 'customer_id', 'payment_state', 'failure_code', 'retryable', 'needs_customer'],
            'payment.refunded' => ['payment_id', 'refund_id', 'amount_minor', 'currency', 'reason_code', 'state'],
            'payment.refund_reversed' => ['payment_id', 'refund_id', 'customer_id', 'amount_minor', 'currency'],
            'payment.requires_action' => ['payment_id', 'billing_document_id', 'customer_id', 'off_session', 'action_url'],
            'dispute.opened' => ['dispute_id', 'payment_id', 'customer_id', 'state', 'amount_minor', 'currency', 'respond_by', 'exceeds_payment'],
            // `entitlement_decision` (always `revoke`): HUMAN-QUEUE #96 (b),
            // owner decision 2026-10-01, changed what this field MEANS, not
            // its shape — it stays additive to `/v1`. Until then it was only
            // a recommendation to the consuming app; ventPay now also acts on
            // its own, through a Dunning module listener on this very event
            // (PR #102 review, design SHOULD accepted 2026-10-02) that moves
            // the disputed payment's own subscription to `unpaid` — and,
            // through it, the customer's entitlement to `read_only` — through
            // the normal `Subscriptions::transition()` path, decoupled from
            // this event's own booking. A consuming app that already revoked
            // on this field keeps working unchanged — the field's VALUE never
            // changed, only who else now also acts on the fact it states.
            'dispute.lost' => ['dispute_id', 'payment_id', 'customer_id', 'billing_document_id', 'amount_minor', 'currency', 'entitlement_decision'],
            'dispute.won' => ['dispute_id', 'payment_id', 'customer_id', 'amount_minor', 'currency', 'funds_withdrawn'],
            // Connect V3b (ADR 0012 13.): a merchant's account changed. Scalars
            // only — the requirement list is read back from
            // `GET /v1/merchants/{id}`. `merchant_ref` last, and the endpoint
            // prefix filter applies to it as it does to `customer_ref`.
            'merchant.updated' => ['merchant_id', 'status', 'charges_enabled', 'payouts_enabled', 'merchant_ref'],
            // Connect V6b (HUMAN-QUEUE #169 (b)): a charge on a card ventPay cloned, made outside ventPay. ventPay ids and an amount only.
            'merchant.off_platform_charge_detected' => ['merchant_off_platform_charge_id', 'merchant_id', 'merchant_payment_method_id', 'amount_minor', 'currency', 'state', 'customer_ref', 'merchant_ref'],
            // Connect V4a (ADR 0012 13.): a guest's payment to a merchant
            // succeeded or failed, read back from the merchant's account.
            // Scalars only; both references fall under the endpoint's prefix
            // filter. `external_ref` is the consumer's own, guest-PII-free.
            'merchant_payment.succeeded' => ['merchant_payment_id', 'merchant_id', 'status', 'purpose', 'amount_minor', 'currency', 'external_ref', 'customer_ref', 'merchant_ref'],
            'merchant_payment.failed' => ['merchant_payment_id', 'merchant_id', 'status', 'purpose', 'amount_minor', 'currency', 'failure_code', 'external_ref', 'customer_ref', 'merchant_ref'],
            // Connect V4b (ADR 0012 13.): an off-session charge needs the
            // guest — `action_url` is ventPay's own `/r/{token}` link, never
            // the provider's; and money given back, by ventPay (`origin: api`)
            // or on the provider's dashboard on a charge of ours (`provider`).
            'merchant_payment.requires_action' => ['merchant_payment_id', 'merchant_id', 'status', 'purpose', 'amount_minor', 'currency', 'action_url', 'external_ref', 'customer_ref', 'merchant_ref'],
            'merchant_payment.refunded' => ['merchant_payment_id', 'merchant_id', 'status', 'purpose', 'amount_minor', 'currency', 'merchant_refund_id', 'refund_amount_minor', 'amount_refunded_minor', 'origin', 'external_ref', 'customer_ref', 'merchant_ref'],
            // Connect V4c (ADR 0012 13., spec 12.6): a dispute on a payment of
            // ours, and its close. Reason and status are ventPay's closed
            // lists; `status` stays the payment's, the dispute's own is
            // `dispute_status`; `outcome` is won/lost. No ledger behind them.
            'merchant_payment.disputed' => ['merchant_payment_id', 'merchant_id', 'status', 'purpose', 'amount_minor', 'currency', 'merchant_dispute_id', 'dispute_status', 'reason_code', 'dispute_amount_minor', 'evidence_due_by', 'inquiry', 'external_ref', 'customer_ref', 'merchant_ref'],
            'merchant_dispute.closed' => ['merchant_dispute_id', 'merchant_payment_id', 'merchant_id', 'outcome', 'funds_withdrawn', 'dispute_amount_minor', 'currency', 'external_ref', 'customer_ref', 'merchant_ref'],
            // Connect V7b (ADR 0012 8., 13.): a fiscal document in the merchant's name
            // was issued by the merchant's own invoicer, or could not be.
            'merchant_invoice.issued' => ['merchant_fiscal_document_id', 'merchant_payment_id', 'merchant_id', 'kind', 'number', 'external_ref', 'merchant_ref', 'customer_ref'],
            'merchant_invoice.failed' => ['merchant_fiscal_document_id', 'merchant_payment_id', 'merchant_id', 'kind', 'error_code', 'retryable', 'external_ref', 'merchant_ref', 'customer_ref'],
            'token.balance_low' => ['wallet_id', 'customer_id', 'balance', 'threshold'],
            'token_wallet.credited' => ['wallet_id', 'customer_id', 'tokens', 'reference'],
            'token_wallet.debited' => ['wallet_id', 'customer_id', 'tokens', 'consumption_key'],
            'token_wallet.expired' => ['wallet_id', 'customer_id', 'tokens', 'lot_id'],
            'dunning.started' => ['dunning_process_id', 'billing_document_id', 'customer_id', 'failure_code'],
            'dunning.recovered' => ['dunning_process_id', 'billing_document_id', 'customer_id', 'reason', 'attempts'],
            'dunning.exhausted' => ['dunning_process_id', 'billing_document_id', 'customer_id', 'reason', 'attempts'],
            'dunning.customer_action_required' => ['dunning_process_id', 'billing_document_id', 'customer_id', 'failure_code'],

            // ADR 0003 §2 step 7: never reaches the outbox or `deliverable`
            // below — `WebhookProbe` sends it synchronously, straight to one
            // endpoint, and this entry exists only so its payload goes
            // through the same `PublishedPayload` allow-list the real
            // deliveries do.
            //
            // No `probe` field (SHOULD #1 review): the whole point of the
            // tampered leg is that its signature does not cover the bytes
            // actually sent, and a body that announced which leg it was would
            // let a naive consumer special-case it instead of verifying.
            // `nonce` correlates the two legs of ONE probe attempt in a
            // consumer's own logs without saying which is which.
            'webhook.test' => ['event', 'test', 'nonce', 'setup_id'],
        ],

        'deliverable' => [
            // Subscription lifecycle: what a consumer app gates its features
            // on, alongside the entitlement snapshot.
            'subscription.created',
            'subscription.changed',
            'subscription.canceled',
            // The one that actually decides what a customer may do.
            'entitlement.changed',
            // Billing documents a customer can see.
            'billing_document.finalized',
            // The fiscal document behind it (#120).
            'invoice.issued',
            'billing_document.paid',
            'billing_document.voided',
            // A credit note changes what the customer owes, so a consumer app
            // showing an invoice has to hear about it — otherwise it shows a
            // corrected document at its original amount.
            'billing_document.credited',
            // Money. `payment.failed` is here because a consumer app usually
            // wants to say something to the customer before dunning does.
            'payment.succeeded',
            'payment.failed',
            'payment.refunded',
            // A refund that came back (HUMAN-QUEUE #37): a consumer that heard
            // `payment.refunded` has to hear that it did not stick.
            'payment.refund_reversed',
            // Chargebacks, which a consumer app may need to act on.
            'dispute.opened',
            'dispute.lost',
            'dispute.won',
            // Tokens.
            'token.balance_low',
            'token_wallet.credited',
            'token_wallet.debited',
            // A vevő egyenlege CSÖKKEN, és a `balance_low` ezt nem pótolja: egy
            // lejárt tétel akkor is elvesz, ha a küszöb fölött maradunk.
            'token_wallet.expired',
            // SCA: enélkül a fogyasztó app nem tud mit mondani a vásárlónak,
            // aki épp a bankja megerősítésére vár.
            'payment.requires_action',
            // Connect V3b: a merchant's connected account changed (ADR 0012 13.).
            'merchant.updated',
            // Connect V4a: a guest's payment to a merchant (ADR 0012 13.).
            'merchant_payment.succeeded',
            'merchant_payment.failed',
            // Connect V4b (ADR 0012 13.).
            'merchant_payment.requires_action',
            'merchant_payment.refunded',
            // Connect V4c (ADR 0012 13.).
            'merchant_payment.disputed',
            'merchant_dispute.closed',
            // Connect V7b (ADR 0012 8.).
            'merchant_invoice.issued',
            'merchant_invoice.failed',
            // Connect V6b (ADR 0012 14. (a), HUMAN-QUEUE #169 (b)).
            'merchant.off_platform_charge_detected',
            // Behajtás. Ezek KI VANNAK bocsátva az M4.2 óta, és a PHASE.md
            // szerint a fogyasztójuk „az M5" — ez az. Nélkülük a fogyasztó app
            // nem tudja megmondani a vásárlónak, hogy a fizetése elakadt, és a
            // vevő a szolgáltatás megszűnésekor értesül róla először.
            'dunning.started',
            'dunning.recovered',
            'dunning.exhausted',
            'dunning.customer_action_required',
        ],
    ],

    'metering' => [
        /*
         * What makes a usage reference identifiable without keeping it.
         *
         * The reference is both an idempotency key and a third party's string.
         * The digest carries the first so the second can be redacted — and it
         * is KEYED, because a bare hash of a batch name like an address is
         * reversible by anybody with a word list, which would leave behind the
         * very identifier the redaction removed.
         */
        'reference_key_id' => env('VENTPAY_USAGE_REFERENCE_KEY_ID', 'v1'),

        /*
         * Rotation is ADDITIVE. Each row records which key made its digest, so
         * a new key can be added and made current while the rows written under
         * the old one stay findable — which matters because a redacted
         * reference can never be re-digested, its message is gone. Emptying a
         * slot is the deliberate retirement: it frees exactly the references
         * that key made, and those batches become billable a second time.
         */
        'reference_keys' => [
            'v1' => env('VENTPAY_USAGE_REFERENCE_SECRET', ''),
            'v2' => env('VENTPAY_USAGE_REFERENCE_SECRET_V2', ''),
        ],
    ],

    // M7.7 (ADR 0007, owner decision D13): the public document page,
    // /p/invoice/{token}. A link lives this many days from its issue — after
    // that it answers 404, like a revoked one, and a new link can be asked
    // for. Throttled per token and per address (HMAC-keyed, never a raw
    // address).
    'documents' => [
        'link_days' => 90,
        'rate_limit_per_minute' => 30,
    ],

    'invoicing' => [
        'driver' => env('INVOICING_DRIVER') ?: 'null',

        /*
         * The merchants' OWN invoicers (ADR 0012 8., Connect V7a): each
         * merchant's Számlázz.hu account, under its own agent key — a separate
         * concept from the tenant's one invoicer above.
         *
         * `driver`: `null` (default — the connection test always answers ok,
         * with zero credentials) or `szamlazz`. The live world reaches the real
         * adapter only with INVOICING_MERCHANT_LIVE; without it, 409 at run time.
         *
         * `secrets_key`: the key the merchants' agent keys are sealed under
         * (HUMAN-QUEUE #155 (a): the framework Encrypter, AES-256-GCM, until
         * `@venture/kms`). `base64:` + 32 bytes, never the APP_KEY. Empty: no
         * agent key is accepted (409). `previous_secrets_keys`: a comma list of
         * earlier keys that may still OPEN, during a rotation
         * (`ventpay:rotate-merchant-secrets`).
         */
        'merchant' => [
            'driver' => env('INVOICING_MERCHANT_DRIVER') ?: 'null',
            'secrets_key' => env('VENTPAY_MERCHANT_SECRETS_KEY', ''),
            'previous_secrets_keys' => env('VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS', ''),

            /*
             * Connect V7b (ADR 0012 8., HUMAN-QUEUE #152, owner decisions
             * 2026-12-12): issuing in the merchant's name.
             *
             * `subject_exempt_note` — the text an alanyi adómentes merchant's
             * document must carry (owner decision (d), 2026-12-12). It comes
             * from here and NEVER from code: a document of such a merchant
             * with no text configured is not issued (`tax_profile_incomplete`).
             * `subject_exempt_vat_code` is the provider's word for the rate
             * of such a line (Számlázz.hu: `AAM`).
             *
             * `test_key_fingerprints` — THE TEST WORLD'S GUARD. The real
             * adapter issues in the test world only with a key whose SHA-256
             * (hex) is listed here by the operator: a key put in the test
             * world is the consumer's word, and the consumer's word is not
             * evidence that the account behind it is a test account. A live
             * account's key in the test world would issue real, NAV-reported
             * invoices. Not a secret (a fingerprint); comma-separated.
             *
             * `agent_api_not_in_plan_codes` / `key_invalid_codes` — which
             * provider refusal codes mean "the plan has no Agent API" /
             * "the key is wrong" (HUMAN-QUEUE #3 (f)). Empty until the
             * provider's codes are confirmed in a sandbox: an unconfirmed
             * code is not mapped, the refusal stays the generic
             * `invoicer_rejected`.
             */
            'subject_exempt_note' => env('INVOICING_MERCHANT_EXEMPT_NOTE', ''),
            'subject_exempt_vat_code' => env('INVOICING_MERCHANT_EXEMPT_VAT_CODE') ?: 'AAM',
            'test_key_fingerprints' => array_values(array_filter(array_map(
                static fn (string $fingerprint): string => strtolower(trim($fingerprint)),
                explode(',', (string) env('INVOICING_MERCHANT_TEST_KEY_FINGERPRINTS', ''))
            ))),
            'agent_api_not_in_plan_codes' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('INVOICING_MERCHANT_AGENT_API_NOT_IN_PLAN_CODES', ''))
            ))),
            'key_invalid_codes' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('INVOICING_MERCHANT_KEY_INVALID_CODES', ''))
            ))),
            // What the document's one line is called, by what the payment was
            // for. Hungarian, like the platform's own line; an accountant owns
            // the wording (#152 (c): the missed-appointment fee is a service).
            // How long a merchant document's attempt counts as in flight. The merchant
            // adapter's worst attempt is a query-back plus the send, each up to its timeout
            // plus its connect timeout (2 x 40 s): the lease must outlast both, or a slow
            // attempt is mistaken for a dead worker and the document is sent twice.
            'claim_lease_seconds' => (int) env('INVOICING_MERCHANT_CLAIM_LEASE_SECONDS', 150),
            // The reason a storno or a correction states (the invoicer prints it).
            'reversal_reason' => env('INVOICING_MERCHANT_REVERSAL_REASON', 'Visszatérítés a vendég részére'),
            'line_descriptions' => [
                'deposit' => env('INVOICING_MERCHANT_LINE_DEPOSIT', 'Előleg'),
                'balance' => env('INVOICING_MERCHANT_LINE_BALANCE', 'Szolgáltatás'),
                'full' => env('INVOICING_MERCHANT_LINE_FULL', 'Szolgáltatás'),
                'pass' => env('INVOICING_MERCHANT_LINE_PASS', 'Szolgáltatás díja (le nem mondott időpont)'),
            ],
            // v1.35.0, the reconciliation sweep (`ventpay:reconcile-merchant-invoices`): a
            // succeeded payment with no document after the grace window lost its event. The
            // grace outlasts the outbox relay and the queue; the look-back bounds the scan; the
            // batch bounds what one run opens per tenant and world; the scan limit bounds what
            // one run reads.
            'reconcile_grace_minutes' => (int) env('INVOICING_MERCHANT_RECONCILE_GRACE_MINUTES', 30),
            'reconcile_lookback_days' => (int) env('INVOICING_MERCHANT_RECONCILE_LOOKBACK_DAYS', 14),
            'reconcile_batch' => (int) env('INVOICING_MERCHANT_RECONCILE_BATCH', 100),
            'reconcile_scan_limit' => (int) env('INVOICING_MERCHANT_RECONCILE_SCAN_LIMIT', 5000),
        ],

        // The issuing companies live in config/issuers/<key>.php (Laravel
        // loads them as `issuers.<key>`). The model is multi-company: a tenant
        // (by id) may name its own issuer; everyone else gets the default.
        'default_issuer' => env('VENTPAY_DEFAULT_ISSUER') ?: 'venture-co-group',
        'tenant_issuers' => [],

        // How many times a fiscal issuance may be attempted before it is given
        // up on. There has to be a number: an issuance that retries for ever is
        // a supply with no document that nobody is ever told about, and a
        // pending row that is a week old looks exactly like one that is a
        // minute old.
        'max_attempts' => (int) env('INVOICING_MAX_ATTEMPTS', 8),
        // How long one attempt may be considered in flight. Above the
        // adapter's own timeout plus its connect timeout, so a slow provider
        // is not mistaken for a dead worker — and short enough that a killed
        // worker's document is picked up again within minutes.
        'claim_lease_seconds' => (int) env('INVOICING_CLAIM_LEASE_SECONDS', 50),
        'retry_base_seconds' => (int) env('INVOICING_RETRY_BASE_SECONDS', 60),
        // The ceiling matters more than the base. Doubling without one reaches
        // days, and the customer is waiting for the invoice now.
        'retry_ceiling_seconds' => (int) env('INVOICING_RETRY_CEILING_SECONDS', 3600),

        // HUMAN-QUEUE #62 (a): how old a `pending` row may be before
        // `ventpay:check-fiscal` treats it as stuck rather than merely
        // in flight. A day, because the retry ceiling on `max_attempts`
        // attempts is measured in hours, not weeks — a row still pending
        // after this many hours is not "on its way", it is waiting on a
        // person.
        'stuck_after_hours' => (int) env('INVOICING_STUCK_AFTER_HOURS', 24),

        'archive' => [
            // ventVault's, when its `/v1` API exists — zero routes today
            // (docs/roadmap.md F4b, blocked on ventSSO client_credentials).
            // Until then 'pending': PendingVaultArchive, on a local disk,
            // unencrypted, and saying so.
            'driver' => env('INVOICING_ARCHIVE_DRIVER') ?: 'pending',
        ],

        'szamlazz' => [
            /*
             * Three things a fiscal document must say that this system does
             * not know, and cannot work out (HUMAN-QUEUE #3, 2026-09-21).
             *
             * The provider's schema makes all three required, and none of
             * them is an engineering fact:
             *
             * - `payment_method` is printed verbatim on the invoice. The
             *   default says what actually happens — collection by card — but
             *   what a Hungarian invoice should call it is a decision an
             *   accountant makes once.
             * - `payment_terms_days` becomes `fizetesiHataridoDatum`. Nothing
             *   in a billing document says when payment is due, because
             *   collection is automatic; zero means "on issue", which is
             *   truthful for an automatic charge and may not be what the
             *   business wants printed.
             * - `language` decides which language the customer's document is
             *   in. Per-tenant would be better and is not modelled yet.
             *
             * Configuration rather than constants, for the same reason the
             * chart of accounts and the tax rates are: when the answer comes,
             * it should be a deployment and not a release.
             */
            'payment_method' => env('SZAMLAZZ_PAYMENT_METHOD', 'Bankkártya'),
            'payment_terms_days' => (int) env('SZAMLAZZ_PAYMENT_TERMS_DAYS', 0),
            'language' => env('SZAMLAZZ_LANGUAGE', 'hu'),
            // The line description. Hungarian by default because the language
            // is; the two have to move together, and a translated invoice
            // whose only line says "Szolgáltatás" is a half-finished switch.
            'line_description' => env('SZAMLAZZ_LINE_DESCRIPTION', 'Szolgáltatás'),
            // A token package's invoice names the package on its line and says
            // in the note that it is a single-purpose voucher (owner decision,
            // 2026-10-15, HUMAN-QUEUE #84 and #82 (c)).
            'voucher_note' => env('SZAMLAZZ_VOUCHER_NOTE', 'Egycélú utalvány (Áfa tv. 18/A. §)'),

            /*
             * WHAT A ZERO-RATED DOCUMENT SAYS, AND UNDER WHICH CODE.
             *
             * Two tables rather than a `match` in the adapter, and the reason
             * is the eleventh prohibition read the other way round: these are
             * TAX RULES, and a tax rule belongs in configuration where an
             * accountant can correct it without a release.
             *
             * It matters because the first version got both halves wrong. The
             * VAT rate code came from a hand-written map (`EU`, `TAM`) that
             * nobody could check — the provider publishes no enumeration and
             * its documentation refuses anonymous readers — and the legal
             * basis printed on the invoice came from `TaxTreatment::reference()`,
             * which returns an INTERNAL ENGLISH LABEL: every Hungarian invoice
             * would have carried the words "domestic vat", and every
             * reverse-charge one "reverse charge", where Áfa tv. 169. § n)
             * requires "fordított adózás". A developer's label on a numbered
             * document sent to a customer and reported to the tax authority.
             *
             * The defaults below are the best reading available and are NOT
             * confirmed. HUMAN-QUEUE #3 carries both tables as their own item,
             * to be checked by an accountant and against the live service —
             * and closing it cannot be "the schema validates", because a
             * schema has nothing to say about which statement is true.
             */
            'vat_codes' => [
                'domestic' => null,
                'oss' => null,
                'reverse_charge' => env('SZAMLAZZ_VAT_CODE_REVERSE_CHARGE', 'EUFAD37'),
                'outside_scope' => env('SZAMLAZZ_VAT_CODE_OUTSIDE_SCOPE', 'ATK'),
            ],

            // The reverse-charge text cites the CROSS-BORDER basis. It used
            // to cite Áfa tv. 142. §, which is Hungary's DOMESTIC reverse
            // charge (construction, scrap and the like) and does not cover an
            // intra-Union B2B service — a wrong legal basis printed on every
            // reverse-charge invoice (ventPay tax decision 2026-09-27, #4).
            'vat_notes' => [
                'domestic' => null,
                'oss' => null,
                'reverse_charge' => env('SZAMLAZZ_VAT_NOTE_REVERSE_CHARGE', 'Fordított adózás — 2006/112/EK irányelv 196. cikk, Áfa tv. 37. § (1)'),
                'outside_scope' => env('SZAMLAZZ_VAT_NOTE_OUTSIDE_SCOPE', 'Áfa területi hatályán kívüli'),
            ],

            // Where this adapter is allowed to send the agent key. The
            // endpoint itself is configurable so a move does not need a
            // deployment; this is the list that makes a typo in it a refusal
            // rather than a credential leaving for an unknown host.
            'allowed_hosts' => ['szamlazz.hu'],

            // Which refusal to a lookup means "there is no such document".
            //
            // `7`, from the provider's own documentation of the query root:
            // *"Missing data: invoice xml (unknown invoice number, order
            // number or external identifier)"*. That sentence is the whole
            // reason this key exists, and it stayed empty for three packets
            // because nobody had read it. Empty, every refusal read as "we
            // could not find out" — the safe side of an asymmetric trade, but
            // it meant a single timeout burned a document's eight attempts on
            // a lookup that could never resolve, and left it `abandoned`.
            //
            // Still overridable, because a published code can change and a
            // deployment should not be the way to react. HUMAN-QUEUE #3 keeps
            // the sandbox confirmation open; what is no longer open is whether
            // anybody knows the value.
            //
            // Trimmed, because "7, 54" from an .env file would otherwise
            // carry a space into the comparison and the second code would
            // never match — a protection quietly weaker than the environment
            // says it is.
            'not_found_codes' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('SZAMLAZZ_NOT_FOUND_CODES', '7'))
            ))),

            // Which refusal means "you already issued this".
            //
            // `152` — "Már létező rendelésszám" — is the provider's own
            // duplicate protection on the order number, and it is the one
            // refusal that means the request SUCCEEDED. Read as an ordinary
            // refusal it would leave a real numbered invoice at the provider
            // and a `failed` row here, permanently out of step. The adapter
            // queries back on it instead.
            //
            // It only fires when the account has "Disable order number
            // repetition" switched on — which is a go-live condition in its
            // own right, because it is the only server-side duplicate
            // protection there is (HUMAN-QUEUE #3).
            'already_issued_codes' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('SZAMLAZZ_ALREADY_ISSUED_CODES', '152'))
            ))),

            // What the provider calls a cancellation in a query answer.
            //
            // The query-back after a timed-out storno accepts an answer ONLY
            // when it says this, because the same identifier can sit on both
            // an invoice and the cancellation of it and the answer is the
            // most recent holder. Anything else — including an answer that
            // does not say — is read as "not confirmed", and a person goes
            // and looks.
            //
            // Configurable because it is a provider's vocabulary, measured
            // rather than published (HUMAN-QUEUE #3 (iii)): if the sandbox
            // shows a different word, this must not need a deployment.
            'storno_type' => env('SZAMLAZZ_STORNO_TYPE', 'SS'),

            // The published Agent API endpoint. In configuration rather than in
            // the adapter so a move does not need a deployment — and checked
            // against the live service before INVOICING_LIVE is flipped
            // (HUMAN-QUEUE #3).
            'endpoint' => env('SZAMLAZZ_ENDPOINT', 'https://www.szamlazz.hu/szamla/'),
            // The agent key is a credential and lives only here, read from the
            // environment. It never reaches a column, a log or an exception.
            'agent_key' => env('SZAMLAZZ_AGENT_KEY', ''),
            // The TEST world's invoicer (ADR 0004 §9, owner decision
            // 2026-10-14, HUMAN-QUEUE #134): a Számlázz.hu test account, with
            // its own agent key. Set → test-mode documents are issued there;
            // empty → the NullInvoicer, as before. The live key above is never
            // used for the test world, whatever the switches say.
            'test_agent_key' => env('SZAMLAZZ_TEST_AGENT_KEY', ''),
            // The number prefix on the test account's documents (ADR 0004,
            // open question 3: a series of its own). It must exist among the
            // test account's prefixes on the provider's side.
            'test_invoice_prefix' => env('SZAMLAZZ_TEST_INVOICE_PREFIX', 'TEST'),
        ],
    ],

    'mail' => [
        // ventMail's, when it is wired up. Until then the Null mailer logs.
        'driver' => env('VENTPAY_MAIL_DRIVER') ?: 'null',

        'ventmail' => [
            'url' => env('VENTMAIL_URL'),
            // A credential and lives only here, read from the environment.
            // It never reaches a column, a log or an exception.
            'api_key' => env('VENTMAIL_API_KEY', ''),
            // Not a secret, but still only from here: a hardcoded sender
            // address survives neither a rebrand nor a sending-domain
            // rotation nobody remembered to grep for.
            'from' => env('VENTMAIL_FROM_ADDRESS', 'ventPay <noreply@ventureco.group>'),
            'timeout' => (int) env('VENTMAIL_TIMEOUT', 5),
            'connect_timeout' => (int) env('VENTMAIL_CONNECT_TIMEOUT', 3),
            // SendVentMailMessage's own ceiling — the same relationship
            // invoicing.max_attempts has to IssueFiscalDocument.
            'max_attempts' => (int) env('VENTMAIL_MAX_ATTEMPTS', 5),
            // ventMail's application host (https://app.ventmail.app — not the
            // ventmail.app landing), for the
            // notifications screen's deep link to `/stored-templates?template=`
            // (HUMAN-QUEUE #127). Empty = no link (disabled).
            'templates_url' => env('VENTMAIL_TEMPLATES_URL', ''),
            // ventPay's own ventMail workspace (uuid, not a secret): the link
            // names it, so an admin last seen in another workspace lands on
            // the template rather than on an empty screen.
            'workspace' => env('VENTMAIL_WORKSPACE', ''),
        ],
    ],

    'files' => [
        // ventVault's, when it is wired up. Until then a local disk.
        'driver' => env('VENTPAY_FILE_DRIVER') ?: 'null',
    ],

    'money' => [
        'ledger_currency' => 'HUF',
        'rounding' => 'half_up',
        'exponents' => [
            'HUF' => 0,
            'JPY' => 0,
            'EUR' => 2,
            'USD' => 2,
            'GBP' => 2,
            'CHF' => 2,
        ],
    ],

    'fx' => [
        'provider' => env('FX_PROVIDER') ?: 'null',
        // The oldest quotation, in calendar days, a conversion may use; past it
        // the conversion refuses (FxRateTooOld). Five, not three (HUMAN-QUEUE
        // #5, 2026-10-28): the MNB publishes nothing on weekends and public
        // holidays, and the longest Hungarian gap — Easter, Good Friday to
        // Easter Monday, or Christmas Eve to the weekend after — leaves the
        // Thursday or Wednesday quotation as the latest published one for five
        // days. That IS the rate the VAT Act (80. §) prescribes then. Every
        // conversion on a quotation older than the day asked for raises
        // `fx.rate_stale` (once per pair and day), weekends included — so a
        // feed outage is visible on its first working day, not after five.
        'max_stale_days' => (int) env('FX_MAX_STALE_DAYS', 5),
        // The largest move, in percent, one quotation may make from the
        // previous day's before it is refused as more likely corrupt than real
        // (HUMAN-QUEUE #5: the MNB answers only over plain HTTP). Raised for a
        // day by a person when the market really moved that much.
        'max_step_percent' => (int) env('FX_MAX_STEP_PERCENT', 10),
        // The move, in basis points (150 = 1.5%), above which the dashboard
        // WARNS. A separate setting from the guard above on purpose: that one
        // refuses a quotation, so tightening it to a warning's size would
        // start refusing real MNB rates. Whole basis points, never a float.
        'alert_step_basis_points' => (int) env('FX_ALERT_STEP_BASIS_POINTS', 150),
        'fallback_enabled_default' => false,

        'mnb' => [
            // The published SOAP endpoint. Pinned in configuration rather than
            // in the adapter so a move does not need a deployment — and
            // checked against the live service before FX_LIVE is flipped
            // (HUMAN-QUEUE #5). Plain HTTP by owner decision (2026-10-15): the
            // service answers every https POST with 404, and its own WSDL
            // names the http address. The step guard above is the mitigation;
            // move to https the day the MNB serves it.
            'endpoint' => env('MNB_ENDPOINT', 'http://www.mnb.hu/arfolyamok.asmx'),
        ],
    ],

    'tax' => [
        'vies_cache_days' => (int) env('VIES_CACHE_DAYS', 30),
        // Specifikáció 11.2: a consumer's location needs two pieces of
        // evidence that do not contradict each other. Configurable because the
        // whole chapter is an engineering frame awaiting a tax adviser's
        // confirmation (HUMAN-QUEUE #4) — not because one piece is ever enough.
        'require_two_evidences' => true,

        // Where the supplier is established. Everything the decision tree calls
        // "domestic" is this country, and it is configuration because a second
        // establishment is a business decision, not a code change.
        'home_country' => env('VENTPAY_HOME_COUNTRY') ?: 'HU',

        // The member states, as a list rather than as a condition in code. A
        // state joining or leaving is then a deployment, not a release — and
        // the list is auditable at a glance, which a chain of ifs is not.
        'eu_member_states' => [
            'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR',
            'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
        ],

        /*
         * Specifikáció 11.1, the decision tree — as data.
         *
         * The chapter opens by saying it is an engineering frame and not tax
         * advice, and that the rules need a tax adviser's confirmation before
         * anything goes live. That is only honourable if changing a rule is a
         * configuration change: a tree expressed as nested ifs makes every
         * correction a release, and the first correction under time pressure
         * gets a special case bolted onto the side instead.
         *
         * Ordered; the first rule whose conditions all hold decides. A fact the
         * rule does not mention is not consulted. Nothing matches → the answer
         * is a refusal, never a default: a rate chosen because nothing else fit
         * is exactly the invented number this module exists to prevent.
         *
         * The facts are deliberately few — in_eu, domestic, business,
         * vies_valid — because every fact is something the engine has to be
         * able to establish honestly for every customer.
         */
        'decision_tree' => [
            // Outside the Union: no EU VAT at all.
            ['when' => ['in_eu' => false], 'then' => 'outside_scope'],
            // Domestic, business or not: the home country's rate. Reverse
            // charge is a cross-border mechanism; inside one state it does not
            // apply even to a customer with a valid VAT number.
            ['when' => ['domestic' => true], 'then' => 'domestic'],
            // Cross-border business with a VAT number the service confirmed.
            ['when' => ['business' => true, 'vies_valid' => true], 'then' => 'reverse_charge'],
            // Everything else in the Union: the customer's own state, declared
            // through OSS. A business whose number did not check out arrives
            // here, which is the specification's "treated as B2C".
            ['when' => [], 'then' => 'oss'],
        ],

        // What to do when the service is unreachable and there is no usable
        // cached check for a cross-border business customer. Charging OSS VAT
        // to a business that is in fact reverse-charge-eligible is a real
        // error, and so is the reverse — the specification allows both
        // readings, so the choice is the owner's (HUMAN-QUEUE #44).
        'vies_unavailable_treatment' => env('VENTPAY_VIES_UNAVAILABLE') ?: 'manual_review',

        /*
         * Where a VAT number's prefix is not the country's ISO code.
         *
         * Greece is the live case: ISO 3166 says GR, a VAT number says EL. Read
         * as a country code, EL is not a member state — which puts an
         * intra-Union sale on the outside-scope branch at zero per cent.
         * Compared against GR directly, no Greek business can ever be
         * confirmed. Both directions are wrong and both are silent.
         *
         * XI (Northern Ireland) belongs here too the day that trade is in
         * scope; it is deliberately absent while it is not.
         */
        'vat_prefix_countries' => [
            'EL' => 'GR',
        ],

        'vies_driver' => env('VIES_DRIVER') ?: 'null',
        'vies_endpoint' => env('VIES_ENDPOINT', 'https://ec.europa.eu/taxation_customs/vies/services/checkVatService'),
    ],

    'billing' => [
        // The most seats a subscription may carry through /v1 — a checkout's
        // `quantity` and a seat change. A ceiling, not a plan limit: the
        // quantity multiplies money, and an unbounded one reaches the money
        // arithmetic's own limit rather than a validation message (v1.33.0).
        'max_seat_quantity' => (int) env('VENTPAY_MAX_SEAT_QUANTITY', 10000),

        // How far back the billing cycle looks for a finalised document that
        // was never charged (HUMAN-QUEUE #73). A cycle that died between
        // finalising and charging picks the document up on the next pass;
        // one finalised longer ago than this is left to a person rather than
        // charged by surprise — the first thing PAYMENTS_LIVE would otherwise
        // do is sweep every open document the system ever raised.
        'first_charge_window_days' => (int) env('VENTPAY_FIRST_CHARGE_WINDOW_DAYS', 7),

        // When a period's fee is billed (owner decision, 2026-10-13,
        // HUMAN-QUEUE #119 (a)): `advance` — when the period starts, so the
        // first period is charged right after checkout; `arrears` — when it
        // ends. Metered prices are billed in arrears either way: usage is
        // only known once the period is over. A plan change in the middle of
        // a period is settled on the next period's document under `advance`.
        // `arrears` is the default because it is what every document so far
        // was raised under; the deployment sets `advance`.
        'timing' => env('VENTPAY_BILLING_TIMING', 'arrears') === 'advance' ? 'advance' : 'arrears',
    ],

    'subscriptions' => [
        // How long a subscription may wait for its first payment before it
        // expires (spec 9.1). A day is long enough for a bank to settle and
        // short enough that an abandoned checkout does not hold a seat.
        'incomplete_hours' => (int) env('VENTPAY_INCOMPLETE_HOURS', 24),

        // How many times the sweep may fail to apply one scheduled change
        // before it gives up on it. Retrying hourly for ever is not a retry,
        // it is a silence: the same exception class goes to the same log and
        // the change never happens. Giving up writes an audit row with the
        // reason, which is a thing somebody can be alerted on.
        'max_schedule_attempts' => (int) env('VENTPAY_MAX_SCHEDULE_ATTEMPTS', 5),
    ],

    'entitlements' => [
        'grace_hours' => env('ENTITLEMENT_GRACE_HOURS', 24),
        'cache_ttl' => 300,

        // What a suite's subscription grants in each app it contains (owner decision, 2027-01-01): the app asking
        // `?product=<app>` gets the plan named here, with that plan's CURRENT limits. The content is the table on
        // ventureco.app/pricing; its "bought one by one" prices are the sums of exactly these plans.
        //   plan        the app's plan in this tenant's catalogue
        //   name        what to call it when the catalogue has no such plan (then `limits` is all of it)
        //   limits      added to the plan's own limits, or replacing them
        //   from_suite  limits taken from the suite's own version (how many people, how many signatures)
        'suites' => [
            'ventsuite' => [
                'start' => [
                    'ventpost' => ['plan' => 'solo'],
                    'ventmail' => ['plan' => 'starter'],
                    'venturl' => ['plan' => 'starter'],
                    // ventWatch's Civil plan, sold by hand and so not in the catalogue: its `billing.fallback`.
                    'ventwatch' => ['name' => 'civil', 'limits' => [
                        'topics.max' => 1,
                        'mentions.monthly' => 2_000,
                        'sources.tier' => 1,
                        'social.owned.max' => 1,
                        'social.reseller.enabled' => 0,
                        'x.posts.monthly' => 0,
                        'ai.tokens.monthly' => 0,
                        'youtube.units.daily' => 0,
                        'digests.daily.max' => 0,
                        'crisis.enabled' => 0,
                        'api.enabled' => 0,
                        'client_accounts.max' => 0,
                        'whitelabel.enabled' => 0,
                        'retention.months' => 6,
                        'backfill.months' => 0,
                    ]],
                    'ventstudio' => ['plan' => 'site', 'limits' => ['sites.max' => 1]],
                    'ventcookie' => ['plan' => 'basic', 'limits' => ['sites.max' => 1]],
                    'venttask' => ['plan' => 'team', 'from_suite' => ['people.max']],
                    'ventdocs' => ['plan' => 'team', 'from_suite' => ['people.max']],
                    'ventsign' => ['name' => 'start', 'from_suite' => ['signatures.monthly', 'people.max']],
                    'ventvault' => ['plan' => 'team', 'from_suite' => ['people.max']],
                    'ventpass' => ['plan' => 'team', 'from_suite' => ['people.max']],
                ],
                'team' => [
                    'ventpost' => ['plan' => 'team'],
                    'ventmail' => ['plan' => 'growth'],
                    'venturl' => ['plan' => 'growth'],
                    'ventwatch' => ['plan' => 'starter'],
                    'ventstudio' => ['plan' => 'business', 'limits' => ['sites.max' => 1]],
                    'ventcookie' => ['plan' => 'pro', 'limits' => ['sites.max' => 1]],
                    'venttask' => ['plan' => 'team', 'from_suite' => ['people.max']],
                    'ventdocs' => ['plan' => 'team', 'from_suite' => ['people.max']],
                    'ventsign' => ['name' => 'team', 'from_suite' => ['signatures.monthly', 'people.max']],
                    'ventvault' => ['plan' => 'team', 'from_suite' => ['people.max']],
                    'ventpass' => ['plan' => 'team', 'from_suite' => ['people.max']],
                ],
                'business' => [
                    'ventpost' => ['plan' => 'agency'],
                    'ventmail' => ['plan' => 'scale'],
                    'venturl' => ['plan' => 'business'],
                    'ventwatch' => ['plan' => 'growth'],
                    'ventstudio' => ['plan' => 'shop', 'limits' => ['sites.max' => 1]],
                    'ventcookie' => ['plan' => 'ultimate', 'limits' => ['sites.max' => 1]],
                    'venttask' => ['plan' => 'business', 'from_suite' => ['people.max']],
                    'ventdocs' => ['plan' => 'business', 'from_suite' => ['people.max']],
                    'ventsign' => ['name' => 'business', 'from_suite' => ['signatures.monthly', 'people.max']],
                    'ventvault' => ['plan' => 'business', 'from_suite' => ['people.max']],
                    'ventpass' => ['plan' => 'business', 'from_suite' => ['people.max']],
                ],
            ],
        ],
    ],

    'dunning' => [
        // A chase held back by the owner's switch looks again after this long
        // (HUMAN-QUEUE #71 b) — no rung, no cap.
        'paused_retry_seconds' => 21_600,
        'schedule_days' => [1, 3, 5, 7],
        'readonly_after_days' => 14,
        'cancel_after_days' => 30,
        // How long past the cancellation day a `processing` payment may still
        // hold the ladder (HUMAN-QUEUE #67, A14 review): money in flight waits,
        // but a chain of slow payments must not keep access for ever.
        'in_flight_grace_days' => 14,
        'business_hours_only' => true,
        // How long to wait after OUR side fails — a timeout, a database
        // hiccup. Not one of the customer's scheduled attempts: nothing was
        // asked of their card, so nothing is spent.
        'deferred_retry_seconds' => (int) env('DUNNING_DEFERRED_RETRY_SECONDS', 3600),
        // How many times our own side may fail before the chase stops and says
        // so. Without a limit a misconfigured deployment defers hourly for
        // ever: no exhaustion, no alarm, and a table that grows and cannot be
        // pruned — a completely broken tenant looking exactly like a working
        // one. Half a day at the default retry interval.
        'max_deferrals' => (int) env('DUNNING_MAX_DEFERRALS', 12),
        // How long a pass's claim on a due attempt holds. Longer than any
        // provider call and shorter than the next useful rung: a claim left
        // by a pass that died is taken over after this, and Payments is asked
        // what happened before the card is.
        'claim_lease_seconds' => (int) env('DUNNING_CLAIM_LEASE_SECONDS', 7_200),
        // The admin override may not ask the card again within this many
        // hours of its last answer. Zero turns the floor off.
        'override_min_interval_hours' => (int) env('DUNNING_OVERRIDE_MIN_INTERVAL_HOURS', 4),
        /*
         * And the same two numbers for a CREDIT-NOTE CONFLICT, which is a
         * different clock.
         *
         * A deferral is an infrastructure fault: it retries hourly and half a
         * day is plenty, because nobody has to do anything for it to clear. A
         * conflict clears when a PERSON cancels a payment at the provider —
         * and half a day does not survive a Friday evening. Issue a credit
         * note at 18:00 beside an in-flight payment and the process is stopped
         * by six on Saturday morning; a stopped process is never revived (only
         * a fresh failure moves one, and this one has nothing left to fail),
         * so on Monday the operator resolves the conflict and nothing happens
         * — while the ladder has gone on cancelling the subscription for a
         * debt nobody will ask for again. The second reviewer walked that
         * weekend through.
         *
         * Six hours apart, twenty times: five days, which covers a long
         * weekend and a bank holiday behind it.
         */
        'conflict_retry_seconds' => (int) env('DUNNING_CONFLICT_RETRY_SECONDS', 21600),
        'max_conflicts' => (int) env('DUNNING_MAX_CONFLICTS', 20),

        /*
         * `ApplyDisputeLost`'s own retry, away from the outbox relay's
         * (PR #102 review, round 3): the listener on `dispute.lost` must
         * never throw — doing so used to hold back the SAME dispatch's other
         * listeners (the ledger, Entitlements' cache invalidation, and the
         * webhook fan-out, which boots after this module and so never even
         * ran) behind this module's own retryable cases. A queued job gets
         * its own backoff instead, decoupled from everyone else who is also
         * listening for this event.
         *
         * ONLY the schedule is configured here (PR #102 review, round 4,
         * security NIT) — `ApplyDisputeLost::$tries` is DERIVED from its own
         * length (`count($backoff) + 1`: one wait before each retry, plus the
         * first, immediate attempt), rather than kept as an independent
         * number that could silently drift from the array it describes. A
         * sixth backoff entry here always means a seventh attempt, never a
         * number to remember to update in two places.
         *
         * Six waits, about 171 minutes (2 h 51 m) end to end across seven
         * attempts — comfortably past the hourly trial sweep
         * (`endExpiredTrials()`) this schedule exists for in the first
         * place: the second wait alone (5 m) already covers one tick most of
         * the time, and the fourth (30 m) covers it even starting right
         * after a sweep just ran.
         */
        'dispute_lost_retry' => [
            'backoff_seconds' => [60, 300, 900, 1800, 3600, 3600],
        ],
    ],

    'tokens' => [
        'allow_overdraft' => false,
        'low_balance_threshold' => 50,
    ],

    /*
     * The admin lists' export and saved views (UI v2 U5).
     */
    'lists' => [
        'export' => [
            // Up to this many rows the file streams in the request; above it,
            // a queued job writes it to the local disk (TODO ventVault).
            'sync_max_rows' => (int) env('VENTPAY_EXPORT_SYNC_MAX_ROWS', 2000),
            // How long a download link works, and how long the file is kept.
            'link_minutes' => (int) env('VENTPAY_EXPORT_LINK_MINUTES', 15),
            'file_hours' => (int) env('VENTPAY_EXPORT_FILE_HOURS', 24),
            'queue' => 'default',
        ],
        // A view per administrator and list, so the menu stays a menu.
        'saved_views_max' => 20,
    ],

    // The accounting report (M7.10): its files are generated by a queued job
    // on the local disk (TODO ventVault) and fetched by who asked.
    'reports' => [
        // Never `payments`: a month-end report must not delay collecting money
        // (`QueuesAreWorkedTest` keeps this one worked).
        'queue' => 'default',
        'link_minutes' => (int) env('VENTPAY_REPORT_LINK_MINUTES', 15),
        'file_hours' => (int) env('VENTPAY_REPORT_FILE_HOURS', 24),
    ],

    'retention' => [
        // The kernel's working data carries customer data, so it has an end.
        // Long enough that a client can still retry, short enough that a
        // stored response body is not a permanent record.
        'idempotency_grace_hours' => env('VENTPAY_IDEMPOTENCY_RETENTION_HOURS', 72),
        'outbox_days' => env('VENTPAY_OUTBOX_RETENTION_DAYS', 30),
        // The Null invoicer's previews: pseudonymous test-mode data, not a
        // fiscal record (ventpay:prune-invoice-previews).
        'invoice_preview_days' => 90,
        // A dead public document link (expired or revoked) goes this many days
        // after it died (ventpay:prune-document-links).
        'document_link_days' => 30,
        // Step-up challenges (ADR 0005): who proved a second factor for which
        // request. The fact stays in the audit; the row ends here.
        'step_up_days' => 90,
        // Read by `ventpay:prune-fiscal` (M6.6b): audit rows and archived
        // invoice PDFs go at the start of the ninth year after the fiscal year
        // they belong to. Never below eight — the command refuses.
        'fiscal_years' => 8,
        // The merchants' own documents (Connect V7b, HUMAN-QUEUE #152, owner decision 2026-12-11): ten years.
        'merchant_fiscal_years' => 10,
        // A year kept on top of the eight while the start of the count is an
        // open legal reading (HUMAN-QUEUE #79). Keeping longer is lawful.
        'fiscal_margin_years' => 1,
        // A VIES check no tax determination cites is a cache entry, not
        // evidence (HUMAN-QUEUE #47): for a sole trader the VAT number
        // identifies a person, and nothing needs it once the cache has aged.
        'unused_vies_check_days' => 90,
        // How long token movements are kept in detail before
        // `ventpay:compact-tokens` folds what nets to zero into an opening
        // row (HUMAN-QUEUE #54). Long enough to answer "you charged me four
        // times for the same signature" about last year's usage.
        'token_detail_days' => 400,
        // Compaction deletes lot-to-draw allocations of UNPRICED lots; a paid
        // lot and the draws from it are never folded (M6.4b PR 5), and the
        // liability release (2300 -> 4200, #52) is booked per allocation as it
        // is written. OFF until the owner has approved the detail window —
        // the accounting retention may want the detail for eight years (#54,
        // #87). Not a live switch; a data-lifecycle one.
        'token_compaction_enabled' => filter_var(env('VENTPAY_TOKEN_COMPACTION', false), FILTER_VALIDATE_BOOLEAN),
        // `accounting_periods.closed_by` is a ventSSO subject and therefore
        // personal data, and it has no prune of its own on purpose: who closed
        // a month is part of the fiscal record the eight years above cover,
        // the same way the coded reason on a subscription event is. It ends
        // when the period does.
        //
        // `reopened_by` is the same fact about the same row and ends the same
        // way. `reopen_reason` is different and worth its own sentence: it is
        // FREE TEXT an operator types, so it can carry a customer's name, and
        // it is deliberately kept anyway — a reopening whose reason has been
        // pruned away is a month that opened for no recorded cause, which is
        // the exact defect the column exists to prevent. It is part of the
        // fiscal record for the same eight years, and it is the operator's
        // job not to write a person into it. The same reason is copied into
        // `audit_logs.changes`, which is append-only and has no prune of its
        // own either — so the sentence lives in two places and ends in
        // neither before the period does.
        'gateway_events_months' => 24,
        'webhook_log_days' => 90,
        // The developer log's redacted /v1 request lines (UI v2, U12).
        'api_request_log_days' => 30,

        // Billed usage, once the document it is behind is old enough to be
        // beyond argument. The rows carry a third party's own names for
        // batches — reporters put usernames and addresses in such fields —
        // and they are the evidence behind an invoice line, so they end when
        // the argument about that line does. Only BILLED rows: an unbilled or
        // voided one is unfinished business.
        'usage_days' => (int) env('VENTPAY_USAGE_RETENTION_DAYS', 400),

        // The chase, once it is over. A dunning process and its attempts name
        // a customer and record that they did not pay — which is personal data
        // with no reason to outlive the question it answers. Kept long enough
        // to settle a dispute about how often a card was charged ("you tried
        // four times in two days"), and no longer. The DOCUMENTS the chase was
        // about are fiscal records and keep their own eight years.
        'dunning_months' => 24,
        'entitlement_snapshot_months' => 24,

        // The billing run's own working log — which subscription it looked at
        // in which hour. Operational, not fiscal: the documents it produced
        // are kept for `fiscal_years`, and this says how they were produced.
        // It grows by one row per subscription per hour, and it is keyed by
        // subscription_id, so it is personal data with no reason to outlive
        // the question "why did last quarter's run behave like that".
        'billing_run_log_days' => env('VENTPAY_BILLING_RUN_LOG_RETENTION_DAYS', 180),

        // The free-text note a person may attach to a subscription change.
        // The coded reason beside it is the audit trail and stays; this is
        // what somebody wrote in their own words, and it is the part a
        // deletion request is actually about. Two years is long enough to
        // answer "why did this change" from memory and short enough that it
        // does not become a permanent record of a phone call.
        'change_note_days' => env('VENTPAY_CHANGE_NOTE_RETENTION_DAYS', 730),

        // A person's account of a reconciliation difference, and the ventSSO
        // subject who gave it. Somebody's words about a named customer's
        // payment, so it has an end — but the end is the fiscal one, not a
        // shorter convenience.
        //
        // Eight years, matching `fiscal_years`, because the month it explains
        // is kept that long: an audit opened in the sixth year would otherwise
        // find a closed month whose reason reads `[retention]`, which is the
        // one question the explanation exists to answer. Five years, as this
        // first said, was shorter than the thing it belongs to — and the
        // comment claimed the opposite.
        'reconciliation_explanation_days' => env('VENTPAY_RECONCILIATION_NOTE_RETENTION_DAYS', 2922),

        // `failed_jobs` (HUMAN-QUEUE #81 a): Laravel's own `queue:prune-
        // failed` default is 24 hours, which is not a decision this repo
        // made — thirty days is long enough for an operator to notice and
        // act on a failure without the table growing forever. The
        // `SafeFailedJobProvider`/`SafeHorizonJobRepository` wrappers
        // (`AppServiceProvider`) are what keep the `exception` column itself
        // safe in the meantime; this is only how long a safe row is kept.
        'failed_jobs_days' => (int) env('VENTPAY_FAILED_JOBS_RETENTION_DAYS', 30),

        // `mail_dispatches` (M6 ventMail activation): the row carries the
        // recipient address and the template's own variables — unlike its
        // siblings above, personal data by construction, not by accident.
        // Read by `ventpay:prune-mail-dispatches`, which only ever removes a
        // finished row (`sent`/`failed`): a `pending` one is a question
        // nobody has answered yet, and deleting it would destroy the one
        // lead a stuck send has.
        'mail_dispatches_days' => (int) env('VENTPAY_MAIL_DISPATCHES_RETENTION_DAYS', 30),

        // `integration_setups.abandon_reason` (ADR 0003, owner decision
        // 2026-10-01): free text an admin typed about why a wizard attempt
        // was given up on, so it ends like the other free-text columns in
        // this list. Read by `ventpay:prune-integration-abandon-reasons`,
        // which only ever empties the column — the row, `abandoned_at` and
        // every other field of a finished setup stay for good.
        'integration_abandon_reason_days' => (int) env('VENTPAY_INTEGRATION_ABANDON_REASON_RETENTION_DAYS', 730),

        // `reasons` (HUMAN-QUEUE #72, #95 c; owner decision, 2026-10-01): the
        // shared home for a free-text reason an administrator typed — a
        // dunning override, a gateway account's stop/resume, an invoicer
        // account's activation. `audit_logs.changes` keeps only the
        // `reason_ref` this table hands out, never the text, and
        // `ventpay:prune-kernel` deletes the row itself once it is past this
        // window — unlike `integration_setups.abandon_reason` or a
        // subscription's change note, a `reasons` row has nothing else worth
        // keeping once its text is gone. Same 730 days as those two: long
        // enough to answer "why was this done" from memory, short enough
        // that it does not become a permanent record of a phone call. NOT
        // `reopen_reason` on `accounting_periods` — that one is a fiscal
        // record on purpose and keeps the eight years `audit_logs` does;
        // this list is for judgement calls, not the fiscal record.
        'reason_days' => (int) env('VENTPAY_REASON_RETENTION_DAYS', 730),
    ],

    /*
     * Domain event to journal entry (specifikáció 14.3).
     *
     * Configuration rather than code because the chart of accounts is a human
     * gate: HUMAN-QUEUE #1 has an accountant reviewing these mappings, and
     * their answer should be a deployment rather than a release. What is NOT
     * here is the arithmetic — a line names an account, a side, and one of the
     * amount roles the mapper derives (`total`, `net`, `tax`, `amount`,
     * `fee`). An accountant reviewing this file reads account codes and sides,
     * not expressions.
     *
     * An event with no entry here is not a ledger event, which most domain
     * events are not. An event WITH an entry here that cannot be mapped stops
     * loudly instead: see UnmappedLedgerEvent.
     */
    'ledger' => [
        'mappings' => [
            'billing_document' => [
                // The invoice is the claim on the customer: the whole of it is
                // receivable, the net is revenue, and the VAT is owed to the
                // tax authority rather than earned.
                //
                // A token-package document is booked by `token_package.*`
                // below (M6.4b): its events carry `ledger_scope`, and each
                // mapping lists the scopes it steps aside for. A scope NOT
                // listed stops the posting — see LedgerMapper.
                'finalized' => [
                    'description' => 'Billing document finalised',
                    'skip_scopes' => ['token_package'],
                    'lines' => [
                        ['account' => '1200', 'side' => 'debit', 'amount' => 'total'],
                        ['account' => '4100', 'side' => 'credit', 'amount' => 'net'],
                        ['account' => '2100', 'side' => 'credit', 'amount' => 'tax'],
                    ],
                ],
                // A credit note. One event, and the split between the two
                // counter-accounts is an AMOUNT rather than a flag, because
                // "has it been paid" is not a yes-or-no question: a document
                // can be part paid, and then part of the credit writes off a
                // claim while part of it becomes money to give back.
                //
                // Two events with fixed lines could not express that. Either
                // one of them was wrong by the paid amount — the receivable
                // ledger showing a debt that is settled, or a liability for
                // money never received. With the split as amounts, the
                // producer states both, the mapper's balance check catches a
                // wrong split for free, and the clean cases still come out as
                // two lines because a zero line is dropped.
                // The customer's own credit — a refund that came back (#93 b) —
                // settling this document: what we owed them pays what they owe
                // us. A settlement, not a discount: revenue and VAT are untouched.
                // Money on a written-off claim (#91, owner decision 2026-10-15):
                // other income, and the VAT comes back — restored where the
                // reversal took it, clearing the receivable where it still
                // stands. Beyond the claim, owed back. Split by `RecoverySplit`,
                // cumulatively; zero lines drop out.
                'recovered' => [
                    'description' => 'Written-off receivable recovered',
                    'lines' => [
                        ['account' => '1100', 'side' => 'debit', 'amount' => 'amount'],
                        ['account' => '4900', 'side' => 'credit', 'amount' => 'recovered_net'],
                        ['account' => '2100', 'side' => 'credit', 'amount' => 'restored_tax'],
                        ['account' => '1200', 'side' => 'credit', 'amount' => 'receivable_tax'],
                        ['account' => '2400', 'side' => 'credit', 'amount' => 'excess'],
                    ],
                ],
                'credit_applied' => [
                    'description' => 'Customer credit applied to a billing document',
                    'lines' => [
                        ['account' => '2400', 'side' => 'debit', 'amount' => 'amount'],
                        ['account' => '1200', 'side' => 'credit', 'amount' => 'amount'],
                    ],
                ],
                'credited' => [
                    'description' => 'Credit note issued',
                    'skip_scopes' => ['token_package'],
                    'lines' => [
                        ['account' => '4100', 'side' => 'debit', 'amount' => 'net'],
                        ['account' => '2100', 'side' => 'debit', 'amount' => 'tax'],
                        ['account' => '1200', 'side' => 'credit', 'amount' => 'receivable_relief'],
                        ['account' => '2400', 'side' => 'credit', 'amount' => 'refund_due'],
                    ],
                ],
                // Written off. The revenue stays earned — the supply happened
                // and the invoice was real — so what is lost is the claim, and
                // a claim is an expense rather than negative revenue.
                //
                // THE NET, and the VAT does not reverse here. Owner decision of
                // 2026-09-20 (HUMAN-QUEUE #1/b): reducing output tax under
                // Áfa tv. 77. § (7) has conditions, and a dunning run does not
                // establish them — so the loss booked now is the net, and the
                // VAT portion of the claim STAYS ON THE RECEIVABLE until
                // somebody has checked those conditions and `vat_reversed`
                // below clears it.
                //
                // There is a second balancing reading, and the owner chose
                // against it: booking the GROSS as a loss now and taking the
                // tax back out of the loss later. The two end identically —
                // 1200 at zero, 2100 at zero, the net in 5300 — and differ
                // only in between: this one leaves a receivable standing on a
                // document already written off, the other overstates the loss
                // by the VAT until the reversal. The owner's answer is that a
                // claim whose tax we have not yet recovered is still a claim.
                'uncollectible' => [
                    'description' => 'Billing document written off as uncollectible',
                    'lines' => [
                        ['account' => '5300', 'side' => 'debit', 'amount' => 'net'],
                        ['account' => '1200', 'side' => 'credit', 'amount' => 'net'],
                    ],
                ],
                // Voided: the supply did not happen, so — unlike the write-off,
                // where the revenue stays — everything the finalisation booked
                // is taken back. But only WHAT IS STILL STANDING: a credit note
                // has already reversed its own share (base, tax and claim)
                // through its own entry, and reversing the document's total
                // here would take that share out a second time.
                //
                // THIS WAS MISSING until the PR #46 review found it: only an
                // open — already booked — document can be voided, and the
                // mapper skips an event it has no mapping for, so a void
                // document's receivable, revenue and VAT stayed in the ledger.
                // `ventpay:ledger-backfill-voids` books the ones voided before.
                'voided' => [
                    'description' => 'Billing document voided',
                    'skip_scopes' => ['token_package'],
                    'lines' => [
                        ['account' => '4100', 'side' => 'debit', 'amount' => 'outstanding_net'],
                        ['account' => '2100', 'side' => 'debit', 'amount' => 'outstanding_tax'],
                        ['account' => '1200', 'side' => 'credit', 'amount' => 'outstanding'],
                    ],
                ],
                // The other half: a human act, after the write-off, reducing
                // the output tax and clearing what was left of the claim.
                //
                // Deliberately NOT the credit note's lines, although 2100 is
                // debited in both — a credit note takes the tax BASE back as
                // well (4100), and this does not. The supply happened, and the
                // revenue stays.
                'vat_reversed' => [
                    'description' => 'VAT reversed on an uncollectible receivable',
                    // Reporting (M7.10): reversing the VAT also takes the written-off net out
                    // of the VAT base — that net is the one `uncollectible` (below, same group)
                    // booked on the same document. Read by the accounting report only; the
                    // mapper ignores it.
                    'base_written_off_by' => 'uncollectible',
                    'lines' => [
                        ['account' => '2100', 'side' => 'debit', 'amount' => 'tax'],
                        ['account' => '1200', 'side' => 'credit', 'amount' => 'tax'],
                    ],
                ],
            ],
            'payment' => [
                // The customer's debt becomes the provider's. No fee here: at
                // this moment nobody knows it — the provider deducts it on its
                // own books, and that movement arrives separately.
                'succeeded' => [
                    'description' => 'Payment succeeded',
                    'lines' => [
                        ['account' => '1100', 'side' => 'debit', 'amount' => 'amount'],
                        ['account' => '1200', 'side' => 'credit', 'amount' => 'amount'],
                    ],
                ],
                // Against the refund liability, not against revenue. Revenue
                // that was earned stays earned; what changes is that we owe
                // the money back, and the provider pays it out of our balance.
                'refunded' => [
                    'description' => 'Refund paid out',
                    'lines' => [
                        ['account' => '2400', 'side' => 'debit', 'amount' => 'amount'],
                        ['account' => '1100', 'side' => 'credit', 'amount' => 'amount'],
                    ],
                ],
                // The same refund, back (HUMAN-QUEUE #37): it failed after it
                // went out, the money returned to our balance, and the
                // customer is owed it again — the refund liability reopens.
                'refund_reversed' => [
                    'description' => 'Refund came back',
                    'lines' => [
                        ['account' => '1100', 'side' => 'debit', 'amount' => 'amount'],
                        ['account' => '2400', 'side' => 'credit', 'amount' => 'amount'],
                    ],
                ],
                // Money on a document that owes nothing any more — voided, or
                // credited in full (HUMAN-QUEUE #85, owner decision
                // 2026-10-15). Not a payment of anything: it is owed back, and
                // the refund the runbook asks for clears this same liability.
                'received_on_closed_document' => [
                    'description' => 'Money received on a closed document, owed back',
                    'lines' => [
                        ['account' => '1100', 'side' => 'debit', 'amount' => 'amount'],
                        ['account' => '2400', 'side' => 'credit', 'amount' => 'amount'],
                    ],
                ],
            ],
            // The provider's cut, once it is known. Separate from the payment
            // on purpose: booked together they would need a figure that does
            // not exist yet, and an estimated fee is a made-up number in the
            // ledger.
            'psp_fee' => [
                'observed' => [
                    'description' => 'Provider fee',
                    'lines' => [
                        ['account' => '5100', 'side' => 'debit', 'amount' => 'fee'],
                        ['account' => '1100', 'side' => 'credit', 'amount' => 'fee'],
                    ],
                ],
            ],
            'dispute' => [
                // The money is taken back out of the balance, and the
                // customer owes it again — this is not a refund, nothing was
                // agreed. Whether the debt is then pursued or written off is a
                // later decision with its own event, which is why the
                // receivable comes back rather than turning straight into a
                // loss.
                'lost' => [
                    'description' => 'Dispute lost',
                    'lines' => [
                        ['account' => '1200', 'side' => 'debit', 'amount' => 'amount'],
                        ['account' => '1100', 'side' => 'credit', 'amount' => 'amount'],
                    ],
                ],
                'fee_charged' => [
                    'description' => 'Dispute fee',
                    'lines' => [
                        ['account' => '5200', 'side' => 'debit', 'amount' => 'fee'],
                        ['account' => '1100', 'side' => 'credit', 'amount' => 'fee'],
                    ],
                ],
            ],
            // Tokens are the customer's money until they are used. Booked as
            // revenue on purchase, the balance sheet would overstate earnings
            // by every token ever sold and not spent.
            //
            // A SINGLE-PURPOSE VOUCHER (owner decision, 2026-09-26, M6.4b):
            // the place of supply and the rate are known when the package is
            // sold, so the VAT is due then, with the fiscal invoice — and the
            // liability is the NET. What consumption and expiry release is
            // the lot's net value; the tax is not touched again.
            //
            // The document these belong to is finalised, credited and voided
            // like any other, but its `billing_document.*` events carry
            // `ledger_scope: token_package` and step aside: the lines here
            // replace them, revenue (4100) with the liability (2300).
            'token_package' => [
                'purchased' => [
                    'description' => 'Token package purchased',
                    'lines' => [
                        ['account' => '1200', 'side' => 'debit', 'amount' => 'total'],
                        ['account' => '2300', 'side' => 'credit', 'amount' => 'net'],
                        ['account' => '2100', 'side' => 'credit', 'amount' => 'tax'],
                    ],
                ],
                // The credit note's lines with the liability in place of
                // revenue. Only unspent value can be credited — that is the
                // producer's rule (M6.4b PR 6); the mapper books the net it is
                // given.
                'credited' => [
                    'description' => 'Token package credited',
                    'lines' => [
                        ['account' => '2300', 'side' => 'debit', 'amount' => 'net'],
                        ['account' => '2100', 'side' => 'debit', 'amount' => 'tax'],
                        ['account' => '1200', 'side' => 'credit', 'amount' => 'receivable_relief'],
                        ['account' => '2400', 'side' => 'credit', 'amount' => 'refund_due'],
                    ],
                ],
                // Only an unpaid document is voided, and tokens reach the
                // wallet on payment — so nothing voided here was ever spent.
                'voided' => [
                    'description' => 'Token package voided',
                    'lines' => [
                        ['account' => '2300', 'side' => 'debit', 'amount' => 'outstanding_net'],
                        ['account' => '2100', 'side' => 'debit', 'amount' => 'outstanding_tax'],
                        ['account' => '1200', 'side' => 'credit', 'amount' => 'outstanding'],
                    ],
                ],
            ],
            // Released at the lot's NET value, per allocation (M6.4b PR 5):
            // the remaining value split by largest remainder
            // (`Allocator::largestRemainder`) as [allocated, remaining] tokens,
            // a tie going to the allocated part, and the allocation that
            // exhausts a lot takes the whole remainder — so
            // what a lot releases sums to exactly its net. The payload's
            // `amount_minor` is that value.
            'tokens' => [
                'consumed' => [
                    'description' => 'Tokens consumed',
                    'lines' => [
                        ['account' => '2300', 'side' => 'debit', 'amount' => 'amount'],
                        ['account' => '4200', 'side' => 'credit', 'amount' => 'amount'],
                    ],
                ],
                // Expiry earns the same way consumption does: the obligation
                // to deliver has ended, and what was held against it is ours.
                'expired' => [
                    'description' => 'Tokens expired',
                    'lines' => [
                        ['account' => '2300', 'side' => 'debit', 'amount' => 'amount'],
                        ['account' => '4200', 'side' => 'credit', 'amount' => 'amount'],
                    ],
                ],
            ],
        ],
    ],

    'outbox' => [
        // Specifikáció 19.2: 1 m, 5 m, 30 m, 2 h, 6 h, 24 h, then dead letter.
        'retry_minutes' => [1, 5, 30, 120, 360, 1440],
        'batch' => 100,

        /*
         * Events that mean somebody has to look.
         *
         * The outbox is where the system says what happened; these are the
         * ones where "said" is not enough until a consumer exists to hear it.
         * Every name here is recorded as an error in the log as well, so the
         * alerting that already watches the log catches them — see
         * HUMAN-QUEUE #26, which is the standing condition that each of these
         * gets a reader before PAYMENTS_LIVE is flipped.
         *
         * One list, in the module that owns the outbox, rather than a
         * Log::error beside each raise: the raises live in four different
         * methods across two packets, and a rule spread that thin is a rule
         * the fifth raise forgets.
         */
        'alarms' => [
            // The provider never decided, so the money may or may not have
            // moved. Neither failed nor succeeded may be assumed.
            'payment.outcome_unknown',
            'payment.refund_outcome_unknown',
            // The provider answered something that cannot be true of what we
            // asked.
            'payment.refund_contradicted',
            // A chargeback larger than the payment it disputes.
            'dispute.exceeds_payment',
            // Money arrived for a payment that is already over.
            'payment.money_after_close',
            // A credit note landed while a payment was in flight, so the
            // instruction at the provider is for more than is now owed. Only a
            // person can decide: cancel and re-collect, or refund afterwards.
            'payment.exceeds_outstanding',
            // And the same conflict after the money has actually landed: the
            // claim is now negative and somebody is owed the difference.
            'payment.money_exceeds_outstanding',
            // Differences between the provider's books and ours.
            'reconciliation.items_open',
            // A charge claimed and never confirmed — a worker died between the
            // claim and the provider (HUMAN-QUEUE #86).
            'payment.stuck_unconfirmed',
            // An Elavon renewal taken as paid (`authorized` + `isAuthorized`)
            // and still not captured three days on, or voided / lapsed: the
            // money may never come (owner decision 2026-11-05, option A).
            'payment.mit_uncaptured',
            'payment.mit_charge_lost',
            // A token order paid and still not credited after the self-healing
            // look-back: money in, no tokens out (HUMAN-QUEUE #88).
            'token_order.paid_not_credited',
            // A gauge reading arrived for a period that is already invoiced.
            // It is not billed — a May peak on a June document would say
            // something false about June — and not thrown away either.
            // Somebody has to decide whether the earlier document needs a
            // credit note.
            'usage.late_for_closed_period',
            // A conversion ran on a quotation older than the day asked for.
            // Inside the threshold it is allowed; it is never silent.
            'fx.rate_stale',
            // A merchant's fiscal documents that only a person can unblock (v1.38.1, PR #181 review):
            // a balance's refund behind an increase that failed or was abandoned; a decrease that
            // would take a settling final invoice below zero; a storno held because its final invoice
            // carries a correction; a balance put on a plain invoice behind a storno not yet issued.
            'merchant_invoice.refund_blocked',
            'merchant_invoice.correction_held_below_zero',
            'merchant_invoice.storno_held_over_correction',
            'merchant_invoice.balance_behind_unissued_storno',
        ],
    ],

    /*
     * Operator alerts by e-mail, through ventMail (owner decision D3,
     * 2026-10-26; HUMAN-QUEUE #26, #99, #60 (b)). The recipient is not decided
     * yet: empty → the log (and the admin bell) only, as before. Sending also
     * needs ventMail switched on (VENTPAY_MAIL_DRIVER=ventmail +
     * VENTMAIL_ENABLED=true) and the `ventpay.operator_alert` template stored
     * in ventMail (variables: alert_kind, alert_name, reference, tenant_id,
     * mode, occurred_at, admin_url — identifiers only, no personal data).
     */
    'alerts' => [
        'email' => env('VENTPAY_ALERT_EMAIL', ''),
        'template' => 'ventpay.operator_alert',
        // The five of HUMAN-QUEUE #26 and #88's. The rest of `outbox.alarms` stays in
        // the bell and the log; adding one here is a review, not an env edit.
        'mail_alarms' => [
            'payment.outcome_unknown',
            'payment.refund_outcome_unknown',
            'payment.refund_contradicted',
            'dispute.exceeds_payment',
            'payment.money_after_close',
            // Token sales go live (owner decision D8, 2026-10-28): money in,
            // no tokens out is a customer waiting — mailed too (#88).
            'token_order.paid_not_credited',
            // The search index's sync job gave up (M7.1): a forgotten customer may still be in the index.
            'search.sync_failed',
            // The daily reindex could not finish (a task failed or timed out): nothing was swept.
            'search.reindex_failed',
            // The Elavon capture watchdog (owner decision 2026-11-05, option A):
            // a renewal on the books as paid whose money may never come.
            'payment.mit_uncaptured',
            'payment.mit_charge_lost',
            // A merchant's fiscal documents that only a person can unblock (v1.38.1, PR #181 review):
            // a balance's refund behind an increase that failed or was abandoned; a decrease that
            // would take a settling final invoice below zero; a storno held because its final invoice
            // carries a correction; a balance put on a plain invoice behind a storno not yet issued.
            'merchant_invoice.refund_blocked',
            'merchant_invoice.correction_held_below_zero',
            'merchant_invoice.storno_held_over_correction',
            'merchant_invoice.balance_behind_unissued_storno',
        ],
        // The test world's alarms are rehearsals: not mailed unless asked for.
        'test_world' => filter_var(env('VENTPAY_ALERT_TEST_WORLD', false), FILTER_VALIDATE_BOOLEAN),
        // The same alert (kind, name, tenant, world) at most once per window.
        'dedup_minutes' => (int) env('VENTPAY_ALERT_DEDUP_MINUTES', 60),
        // And at most this many alert mails an hour, all together.
        'max_per_hour' => (int) env('VENTPAY_ALERT_MAX_PER_HOUR', 20),
    ],

    /*
     * The product's languages (CLAUDE.md: i18n, English base, HU/DE/FR/IT/ES/RU)
     * — owner decision of 2026-09-28. The first is the default. Chosen per
     * request by Accept-Language; a language without its files falls back to
     * English, and `lang/<code>/` is where its translation goes.
     */
    'locales' => [
        'supported' => ['en', 'hu', 'de', 'fr', 'it', 'es', 'ru'],
        // Held to the framework's English keys by a contract test.
        'translated' => ['hu'],
    ],

    'api' => [
        // Per tenant, per minute. Generous enough for a catalogue import,
        // small enough that a retry loop cannot become an outage.
        'rate_limit_per_minute' => (int) env('VENTPAY_API_RATE_LIMIT', 300),
        // This one runs before authentication, so it sees every request —
        // including the family applications, which all arrive from one
        // gateway address. It is an abuse ceiling, not a shaping limit: the
        // per-tenant bucket does the shaping, and a tight number here would
        // have looked like an outage on launch day.
        'unauthenticated_rate_limit_per_minute' => (int) env('VENTPAY_API_ANON_RATE_LIMIT', 600),

        // Reporting reads whole tables to answer one question, and it shares
        // a database with the payment path — which specifikáció 22 says it
        // must not compete with. A dashboard refreshing every few seconds
        // fits comfortably; three hundred full scans a minute do not.
        'reporting_rate_limit_per_minute' => (int) env('VENTPAY_REPORTING_RATE_LIMIT', 30),

        /*
         * The admin screens: a person clicking through pages. Ten a minute —
         * the number below, once applied to every screen — answered 429 to
         * the owner after a handful of clicks (2026-10-13). An abuse ceiling
         * per signed-in subject, not a shaping limit.
         */
        'admin_rate_limit_per_minute' => (int) env('VENTPAY_ADMIN_RATE_LIMIT', 120),

        /*
         * The platform view alone, and a smaller number than the reporting
         * one on purpose: the reporting ceiling was sized for ONE report per
         * request, and the platform view runs one per TENANT — the price of
         * aggregating without bypassing row level security — so the same
         * number would mean thirty requests a minute each doing N full-table
         * reads, on the database specifikáció 22 says must not compete with
         * the payment path.
         */
        // The connectors' connection test: every call reaches a provider (UI v2 U8).
        'admin_connection_test_rate_limit_per_minute' => (int) env('VENTPAY_ADMIN_CONNECTION_TEST_RATE_LIMIT', 6),
        'admin_platform_rate_limit_per_minute' => (int) env('VENTPAY_ADMIN_PLATFORM_RATE_LIMIT', 10),

        /*
         * The command palette's search (ADR 0010), on top of the admin bucket.
         * It fires on typing (debounced), so it needs room above a page click
         * and a ceiling below "unbounded": every call is up to four indexed
         * prefix reads under a 500 ms statement timeout.
         */
        'admin_search_rate_limit_per_minute' => (int) env('VENTPAY_ADMIN_SEARCH_RATE_LIMIT', 60),

        // The inbound webhook ceiling. Higher still, because the caller is a
        // payment provider replaying a backlog after an outage, and throttling
        // that is how a webhook endpoint gets disabled and a day of
        // settlements goes unrecorded.
        'webhook_rate_limit_per_minute' => (int) env('VENTPAY_WEBHOOK_RATE_LIMIT', 3000),
    ],

    'idempotency' => [
        // How long a stored response stays replayable.
        'ttl_hours' => 24,
        // How long a claim holds the operation shut. Deliberately short: a
        // process that dies between claiming and answering must not freeze the
        // operation for the whole replay window.
        'lock_seconds' => env('VENTPAY_IDEMPOTENCY_LOCK_SECONDS', 90),
    ],

    // The public legal pages ventPay serves itself (owner, 2026-10-28,
    // HUMAN-QUEUE #113): `/aszf` (the current ÁSZF), `/aszf/{version}`
    // (a permalink), `/aszf/vemoa` and `/aszf/vemoa/{version}` (the Vemoa
    // annex, with the ÁSZF it belongs to). A published version's file never
    // changes — a correction is a new file, a new version and a new `current`
    // (tests/Feature/Platform/PublicTermsPagesTest pins the hashes). The
    // working drafts with internal notes stay in docs/jog/.
    'legal' => [
        'base_url' => 'https://pay.ventureco.app',
        'documents' => [
            'aszf' => [
                'path' => 'aszf',
                'title' => 'Általános Szerződési Feltételek — fizetős előfizetések',
                'current' => '1.0',
                'versions' => [
                    '1.0' => ['file' => 'resources/legal/aszf/1.0.md', 'effective' => '2026-10-28'],
                    // Elavon as a choosable payment partner (owner decision,
                    // 2026-11-01). Published, NOT current: making it the
                    // current version is the owner's act (HUMAN-QUEUE #144).
                    '1.1' => ['file' => 'resources/legal/aszf/1.1.md', 'effective' => '2026-11-01'],
                ],
            ],
            'aszf-vemoa' => [
                'path' => 'aszf/vemoa',
                'title' => 'A Vemoa-előfizetés feltételei — ÁSZF és C. melléklet',
                'current' => '1.0',
                'versions' => [
                    // The annex is part of the ÁSZF: each published version
                    // carries the ÁSZF version it was published with, so one
                    // address is the whole contract the customer accepted —
                    // per version, never per document.
                    '1.0' => ['file' => 'resources/legal/aszf-vemoa/1.0.md', 'effective' => '2026-10-28', 'includes' => ['aszf' => '1.0']],
                    // The Vemoa subscription through Elavon (owner decision,
                    // 2026-11-01). A tenant moves to it with
                    // `ventpay:set-tenant-terms vemoa --url=…/aszf/vemoa/1.1
                    // --terms-version=1.1` — the owner's act (#144).
                    '1.1' => ['file' => 'resources/legal/aszf-vemoa/1.1.md', 'effective' => '2026-11-01', 'includes' => ['aszf' => '1.1']],
                ],
            ],
        ],
    ],

    /*
     * The public release notes ventHub reads (`GET /changelog.json`, the
     * family's changelog-feed contract). Product content a person writes:
     * the file lives in the repository and ships with the release.
     */
    'changelog' => [
        'path' => resource_path('changelog.json'),
    ],

    /*
     * Realtime for the admin shell (M7.2). Whether it is on is the broadcast
     * connection (`broadcasting.default` = `reverb`), not a switch here.
     *
     * `public_url` is where a BROWSER connects, when that is not the
     * application's own origin under `/app` (which is what the in-image web
     * tier proxies to Reverb). Development points it at the Reverb port:
     * `ws://127.0.0.1:8093/app`.
     */
    'realtime' => [
        'public_url' => env('VENTPAY_REALTIME_PUBLIC_URL', ''),
    ],

];
