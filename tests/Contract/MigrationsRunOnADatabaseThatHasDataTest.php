<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class, CreatesBillingDocuments::class);

/**
 * Egy migráció ÜRES adatbázison zöld, és éles adaton nem fut le.
 *
 * Ez a teszt egy konkrét kudarcból született. A `written_off_at` migrációja
 * hozzáadta az oszlopot, feltöltötte a meglévő leírt követelésekre, és CSAK
 * EZUTÁN cserélte le a fagyasztó triggert, aminek az engedélyező listájára az
 * új oszlop felkerül. Az üres tesztadatbázison a feltöltés nulla sort érintett,
 * a trigger meg sem szólalt, és minden zöld volt — egy olyan adatbázison
 * viszont, ahol EGYETLEN leírt követelés áll, a régi trigger visszautasítja a
 * saját backfilljét, és a deploy megáll.
 *
 * A tesztkészlet ezt szerkezetileg nem tudta elkapni: a migrációk mindig
 * frissen, üresen futnak. Ezért fut ez a teszt visszafelé és újra előre, egy
 * olyan sorral a táblában, amit a migráció éppen meg akar érinteni.
 *
 * *Egy migrációnak nem az üres adatbázison kell működnie.*
 */
it('a leírás-oszlop migrációja LEFUT egy olyan bázison, amin már van leírt követelés', function () {
    $owner = DB::connection('pgsql_owner');

    // ANNYI LÉPÉST, AMENNYI EZT A MIGRÁCIÓT IS VISSZAVONJA — nem egyet. Az
    // első alakom `--step=1`-et mondott, tehát a teszt a LEGUTOLSÓ migrációt
    // mérte, bármi legyen is az: a következő packet első migrációja
    // észrevétlenül átvette a helyét, és ez a teszt zöld maradt anélkül, hogy
    // azt mérte volna, amiért megírtuk. A cél nevesítve van.
    $target = '2026_10_06_100000_a_write_off_records_when';

    // A NÉV SZERINT, nem a batch szerint: a `migrate:fresh` mindent egyetlen
    // batchbe tesz, tehát a batch-re számolva ez a teszt az egész sémát
    // visszabontotta volna. A migrációk nevei időbélyeggel kezdődnek, tehát a
    // lexikografikus rendezés az alkalmazási sorrend.
    expect($owner->table('migrations')->where('migration', $target)->exists())
        ->toBeTrue("Nincs ilyen migráció: {$target}");

    $steps = $owner->table('migrations')->where('migration', '>=', $target)->count();

    $tenantId = (string) Str::uuid();
    $documentId = (string) Str::uuid();
    $draftId = null;
    $now = now();

    // MINDEN a `finally` védelme alatt, a visszagörgetést is beleértve: ez a
    // teszt szándékosan tranzakción kívül fut, tehát egy elhasalt `down()`
    // vagy egy elbukott asszerció a MEGOSZTOTT tesztbázist hagyná egy
    // migrációval elmaradva — és a következő teszt hibája egy egészen más
    // fájlban jelenne meg.
    try {
        // Vissza: az oszlop és a kényszer eltűnik, a trigger a régi alakjára
        // áll vissza — pontosan az az állapot, amiben egy éles bázis van
        // közvetlenül a deploy előtt.
        Artisan::call('migrate:rollback', ['--step' => $steps, '--database' => 'pgsql_owner', '--force' => true]);

        expect($owner->getSchemaBuilder()->hasColumn('billing_documents', 'written_off_at'))->toBeFalse();

        $owner->table('tenants')->insert([
            'id' => $tenantId, 'slug' => 'mig-'.Str::random(6), 'name' => 'Migrációs bérlő',
            'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        // Egy teljes bizonylat a szokásos fixtúrából — az előfizetés és a
        // vevő idegen kulcsai miatt.
        $draftId = $this->createBillingDocument($tenantId, 'HUF', 'pgsql_owner');
        $draft = $owner->table('billing_documents')->where('id', $draftId)->first();

        // A LEÍRT követelés. INSERT és nem UPDATE: a státuszgráf `draft`-ból
        // nem enged ide, és amit mérünk, az nem a gráf, hanem a backfill.
        $owner->table('billing_documents')->insert([
            'id' => $documentId,
            'tenant_id' => $tenantId,
            'subscription_id' => $draft->subscription_id,
            'customer_id' => $draft->customer_id,
            'status' => 'uncollectible',
            'currency' => 'HUF',
            'period_start' => $now->copy()->subMonths(2),
            'period_end' => $now->copy()->subMonth(),
            'subtotal_minor' => 10_000,
            'discount_minor' => 0,
            'tax_minor' => 2_700,
            'total_minor' => 12_700,
            'finalized_at' => $now->copy()->subDays(30),
            'credited_total_minor' => 0,
            'credited_tax_minor' => 0,
            'created_at' => $now->copy()->subDays(40),
            'updated_at' => $now->copy()->subDays(30),
        ]);

        Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);

        // Lefutott — és a sor meg is kapta a pillanatot, nem maradt nullon,
        // amit a kényszernek amúgy is vissza kellene utasítania.
        expect($owner->getSchemaBuilder()->hasColumn('billing_documents', 'written_off_at'))->toBeTrue()
            ->and($owner->table('billing_documents')->where('id', $documentId)->value('written_off_at'))
            ->not->toBeNull();
    } finally {
        // A séma előre, akkor is — sőt főleg akkor —, ha fent bármi elhasalt.
        Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);

        $owner->table('billing_documents')->whereIn('id', array_filter([$documentId, $draftId]))->delete();
        $owner->table('subscriptions')->where('tenant_id', $tenantId)->delete();
        $owner->table('customer_billing_profiles')->where('tenant_id', $tenantId)->delete();
        $owner->table('addresses')->where('tenant_id', $tenantId)->delete();
        $owner->table('customers')->where('tenant_id', $tenantId)->delete();
        $owner->table('plan_versions')->where('tenant_id', $tenantId)->delete();
        $owner->table('plans')->where('tenant_id', $tenantId)->delete();
        $owner->table('products')->where('tenant_id', $tenantId)->delete();
        $owner->table('tenants')->where('id', $tenantId)->delete();
    }
});
