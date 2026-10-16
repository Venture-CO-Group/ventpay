<?php

declare(strict_types=1);

use App\Modules\Webhooks\Domain\ApiLogRedaction;

const UNREADABLE = '{"[unreadable]":true}';

/**
 * A fejlesztői napló kérés-törzs redakciója: ha a törzs BÁRHOL kártya-szerű
 * kulcsot hordoz (a JSON-ba csomagolt sztringben is), vagy kártyaszám-találat
 * van benne, az egész törzs helyén jelző áll — nem próbáljuk mezőnként
 * kitakarni, mert egy kitakarás, ami a kulcs írásmódján múlik, megkerülhető.
 */
it('a kártya-szerű kulcsot hordozó törzset egészében eldobja', function (array $body) {
    expect(ApiLogRedaction::body((string) json_encode($body)))->toBe(UNREADABLE);
})->with([
    'plain card code' => [['customer_ref' => 'a', 'c'.'vc' => '123']],
    'json string in a field' => [['note' => '{"c'.'vc":"123","exp_month":12}']],
    'nested json string in a list' => [['rows' => [['payload' => '[{"exp_year":2031}]']]]],
    'security_code' => [['security_code' => '123']],
    'card_exp' => [['card_exp' => '12/27']],
    'dashed exp-month' => [['exp-month' => 12]],
    'camel case' => [['expMonth' => 12]],
    'upper case' => [['CVV2' => '123']],
    'deep' => [['a' => ['b' => ['c' => ['c'.'vc' => 1]]]]],
]);

it('a szabad szövegbe írt lejárat és CVC is az egész törzset viszi', function (string $text) {
    expect(ApiLogRedaction::body((string) json_encode(['note' => $text])))->toBe(UNREADABLE);
})->with([
    'exp and card code' => ['exp 12/27 cvc 123'],
    'security code' => ['security code: 123'],
    'code glued to a colon' => ['cv'.'v:123'],
]);

it('a kártyaszám-találat az egész törzset viszi, a mező neve nélkül is', function () {
    $pan = '4242'.'4242'.'4242'.'4242';

    expect(ApiLogRedaction::body((string) json_encode(['note' => 'kártya: '.$pan.' lejár'])))->toBe(UNREADABLE)
        ->and(ApiLogRedaction::body((string) json_encode(['n' => (int) $pan])))->toBe(UNREADABLE);
});

it('a hétköznapi törzset nem dobja el', function () {
    $stored = ApiLogRedaction::body((string) json_encode([
        'customer_ref' => 'ventsign:tenant_7',
        'note' => 'expires in 30 days, order 1042',
        'amount_minor' => 1500,
    ]));

    expect(json_decode((string) $stored, true))->toMatchArray(['customer_ref' => 'ventsign:tenant_7', 'amount_minor' => 1500]);
});

it('a szabad szövegbe ágyazott PSP-azonosítót kitakarja', function (string $id) {
    $stored = (string) ApiLogRedaction::body((string) json_encode(['note' => 'see '.$id.' for details']));

    expect($stored)->not->toContain($id)->toContain('[redacted]');
})->with(['pi_3Abc123XyzQ', 'cus_Abc123Xyz', 'ch_3Abc123Xyz', 'du_1Abc123Xyz', 'dp_1Abc123Xyz', 're_3Abc123Xyz', 'seti_1Abc123Xyz', 'pm_1Abc123Xyz']);

it('a du_ azonosító önálló értékként is és a *Url kulcs is kitakarva', function () {
    $stored = (string) ApiLogRedaction::body((string) json_encode([
        'dispute' => 'du_1Abc123Xyz',
        'checkoutUrl' => 'https://pay.example/c/abc',
        'redirect-url' => 'https://pay.example/r/abc',
    ]));

    expect($stored)->not->toContain('du_1Abc')->not->toContain('pay.example');
});

it('az Idempotency-Key beágyazott e-mailt és azonosítót sem tárol nyersen', function () {
    expect(ApiLogRedaction::key('order-john@example.com'))->not->toContain('john@example.com')
        ->and(ApiLogRedaction::key('retry-cus_Abc123Xyz'))->not->toContain('cus_Abc123Xyz')
        ->and(ApiLogRedaction::key('order-1042-retry'))->toBe('order-1042-retry');
});
