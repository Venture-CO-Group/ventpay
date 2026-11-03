<?php

declare(strict_types=1);

use App\Modules\Payments\Infrastructure\Elavon\ElavonWebhookVerifier;

/**
 * Az Elavon push-aláírás ellenőrzője RÖGZÍTETT vektorokkal (KAT): a
 * konstrukció base64(sha512(base64decode(secret) || törzs)), a
 * `signature-<SignerID>` fejlécben. Az első vektor az Elavon SAJÁT,
 * dokumentált példája — a vizsgált osztálytól független forrás.
 */

/**
 * @return array{secret: string, vectors: list<array{note: string, body: string, signature: string}>}
 */
function elavon_vectors(): array
{
    /** @var array{secret: string, vectors: list<array{note: string, body: string, signature: string}>} $decoded */
    $decoded = json_decode((string) file_get_contents(__DIR__.'/../../Golden/vectors/elavon-signature.json'), true, flags: JSON_THROW_ON_ERROR);

    return $decoded;
}

const ELAVON_SIGNER = '2v24rpkw4hjm8p73vfqx7cwrx7w7';

beforeEach(function () {
    config()->set('ventpay.payments.elavon.webhook_signer_id', ELAVON_SIGNER);
    config()->set('ventpay.payments.elavon.webhook_secret', elavon_vectors()['secret']);
    config()->set('ventpay.payments.elavon.live_webhook_signer_id', '');
    config()->set('ventpay.payments.elavon.live_webhook_secret', '');
});

it('a rögzített vektorok aláírása bitre egyezik — az Elavon dokumentált példájával együtt', function () {
    foreach (elavon_vectors()['vectors'] as $vector) {
        expect(ElavonWebhookVerifier::sign($vector['body'], elavon_vectors()['secret']))->toBe($vector['signature'], $vector['note']);
    }

    expect(elavon_vectors()['vectors'][0]['signature'])->toBe('BYPhl69vk6S5A4lEc/asiPWZMz+gUiIsx7DopUWU79uXqqHhCBJ17u+I32iVdlmugEZxxv7kQbNXOVNkmYFHhQ==');
});

it('egy helyesen aláírt sandbox-értesítést elfogad, a teszt világban — a NovoPayment EU UAT hosztjáról', function () {
    // The vector's body names the old (non-EU) sandbox host: with the shared
    // secret it is re-signed here on the EU UAT host the NovoPayment notes name
    // (2026-11-03). The golden file itself is unchanged.
    $body = str_replace('api.sandbox.elavonpayments.com', 'uat.api.converge.eu.elavonaws.com', elavon_vectors()['vectors'][2]['body']);
    $signature = ElavonWebhookVerifier::sign($body, elavon_vectors()['secret']);

    $verification = (new ElavonWebhookVerifier)->verify($body, ['signature-'.ELAVON_SIGNER => $signature]);

    expect($verification->verified)->toBeTrue()
        ->and($verification->eventId)->toBe('j8t32fd7p29twgyj2fcb6dd4fdpw')
        ->and($verification->livemode)->toBeFalse();

    // the vector as it is: signed right, but its host is no longer the sandbox world's
    $vector = elavon_vectors()['vectors'][2];
    $old = (new ElavonWebhookVerifier)->verify($vector['body'], ['signature-'.ELAVON_SIGNER => $vector['signature']]);
    expect($old->verified)->toBeFalse()
        ->and($old->reason)->toContain('host');
});

it('elutasítja a megváltoztatott törzset, a hiányzó fejlécet és a más világ hosztját', function () {
    $vector = elavon_vectors()['vectors'][2];
    $verifier = new ElavonWebhookVerifier;

    expect($verifier->verify($vector['body'].' ', ['signature-'.ELAVON_SIGNER => $vector['signature']])->verified)->toBeFalse()
        ->and($verifier->verify($vector['body'], [])->verified)->toBeFalse()
        ->and($verifier->verify($vector['body'], ['signature-masik' => $vector['signature']])->verified)->toBeFalse();

    // Elavon's own example names localhost: signed correctly, but not by a
    // sandbox notification — refused for the host, not for the digest.
    $doc = elavon_vectors()['vectors'][0];
    $refused = $verifier->verify($doc['body'], ['signature-'.ELAVON_SIGNER => $doc['signature']]);

    expect($refused->verified)->toBeFalse()
        ->and($refused->reason)->toContain('host');
});

it('aláíró nélkül semmit nem fogad el', function () {
    config()->set('ventpay.payments.elavon.webhook_secret', '');
    $vector = elavon_vectors()['vectors'][2];

    expect((new ElavonWebhookVerifier)->verify($vector['body'], ['signature-'.ELAVON_SIGNER => $vector['signature']])->verified)->toBeFalse();
});

it('egy nem base64 titokkal semmit nem fogad el — üres kulccsal sem számol', function () {
    $vector = elavon_vectors()['vectors'][2];
    config()->set('ventpay.payments.elavon.webhook_secret', '***not base64***');
    $forged = base64_encode(hash('sha512', $vector['body'], true));

    expect((new ElavonWebhookVerifier)->verify($vector['body'], ['signature-'.ELAVON_SIGNER => $forged])->verified)->toBeFalse()
        ->and(fn () => ElavonWebhookVerifier::sign($vector['body'], ''))->toThrow(InvalidArgumentException::class);
});

it('az éles aláíró az éles világba sorol — akkor is, ha a két világ aláírója azonos azonosítójú', function () {
    $secret = base64_encode(str_repeat('L', 64));
    config()->set('ventpay.payments.elavon.live_webhook_signer_id', ELAVON_SIGNER);
    config()->set('ventpay.payments.elavon.live_webhook_secret', $secret);
    $body = '{"href":"https://api.eu.convergepay.com/notifications/live0001","id":"live0001","eventType":"saleSettled","resourceType":"transaction","resource":"https://api.eu.convergepay.com/transactions/t1","createdAt":"2026-11-01T10:00:00.000Z"}';

    $verification = (new ElavonWebhookVerifier)->verify($body, ['signature-'.ELAVON_SIGNER => ElavonWebhookVerifier::sign($body, $secret)]);

    expect($verification->verified)->toBeTrue()
        ->and($verification->livemode)->toBeTrue();

    // signed with the live secret but naming the sandbox host: refused
    $sandbox = str_replace('api.eu.convergepay.com', 'uat.api.converge.eu.elavonaws.com', $body);
    expect((new ElavonWebhookVerifier)->verify($sandbox, ['signature-'.ELAVON_SIGNER => ElavonWebhookVerifier::sign($sandbox, $secret)])->verified)->toBeFalse();
});
