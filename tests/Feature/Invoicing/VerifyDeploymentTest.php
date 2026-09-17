<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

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
    config()->set('ventpay.metering.reference_key_id', 'v1');
    config()->set('ventpay.metering.reference_keys', ['v1' => 'ventpay-testing-usage-digest-key-000']);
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

it('megszólal, ha az AKTUÁLIS fogyasztás-kulcsnak nincs titka', function () {
    // Egy friss telepítés alapértelmezett állapota. Enélkül minden jelentés
    // hibára fut — a `POST /v1/usage` teljesen halott —, és semmi nem mondja
    // meg, miért.
    config()->set('ventpay.metering.reference_keys', ['v1' => '']);

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('has no secret configured')
        ->assertFailed();
});

it('megszólal, ha egy NEM AKTUÁLIS kulcs titka túl rövid', function () {
    // Mérve: a keresés MINDEN konfigurált kulcsot megkérdez, tehát egyetlen
    // csonka rés bárhol az egész végpontot megöli — a parancs korábbi alakja
    // viszont csak az aktuálisat nézte, és „ok"-ot írt fölé.
    config()->set('ventpay.metering.reference_key_id', 'v2');
    config()->set('ventpay.metering.reference_keys', [
        'v1' => 'rovid',
        'v2' => 'ventpay-testing-usage-digest-key-002',
    ]);

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('shorter than 32 characters')
        ->assertFailed();
});

it('megszólal, ha egy identitás olyan kulcson áll, ami már nincs konfigurálva', function () {
    // Egy kulcs nyugdíjazása pontosan azokat a referenciákat szabadítja fel,
    // amiket az a kulcs írt le — ez a forgatás egyetlen romboló lépése.
    // Semmi más nem mondja meg, hány ilyen sor van; az operátor egy számláról
    // tudná meg.
    $tenant = DB::connection('pgsql_owner')->table('tenants')->insertGetId([
        'id' => (string) Str::uuid(),
        'slug' => 'kulcs-'.Str::random(6),
        'name' => 'Kulcs Kft.',
        'timezone' => 'UTC',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'id');

    $document = $this->createBillingDocument((string) $tenant, connection: 'pgsql_owner');
    $owner = DB::connection('pgsql_owner');
    $subscriptionId = (string) $owner->table('billing_documents')->where('id', $document)->value('subscription_id');

    $recordId = (string) Str::uuid();
    $owner->table('usage_records')->insert([
        'id' => $recordId,
        'tenant_id' => (string) $tenant,
        'subscription_id' => $subscriptionId,
        'meter_key' => 'api_calls',
        'quantity' => 10,
        'occurred_at' => now(),
        'recorded_at' => now(),
        'reference' => 'regi-kulcson',
    ]);

    $owner->table('usage_reference_digests')->insert([
        'tenant_id' => (string) $tenant,
        'meter_key' => 'api_calls',
        // A konfigurációban nincs ilyen rés.
        'digest_key_id' => 'v0',
        'reference_digest' => str_repeat('a', 64),
        'usage_record_id' => $recordId,
        'created_at' => now(),
    ]);

    try {
        $this->artisan('ventpay:verify-deployment')
            ->expectsOutputToContain('no longer configured')
            ->assertFailed();
    } finally {
        $owner->table('usage_reference_digests')->where('tenant_id', (string) $tenant)->delete();
        $owner->table('usage_records')->where('tenant_id', (string) $tenant)->delete();
        $owner->table('tenants')->where('id', (string) $tenant)->delete();
    }
});

it('megszólal, ha a kulcsazonosító nem CÍMKE', function () {
    // Egy tizenhét karakteres vagy nagybetűs résnév átmegy az ürességen és a
    // hosszon, aztán MINDEN `record()`-ot elbuktat — a mintán vagy a
    // `varchar(16)`-on. Az ellenőrzés ugyanazt a szabályt mondja, amit a
    // `ReferenceDigest` kikényszerít.
    config()->set('ventpay.metering.reference_key_id', 'ez-egy-tul-hosszu-kulcsazonosito');
    config()->set('ventpay.metering.reference_keys', [
        'ez-egy-tul-hosszu-kulcsazonosito' => 'ventpay-testing-usage-digest-key-000',
    ]);

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('not a label')
        ->assertFailed();
});

it('a parancs után is ÁLL a FORCE mindkét fogyasztási táblán', function () {
    // Az árva-kulcs ellenőrzés korábbi alakja levett egy ACCESS EXCLUSIVE-ot és
    // levette a FORCE-t egy globális számoláshoz. Mérve: egy hétköznapi
    // `POST /v1/usage` mögötte blokkolt a saját időkorlátjáig, és bármely
    // nyitott olvasó mellett maga az ellenőrzés mondott „nem tudom"-ot — egy
    // ellenőrzés, ami éles alatt nem tud átmenni, olyan, amit megtanulnak
    // figyelmen kívül hagyni. Most bérlőnként, a policy alatt olvas: nulla
    // lock, nulla sémaváltás.
    //
    // A teszt marad, mert a bérlő-izoláció kikapcsolása mellékhatásként pont az
    // a fajta hiba, amit senki nem venne észre — mérve, a `rollBack()`-et
    // `commit()`-ra cserélve semmi nem szólt.
    $force = fn (string $table): bool => (bool) DB::connection('pgsql_owner')
        ->scalar('select relforcerowsecurity from pg_class where relname = ?', [$table]);

    expect($force('usage_reference_digests'))->toBeTrue();

    $this->artisan('ventpay:verify-deployment')->assertSuccessful();

    expect($force('usage_reference_digests'))->toBeTrue()
        ->and($force('usage_records'))->toBeTrue();
});

it('megszólal, ha egy NEM AKTUÁLIS rés neve nem címke', function () {
    // A hosszellenőrzés kimondottan MINDEN nem üres rést néz; a mintaellenőrzés
    // korábban csak az aktuálisat. Mérve: egy huszonkét karakteres nem
    // aktuális résnév mellett a parancs „ok"-ot írt és nullával tért vissza,
    // miközben MINDEN `record()` meghalt a `varchar(16)`-on — és a hívó egy
    // nyers driver-kivételt kapott, benne a kapcsolat hostjával és portjával.
    config()->set('ventpay.metering.reference_keys', [
        'v1' => 'ventpay-testing-usage-digest-key-000',
        'ez-a-resnev-huszonket-karakter' => 'ventpay-testing-usage-digest-key-002',
    ]);

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('not a label')
        ->assertFailed();
});
