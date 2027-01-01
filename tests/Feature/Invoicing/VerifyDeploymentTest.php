<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Infrastructure\Secrets\PreloadProbe;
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
    // Fixture rows the owner inserts belong to the test world (ADR 0004).
    DB::connection('pgsql_owner')->statement("select set_config('ventpay.livemode', 'false', false)");
    // A parancs azt ellenőrzi, amit csak egy VALÓDI telepítés tud megválaszolni,
    // és ebbe a kimenő webhookok aláíró titka is beletartozik. Egy „rendben
    // lévő" telepítéshez ez hozzátartozik, tehát a teszt is adja meg.
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');
    config()->set('ventpay.metering.reference_key_id', 'v1');
    config()->set('ventpay.metering.reference_keys', ['v1' => 'ventpay-testing-usage-digest-key-000']);
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.previous_secrets_keys', '');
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

/**
 * Egy identitás, ami olyan kulcson áll, ami már nincs konfigurálva — a
 * tulajdonosi kapcsolaton, mert az ellenőrzés a saját munkamenetében fut.
 *
 * A bizonylatot a hívó készíti: a `createBillingDocument` védett, tehát csak a
 * teszt törzsében kötött closure-ből érhető el.
 *
 * @param  callable(string): string  $makeDocument
 * @return callable(): void a takarítás
 */
function seed_orphan_identity(callable $makeDocument): callable
{
    $tenant = (string) DB::connection('pgsql_owner')->table('tenants')->insertGetId([
        'id' => (string) Str::uuid(),
        'slug' => 'kulcs-'.Str::random(6),
        'name' => 'Kulcs Kft.',
        'timezone' => 'UTC',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'id');

    $owner = DB::connection('pgsql_owner');
    $document = $makeDocument($tenant);
    $subscriptionId = (string) $owner->table('billing_documents')->where('id', $document)->value('subscription_id');

    $recordId = (string) Str::uuid();
    $owner->table('usage_records')->insert([
        'id' => $recordId,
        'tenant_id' => $tenant,
        'subscription_id' => $subscriptionId,
        'meter_key' => 'api_calls',
        'quantity' => 10,
        'occurred_at' => now(),
        'recorded_at' => now(),
        'reference' => 'regi-kulcson',
    ]);

    $owner->table('usage_reference_digests')->insert([
        'tenant_id' => $tenant,
        'meter_key' => 'api_calls',
        // A konfigurációban nincs ilyen rés.
        'digest_key_id' => 'v0',
        'reference_digest' => str_repeat('a', 64),
        'usage_record_id' => $recordId,
        'created_at' => now(),
    ]);

    return function () use ($owner, $tenant): void {
        $owner->table('usage_reference_digests')->where('tenant_id', $tenant)->delete();
        $owner->table('usage_records')->where('tenant_id', $tenant)->delete();
        // A fixture's billing document is an accounting record: the tenant
        // goes only under a declared retention purge (M6.6c).
        $owner->statement("select set_config('ventpay.retention_purge', 'on', false)");
        $owner->table('tenants')->where('id', $tenant)->delete();
        $owner->statement("select set_config('ventpay.retention_purge', '', false)");
    };
}

it('megszólal, ha egy identitás olyan kulcson áll, ami már nincs konfigurálva', function () {
    // Egy kulcs nyugdíjazása pontosan azokat a referenciákat szabadítja fel,
    // amiket az a kulcs írt le — ez a forgatás egyetlen romboló lépése.
    // Semmi más nem mondja meg, hány ilyen sor van; az operátor egy számláról
    // tudná meg.
    $cleanUp = seed_orphan_identity(fn (string $t): string => $this->createBillingDocument($t, connection: 'pgsql_owner'));

    try {
        $this->artisan('ventpay:verify-deployment')
            ->expectsOutputToContain('no longer configured')
            ->assertFailed();
    } finally {
        $cleanUp();
    }
});

it('VALÓDI RLS alatt, nem BYPASSRLS szereppel is megtalálja az árvát', function () {
    // Ez az, amit a superuser CI elrejt. Az ellenőrzés bérlőnként köti a
    // session-változót és a policy alatt olvas — élesben, ahol a tulajdonos
    // szándékosan nem superuser, EZ az egyetlen, amitől lát bármit is. A
    // bérlő-kötés egyetlen sorát törölve a fenti teszt zölden átmegy, mert a
    // dev és a CI tulajdonosa superuser + BYPASSRLS, tehát a globális
    // lekérdezés kötés nélkül is őszinte.
    //
    // Az alkalmazás-szerep ugyanazt a policy-utat járja, mint egy nem superuser
    // tulajdonos — a `tenant_isolation` policy `TO PUBLIC`, tehát mindkettőre
    // illeszkedik.
    $cleanUp = seed_orphan_identity(fn (string $t): string => $this->createBillingDocument($t, connection: 'pgsql_owner'));

    try {
        $this->artisan('ventpay:verify-deployment --connection=pgsql')
            ->expectsOutputToContain('no longer configured')
            ->assertFailed();
    } finally {
        $cleanUp();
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

it('a digest-migráció TULAJDONOSKÉNT a nem üres usage_records-ra megáll', function () {
    // A másik ág, ami eddig mérhetetlen volt. A `UsageRecordingTest` a NEM
    // tulajdonosi ágat méri (az `alter table` jogosultsági hibáját); azt, hogy
    // a FORCE levétele után a SZÁMOLÁS mit ad vissza, semmi. Mérve: a
    // `countIgnoringRowSecurity()` visszatérését `return 0;`-ra cserélve, és a
    // két őr küszöbét `> 1`-re állítva, a teljes készlet zöld maradt — vagyis
    // mindkét őr no-op lehetett volna, észrevétlenül.
    //
    // Itt a tulajdonosi kapcsolat az alapértelmezett, tehát a `no force`
    // sikerül, és a számolás valóban lefut.
    $cleanUp = seed_orphan_identity(fn (string $t): string => $this->createBillingDocument($t, connection: 'pgsql_owner'));

    $migration = require database_path(
        'migrations/2026_09_28_100000_usage_reference_digest_carries_uniqueness.php'
    );

    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');

    try {
        expect(fn () => $migration->up())
            ->toThrow(RuntimeException::class, 'already holds rows');

        // És ugyanígy visszafelé: a visszagörgetés eldobná az identitásokat.
        expect(fn () => $migration->down())
            ->toThrow(RuntimeException::class, 'identities, and rolling back');
    } finally {
        DB::setDefaultConnection($previous);
        $cleanUp();
    }
});

it('megszólal, ha a gateway végpontja NEM MONDJA MEG, melyik világban van', function () {
    // A második gateway az élességet a végpont HOSZTJÁBÓL vezeti le, tehát egy
    // be nem állított vagy ismeretlen endpoint nem részletkérdés: az dönti el,
    // hogy a beállított kulcs valódi pénzt mozgat-e. Az alapértelmezés a
    // sandbox — a biztonságos irány, és ezért az, amit elfelejtenek átállítani.
    config()->set('ventpay.payments.driver', 'simplepay');
    config()->set('ventpay.payments.simplepay.endpoint', 'https://valami.mas.example/payment/v2');

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('neither the live nor the sandbox')
        ->assertFailed();
});

it('az ALAPÉRTELMEZETT gateway-végpont a SANDBOX', function () {
    // Mérve: az alapértelmezést élesre állítva semmi nem szólt. Egy be nem
    // állított konfiguráció nem mutathat az éles világra.
    $default = parse_url((string) config('ventpay.payments.simplepay.endpoint'), PHP_URL_HOST);

    expect($default)->toBe('sandbox.simplepay.hu');
});

it('megszólal, ha egy kivezetett kulcson már csak token-tombstone áll (M6.6d)', function () {
    // A kulcs kiürítése a tombstone-okat is megtalálhatatlanná tenné: egy
    // tömörített fogyasztási kulcs újrapróbálása újra levonna.
    $owner = DB::connection('pgsql_owner');
    $tenant = (string) Str::uuid();
    $owner->table('tenants')->insert(['id' => $tenant, 'slug' => 'tomb-'.Str::random(6), 'name' => 'Tomb Kft.', 'timezone' => 'UTC', 'created_at' => now(), 'updated_at' => now()]);
    $customer = (string) Str::uuid();
    $owner->table('customers')->insert(['id' => $customer, 'tenant_id' => $tenant, 'name' => 'Token Ügyfél', 'created_at' => now(), 'updated_at' => now()]);
    $wallet = (string) Str::uuid();
    $owner->table('token_wallets')->insert(['id' => $wallet, 'tenant_id' => $tenant, 'customer_id' => $customer, 'product_key' => 'ventsign', 'created_at' => now(), 'updated_at' => now()]);
    $owner->table('token_compacted_keys')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'wallet_id' => $wallet,
        'key_id' => 'v0', 'key_digest' => str_repeat('b', 64), 'created_at' => now(),
    ]);

    try {
        $this->artisan('ventpay:verify-deployment')
            ->expectsOutputToContain('no longer configured')
            ->assertFailed();
    } finally {
        $owner->table('tenants')->where('id', $tenant)->delete();
    }
});

it('az U2b mindkét része a helyén: az éles kapcsolók ezen az ellenőrzésen átmennek', function (string $key) {
    // U2a biztonsági review + tulajdonosi döntés (2026-10-14, élesítés (a)):
    // az U2b mind a négy éles kapcsoló előtt kész. A módra szűrő RLS (U2b-1)
    // és az esemény világa (U2b-2) után ez az ellenőrzés már nem állít meg —
    // a többi (kulcsok, végpontok) továbbra is igen.
    config()->set("ventpay.live.{$key}", true);

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('ok    no live switch before rows are kept apart by mode');
})->with([
    'fizetés' => ['payments'],
    'számlázás' => ['invoicing'],
    'főkönyv' => ['ledger_authoritative'],
    'árfolyam' => ['fx'],
]);

it('megáll, ha az éles kapcsoló mellett a módkezelés hiányos', function () {
    // Negatív kontroll a kapura magára: a gateway-esemény világa nélkül (U2b-2
    // előtt) az éles kapcsoló a deployt megállítja.
    config()->set('ventpay.live.payments', true);
    $owner = DB::connection('pgsql_owner');
    $owner->statement('alter table gateway_events rename column livemode to livemode_probe');

    try {
        $this->artisan('ventpay:verify-deployment')
            ->expectsOutputToContain('PAYMENTS_LIVE on, but the mode isolation of ADR 0004 (U2b) is not complete')
            ->assertFailed();
    } finally {
        $owner->statement('alter table gateway_events rename column livemode_probe to livemode');
    }
});

it('#38: FX_LIVE mellett MNB-forrás és friss jegyzés kell — különben megáll', function () {
    config()->set('ventpay.live.fx', true);
    config()->set('ventpay.fx.provider', 'null');

    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('FX_PROVIDER is not mnb')->assertFailed();

    config()->set('ventpay.fx.provider', 'mnb');
    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('no MNB quotation since')->assertFailed();

    DB::connection('pgsql_owner')->table('fx_rates')->insert([
        'id' => $quotation = (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => '400.000000',
        'quote_date' => now('Europe/Budapest')->subDay()->toDateString(), 'source' => 'mnb',
        'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    // A tulajdonos kapcsolata a teszt tranzakcióján KÍVÜL ír: ami itt marad,
    // azt minden későbbi teszt „tegnapi” jegyzésként látja.
    try {
        $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('ok    FX_LIVE reads the MNB')->assertSuccessful();
    } finally {
        DB::connection('pgsql_owner')->table('fx_rates')->where('id', $quotation)->delete();
    }
});

it('#111: INVOICING_LIVE mellett a kibocsátó minden cégadata kitöltve — a hiányzó bankszámla megállít', function () {
    config()->set('ventpay.live.invoicing', true);
    config()->set('issuers.venture-co-group.bank_account', '<KITÖLTENDŐ>');
    config()->set('issuers.venture-co-group.eu_vat_number', '<KITÖLTENDŐ>');

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('Venture CO Group Kft.: eu_vat_number, bank_account')
        ->assertFailed();

    config()->set('issuers.venture-co-group.bank_account', 'HU00 PELDA SZAMLA');
    config()->set('issuers.venture-co-group.eu_vat_number', 'HU32687062');

    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('ok    INVOICING_LIVE has every issuer company fact')->assertSuccessful();
});

it('#111: a Venture CO Group Kft. a repóban kitöltött adataival átmegy a kibocsátói kapun (2026-10-28)', function () {
    config()->set('ventpay.live.invoicing', true);

    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('ok    INVOICING_LIVE has every issuer company fact')->assertSuccessful();
});

it('#113: a beállított VENTPAY_TERMS_URL a közzétett, a mandátumban nevezett ÁSZF-változatra mutat', function () {
    config()->set('ventpay.payments.terms.url', '');
    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('ok    VENTPAY_TERMS_URL names the published')->assertSuccessful();

    config()->set('ventpay.payments.terms.url', 'https://pay.ventureco.app/aszf');
    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('must be the permalink of version 1.0')->assertFailed();

    config()->set('ventpay.payments.terms.url', 'https://ventureco.app/aszf/1.0');
    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('must be the permalink of version 1.0')->assertFailed();

    config()->set('ventpay.payments.terms.url', 'https://pay.ventureco.app/aszf/1.0');
    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('ok    VENTPAY_TERMS_URL names the published')->assertSuccessful();
});

it('tulajdonosi döntés 2026-12-12: a hosztolt onboarding saját originen — ugyanaz a hoszt, mint az app.url, megállít', function () {
    config()->set('app.url', 'https://pay.ventureco.app');
    config()->set('ventpay.connect.hosted_onboarding_url', 'https://onboard.ventureco.app');
    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('ok    The hosted onboarding has its own origin')->assertSuccessful();

    config()->set('ventpay.connect.hosted_onboarding_url', 'https://PAY.ventureco.app/');
    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('FAIL  The hosted onboarding has its own origin')->assertFailed();
});

it('tulajdonosi döntés 2026-12-12: a munkamenet-süti nem terjedhet ki az onboarding-hosztra', function () {
    config()->set('app.url', 'https://pay.ventureco.app');
    config()->set('ventpay.connect.hosted_onboarding_url', 'https://onboard.ventureco.app');
    config()->set('session.domain', '.ventureco.app');

    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('FAIL  The hosted onboarding has its own origin')->assertFailed();
});

it('review: élesben az onboarding-URL https kell legyen; CONNECT_LIVE mellett üresen megállít', function () {
    config()->set('app.url', 'https://pay.ventureco.app');
    app()->instance('env', 'production');

    config()->set('ventpay.connect.hosted_onboarding_url', 'http://onboard.ventureco.app');
    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('FAIL  The hosted onboarding has its own origin')->assertFailed();

    config()->set('ventpay.connect.hosted_onboarding_url', '');
    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('ok    The hosted onboarding has its own origin')->assertSuccessful();

    config()->set('ventpay.live.connect', true);
    config()->set('ventpay.live.payments', true);
    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('FAIL  The hosted onboarding has its own origin');
});

it('V7a: megszólal, ha a merchant-titkok kulcsa hiányzik, rossz alakú, vagy az APP_KEY', function (string $key) {
    if ($key === 'APP_KEY') {
        $key = 'base64:'.base64_encode(random_bytes(32));
        config()->set('app.key', $key);
    }

    config()->set('ventpay.invoicing.merchant.secrets_key', $key);

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('VENTPAY_MERCHANT_SECRETS_KEY')
        ->assertFailed();
})->with([
    'üres' => [''],
    'rövid' => ['base64:'.base64_encode(random_bytes(16))],
    'előtag nélkül' => [base64_encode(random_bytes(32))],
    'az APP_KEY' => ['APP_KEY'],
]);

it('V7a: megszólal, ha a korábbi kulcsok listáján rossz alakú érték áll', function () {
    config()->set('ventpay.invoicing.merchant.previous_secrets_keys', 'base64:'.base64_encode(random_bytes(32)).',nem-kulcs');

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS')
        ->assertFailed();
});

it('V7a: INVOICING_MERCHANT_LIVE csak CONNECT_LIVE mellett — az ellentmondás megállít, a kulcs értéke a kimenetben nincs', function () {
    $key = 'base64:'.base64_encode(random_bytes(32));
    config()->set('ventpay.invoicing.merchant.secrets_key', $key);
    config()->set('ventpay.live.invoicing_merchant', true);
    config()->set('ventpay.live.connect', false);

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('INVOICING_MERCHANT_LIVE is on while CONNECT_LIVE is off')
        ->doesntExpectOutputToContain(substr($key, 7, 20))
        ->assertFailed();
});

it('connector-secret KMS: with no ring configured the check passes and asks nothing of the image (the default state)', function () {
    config()->set('ventpay.kms.keys', null);
    config()->set('ventpay.kms.library', null);

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('connector-secret KMS (ADR 0014)')
        ->assertSuccessful();
});

it('connector-secret KMS: a ring without a usable library FAILS the deployment check (the Null sealer would be bound silently)', function () {
    config()->set('ventpay.kms.keys', 'k1:'.base64_encode(hash('sha256', 'ventpay-verify-ring', true)));
    config()->set('ventpay.kms.active_kid', 'k1');
    config()->set('ventpay.kms.library', '/nonexistent/libventure_crypto_core.so');
    app()->forgetInstance(SecretSealer::class);

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('VENTPAY_KMS_KEYS is set, but no sealer can be built')
        ->assertFailed();
});

it('connector-secret KMS: a ring with the library passes the sealer check; the php-fpm check names the missing preload', function () {
    if ((string) ini_get('opcache.preload') !== '') {
        $this->markTestSkipped('opcache.preload is configured in this PHP (the dev image sets it): the failing branch cannot be shown here.');
    }

    config()->set('ventpay.kms.keys', 'k1:'.base64_encode(hash('sha256', 'ventpay-verify-ring', true)));
    config()->set('ventpay.kms.active_kid', 'k1');
    config()->set('ventpay.kms.library', require_crypto_core());
    app()->forgetInstance(SecretSealer::class);

    // The label of the php-fpm check contains "opcache.preload" itself, so only the concrete reason proves anything.
    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('ok    connector-secret KMS (ADR 0014): the sealer is available')
        ->expectsOutputToContain('opcache.preload is not set to a readable file')
        ->assertFailed();
});

it('connector-secret KMS: the php-fpm probe passes for the production preload file (a child PHP that preloads it finds the binding)', function () {
    $probe = new PreloadProbe;

    expect($probe->problem('preload', base_path('docker/prod/preload.php'), '1'))->toBeNull()
        ->and($probe->problem('preload', base_path('docker/php/preload.php'), '1'))->toBeNull();
});

it('connector-secret KMS: the php-fpm probe fails for a preload that loads nothing, a missing file, ffi off and opcache off', function () {
    $empty = tempnam(sys_get_temp_dir(), 'preload');
    file_put_contents($empty, "<?php\n");

    try {
        $probe = new PreloadProbe;

        expect($probe->problem('preload', $empty, '1'))->toContain('does not load the crypto-core binding')
            ->and($probe->problem('preload', '/nonexistent/preload.php', '1'))->toContain('opcache.preload is not set to a readable file')
            ->and($probe->problem('false', base_path('docker/prod/preload.php'), '1'))->toContain('ffi.enable')
            ->and($probe->problem('preload', base_path('docker/prod/preload.php'), '0'))->toContain('opcache.enable is off')
            ->and($probe->problem('preload', base_path('docker/prod/preload.php'), ''))->toContain('opcache.enable is off');
    } finally {
        unlink($empty);
    }
});

it('számlázás élesben MNB nélkül: kimondja, hogy eurós számla nem megy ki, de a forintos üzem rendben van (M6.16)', function () {
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.live.fx', false);

    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('INVOICING_LIVE is on while FX_LIVE is off')->assertSuccessful();

    config()->set('ventpay.live.invoicing', false);
    config()->set('ventpay.live.invoicing_merchant', true);
    $this->artisan('ventpay:verify-deployment')->expectsOutputToContain('INVOICING_MERCHANT_LIVE is on while FX_LIVE is off');
});
