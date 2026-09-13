<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Infrastructure\Stripe\StripeErrorMapper;

beforeEach(fn () => $this->mapper = new StripeErrorMapper);

it('a decline_code pontosabb, mint a code — azt olvassa előbb', function () {
    // `card_declined` mindenre ráillik; a `decline_code` mondja meg, hogy
    // újrapróbálható-e. A sorrend felcserélve minden elutasítás egyforma
    // lenne, és a dunning egy lezárt kártyát is kergetne hónapokig.
    expect($this->mapper->map('card_error', 'card_declined', 'insufficient_funds'))
        ->toBe(GatewayFailure::InsufficientFunds)
        // A lopott kártya nem „elhasználódott": nulla retry ÉS azonnali
        // leválasztás, mert a token bent maradva a következő megújításnál újra
        // próbálkozna — az a retry, amit a szabály tilt, csak egy hónappal
        // később.
        ->and($this->mapper->map('card_error', 'card_declined', 'lost_card'))
        ->toBe(GatewayFailure::CardStolen)
        ->and($this->mapper->map('card_error', 'card_declined', 'generic_decline'))
        ->toBe(GatewayFailure::Declined);
});

it('az SCA-t külön tartja, mert az soha nem néma újrapróbálás', function () {
    expect($this->mapper->map('card_error', 'authentication_required', null))
        ->toBe(GatewayFailure::AuthenticationRequired)
        ->and(GatewayFailure::AuthenticationRequired->isRetryable())->toBeFalse()
        ->and(GatewayFailure::AuthenticationRequired->needsCustomer())->toBeTrue();
});

it('a csalárd tranzakciót külön esetnek látja, és leválasztást kér', function () {
    expect($this->mapper->map('card_error', 'card_declined', 'fraudulent'))
        ->toBe(GatewayFailure::Fraudulent)
        ->and(GatewayFailure::Fraudulent->mustDetach())->toBeTrue()
        ->and($this->mapper->map('card_error', 'card_declined', 'stolen_card')->mustDetach())->toBeTrue();
});

it('a kibocsátó által kért újraküldést nem nevezi véglegesnek', function () {
    // Véglegesnek olvasva ez elmaradt bevétel: a kibocsátó pont azt kérte,
    // hogy küldjük újra.
    foreach (['approve_with_id', 'reenter_transaction', 'card_velocity_exceeded'] as $code) {
        expect($this->mapper->map('card_error', 'card_declined', $code)->isRetryable())
            ->toBeTrue("{$code}: a kibocsátó újraküldést kért, mi végleget mondunk");
    }
});

it('a lejárt és a hibás adatú kártyát nem keveri össze', function () {
    expect($this->mapper->map('card_error', 'expired_card', null))
        ->toBe(GatewayFailure::CardUnusable)
        ->and($this->mapper->map('card_error', 'incorrect_cvc', null))
        ->toBe(GatewayFailure::CardDetailsWrong);
});

it('az átmeneti hibát újrapróbálhatónak jelöli', function () {
    expect($this->mapper->map('rate_limit_error', 'rate_limit', null))
        ->toBe(GatewayFailure::TemporarilyUnavailable)
        ->and($this->mapper->map('api_error', null, null))
        ->toBe(GatewayFailure::TemporarilyUnavailable);
});

it('a mi hibás kérésünket nem próbálja újra', function () {
    expect($this->mapper->map('invalid_request_error', 'parameter_missing', null))
        ->toBe(GatewayFailure::RequestRejected)
        ->and(GatewayFailure::RequestRejected->isRetryable())->toBeFalse();
});

it('az ismeretlen kód nem lesz csendben újrapróbálható', function () {
    // Egy jövőbeli Stripe-kód az alapértelmezésbe esik. Ha az alapértelmezés
    // újrapróbálható volna, egy ismeretlen VÉGLEGES hibát kergetnénk örökké.
    expect($this->mapper->map('card_error', 'some_future_code', null))
        ->toBe(GatewayFailure::Unknown)
        ->and(GatewayFailure::Unknown->isRetryable())->toBeFalse();
});

it('minden belső hibakódra kimondott újrapróbálási döntés van', function () {
    // Nem mintavétel: ha valaki új esetet vesz fel az enumba, itt kell
    // megmondania, mit jelent — különben a dunning találgat.
    foreach (GatewayFailure::cases() as $failure) {
        expect($failure->isRetryable())->toBeBool()
            ->and($failure->needsCustomer())->toBeBool();

        // És a kettő együtt sem lehet „újrapróbálom, de a vevőre várok".
        if ($failure->needsCustomer()) {
            expect($failure->isRetryable())->toBeFalse("{$failure->value}: a vevőre vár, mégis újrapróbálható");
        }

        // És amit le kell választani, azt soha nem próbáljuk újra.
        if ($failure->mustDetach()) {
            expect($failure->isRetryable())->toBeFalse("{$failure->value}: leválasztandó, mégis újrapróbálható");
        }
    }
});

it('a leképzés soha nem viszi tovább a szolgáltató szövegét', function () {
    // A 7. tiltás: PSP-specifikus mező a publikus API-ban. A hibaüzenet a
    // leggyakoribb szivárgási út, mert „csak egy sztring".
    $failure = $this->mapper->map('card_error', 'card_declined', 'insufficient_funds');

    expect($failure->value)->not->toContain('stripe')
        ->and(GatewayFailure::tryFrom($failure->value))->toBe($failure);
});
