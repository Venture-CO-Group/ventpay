<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * A modulhatárt nem csak névtérrel lehet átlépni.
 *
 * A `ModuleBoundariesTest` importokat vizsgál, és pont ezért engedte át, hogy
 * egy modul nyers táblanévvel olvasson egy másikéból — ami ugyanaz a
 * függőség, csak láthatatlanabb, és a kontraktus megkerülésével jár (nincs
 * `quantity`, nincs állapot, nincs semmi, amit a tulajdonos modul hozzátenne).
 */
$ownership = [
    'Platform' => ['tenants', 'idempotency_keys', 'audit_logs', 'outbox_events', 'currencies', 'maintenance_runs', 'reasons', 'role_limits', 'role_limit_usages', 'tenant_terms', 'tenant_return_urls', 'tenant_settings',
        // ADR 0007: the token pages' tenant lookup, behind `PublicLinkRoutes`.
        'public_link_routes'],
    'Identity' => ['workspace_members', 'service_clients'],
    'Customers' => ['customers', 'addresses', 'tax_identities', 'customer_billing_profiles'],
    'Catalog' => ['products', 'plans', 'plan_versions', 'prices', 'price_tiers', 'price_country_overrides', 'features', 'plan_features', 'coupons', 'discounts', 'token_packages', 'token_package_prices'],
    'Subscriptions' => ['subscriptions', 'subscription_items', 'subscription_phases', 'subscription_schedules', 'subscription_events',
        // M7.5 (ADR 0009): the save offers and the cancellation requests.
        'save_offers', 'cancellation_requests'],
    'Billing' => ['billing_runs', 'billing_documents', 'billing_document_lines', 'billing_run_items', 'customer_credits', 'billing_document_recoveries',
        // M7.7 (ADR 0007): the public document links.
        'document_links'],
    'Ledger' => [
        'ledger_accounts', 'journal_entries', 'journal_lines', 'ledger_balances', 'ledger_balances_snapshot',
        // A rekonciliáció tételei emberi szabad szöveget és SSO-alanyt
        // tartalmaznak; a zárás pedig azt mondja ki, hogy egy hónap számai
        // véglegesek. Egyik sem más modul nyers lekérdezésének való.
        'reconciliation_runs', 'reconciliation_items', 'accounting_periods',
        // ADR 0011: the FIFO lots of the exchange positions.
        'fx_lots',
    ],
    // A fizetési modul táblái. A `gateway_object_owners` külön figyelmet
    // érdemel: RLS nélküli, tehát egy másik modul lekérdezése bérlőhatáron át
    // olvasna — itt nem a modul-tisztaság a tét, hanem a tenancy.
    'Payments' => [
        'gateway_accounts', 'payment_methods', 'mandates', 'payments',
        'payment_attempts', 'refunds', 'disputes', 'gateway_object_owners',
        'gateway_customers', 'checkout_sessions', 'merchants', 'merchant_gateway_accounts', 'merchant_onboarding_sessions', 'merchant_customers', 'merchant_mandates', 'merchant_payment_methods', 'merchant_payments', 'merchant_refunds', 'merchant_disputes', 'merchant_off_platform_charges',
        // RLS-free like `gateway_object_owners`: a capability store (#25/#90).
        'payment_action_links',
        // M7.6 (ADR 0007): the hosted card update links.
        'card_update_links',
    ],
    // Ugyanez, még élesebben: a `gateway_events.payload` egy szolgáltató szó
    // szerinti üzenete egy megnevezett vevő fizetéséről, és a tábla nincs
    // bérlőre szűrve. Egy jövőbeli Reporting- vagy Admin-lekérdezés rajta
    // MINDEN bérlő eseményeit látná, és semmi nem szólna érte.
    'Webhooks' => ['gateway_events', 'gateway_event_processing', 'api_request_logs'],
    'Fx' => ['fx_rates'],
    'Tax' => ['tax_rates', 'vies_checks', 'tax_determinations', 'tax_evidences'],
    'Invoicing' => ['invoicer_accounts', 'fiscal_documents', 'fiscal_document_attempts', 'fiscal_buyers', 'invoice_previews', 'merchant_invoicer_accounts', 'merchant_fiscal_documents', 'merchant_fiscal_buyers'],
    // A mérés táblái, amik eddig hiányoztak a térképről — egy másik modul
    // nyersen lekérdezhette őket, és az őr nem szólt. A
    // `usage_reference_digests` a legélesebb: ő HORDOZZA az idempotenciát,
    // tehát aki megkerülve ír bele vagy olvassa, az a „ugyanaz a batch egyszer
    // kerül pénzbe" ígéretet kerüli meg.
    'Metering' => [
        'meters', 'usage_records', 'usage_reference_digests',
        'token_wallets', 'token_transactions', 'token_allocations', 'token_compacted_keys',
    ],
    // U3: the operator's bell. Written by the Admin listener on an outbox alarm.
    'Admin' => ['admin_notifications', 'admin_saved_views', 'admin_exports'],
    // M7.10: the accounting report's files, queued and finished.
    'Reporting' => ['report_exports'],
    // ADR 0003: the wizard's own state machine and probe log.
    'Integrations' => ['integration_setups', 'integration_probes'],
];

/**
 * Egy fájl sértései a tulajdonosi térkép szerint.
 *
 * Kiemelve, hogy ne csak a repó mai állapotára lehessen ráengedni, hanem egy
 * szintetikus párra is — enélkül az „őr tényleg megszólal" teszt a saját
 * keresőkifejezését keresi a saját maga összeállított sztringjében, ami a
 * PHP-t méri, nem az őrt.
 *
 * @param  array<string, list<string>>  $ownership
 * @return list<string>
 */
function table_access_violations(array $ownership, string $module, string $contents): array
{
    $violations = [];

    foreach ($ownership as $owner => $tables) {
        if ($module === $owner) {
            continue;
        }

        foreach ($tables as $table) {
            if (str_contains($contents, "table('{$table}')")) {
                $violations[] = "{$module} → {$table} (a {$owner} modulé)";
            }
        }
    }

    return $violations;
}

it('egy modul nem olvassa nyersen egy másik tábláját', function () use ($ownership) {
    $violations = [];
    $finder = (new Finder)->files()->in(base_path('app/Modules'))->name('*.php');

    foreach ($finder as $file) {
        $module = explode('/', $file->getRelativePathname())[0];

        $violations = [
            ...$violations,
            ...table_access_violations($ownership, $module, $file->getContents()),
        ];
    }

    expect($violations)->toBe([]);
});

it('az őr tényleg megszólal egy határátlépésre — és a térképről kivett névre nem', function () use ($ownership) {
    // Ugyanaz a predikátum, szintetikus bemeneten. Így egy TÉRKÉPRŐL KIVETT
    // név is mérhető: az alábbi állítás elbukik, ha a tábla lekerül a listáról.
    expect(table_access_violations($ownership, 'Reporting', "<?php DB::table('maintenance_runs')->get();"))
        ->toBe(['Reporting → maintenance_runs (a Platform modulé)']);

    // A saját tábláját a tulajdonos olvashatja — enélkül az őr minden modult
    // megállítana a saját adatain.
    expect(table_access_violations($ownership, 'Platform', "<?php DB::table('maintenance_runs')->get();"))
        ->toBe([]);

    // És a térképen kívüli tábla nem sértés: az őr a nevesített halmazt őrzi,
    // nem mindent, ami táblának néz ki.
    expect(table_access_violations($ownership, 'Reporting', "<?php DB::table('valami_mas')->get();"))
        ->toBe([]);
});

it('van mit őriznie ennek a tesztnek', function () use ($ownership) {
    // Elgépelt táblanevek mellett a fenti állítás vákuumban igaz lenne.
    $tables = array_merge(...array_values($ownership));

    expect(count($tables))->toBeGreaterThan(20);
});
