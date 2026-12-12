<?php

declare(strict_types=1);

use App\Modules\Invoicing\Infrastructure\MerchantSecretBinding;
use App\Modules\Invoicing\Infrastructure\MerchantSecretBox;
use App\Modules\Invoicing\Infrastructure\MerchantSecretUnreadable;

/*
 * ADR 0012 8. és 14. (f), HUMAN-QUEUE #155 (a): a merchant számlázó-kulcsa a
 * keretrendszer Encrypterével (AES-256-GCM), külön kulccsal, a sorhoz és a
 * célhoz kötve. Új primitív nincs: a vektorokat a teszt az `openssl_encrypt`-tel
 * maga állítja elő, a Laravel-payload formátumában — a dobozt kívülről méri.
 */

const MSB_KEY_HEX = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';
const MSB_OLD_KEY_HEX = 'f0f1f2f3f4f5f6f7f8f9fafbfcfdfeff000102030405060708090a0b0c0d0e0f';
const MSB_TENANT = '11111111-1111-4111-8111-111111111111';
const MSB_MERCHANT = '22222222-2222-4222-8222-222222222222';
// Recorded once from the hand-built construction below (fixed IV); the box must open it.
const MSB_FROZEN_VECTOR = 'vpms1.1ec50a85b1bcc34b.eyJpdiI6IkFBQUFBQUFBQUFBQUFBQUIiLCJ2YWx1ZSI6ImJ2VEozbjdGSER4K0RHc2JnY05JbEgzK2NpQTcyenJ5SEdsZ3ZGUUtFamxmK0JPdVEwbjlIblg5dHlOV3hqWUNIeWRpbzh6Zk1IYVBKQ3hJYklTcU9TbEpWTXNnWkt6Mys1b0ZnSEVJcWRqbGxQZzdWaktpSXFXWW9STlJjRXBrYnMyRENHN3B4UGMwMEVLMUNkZzlSVzR1T1gxR2VkQk81SUF2L3ZzamUxZCtnQmxvQ3lIcDdTdFZWRXVxaTRjZHQ4NUs5TU1wRXFBZkNDSlUzbmttOEpSSm1ESitnNWp1Ukl3PSIsIm1hYyI6IiIsInRhZyI6IkdzcFoxVktYTFd6ancwTUVVcUptK1E9PSJ9';

function msb_key(string $hex = MSB_KEY_HEX): string
{
    return 'base64:'.base64_encode((string) hex2bin($hex));
}

function msb_binding(array $overrides = []): MerchantSecretBinding
{
    return new MerchantSecretBinding(
        purpose: $overrides['purpose'] ?? MerchantSecretBinding::AGENT_KEY,
        tenantId: $overrides['tenant'] ?? MSB_TENANT,
        livemode: $overrides['livemode'] ?? false,
        merchantId: $overrides['merchant'] ?? MSB_MERCHANT,
    );
}

/**
 * The stored form, built by hand: `vpms1.<key id>.<Laravel GCM payload>`,
 * with a fixed IV. Independent of the box's own encrypt path.
 */
function msb_vector(string $keyHex, string $plaintext, string $ivHex = '000000000000000000000001'): string
{
    $key = (string) hex2bin($keyHex);
    $iv = (string) hex2bin($ivHex);
    $tag = '';
    $value = openssl_encrypt($plaintext, 'aes-256-gcm', $key, 0, $iv, $tag);

    $payload = base64_encode((string) json_encode([
        'iv' => base64_encode($iv),
        'value' => $value,
        'mac' => '',
        'tag' => base64_encode($tag),
    ], JSON_UNESCAPED_SLASHES));

    return 'vpms1.'.substr(hash('sha256', 'ventpay-merchant-secrets-key-id|'.$key), 0, 16).'.'.$payload;
}

function msb_envelope(array $overrides = []): string
{
    return (string) json_encode($overrides + [
        'v' => 1,
        'p' => 'merchant_invoicer:agent_key',
        't' => MSB_TENANT,
        'l' => false,
        'm' => MSB_MERCHANT,
        's' => 'agent-key-0123456789abcdef',
    ], JSON_UNESCAPED_SLASHES);
}

it('a kézzel épített vektort visszafejti — a formátum rögzített (KAT)', function () {
    $box = new MerchantSecretBox(msb_key());

    expect($box->open(msb_binding(), msb_vector(MSB_KEY_HEX, msb_envelope())))->toBe('agent-key-0123456789abcdef');
});

it('a rögzített szöveges vektor (fix IV) bájtra ugyanaz marad', function () {
    // Frozen: a change to the format or the key-id derivation breaks this line.
    expect(msb_vector(MSB_KEY_HEX, msb_envelope()))->toBe(MSB_FROZEN_VECTOR)
        ->and((new MerchantSecretBox(msb_key()))->open(msb_binding(), MSB_FROZEN_VECTOR))->toBe('agent-key-0123456789abcdef');
});

it('egy másik sorhoz, bérlőhöz, világhoz vagy célhoz kötött rejtjelszöveget elutasít', function (array $binding) {
    $box = new MerchantSecretBox(msb_key());

    expect(fn () => $box->open(msb_binding($binding), msb_vector(MSB_KEY_HEX, msb_envelope())))
        ->toThrow(MerchantSecretUnreadable::class);
})->with([
    'másik merchant' => [['merchant' => '33333333-3333-4333-8333-333333333333']],
    'másik bérlő' => [['tenant' => '44444444-4444-4444-8444-444444444444']],
    'másik világ' => [['livemode' => true]],
    'másik cél' => [['purpose' => 'something:else']],
]);

it('a megbontott rejtjelszöveget, a rossz kulcsot és a rossz fejlécet elutasítja — a hibaüzenetben a titok nincs', function () {
    $box = new MerchantSecretBox(msb_key());
    $good = msb_vector(MSB_KEY_HEX, msb_envelope());
    [$prefix, $kid, $payload] = explode('.', $good, 3);
    $decoded = json_decode(base64_decode($payload, true), true);
    $decoded['tag'] = base64_encode(str_repeat("\0", 16));
    $tampered = $prefix.'.'.$kid.'.'.base64_encode((string) json_encode($decoded, JSON_UNESCAPED_SLASHES));

    foreach ([
        $tampered,
        msb_vector(MSB_OLD_KEY_HEX, msb_envelope()),
        'vpms0.'.$kid.'.'.$payload,
        'nonsense',
        '',
        msb_vector(MSB_KEY_HEX, 'not json'),
        msb_vector(MSB_KEY_HEX, msb_envelope(['v' => 2])),
    ] as $stored) {
        try {
            $box->open(msb_binding(), $stored);
            test()->fail('opened: '.$stored);
        } catch (MerchantSecretUnreadable $e) {
            expect($e->getMessage())->not->toContain('agent-key-0123456789abcdef')
                ->and($e->getPrevious())->toBeNull();
        }
    }
});

it('lezár és kinyit; két lezárás különböző (véletlen IV), a kulcsazonosító a fejlécben', function () {
    $box = new MerchantSecretBox(msb_key());

    $a = $box->seal(msb_binding(), 'agent-key-xyz');
    $b = $box->seal(msb_binding(), 'agent-key-xyz');

    expect($a)->not->toBe($b)
        ->and($a)->not->toContain('agent-key-xyz')
        ->and(MerchantSecretBox::keyIdOf($a))->toBe($box->keyId())
        ->and($box->open(msb_binding(), $a))->toBe('agent-key-xyz')
        ->and(fn () => $box->open(msb_binding(['merchant' => '55555555-5555-4555-8555-555555555555']), $a))
        ->toThrow(MerchantSecretUnreadable::class);
});

it('rotáció: a régi kulccsal lezártat a korábbi kulcsok listájáról olvassa, és a jelenlegivel zár újra', function () {
    $old = new MerchantSecretBox(msb_key(MSB_OLD_KEY_HEX));
    $stored = $old->seal(msb_binding(), 'agent-key-rot');

    $rotated = new MerchantSecretBox(msb_key(), [msb_key(MSB_OLD_KEY_HEX)]);
    $without = new MerchantSecretBox(msb_key());

    expect($rotated->open(msb_binding(), $stored))->toBe('agent-key-rot')
        ->and($rotated->isCurrent($stored))->toBeFalse()
        ->and(fn () => $without->open(msb_binding(), $stored))->toThrow(MerchantSecretUnreadable::class);

    $resealed = $rotated->seal(msb_binding(), $rotated->open(msb_binding(), $stored));

    expect($rotated->isCurrent($resealed))->toBeTrue()
        ->and($without->open(msb_binding(), $resealed))->toBe('agent-key-rot');
});

it('csak 32 bájtos, base64: előtagú kulcsot fogad, és nem az APP_KEY-t', function (string $key) {
    expect(fn () => new MerchantSecretBox($key))->toThrow(InvalidArgumentException::class);
})->with([
    'üres' => [''],
    'rövid' => ['base64:'.base64_encode(random_bytes(16))],
    'előtag nélkül' => [base64_encode(random_bytes(32))],
    'nem base64' => ['base64:@@@@'],
]);

it('a konfigurációból épül; üres kulccsal nincs doboz', function () {
    config()->set('ventpay.invoicing.merchant.secrets_key', '');
    expect(MerchantSecretBox::fromConfig())->toBeNull();

    config()->set('ventpay.invoicing.merchant.secrets_key', msb_key());
    config()->set('ventpay.invoicing.merchant.previous_secrets_keys', msb_key(MSB_OLD_KEY_HEX));
    $box = MerchantSecretBox::fromConfig();

    expect($box)->toBeInstanceOf(MerchantSecretBox::class)
        ->and($box->open(msb_binding(), (new MerchantSecretBox(msb_key(MSB_OLD_KEY_HEX)))->seal(msb_binding(), 'k-old')))->toBe('k-old');
});

it('ugyanazt a kulcsot nem fogadja el, mint az APP_KEY', function () {
    config()->set('app.key', msb_key());
    config()->set('ventpay.invoicing.merchant.secrets_key', msb_key());

    expect(fn () => MerchantSecretBox::fromConfig())->toThrow(InvalidArgumentException::class);
});
