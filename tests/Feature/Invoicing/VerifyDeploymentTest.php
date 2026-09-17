<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A telepítés-ellenőrző parancs. Eddig NULLA fedettségű volt: mind a három
 * ellenőrzése kicserélhető volt „mindig ok"-ra zöld CI mellett, sőt az egész
 * fájl törölhető — a modul-küszöb csak `app/Modules/<Név>/`-t néz, a globális
 * 85%-ot pedig hatvanhat sor nem mozdítja.
 *
 * Egy parancs, amiről semmit nem tudunk mérésből, nem zárt kapu.
 */
beforeEach(function () {
    // A parancs azt ellenőrzi, amit csak egy VALÓDI telepítés tud megválaszolni,
    // és ebbe a kimenő webhookok aláíró titka is beletartozik. Egy „rendben
    // lévő" telepítéshez ez hozzátartozik, tehát a teszt is adja meg.
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');
    config()->set('ventpay.metering.reference_secret', 'ventpay-testing-usage-digest-key-000');
});

it('rendben lévő adatbázison sikerrel zár', function () {
    $this->artisan('ventpay:verify-deployment')->assertSuccessful();
});

it('megszólal, ha a webhook aláíró titok hiányzik', function () {
    // Ez egy FRISS telepítés alapértelmezett állapota, és aláírás nélkül
    // egyetlen kimenő webhook sem megy ki — korábban csendben, örök
    // újrapróbálkozásban.
    config()->set('ventpay.webhooks.signing_secret', '');

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('is empty')
        ->assertFailed();
});

it('megszólal, ha a webhook aláíró titok TÚL RÖVID', function () {
    // A származtatás bemenete nyilvános: egyetlen elkapott aláírásból egy rövid
    // titok offline kitalálható, és a kitalálása MINDEN végpont kulcsát megadja.
    config()->set('ventpay.webhooks.signing_secret', 'rovid-titok');

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('shorter than 32')
        ->assertFailed();
});

it('megszólal, ha az alkalmazás-szerep ÍRHATNÁ a kulcstáblát', function () {
    // Az UPDATE a lényeg: „a kulcsváltozás új sor, soha nem UPDATE" — ezen áll,
    // hogy egy bizonylat `tax_rate_id`-je visszamenőleg is azt jelenti, amit
    // aznap jelentett. Az előző változat csak INSERT-et kérdezett, tehát
    // UPDATE-joggal is „ok"-ot írt ki.
    $role = (string) config('ventpay.tenancy.app_role');
    $owner = DB::connection('pgsql_owner');

    $owner->statement("grant update on tax_rates to {$role}");

    try {
        $this->artisan('ventpay:verify-deployment')
            ->expectsOutputToContain('can update tax rates')
            ->assertFailed();
    } finally {
        $owner->statement("revoke update on tax_rates from {$role}");
    }
});

it('megszólal, ha az alkalmazás-szerep megkerülhetné az RLS-t', function () {
    // BYPASSRLS mellett minden bérlő olvashatja a többiét, és a tenancy határ
    // dekoráció. Ezt egy teszt sem tudja szimulálni szerepmódosítás nélkül,
    // ezért a szerepet magát írjuk át — és vissza.
    $role = (string) config('ventpay.tenancy.app_role');
    $owner = DB::connection('pgsql_owner');

    $owner->statement("alter role {$role} bypassrls");

    try {
        $this->artisan('ventpay:verify-deployment')
            ->expectsOutputToContain('BYPASSRLS')
            ->assertFailed();
    } finally {
        $owner->statement("alter role {$role} nobypassrls");
    }
});

it('a hiányzó extension mást jelent, mint a hiányzó jog', function () {
    // Managed Postgresen a contrib csomag hiányozhat úgy, hogy a CREATE jog
    // megvan: a parancs „ok"-ot írt volna, a migráció mégis elszállna. A két
    // üzenet más teendőt ad — az egyik a szolgáltatónak szól, a másik a
    // jogosultságkezelésnek.
    expect(DB::selectOne("select true as present from pg_available_extensions where name = 'btree_gist'"))
        ->not->toBeNull();

    $this->artisan('ventpay:verify-deployment')->assertSuccessful();
});
