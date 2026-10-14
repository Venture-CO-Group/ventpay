<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A platform-nézet nem kerüli meg a row level securityt — bérlőnként köt.
 *
 * Tulajdonosi döntés (2026-09-21): **mindkét nézet kell, biztonságosan.** A
 * „biztonságosan" ennek az osztálynak az egész alakja, mert a kézenfekvő út a
 * veszélyes: adni az olvasónak egy adatbázis-szerepet, ami megkerüli a row
 * level securityt, és egy lekérdezéssel összeadni mindent. Az egy elfelejtett
 * `where` záradékra van attól, hogy egy ügyfélnek egy másik ügyfél bevételét
 * mutassa — és semmi nem hasalna el előbb.
 *
 * Ez a teszt azt a tulajdonságot méri, ami ezt kizárja: MINDEN olvasás kötött
 * bérlő mellett fut. Egy hiba itt egy bérlőt kétszer számol vagy kihagy; nem
 * tud keresztbe olvasni.
 */
it('MINDEN olvasás kötött bérlő mellett fut', function () {
    $alpha = Tenant::create(['slug' => 'scope-a', 'name' => 'A', 'timezone' => 'Europe/Budapest']);
    $beta = Tenant::create(['slug' => 'scope-b', 'name' => 'B', 'timezone' => 'Europe/Budapest']);

    $context = app(TenantContext::class);

    $seen = app(AdminScope::class)->acrossTenants(
        // A KÖTÖTT bérlőt kérdezi vissza, nem azt, amit kapott: ha a kötés
        // elmaradna, ez dobna — és pontosan ez a mérendő.
        fn (string $id): string => $context->id(),
    );

    expect($seen[$alpha->id])->toBe($alpha->id)
        ->and($seen[$beta->id])->toBe($beta->id);
});

it('a kötés az ADATBÁZIS munkamenetén is ott van, nem csak PHP-ban', function () {
    // A PHP-oldali `id()` akkor is helyes lehetne, ha a session-változó nem
    // került ki — és akkor a policy mindent elrejtene, az összesítés pedig
    // csendben nullát adna. A row level security ezt a változót olvassa.
    $alpha = Tenant::create(['slug' => 'scope-c', 'name' => 'C', 'timezone' => 'Europe/Budapest']);

    $bound = app(AdminScope::class)->acrossTenants(
        fn (): string => (string) DB::selectOne(
            "select current_setting('ventpay.tenant_id', true) as id"
        )->id,
    );

    expect($bound[$alpha->id])->toBe($alpha->id);
});

it('a kötés a futás UTÁN elenged — nem szivárog a következő olvasásra', function () {
    $alpha = Tenant::create(['slug' => 'scope-d', 'name' => 'D', 'timezone' => 'Europe/Budapest']);

    app(AdminScope::class)->acrossTenants(fn (): bool => true);

    $after = (string) DB::selectOne(
        "select current_setting('ventpay.tenant_id', true) as id"
    )->id;

    expect($after)->toBe('', 'A bérlő kötve maradt a futás után: '.$after);
});

it('a bérlőnkénti olvasás TÉNYLEG szűr — egy bérlő sorait a másik nem látja', function () {
    // A garancia legvégső alakja: ugyanaz a lekérdezés két bérlőre kötve két
    // különböző választ ad. Ha a policy nem élne, mindkettő kettőt látna.
    $alpha = Tenant::create(['slug' => 'scope-e', 'name' => 'E', 'timezone' => 'Europe/Budapest']);
    $beta = Tenant::create(['slug' => 'scope-f', 'name' => 'F', 'timezone' => 'Europe/Budapest']);

    $context = app(TenantContext::class);

    foreach ([$alpha->id => 2, $beta->id => 1] as $tenantId => $count) {
        $context->runFor($tenantId, function () use ($tenantId, $count): void {
            for ($i = 0; $i < $count; $i++) {
                DB::table('customers')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'name' => 'Ügyfél '.$i,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }, Mode::Test);
    }

    $counts = app(AdminScope::class)->acrossTenants(
        fn (): int => DB::table('customers')->count(),
    );

    expect($counts[$alpha->id])->toBe(2)
        ->and($counts[$beta->id])->toBe(1);
});
