<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A válasz nyelve (tulajdonosi döntés, 2026-09-28): az `Accept-Language`
 * választja a termék nyelvei közül. Alapnyelv az angol, a magyar fordítva, a
 * többi nyelv felismerve és angolra esik vissza. A SZERZŐDÉS — a problem
 * típusa, a mezőnevek — minden nyelven ugyanaz.
 */
beforeEach(function () {
    Route::post('/_test/validated', function (Request $request): array {
        return $request->validate(['amount_minor' => ['required', 'integer']]);
    });
});

it('magyar hívónak magyar validációs üzenet — a típus és a mezőnév változatlan', function () {
    $this->postJson('/_test/validated', [], ['Accept-Language' => 'hu'])
        ->assertStatus(422)
        ->assertHeader('Content-Language', 'hu')
        ->assertJsonPath('type', 'https://ventpay.app/problems/validation-failed')
        ->assertJsonPath('errors.amount_minor.0', 'A(z) amount minor mező kötelező.');
});

it('a régióval kért magyar is magyar', function () {
    $this->postJson('/_test/validated', [], ['Accept-Language' => 'hu-HU,hu;q=0.9,en;q=0.5'])
        ->assertHeader('Content-Language', 'hu')
        ->assertJsonPath('errors.amount_minor.0', 'A(z) amount minor mező kötelező.');
});

it('fejléc nélkül angol', function () {
    $this->postJson('/_test/validated', [])
        ->assertHeader('Content-Language', 'en')
        ->assertJsonPath('errors.amount_minor.0', 'The amount minor field is required.');
});

it('a még le nem fordított termék-nyelv angolul kap választ — és a fejléc is angolt mond, nem hamis németet', function () {
    $this->postJson('/_test/validated', [], ['Accept-Language' => 'de-DE'])
        ->assertHeader('Content-Language', 'en')
        ->assertJsonPath('errors.amount_minor.0', 'The amount minor field is required.');
});

it('a nem támogatott nyelv az alapnyelvre esik', function () {
    $this->postJson('/_test/validated', [], ['Accept-Language' => 'ja'])
        ->assertHeader('Content-Language', 'en');
});

it('a válasz nyelvenként gyorsítótárazható — egy megosztott cache nem keveri a nyelveket', function () {
    $vary = $this->postJson('/_test/validated', [], ['Accept-Language' => 'hu'])->headers->get('Vary');

    expect((string) $vary)->toContain('Accept-Language');
});

it('a le nem fordított első választás után a LEFORDÍTOTT második nyer — nem az angol', function () {
    $this->postJson('/_test/validated', [], ['Accept-Language' => 'de-DE,de;q=0.9,hu;q=0.8'])
        ->assertHeader('Content-Language', 'hu')
        ->assertJsonPath('errors.amount_minor.0', 'A(z) amount minor mező kötelező.');
});
