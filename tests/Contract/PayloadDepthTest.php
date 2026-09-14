<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Payments\Infrastructure\Stripe\StripeGateway;
use App\Modules\Payments\Infrastructure\Stripe\StripeWebhookVerifier;
use App\Modules\Webhooks\Domain\PayloadRedaction;
use Symfony\Component\Finder\Finder;

/**
 * Egy bejövő törzset három dolog olvas: az adapter, ami eseményt csinál belőle,
 * az aláírás-ellenőrző, ami az azonosítót emeli ki, és a redaktor, ami a
 * tárolás előtt szűri. Ha ezek külön számot tartanak, a szám legkisebbike dönt
 * — csendben. A redaktor a szigorúbb oldalon `[unreadable]`-gyárrá válik, a
 * lazábbon pedig sosem jelez.
 */
it('a törzs mélységkorlátja egy helyen van megadva', function () {
    $literals = [];

    $finder = (new Finder)->files()
        ->in([base_path('app/Modules/Payments'), base_path('app/Modules/Webhooks')])
        ->name('*.php');

    foreach ($finder as $file) {
        if (preg_match_all('/json_decode\([^)]*?,\s*(\d+)\s*[,)]/', $file->getContents(), $matches) === 0) {
            continue;
        }

        foreach ($matches[1] as $depth) {
            $literals[] = $file->getRelativePathname().' → '.$depth;
        }
    }

    expect($literals)->toBe([]);
});

it('van mit őriznie ennek a tesztnek', function () {
    // Elgépelt mintával az előbbi vákuumban igaz. Ez az alak, amit fognia kell.
    expect(preg_match('/json_decode\([^)]*?,\s*(\d+)\s*[,)]/', '$x = json_decode($p, true, 16, JSON_THROW_ON_ERROR);'))
        ->toBe(1)
        ->and(preg_match('/json_decode\([^)]*?,\s*(\d+)\s*[,)]/', '$x = json_decode($p, true, $this->maxPayloadDepth());'))
        ->toBe(0);
});

it('a három olvasó ugyanazt a mélységet kapja', function () {
    config()->set('ventpay.webhooks.max_payload_depth', 4);
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');

    // Öt mély: mindhármuknak el kell akadnia rajta, ugyanott.
    $payload = (string) json_encode(['id' => 'evt', 'type' => 't', 'data' => ['object' => ['deep' => ['x' => 1]]]]);

    expect(PayloadRedaction::apply($payload))->toBe('{"[unreadable]":true}');

    expect(fn (): GatewayEvent => app(StripeGateway::class)->parseEvent($payload))
        ->toThrow(InvalidArgumentException::class);

    $timestamp = now()->getTimestamp();
    $signature = 't='.$timestamp.',v1='
        .hash_hmac('sha256', $timestamp.'.'.$payload, 'ventpay-test-webhook-signing-value');

    // Az aláírás stimmel, az azonosító viszont a korlát miatt nem olvasható ki
    // — az elutasítás itt a helyes válasz, nem a mélyebb beolvasás.
    expect(app(StripeWebhookVerifier::class)->verify($payload, ['stripe-signature' => $signature])->verified)
        ->toBeFalse();
});
