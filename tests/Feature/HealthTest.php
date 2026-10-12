<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('a /up health endpoint 200-at ad', function () {
    $this->get('/up')->assertOk();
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

it('a /health kimondja az éles kapcsolók állapotát (teszt módban mind hamis)', function () {
    $this->getJson('/health')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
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

it('a /health sem szivárogtat titkot vagy szolgáltatót', function () {
    config()->set('ventpay.payments.stripe.secret', 'sk_test_HEALTHLEAK');
    config()->set('ventpay.payments.driver', 'stripe');

    $body = (string) $this->get('/health')->getContent();

    expect($body)->not->toContain('HEALTHLEAK')->not->toContain('stripe')->not->toContain('base64:');
});

it('a /health adatbázis nélkül 503-at ad, és ezt kimondja', function () {
    config()->set('database.connections.pgsql.host', '127.0.0.1');
    config()->set('database.connections.pgsql.port', '1');
    DB::purge('pgsql');

    $this->getJson('/health')->assertStatus(503)->assertJsonPath('status', 'degraded')->assertJsonPath('checks.database', false);
});
