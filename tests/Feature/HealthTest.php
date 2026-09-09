<?php

declare(strict_types=1);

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
