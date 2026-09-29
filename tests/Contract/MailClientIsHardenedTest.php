<?php

declare(strict_types=1);

/**
 * `VentMailClient`'s own version of `WebhookClientIsHardenedTest` — the same
 * finding, a different outbound client (PR #93 second-reviewer pass): the
 * `https` scheme check on `VENTMAIL_URL` only covers the first hop, and a
 * redirect on the second one carries the same bearer token wherever it points.
 *
 * A source-text guard rather than a behavioural one, on purpose, and for the
 * reason `WebhookClientIsHardenedTest` gives: this is a setting whose removal
 * leaves the test suite green right up until somebody notices in production.
 */
it('a ventMail-kliens nem követ átirányítást', function () {
    $client = (string) file_get_contents(
        base_path('app/Modules/Platform/Infrastructure/Mail/VentMailClient.php')
    );

    expect($client)->toContain('->withoutRedirecting()');

    // És nem kapcsolja vissza máshol.
    expect($client)->not->toContain('withRedirecting');
    expect($client)->not->toContain("'allow_redirects'");
});

it('a ventMail-kliens nem kapcsolja ki a tanúsítvány-ellenőrzést', function () {
    $client = (string) file_get_contents(
        base_path('app/Modules/Platform/Infrastructure/Mail/VentMailClient.php')
    );

    foreach (['withoutVerifying(', "'verify' => false", 'verify" => false'] as $needle) {
        expect($client)->not->toContain($needle);
    }
});
