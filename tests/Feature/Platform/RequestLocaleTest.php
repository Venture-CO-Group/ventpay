<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Money\MoneyDisplay;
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

    // A szöveges nyelv (fordítás-korlátos) és a pénz-megjelenítés nyelve
    // (HUMAN-QUEUE #98) KÉT KÜLÖN negociáció — ez a próba mindkettőt
    // visszaolvassa EGY kérésből, ahelyett hogy csak a `Content-Language`
    // fejlécre hagyatkozna, ami kizárólag a szöveges oldalt mondja ki.
    Route::get('/_test/locales', fn (): array => [
        'wording' => app()->getLocale(),
        'display' => MoneyDisplay::requestLocale(),
    ]);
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

it('a kevert fejléc szétválasztja a két negociációt: a szöveg a FORDÍTOTT nyelvre esik, a pénz megjelenítése a legmagasabb rangú TÁMOGATOTT nyelvre', function () {
    // Ugyanaz a fejléc, mint a fenti teszté — de itt a `MoneyDisplay`
    // oldalát is megnézzük, nem csak a `Content-Language`-et. A német nincs
    // lefordítva (a szöveg ezért magyarra esik vissza), de a CLDR ismeri a
    // német számformázást, tehát a pénz megjelenítése NEM esik vissza — a
    // kérő első, legmagasabb rangú kérése nyer.
    $response = $this->getJson('/_test/locales', ['Accept-Language' => 'de-DE,de;q=0.9,hu;q=0.8']);

    $response->assertHeader('Content-Language', 'hu')
        ->assertJsonPath('wording', 'hu')
        ->assertJsonPath('display', 'de');
});

it('a display-locale kötés a konténer SCOPED listáján van, nem csak egy ki nem ürülő instance', function () {
    // Fehér doboz: a `MoneyDisplay::REQUEST_LOCALE`-nak a konténer saját
    // `scopedInstances` listáján kell szerepelnie, mert Octane EZEN a listán
    // át üríti a kötéseket a kérések között (`forgetScopedInstances()`), és
    // Horizon a jobok között ugyanígy — egy sima `$app->instance(...)` ezen a
    // listán kívül marad, és egy hosszú életű workerben soha nem ürülne ki
    // magától. Nem lehet Octane-t indítani ebben a tesztben, de az, amire
    // Octane támaszkodna, közvetlenül megnézhető.
    $this->getJson('/_test/locales', ['Accept-Language' => 'de'])
        ->assertJsonPath('display', 'de');

    $scoped = (new ReflectionProperty(app(), 'scopedInstances'))->getValue(app());

    expect($scoped)->toContain(MoneyDisplay::REQUEST_LOCALE);
});
