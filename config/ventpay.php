<?php

declare(strict_types=1);

return [

    'live' => [
        'payments' => env('PAYMENTS_LIVE', false),
        'invoicing' => env('INVOICING_LIVE', false),
        'fx' => env('FX_LIVE', false),
        'ledger_authoritative' => env('LEDGER_AUTHORITATIVE', false),
    ],

    'family' => [
        'ventvault_enabled' => env('VENTVAULT_ENABLED', false),
        'ventmail_enabled' => env('VENTMAIL_ENABLED', false),
        'ventsso_issuer' => env('VENTSSO_ISSUER'),
    ],

    'tenancy' => [
        // Every table with a tenant_id belongs here; a contract test fails if
        // one is missing, because a table outside this list has no policy.
        'scoped_tables' => [
            'workspace_members',
            'service_clients',
            'idempotency_keys',
            'audit_logs',
            'outbox_events',
        ],
        'app_role' => env('DB_APP_ROLE', 'ventpay_app'),
        'session_variable' => 'ventpay.tenant_id',
    ],

    'identity' => [
        // The ventSSO client whose roles count as ventPay roles.
        // ?: not the env() default: an empty VENTSSO_CLIENT_ID reaches config
        // as '' and would silently map every claim path to nothing.
        'client_role_key' => env('VENTSSO_CLIENT_ID') ?: 'ventpay',
        // The signature-free development verifiers refuse to run without this.
        // filter_var, because a boolean arrives as "1" from PHPUnit, as "true"
        // from a .env file, and as true from a cached config.
        'dev_tokens' => filter_var(env('VENTPAY_DEV_TOKENS', false), FILTER_VALIDATE_BOOLEAN),
        'audience' => 'ventpay',
        // Ordered by decreasing authority; a role outside this list is ignored.
        'roles' => ['owner', 'admin', 'finance', 'support', 'readonly'],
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
        'provider' => env('FX_PROVIDER', 'null'),
        'max_stale_days' => env('FX_MAX_STALE_DAYS', 3),
        'fallback_enabled_default' => false,
    ],

    'tax' => [
        'vies_cache_days' => env('VIES_CACHE_DAYS', 30),
        'require_two_evidences' => true,
    ],

    'entitlements' => [
        'grace_hours' => env('ENTITLEMENT_GRACE_HOURS', 24),
        'cache_ttl' => 300,
    ],

    'dunning' => [
        'schedule_days' => [1, 3, 5, 7],
        'readonly_after_days' => 14,
        'cancel_after_days' => 30,
        'business_hours_only' => true,
    ],

    'tokens' => [
        'allow_overdraft' => false,
        'low_balance_threshold' => 50,
    ],

    'retention' => [
        'fiscal_years' => 8,
        'gateway_events_months' => 24,
        'webhook_log_days' => 90,
        'entitlement_snapshot_months' => 24,
    ],

    'idempotency' => [
        'ttl_hours' => 24,
    ],

];
