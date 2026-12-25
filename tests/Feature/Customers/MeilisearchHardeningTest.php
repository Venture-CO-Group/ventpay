<?php

declare(strict_types=1);

use App\Modules\Customers\Application\ForgetCustomer;
use App\Modules\Customers\Application\ReindexCustomerSearch;
use App\Modules\Customers\Application\SyncCustomerSearchDocument;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\Contracts\SearchCustomers;
use App\Modules\Customers\Domain\Search\SearchIndexMissing;
use App\Modules\Platform\Domain\Alerts\OperatorAlert;
use App\Modules\Platform\Domain\Contracts\OperatorAlerts;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Search\SearchTerm;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\RefreshesSchema;
use Tests\Support\FakeMeilisearch;

uses(RefreshesSchema::class);

/**
 * M7.1, PR #185 review round: what must hold before SEARCH_DRIVER=meilisearch
 * is ever switched on.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->customers = app(Customers::class);
    $this->tenant = Tenant::create(['slug' => 'mei-hard', 'name' => 'Hard Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->useMeilisearch = function (): FakeMeilisearch {
        config()->set('ventpay.search.driver', 'meilisearch');
        config()->set('ventpay.search.meilisearch.host', FakeMeilisearch::HOST);
        config()->set('ventpay.search.meilisearch.key', FakeMeilisearch::KEY);

        return FakeMeilisearch::install();
    };
    $this->hits = fn (string $q): array => array_map(fn ($h) => $h->id, app(SearchCustomers::class)->search(SearchTerm::parse($q), 5));
    $this->uid = 'ventpay-customers-'.$this->tenant->id.'-test';
});

it('az újraindexelés közben elfelejtett ügyfél nem támad fel: a végén nincs az indexben', function () {
    $meili = ($this->useMeilisearch)();

    $keep = $this->customers->create('Marad Anna', 'anna@example.test')->id;
    $forgotten = $this->customers->create('Felejtő Béla', 'bela@example.test')->id;

    // A felejtés az első írás UTÁN történik: a lapot már olvasta, a put megvolt.
    $meili->afterTheFirstWrite(fn () => app(ForgetCustomer::class)->handle($forgotten));

    app(ReindexCustomerSearch::class)->handle($this->tenant->id, Mode::Test);

    expect($meili->idsIn($this->uid))->toBe([$keep])
        ->and(($this->hits)('felejtő'))->toBe([]);
});

it('az újraindexelés a törölt ügyfél dokumentumát akkor is kiveszi, ha az index őrzi', function () {
    $meili = ($this->useMeilisearch)();

    $id = $this->customers->create('Felejtő Béla', 'bela@example.test')->id;
    app(ReindexCustomerSearch::class)->handle($this->tenant->id, Mode::Test);
    expect($meili->idsIn($this->uid))->toBe([$id]);

    app(ForgetCustomer::class)->handle($id);
    app(ReindexCustomerSearch::class)->handle($this->tenant->id, Mode::Test);

    expect($meili->idsIn($this->uid))->toBe([]);
});

it('hiányzó index (404) a keresésnél nem csendes üres lista: a Postgres válaszol, figyelmeztetéssel', function () {
    ($this->useMeilisearch)();
    Log::spy();

    // Nincs relay: az index nem létezik, a fake 404-et ad.
    $id = $this->customers->create('Kovács Anna', 'anna@example.test')->id;

    expect(($this->hits)('kov'))->toBe([$id]);

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $m, array $ctx) => $ctx === ['exception' => SearchIndexMissing::class]);
    // One tenant's missing index is not the service being down: no breaker.
    expect(Cache::has('search.breaker.meilisearch'))->toBeFalse();
});

it('megszakadt kapcsolatnál és időtúllépésnél is a Postgres-kereső válaszol, a kifejezés nélkül a logban', function (string $message) {
    $meili = ($this->useMeilisearch)();
    $id = $this->customers->create('Kovács Anna', 'anna@example.test')->id;
    $meili->failTransport(new ConnectionException($message));
    Log::spy();

    expect(($this->hits)('kov'))->toBe([$id]);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $ctx) => ! str_contains(json_encode($ctx), 'kov'));
})->with([
    'connection refused' => 'cURL error 7: Failed to connect to meili.test port 7700',
    'timeout' => 'cURL error 28: Operation timed out after 1500 milliseconds',
]);

it('egy hiba után 30 másodpercig nem próbálkozik a Meilisearch-csel (megszakító), utána újra', function () {
    $meili = ($this->useMeilisearch)();
    $id = $this->customers->create('Kovács Anna', 'anna@example.test')->id;
    $meili->failTransport(new ConnectionException('cURL error 28: Operation timed out'));

    expect(($this->hits)('kov'))->toBe([$id]);
    $afterFirst = count($meili->requests);

    // A következő billentyűk: nincs újabb kérés.
    expect(($this->hits)('ko'))->toBe([$id])
        ->and(($this->hits)('kovács'))->toBe([$id])
        ->and(count($meili->requests))->toBe($afterFirst);

    $this->travel(31)->seconds();

    ($this->hits)('kov');

    expect(count($meili->requests))->toBeGreaterThan($afterFirst);
});

it('a sikeres válasz nem nyitja a megszakítót', function () {
    $meili = ($this->useMeilisearch)();
    $this->customers->create('Kovács Anna', 'anna@example.test');
    app(ReindexCustomerSearch::class)->handle($this->tenant->id, Mode::Test);

    ($this->hits)('kov');
    ($this->hits)('kovács');

    expect(count($meili->searches()))->toBe(2)->and(Cache::has('search.breaker.meilisearch'))->toBeFalse();
});

it('a beágyazott, érvényes kártyaszámot tartalmazó kifejezés sem hagyja el a rendszert', function () {
    $meili = ($this->useMeilisearch)();
    $this->customers->create('Kovács Anna', 'anna@example.test');
    $pan = str_repeat('4242', 4);

    expect(($this->hits)("kovács $pan"))->toBe([])
        ->and(($this->hits)("név:{$pan}x"))->toBe([])
        ->and($meili->searches())->toBe([]);
});

it('a végleg elbukó szinkron-job riasztást küld: azonosítókkal, ügyfél-adat nélkül', function () {
    $alerts = Mockery::mock(OperatorAlerts::class);
    $alerts->shouldReceive('raise')->once()->withArgs(function (OperatorAlert $alert) {
        return $alert->kind === OperatorAlert::OUTBOX_ALARM
            && $alert->name === 'search.sync_failed'
            && $alert->reference === 'c0ffee00-0000-4000-8000-000000000001'
            && $alert->tenantId === $this->tenant->id
            && $alert->mode === 'test';
    });
    $this->app->instance(OperatorAlerts::class, $alerts);

    (new SyncCustomerSearchDocument($this->tenant->id, Mode::Test, 'c0ffee00-0000-4000-8000-000000000001'))->failed(new RuntimeException('kovács anna'));

    expect(config('ventpay.alerts.mail_alarms'))->toContain('search.sync_failed');
});

it('a napi újraindexelés be van ütemezve, csak meilisearch driver mellett fut, és nem az owner kapcsolaton', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'ventpay:reindex-search'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toMatch('/^\d+ \d+ \* \* \*$/')
        ->and((string) $event->command)->not->toContain('owner')
        ->and($event->filtersPass(app()))->toBeFalse();

    ($this->useMeilisearch)();

    expect($event->filtersPass(app()))->toBeTrue();
});

it('a szűkített kulcsot a parancs a master kulccsal hozza létre, és csak a kulcsot írja a kimenetre', function () {
    $meili = FakeMeilisearch::install();
    config()->set('ventpay.search.meilisearch.host', FakeMeilisearch::HOST);
    config()->set('ventpay.search.meilisearch.master_key', FakeMeilisearch::MASTER);

    $this->artisan('ventpay:create-search-key')->expectsOutput('generated-scoped-key-1')->assertSuccessful();

    $request = collect($meili->requests)->firstWhere('method', 'POST');

    expect($request['path'])->toBe('/keys')
        ->and($request['auth'])->toBe('Bearer '.FakeMeilisearch::MASTER)
        ->and($request['body']['indexes'])->toBe(['ventpay-customers-*'])
        ->and($request['body']['actions'])->toEqualCanonicalizing(['search', 'documents.add', 'documents.get', 'documents.delete', 'indexes.create', 'settings.update'])
        ->and($request['body']['expiresAt'])->toBeNull();
});

it('a kulcs-parancs master kulcs nélkül nem csinál semmit, és meglévő kulcsot csak --replace cserél', function () {
    $meili = FakeMeilisearch::install();
    config()->set('ventpay.search.meilisearch.host', FakeMeilisearch::HOST);

    $this->artisan('ventpay:create-search-key')->assertFailed();
    expect($meili->requests)->toBe([]);

    config()->set('ventpay.search.meilisearch.master_key', FakeMeilisearch::MASTER);
    $this->artisan('ventpay:create-search-key')->assertSuccessful();
    $this->artisan('ventpay:create-search-key')->assertFailed();
    expect($meili->keys)->toHaveCount(1);

    $this->artisan('ventpay:create-search-key', ['--replace' => true])->assertSuccessful();
    expect($meili->keys)->toHaveCount(1)->and($meili->keys[0]['key'])->toBe('generated-scoped-key-2');
});

it('az alkalmazás kulcsa nem tud kulcsot kezelni, a master kulcsot pedig a keresés/indexelés nem fogadja el', function () {
    $meili = ($this->useMeilisearch)();

    // A kereső a szűkített kulccsal dolgozik; a fake a masterrel forduló
    // adatkérést 403-mal utasítja, a kulcskezelést a szűkítettel is.
    $this->customers->create('Kovács Anna', 'anna@example.test');
    app(ReindexCustomerSearch::class)->handle($this->tenant->id, Mode::Test);

    expect(collect($meili->requests)->pluck('auth')->unique()->all())->toBe(['Bearer '.FakeMeilisearch::KEY]);
});
