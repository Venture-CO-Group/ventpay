<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Customers\Application\ForgetCustomer;
use App\Modules\Customers\Application\SyncCustomerSearchDocument;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\Contracts\SearchCustomers;
use App\Modules\Customers\Infrastructure\DatabaseSearchCustomers;
use App\Modules\Customers\Infrastructure\Search\MeilisearchSearchCustomers;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Search\SearchTerm;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshesSchema;
use Tests\Support\FakeMeilisearch;

uses(RefreshesSchema::class);

/**
 * M7.1 — the Meilisearch customer index behind the palette's search (ADR 0010,
 * ADR 0013). The index lives OUTSIDE row level security, so the tenant and the
 * world are enforced three times over: one index per tenant and world, a
 * mandatory server-built filter, and a read-back through the RLS-bound
 * connection that decides what the operator is shown.
 */
beforeEach(function () {
    $this->withoutVite();
    $this->context = app(TenantContext::class);
    $this->customers = app(Customers::class);

    $this->alpha = Tenant::create(['slug' => 'mei-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'mei-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->alpha->id, Mode::Test);

    $this->useMeilisearch = function (): FakeMeilisearch {
        config()->set('ventpay.search.driver', 'meilisearch');
        config()->set('ventpay.search.meilisearch.host', FakeMeilisearch::HOST);
        config()->set('ventpay.search.meilisearch.key', FakeMeilisearch::KEY);

        return FakeMeilisearch::install();
    };

    $this->relay = fn (): int => app(RelayOutbox::class)->handle();

    $this->as = fn (Tenant $tenant, Mode $mode, callable $work): mixed => $this->context->runFor($tenant->id, $work, $mode);

    $this->searchHits = fn (string $q): array => array_map(
        fn ($hit) => $hit->id,
        app(SearchCustomers::class)->search(SearchTerm::parse($q), 5),
    );

    $this->uid = fn (Tenant $tenant, Mode $mode): string => 'ventpay-customers-'.$tenant->id.'-'.$mode->value;
});

it('alapból a Postgres-kereső válaszol, és semmi nem megy ki a hálózatra', function () {
    expect(config('ventpay.search.driver'))->toBe('postgres')
        ->and(app(SearchCustomers::class))->toBeInstanceOf(DatabaseSearchCustomers::class);

    $id = $this->customers->create('Kovács Anna', 'anna@example.test')->id;

    // A preventStrayRequests a TestCase-ben él: egy kimenő hívás itt kivétel.
    expect(($this->searchHits)('kov'))->toBe([$id]);

    Http::assertNothingSent();
});

it('Meilisearch-kiválasztással, de host és kulcs nélkül is a Postgres-kereső válaszol', function () {
    config()->set('ventpay.search.driver', 'meilisearch');

    $id = $this->customers->create('Kovács Anna', 'anna@example.test')->id;

    expect(app(SearchCustomers::class))->toBeInstanceOf(DatabaseSearchCustomers::class)
        ->and(($this->searchHits)('kov'))->toBe([$id]);

    Http::assertNothingSent();
});

it('felismeri a Meilisearch-et, ha be van állítva, és a kereső onnan találja meg az ügyfelet', function () {
    $meili = ($this->useMeilisearch)();

    $id = $this->customers->create('Kovács Anna', 'anna@example.test', 'app:user-1')->id;
    ($this->relay)();

    expect(app(SearchCustomers::class))->toBeInstanceOf(MeilisearchSearchCustomers::class)
        ->and($meili->idsIn(($this->uid)($this->alpha, Mode::Test)))->toBe([$id])
        ->and(($this->searchHits)('kov'))->toBe([$id])
        ->and(($this->searchHits)('anna@ex'))->toBe([$id])
        ->and(($this->searchHits)('app:user-1'))->toBe([$id])
        ->and(($this->searchHits)('nincsilyen'))->toBe([]);
});

it('az index tenantonként és világonként külön van, a szűrő a szerveren épül', function () {
    $meili = ($this->useMeilisearch)();

    $alphaTest = $this->customers->create('Közös Név', 'a-test@example.test')->id;
    $alphaLive = ($this->as)($this->alpha, Mode::Live, fn () => $this->customers->create('Közös Név', 'a-live@example.test')->id);
    $betaTest = ($this->as)($this->beta, Mode::Test, fn () => $this->customers->create('Közös Név', 'b-test@example.test')->id);
    ($this->relay)();

    expect($meili->idsIn(($this->uid)($this->alpha, Mode::Test)))->toBe([$alphaTest])
        ->and($meili->idsIn(($this->uid)($this->alpha, Mode::Live)))->toBe([$alphaLive])
        ->and($meili->idsIn(($this->uid)($this->beta, Mode::Test)))->toBe([$betaTest]);

    // Minden dokumentum a saját indexének tenantját és világát viseli.
    expect($meili->indexes[($this->uid)($this->alpha, Mode::Live)][$alphaLive])
        ->toMatchArray(['tenant_id' => $this->alpha->id, 'livemode' => true]);

    expect(($this->searchHits)('közös'))->toBe([$alphaTest]);

    $search = $meili->searches()[0];

    expect($search['path'])->toBe('/indexes/'.($this->uid)($this->alpha, Mode::Test).'/search')
        ->and($search['body']['filter'])->toContain('tenant_id = "'.$this->alpha->id.'"', 'livemode = false');
});

it('a kliens nem ad szűrőt: a kereső szignatúrája csak a kifejezést és a limitet ismeri', function () {
    $method = new ReflectionMethod(SearchCustomers::class, 'search');

    expect(array_map(fn (ReflectionParameter $p) => $p->getName(), $method->getParameters()))->toBe(['term', 'limit']);
});

it('negatív kontroll: ha az index szűrés nélkül mindent ad, az RLS-visszaolvasás akkor sem enged idegen találatot', function () {
    $meili = ($this->useMeilisearch)();

    $mine = $this->customers->create('Közös Név', 'mine@example.test')->id;
    ($this->as)($this->alpha, Mode::Live, fn () => $this->customers->create('Közös Név', 'live@example.test'));
    ($this->as)($this->beta, Mode::Test, fn () => $this->customers->create('Közös Név', 'beta@example.test'));
    ($this->relay)();

    $meili->leakAcrossIndexes();

    // A szivárgó szerver mindhárom dokumentumot visszaadta; az operátor egyet lát.
    expect(($this->searchHits)('közös'))->toBe([$mine])
        ->and(count($meili->searches()))->toBe(1);
});

it('a törölt ügyfél kikerül az indexből, és a kártyája is', function () {
    $meili = ($this->useMeilisearch)();
    $uid = ($this->uid)($this->alpha, Mode::Test);

    $id = $this->customers->create('Kovács Anna', 'anna@example.test', 'app:user-9')->id;
    app(Payments::class)->storePaymentMethod($id, 'pm_anna', 'visa', '4242', 'HU', 11, 2031);
    ($this->relay)();

    expect($meili->idsIn($uid))->toBe([$id])
        ->and(($this->searchHits)('4242'))->toBe([$id]);

    app(ForgetCustomer::class)->handle($id);
    ($this->relay)();

    expect($meili->idsIn($uid))->toBe([])
        ->and(($this->searchHits)('kov'))->toBe([])
        ->and(($this->searchHits)('4242'))->toBe([]);
});

it('a törölt ügyfél akkor sem jelenik meg, ha az index még őrzi (a visszaolvasás dönt)', function () {
    $meili = ($this->useMeilisearch)();
    $uid = ($this->uid)($this->alpha, Mode::Test);

    $id = $this->customers->create('Kovács Anna', 'anna@example.test')->id;
    ($this->relay)();

    app(ForgetCustomer::class)->handle($id);
    // A relay még nem futott: az index régi állapotú.
    expect($meili->idsIn($uid))->toBe([$id])
        ->and(($this->searchHits)('kov'))->toBe([]);
});

it('az index dokumentuma nem hordoz kártyaadatot: csak márka és az utolsó négy számjegy, lejárat soha', function () {
    $meili = ($this->useMeilisearch)();

    $id = $this->customers->create('Kártyás Kata', 'kata@example.test')->id;
    app(Payments::class)->storePaymentMethod($id, 'pm_titkos_token', 'visa', '4242', 'HU', 11, 2031);
    ($this->relay)();

    $document = $meili->indexes[($this->uid)($this->alpha, Mode::Test)][$id];

    expect(array_keys($document))->toEqualCanonicalizing(['id', 'tenant_id', 'livemode', 'name', 'email', 'external_ref', 'card_last_fours', 'cards'])
        ->and($document['card_last_fours'])->toBe(['4242'])
        ->and($document['cards'])->toBe([['brand' => 'visa', 'last_four' => '4242']]);

    $wire = json_encode($meili->requests, JSON_THROW_ON_ERROR);

    expect($wire)->not->toContain('pm_titkos_token')
        ->not->toContain('2031')
        ->not->toContain('exp_');
});

it('kártyára csak az utolsó négy számjegy kereshető, és a kártyaszám-alakú kifejezés el sem hagyja a rendszert', function () {
    $meili = ($this->useMeilisearch)();

    $id = $this->customers->create('Kártyás Kata', 'kata@example.test')->id;
    app(Payments::class)->storePaymentMethod($id, 'pm_kata', 'visa', '4242');
    ($this->relay)();

    $before = count($meili->requests);
    // Built, not written out: a literal card number in a file is what the secret scan is for.
    $pan = str_repeat('4242', 4);
    $spaced = implode(' ', array_fill(0, 4, '4242'));

    expect(($this->searchHits)('4242'))->toBe([$id])
        ->and(($this->searchHits)('4000'))->toBe([])
        // Luhn-érvényes, 16 jegyű: egy beírt kártyaszám nem kerül Meilisearch-be.
        ->and(($this->searchHits)($pan))->toBe([])
        ->and(($this->searchHits)($spaced))->toBe([]);

    $sent = array_slice($meili->requests, $before);

    expect(json_encode($sent))->not->toContain($pan)->not->toContain($spaced);
    // A négyjegyű keresés a szűrőn át megy, nem szövegként.
    expect($sent[0]['body']['filter'])->toContain('card_last_fours = "4242"');
});

it('a leválasztott kártya utolsó négy jegye kikerül az indexből', function () {
    $meili = ($this->useMeilisearch)();

    $id = $this->customers->create('Kártyás Kata', 'kata@example.test')->id;
    $method = app(Payments::class)->storePaymentMethod($id, 'pm_kata', 'visa', '4242');
    ($this->relay)();

    expect(($this->searchHits)('4242'))->toBe([$id]);

    app(Payments::class)->detachPaymentMethod($method->id, 'customer_requested');
    ($this->relay)();

    expect(($this->searchHits)('4242'))->toBe([])
        ->and($meili->indexes[($this->uid)($this->alpha, Mode::Test)][$id]['card_last_fours'])->toBe([]);
});

it('az indexelő job a search soron fut, nem a payments soron', function () {
    Bus::fake();
    config()->set('ventpay.search.driver', 'meilisearch');
    config()->set('ventpay.search.meilisearch.host', FakeMeilisearch::HOST);
    config()->set('ventpay.search.meilisearch.key', FakeMeilisearch::KEY);

    $this->customers->create('Kovács Anna', 'anna@example.test');
    ($this->relay)();

    Bus::assertDispatched(SyncCustomerSearchDocument::class, fn (SyncCustomerSearchDocument $job) => $job->queue === 'search'
        && $job->tenantId === $this->alpha->id && $job->mode === Mode::Test);
    Bus::assertNotDispatched(SyncCustomerSearchDocument::class, fn ($job) => $job->queue === 'payments');
});

it('Meilisearch nélkül az outbox-esemény nem indít indexelő jobot', function () {
    Bus::fake();

    $this->customers->create('Kovács Anna', 'anna@example.test');
    ($this->relay)();

    Bus::assertNotDispatched(SyncCustomerSearchDocument::class);
});

it('ha a Meilisearch nem elérhető, a Postgres-kereső válaszol', function () {
    $meili = ($this->useMeilisearch)();

    $id = $this->customers->create('Kovács Anna', 'anna@example.test')->id;
    ($this->relay)();
    $meili->goDown();

    expect(($this->searchHits)('kov'))->toBe([$id]);
});

it('az újraindexelő parancs idempotens, és a tenantonkénti-világonkénti indexet igazítja a Postgreshez', function () {
    $meili = ($this->useMeilisearch)();
    $uid = ($this->uid)($this->alpha, Mode::Test);

    $a = $this->customers->create('Anna', 'anna@example.test')->id;
    $b = $this->customers->create('Béla', 'bela@example.test')->id;
    $betaLive = ($this->as)($this->beta, Mode::Live, fn () => $this->customers->create('Cecil', 'cecil@example.test')->id);

    // Nincs relay: az index üres, a parancsnak kell felépítenie.
    $this->artisan('ventpay:reindex-search')->assertSuccessful();

    expect($meili->idsIn($uid))->toEqualCanonicalizing([$a, $b])
        ->and($meili->idsIn(($this->uid)($this->beta, Mode::Live)))->toBe([$betaLive]);

    // Elavult dokumentum, ami Postgresben nincs: a parancs kitakarítja.
    $meili->indexes[$uid]['00000000-0000-4000-8000-000000000000'] = ['id' => '00000000-0000-4000-8000-000000000000', 'tenant_id' => $this->alpha->id, 'livemode' => false, 'name' => 'Szellem'];

    $this->artisan('ventpay:reindex-search')->assertSuccessful();
    $snapshot = $meili->indexes;
    $this->artisan('ventpay:reindex-search')->assertSuccessful();

    expect($meili->idsIn($uid))->toEqualCanonicalizing([$a, $b])
        ->and($meili->indexes)->toEqual($snapshot);
});

it('az újraindexelő parancs egy tenantra és világra is szűkíthető', function () {
    $meili = ($this->useMeilisearch)();

    $this->customers->create('Anna', 'anna@example.test');
    ($this->as)($this->beta, Mode::Test, fn () => $this->customers->create('Cecil', 'cecil@example.test'));

    $this->artisan('ventpay:reindex-search', ['--tenant' => $this->beta->id, '--mode' => 'test'])->assertSuccessful();

    expect(array_keys($meili->indexes))->toBe([($this->uid)($this->beta, Mode::Test)]);
});

it('a parancs Meilisearch nélkül nem csinál semmit, és nem hiba', function () {
    $this->customers->create('Anna', 'anna@example.test');

    $this->artisan('ventpay:reindex-search')->expectsOutputToContain('not configured')->assertSuccessful();

    Http::assertNothingSent();
});

it('az admin végponton át is ugyanez: a paletta a Meilisearch-ből keres, a tenant a munkamenetből jön', function () {
    $meili = ($this->useMeilisearch)();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $mine = $this->customers->create('Közös Név', 'mine@example.test')->id;
    ($this->as)($this->beta, Mode::Test, fn () => $this->customers->create('Közös Név', 'beta@example.test'));
    ($this->relay)();

    $response = $this->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(),
        RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['support']),
        AdminScope::SESSION_KEY => $this->alpha->id,
    ])->postJson('/admin/search', ['q' => 'közös', 'tenant_id' => $this->beta->id, 'filter' => 'livemode = true']);

    $response->assertOk();
    expect(array_column($response->json('results'), 'id'))->toBe([$mine]);

    // A kliens tenant_id és filter mezőjét senki nem olvassa.
    expect($meili->searches()[0]['path'])->toBe('/indexes/'.($this->uid)($this->alpha, Mode::Test).'/search');
    expect(json_encode(array_column($meili->searches(), 'body')))->not->toContain($this->beta->id);
});
