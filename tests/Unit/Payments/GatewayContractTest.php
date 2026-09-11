<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\GatewayCapabilities;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Payments\Domain\WebhookNotVerified;

it('a végállapotok végállapotok, a köztesek nem', function () {
    // A megújítás ezen fordul meg: a `requires_action` nem kudarc, hanem
    // várakozás az ügyfélre, és aki végállapotnak veszi, lemond egy élő
    // előfizetést (spec 12.3).
    expect(PaymentIntentStatus::Succeeded->isFinal())->toBeTrue()
        ->and(PaymentIntentStatus::Failed->isFinal())->toBeTrue()
        ->and(PaymentIntentStatus::Canceled->isFinal())->toBeTrue()
        ->and(PaymentIntentStatus::RequiresAction->isFinal())->toBeFalse()
        ->and(PaymentIntentStatus::Processing->isFinal())->toBeFalse();
});

it('a képességlista zárt — elgépelt nevet nem fogad el', function () {
    expect(fn () => new GatewayCapabilities(['recurrring']))
        ->toThrow(InvalidArgumentException::class);
});

it('a require a hiányzó képességnél mond nemet, a meglévőnél hallgat', function () {
    $capabilities = new GatewayCapabilities(['recurring']);

    $capabilities->require('recurring');

    expect(fn () => $capabilities->require('mit'))->toThrow(UnsupportedCapability::class);
});

it('az elutasított ellenőrzésből nem lehet esemény-azonosítót kicsikarni', function () {
    expect(fn () => WebhookVerification::rejected('bad signature')->eventIdOrFail())
        ->toThrow(WebhookNotVerified::class)
        ->and(WebhookVerification::verified('evt_1')->eventIdOrFail())->toBe('evt_1');
});

it('a hitelesített webhook viszi az esemény azonosítóját, az elutasított az okot', function () {
    $verified = WebhookVerification::verified('evt_1');
    $rejected = WebhookVerification::rejected('bad signature');

    expect($verified->verified)->toBeTrue()
        ->and($verified->eventId)->toBe('evt_1')
        ->and($verified->reason)->toBeNull()
        // Az elutasított ellenőrzés nem hordoz azonosítót: egy aláíratlan
        // payloadból semmi nem igaz, az azonosítója sem.
        ->and($rejected->verified)->toBeFalse()
        ->and($rejected->eventId)->toBeNull()
        ->and($rejected->reason)->toBe('bad signature');
});
