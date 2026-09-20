<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Payment\PaymentExceedsOutstanding;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    Route::get('/_test/missing', function (): void {
        // Laravel a render-callbackek előtt NotFoundHttpException-re alakítja,
        // és az eredeti üzenet tartalmazza a modell teljes osztálynevét.
        throw (new ModelNotFoundException)->setModel(Tenant::class, ['9f8e-secret-id']);
    });

    Route::get('/_test/denied', function (): void {
        throw new AuthorizationException(
            'Customer cus_1 belongs to another tenant.'
        );
    });

    Route::get('/_test/mismatch', function (): void {
        Money::of(100, new Currency('EUR', 2))->plus(Money::of(100, new Currency('HUF', 0)));
    });

    Route::get('/_test/conflict', function (): void {
        // Egy modul saját ütközése, a `Conflict` jelölőn át. A jelölő egész
        // értelme ez: a kernel NEM ismeri a modulokat, tehát a `ProblemRenderer`
        // nem importálhatja ezt az osztályt — ahogy az első alakom tette.
        throw PaymentExceedsOutstanding::of(
            'pay-1',
            'doc-1',
            Money::of(12_700, new Currency('HUF', 0)),
            Money::of(7_700, new Currency('HUF', 0)),
        );
    });

    Route::get('/_test/exploding', function (): void {
        throw new RuntimeException('the provider said: token sk_live_abc');
    });
});

it('a 404 nem szivárogtat osztálynevet és azonosítót', function () {
    $response = $this->getJson('/_test/missing');

    $response->assertStatus(404)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('title', 'Not found');

    expect($response->getContent())->not->toContain('App\\')
        ->and($response->getContent())->not->toContain('Tenant')
        ->and($response->getContent())->not->toContain('9f8e-secret-id');
});

it('a 403 nem magyarázza el, mi kihez tartozik', function () {
    $response = $this->getJson('/_test/denied');

    $response->assertStatus(403)->assertJsonPath('title', 'Forbidden');

    expect($response->getContent())->not->toContain('cus_1')
        ->and($response->getContent())->not->toContain('another tenant');
});

it('a domain-kivétel saját problem típust kap', function () {
    $this->getJson('/_test/mismatch')
        ->assertStatus(422)
        ->assertJsonPath('title', 'Currency mismatch')
        ->assertJsonPath('type', 'https://ventpay.app/problems/currency-mismatch');
});

it('a modul ÜTKÖZÉSE 409, nem 500 — és a kernel nem ismeri a modult', function () {
    // A negyedik kör N-i-je, és az ötödiké a javítás alakja. Tipizált
    // kivétellel, `Conflict` jelölő nélkül ez az ág `default`-ra esett volna:
    // **500**, „valami elromlott nálunk" — pont az a hibaosztály, ami miatt a
    // típus egyáltalán létrejött, csak egy réteggel feljebb. Egy 500 azt
    // üzeni a hívónak, hogy próbálja újra; itt az újrapróbálás soha nem
    // működhet, amíg valaki le nem mondja azt a fizetést.
    $response = $this->getJson('/_test/conflict');

    $response->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('type', 'https://ventpay.app/problems/payment-exceeds-outstanding');

    // És a kivétel üzenete — ami azonosítókat visz — nem megy ki.
    expect($response->getContent())->not->toContain('pay-1')
        ->and($response->getContent())->not->toContain('doc-1');
});

it('az 500 is problem+json, trace_id-vel és belső részletek nélkül', function () {
    // Épp akkor van a legnagyobb szükség nyomkövetési azonosítóra, amikor a
    // hívó nem tudja, mi történt.
    $response = $this->getJson('/_test/exploding');

    $response->assertStatus(500)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonStructure(['type', 'title', 'status', 'detail', 'trace_id']);

    expect($response->getContent())->not->toContain('sk_live_')
        ->and($response->getContent())->not->toContain('RuntimeException')
        ->and($response->json('trace_id'))->not->toBeEmpty();
});

it('a hibatest sosem tartalmaz SQL-t vagy fájlútvonalat', function (string $uri) {
    $body = (string) $this->getJson($uri)->getContent();

    expect($body)->not->toContain('select ')
        ->and($body)->not->toContain('/Users/')
        ->and($body)->not->toContain('vendor/')
        ->and($body)->not->toContain('.php');
})->with(['/_test/missing', '/_test/denied', '/_test/exploding']);

it('a trace_id kérésenként egy, és a kliens nem tudja beállítani', function () {
    $first = $this->getJson('/_test/exploding')->json('trace_id');
    $second = $this->getJson('/_test/exploding')->json('trace_id');

    expect($first)->not->toBe($second);

    $spoofed = $this->getJson('/_test/exploding', ['X-Trace-Id' => 'attacker-chosen'])->json('trace_id');

    expect($spoofed)->not->toBe('attacker-chosen');
});
