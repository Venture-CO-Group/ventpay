<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;

it('a tesztkészlet nem engedi ki a hálózatra a kérést', function () {
    expect(fn () => Http::get('https://api.stripe.com/v1/charges'))
        ->toThrow(RuntimeException::class);
});

it('a felfakeolt válasz továbbra is működik', function () {
    Http::fake(['example.test/*' => Http::response(['ok' => true], 200)]);

    expect(Http::get('https://example.test/ping')->json('ok'))->toBeTrue();
});

it('nem hív külső szolgáltatót a health endpoint', function () {
    Http::fake();

    $this->get('/up')->assertOk();

    Http::assertNothingSent();
});
