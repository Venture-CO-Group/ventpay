<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Contracts\SsoTokenVerifier;
use App\Modules\Identity\Domain\InvalidSsoToken;

/**
 * @param  array<string, mixed>  $claims
 */
function sso_id_token(array $claims): string
{
    return 'dev.'.base64_encode((string) json_encode($claims));
}

beforeEach(function () {
    $this->verifier = app(SsoTokenVerifier::class);
});

it('a fejlesztői tokenből identitást olvas', function () {
    $identity = $this->verifier->verify(sso_id_token([
        'sub' => 'sso-1',
        'email' => 'anna@alpha.test',
        'name' => 'Anna',
        'resource_access' => ['ventpay' => ['roles' => ['admin', 'finance']]],
    ]));

    expect($identity->subject)->toBe('sso-1')
        ->and($identity->email)->toBe('anna@alpha.test')
        ->and($identity->name)->toBe('Anna')
        ->and($identity->roles)->toBe(['admin', 'finance']);
});

it('a nem string email és név nem szivárog be', function () {
    $identity = $this->verifier->verify(sso_id_token([
        'sub' => 'sso-1',
        'email' => ['a@b.c'],
        'name' => 42,
    ]));

    expect($identity->email)->toBeNull()
        ->and($identity->name)->toBeNull()
        ->and($identity->roles)->toBe([]);
});

it('elutasítja, ha nincs subject', function (array $claims) {
    expect(fn () => $this->verifier->verify(sso_id_token($claims)))
        ->toThrow(InvalidSsoToken::class);
})->with([
    'missing' => [['email' => 'a@b.c']],
    'empty' => [['sub' => '']],
    'not a string' => [['sub' => 17]],
]);

it('elutasítja az értelmezhetetlen tokent', function (string $token) {
    expect(fn () => $this->verifier->verify($token))->toThrow(InvalidSsoToken::class);
})->with([
    'empty' => '',
    'no prefix' => 'eyJzdWIiOiJzc28tMSJ9',
    'not base64' => 'dev.!!!!',
    'not json' => 'dev.'.'bm90IGpzb24=',
    'json scalar' => 'dev.'.'MTc=',
]);

it('megtagadja a futást, ha ventSSO issuer van beállítva', function () {
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.ventpay.test');

    expect(fn () => $this->verifier->verify(sso_id_token(['sub' => 'sso-1'])))
        ->toThrow(InvalidSsoToken::class, 'TODO ventSSO');
});

it('a hibaüzenet soha nem tartalmazza a tokent', function () {
    $token = sso_id_token(['email' => 'anna@alpha.test']);

    try {
        $this->verifier->verify($token);
    } catch (InvalidSsoToken $e) {
        expect($e->getMessage())->not->toContain($token)
            ->and($e->getMessage())->not->toContain('anna@alpha.test');

        return;
    }

    $this->fail('Nem dobott kivételt.');
});

it('megtagadja a futást, ha a fejlesztői kapcsoló nincs bekapcsolva', function () {
    config()->set('ventpay.identity.dev_tokens', false);

    expect(fn () => $this->verifier->verify(sso_id_token(['sub' => 'sso-1'])))
        ->toThrow(InvalidSsoToken::class, 'VENTPAY_DEV_TOKENS');
});

it('megtagadja a futást éles környezetben', function (string $environment) {
    app()->detectEnvironment(fn (): string => $environment);

    expect(fn () => $this->verifier->verify(sso_id_token(['sub' => 'sso-1'])))
        ->toThrow(InvalidSsoToken::class);
})->with(['production', 'prod', 'staging']);
