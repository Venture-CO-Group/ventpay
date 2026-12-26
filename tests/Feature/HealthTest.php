<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

// The family's health format (ventHub reads it): `/up` is liveness only,
// `/health` is the dependency verdict in application/health+json.

beforeEach(function () {
    Cache::forget('ventpay:health');
});

it('a /up health endpoint 200-at ad', function () {
    $this->get('/up')->assertOk();
});

it('a /up a közös formátumban felel, függőség-ellenőrzés nélkül', function () {
    DB::listen(fn () => throw new RuntimeException('a /up nem kérdezhet adatbázist'));

    $response = $this->get('/up');

    $response->assertOk()->assertExactJson(['status' => 'pass']);
    expect($response->headers->get('Content-Type'))->toStartWith('application/health+json');
});

it('a /up akkor is él, ha az adatbázis nem érhető el', function () {
    config()->set('database.connections.pgsql.host', '127.0.0.1');
    config()->set('database.connections.pgsql.port', '1');
    DB::purge('pgsql');

    $this->get('/up')->assertOk()->assertExactJson(['status' => 'pass']);
});

it('a health endpoint nem szivárogtat konfigurációt', function () {
    // A deterministic key, because with no .env at all config('app.key') is
    // empty — and every string contains the empty string.
    $key = 'base64:'.base64_encode(random_bytes(32));
    config()->set('app.key', $key);

    $body = $this->get('/up')->getContent();

    expect($body)
        ->not->toContain($key)
        ->and($body)->not->toContain('STRIPE')
        ->and($body)->not->toContain('SZAMLAZZ');
});

it('a /health a közös formátumot adja: status, version, checks komponensenként', function () {
    $response = $this->get('/health');

    $response->assertOk()
        ->assertJsonPath('status', 'pass')
        ->assertJsonPath('version', null)
        ->assertJsonPath('checks.database.0.status', 'pass')
        ->assertJsonPath('checks.database.0.componentType', 'datastore')
        ->assertJsonPath('checks.cache.0.status', 'pass')
        ->assertJsonPath('checks.cache.0.componentType', 'datastore');
    expect($response->headers->get('Content-Type'))->toStartWith('application/health+json')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('a /health a kiadás címkéjét mondja verziónak', function () {
    config()->set('ventpay.version', 'v1.53.0');

    $this->get('/health')->assertJsonPath('version', 'v1.53.0');
});

it('a /health és a /up nem nyit munkamenetet, sütit nem tesz', function (string $path) {
    $response = $this->get($path);

    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();
})->with(['/health', '/up']);

it('a /health kimondja az éles kapcsolók állapotát (teszt módban mind hamis)', function () {
    $this->getJson('/health')
        ->assertOk()
        ->assertJsonPath('mode', 'test')
        ->assertJsonPath('switches.PAYMENTS_LIVE', false)
        ->assertJsonPath('switches.INVOICING_LIVE', false)
        ->assertJsonPath('switches.LEDGER_AUTHORITATIVE', false)
        ->assertJsonPath('switches.FX_LIVE', false);
});

it('a /health élő kapcsolónál live módot mond', function () {
    config()->set('ventpay.live.payments', true);

    $this->getJson('/health')->assertJsonPath('mode', 'live')->assertJsonPath('switches.PAYMENTS_LIVE', true);
});

it('a /health sem szivárogtat titkot, szolgáltatót, hostot', function () {
    config()->set('ventpay.payments.stripe.secret', 'sk_test_HEALTHLEAK');
    config()->set('ventpay.payments.driver', 'stripe');

    $body = (string) $this->get('/health')->getContent();

    expect($body)->not->toContain('HEALTHLEAK')->not->toContain('stripe')->not->toContain('base64:')
        ->not->toContain((string) config('database.connections.pgsql.host'))
        ->not->toContain('PostgreSQL');
});

it('a /health adatbázis nélkül 503-at ad fail ítélettel, hibaüzenet nélkül', function () {
    config()->set('database.connections.pgsql.host', '127.0.0.1');
    config()->set('database.connections.pgsql.port', '1');
    DB::purge('pgsql');

    $response = $this->get('/health');

    $response->assertStatus(503)
        ->assertJsonPath('status', 'fail')
        ->assertJsonPath('checks.database.0.status', 'fail')
        ->assertJsonPath('checks.database.0.componentType', 'datastore');
    expect($response->headers->get('Content-Type'))->toStartWith('application/health+json')
        ->and((string) $response->getContent())->not->toContain('SQLSTATE')->not->toContain('Connection refused')
        ->and(array_keys($response->json('checks.database.0')))->toBe(['status', 'componentType']);
});

it('a /health gyorsítótár nélkül is felel: a cache bukása fail', function () {
    config()->set('cache.stores.broken', ['driver' => 'redis', 'connection' => 'broken']);
    config()->set('database.redis.broken', ['host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.2]);
    config()->set('cache.default', 'broken');

    $this->get('/health')
        ->assertStatus(503)
        ->assertJsonPath('status', 'fail')
        ->assertJsonPath('checks.cache.0.status', 'fail')
        ->assertJsonPath('checks.database.0.status', 'pass');
});

it('a /health ~10 másodpercig ugyanazt az ítéletet adja, nem kérdez újra', function () {
    $this->get('/health')->assertOk();

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    $this->get('/health')->assertOk();
    $this->get('/health')->assertOk();

    expect($queries)->toBe(0);
});

it('a /health redis-sornál a Horizont is nézi: futó felügyelő nélkül warn, 200', function () {
    config()->set('queue.default', 'redis');
    app()->instance(MasterSupervisorRepository::class, Mockery::mock(MasterSupervisorRepository::class, [
        'all' => [],
    ]));

    $this->get('/health')
        ->assertOk()
        ->assertJsonPath('status', 'warn')
        ->assertJsonPath('checks.queue.0.status', 'warn')
        ->assertJsonPath('checks.queue.0.componentType', 'component');
});

it('a /health redis-sornál futó Horizonnal pass', function () {
    config()->set('queue.default', 'redis');
    app()->instance(MasterSupervisorRepository::class, Mockery::mock(MasterSupervisorRepository::class, [
        'all' => [(object) ['name' => 'master', 'status' => 'running']],
    ]));

    $this->get('/health')->assertOk()->assertJsonPath('status', 'pass')->assertJsonPath('checks.queue.0.status', 'pass');
});

it('a /health szinkron sornál nem állít semmit a sorról', function () {
    $this->get('/health')->assertJsonMissingPath('checks.queue');
});

it('a /health Meilisearch-csel a keresőt is nézi; elérhetetlenül warn, mert a Postgres felel helyette', function () {
    config()->set('ventpay.search.driver', 'meilisearch');
    config()->set('ventpay.search.meilisearch.host', 'http://meili.internal:7700');
    Http::fake(['meili.internal:7700/health' => Http::response('', 503)]);

    $response = $this->get('/health');

    $response->assertOk()
        ->assertJsonPath('status', 'warn')
        ->assertJsonPath('checks.search.0.status', 'warn')
        ->assertJsonPath('checks.search.0.componentType', 'datastore');
    expect((string) $response->getContent())->not->toContain('meili.internal');
});

it('a /health elérhető Meilisearch-csel pass', function () {
    config()->set('ventpay.search.driver', 'meilisearch');
    config()->set('ventpay.search.meilisearch.host', 'http://meili.internal:7700');
    Http::fake(['meili.internal:7700/health' => Http::response(['status' => 'available'])]);

    $this->get('/health')->assertOk()->assertJsonPath('status', 'pass')->assertJsonPath('checks.search.0.status', 'pass');
});
