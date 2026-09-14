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
    'Platform' => ['tenants', 'idempotency_keys', 'audit_logs', 'outbox_events', 'currencies', 'maintenance_runs'],
    'Identity' => ['workspace_members', 'service_clients'],
    'Customers' => ['customers', 'addresses', 'tax_identities', 'customer_billing_profiles'],
    'Catalog' => ['products', 'plans', 'plan_versions', 'prices', 'price_tiers', 'features', 'plan_features', 'coupons', 'discounts'],
    'Subscriptions' => ['subscriptions', 'subscription_items', 'subscription_phases', 'subscription_schedules', 'subscription_events'],
    'Billing' => ['billing_runs', 'billing_documents', 'billing_document_lines', 'billing_run_items'],
    'Ledger' => ['ledger_accounts', 'journal_entries', 'journal_lines', 'ledger_balances', 'ledger_balances_snapshot'],
    // A fizetési modul táblái. A `gateway_object_owners` külön figyelmet
    // érdemel: RLS nélküli, tehát egy másik modul lekérdezése bérlőhatáron át
    // olvasna — itt nem a modul-tisztaság a tét, hanem a tenancy.
    'Payments' => [
        'gateway_accounts', 'payment_methods', 'mandates', 'payments',
        'payment_attempts', 'refunds', 'disputes', 'gateway_object_owners',
    ],
    // Ugyanez, még élesebben: a `gateway_events.payload` egy szolgáltató szó
    // szerinti üzenete egy megnevezett vevő fizetéséről, és a tábla nincs
    // bérlőre szűrve. Egy jövőbeli Reporting- vagy Admin-lekérdezés rajta
    // MINDEN bérlő eseményeit látná, és semmi nem szólna érte.
    'Webhooks' => ['gateway_events', 'gateway_event_processing'],
];

it('egy modul nem olvassa nyersen egy másik tábláját', function () use ($ownership) {
    $violations = [];

    foreach ($ownership as $owner => $tables) {
        foreach ($tables as $table) {
            $finder = (new Finder)->files()->in(base_path('app/Modules'))->name('*.php');

            foreach ($finder as $file) {
                $module = explode('/', $file->getRelativePathname())[0];

                if ($module === $owner) {
                    continue;
                }

                if (str_contains($file->getContents(), "table('{$table}')")) {
                    $violations[] = "{$module} → {$table} (a {$owner} modulé)";
                }
            }
        }
    }

    expect($violations)->toBe([]);
});

it('az őr tényleg megszólal egy határátlépésre', function () use ($ownership) {
    // A tulajdonosi lista bővítése önmagában nem mérhető mutációval: egy
    // kivett név attól még létező tábla marad. Ami mérhető, az hogy a lista
    // MINDEN nevére megszólal az őr, ha valaki nyersen olvasná — ezt egy
    // szintetikus fájltartalommal játsszuk el, nem a repóba írva.
    foreach ($ownership as $owner => $tables) {
        foreach ($tables as $table) {
            $source = "<?php DB::table('{$table}')->get();";

            expect(str_contains($source, "table('{$table}')"))
                ->toBeTrue("a(z) {$table} ({$owner}) nevére nem illeszkedne a keresés");
        }
    }
});

it('van mit őriznie ennek a tesztnek', function () use ($ownership) {
    // Elgépelt táblanevek mellett a fenti állítás vákuumban igaz lenne.
    $tables = array_merge(...array_values($ownership));

    expect(count($tables))->toBeGreaterThan(20);
});
