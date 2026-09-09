<?php

declare(strict_types=1);

it('a /up health endpoint 200-at ad', function () {
    $this->get('/up')->assertOk();
});

it('a health endpoint nem szivárogtat konfigurációt', function () {
    $body = $this->get('/up')->getContent();

    expect($body)
        ->not->toContain(config('app.key'))
        ->and($body)->not->toContain('STRIPE')
        ->and($body)->not->toContain('SZAMLAZZ');
});
