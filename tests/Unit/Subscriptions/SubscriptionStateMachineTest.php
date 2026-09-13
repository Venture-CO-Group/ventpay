<?php

declare(strict_types=1);

use App\Modules\Subscriptions\Domain\ForbiddenTransition;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Subscriptions\Domain\SubscriptionStateMachine;

/**
 * A spec 9.1 diagramja, táblázatként. Ami nincs a táblázatban, az kivétel —
 * és a teszt mindkét irányt végigjárja, mert egy hiányzó átmenet ugyanúgy
 * hiba, mint egy fölösleges.
 *
 * @return list<array{SubscriptionState, SubscriptionState}>
 */
function allowed_transitions(): array
{
    return [
        [SubscriptionState::Incomplete, SubscriptionState::Trialing],
        [SubscriptionState::Incomplete, SubscriptionState::Active],
        [SubscriptionState::Incomplete, SubscriptionState::IncompleteExpired],
        [SubscriptionState::Trialing, SubscriptionState::Active],
        [SubscriptionState::Trialing, SubscriptionState::Canceled],
        [SubscriptionState::Trialing, SubscriptionState::Paused],
        [SubscriptionState::Active, SubscriptionState::PastDue],
        [SubscriptionState::Active, SubscriptionState::Paused],
        [SubscriptionState::Active, SubscriptionState::Canceled],
        [SubscriptionState::PastDue, SubscriptionState::Active],
        [SubscriptionState::PastDue, SubscriptionState::Unpaid],
        [SubscriptionState::PastDue, SubscriptionState::Canceled],
        [SubscriptionState::Unpaid, SubscriptionState::Active],
        [SubscriptionState::Unpaid, SubscriptionState::Canceled],
        [SubscriptionState::Paused, SubscriptionState::Active],
        // A szünet oda enged vissza, ahonnan indult: egy próbaidő alatt
        // szüneteltetett előfizetés próbaidős marad, a hátralévő ingyenes
        // napjaival együtt. Melyik ág érvényes, azt a `paused_from` dönti el,
        // nem a hívó — ezt a DatabaseSubscriptions őrzi.
        [SubscriptionState::Paused, SubscriptionState::Trialing],
        [SubscriptionState::Paused, SubscriptionState::Canceled],
    ];
}

beforeEach(function () {
    $this->machine = new SubscriptionStateMachine;
});

it('a megengedett átmenetek működnek', function (SubscriptionState $from, SubscriptionState $to) {
    expect($this->machine->allows($from, $to))->toBeTrue()
        ->and($this->machine->assert($from, $to, 'teszt'))->toBeNull();
})->with(allowed_transitions());

it('minden más átmenet kivétel', function () {
    // Nem mintavétel: a teljes mátrixot végigjárjuk. Egy véletlenül
    // megengedett átmenet — mondjuk canceled → active — csendben
    // feltámasztana egy lemondott előfizetést.
    $allowed = array_map(
        fn (array $pair): string => $pair[0]->value.'→'.$pair[1]->value,
        allowed_transitions(),
    );

    $unexpected = [];

    foreach (SubscriptionState::cases() as $from) {
        foreach (SubscriptionState::cases() as $to) {
            $key = $from->value.'→'.$to->value;

            if (in_array($key, $allowed, true)) {
                continue;
            }

            if ($this->machine->allows($from, $to)) {
                $unexpected[] = $key;
            }
        }
    }

    expect($unexpected)->toBe([]);
});

it('a végállapotokból nincs kiút', function (SubscriptionState $terminal) {
    foreach (SubscriptionState::cases() as $to) {
        expect($this->machine->allows($terminal, $to))->toBeFalse();
    }
})->with([SubscriptionState::Canceled, SubscriptionState::IncompleteExpired]);

it('önmagába nem lép át', function (SubscriptionState $state) {
    // Az „átmenet ugyanabba az állapotba" eseményt írna anélkül, hogy
    // bármi történt volna, és a dunning számlálói így elmásznának.
    expect($this->machine->allows($state, $state))->toBeFalse();
})->with(SubscriptionState::cases());

it('a tiltott átmenet megnevezi mindkét állapotot', function () {
    expect(fn () => $this->machine->assert(
        SubscriptionState::Canceled,
        SubscriptionState::Active,
        'valaki megpróbálta',
    ))->toThrow(ForbiddenTransition::class, 'canceled');
});

it('az átmenet indok nélkül nem megy', function () {
    // Minden átmenet subscription_events sort ír okkal (spec 9.1). Üres ok
    // mellett a sor ott lesz, és semmit nem magyaráz meg.
    expect(fn () => $this->machine->assert(SubscriptionState::Active, SubscriptionState::Paused, ''))
        ->toThrow(InvalidArgumentException::class);
});

it('az entitlement az állapotból következik, nem külön mezőből', function (SubscriptionState $state, bool $entitled) {
    // Spec 9.1 táblázata. Egy külön „entitled" mező előbb-utóbb eltérne az
    // állapottól, és akkor melyik az igaz.
    expect($state->grantsEntitlement())->toBe($entitled);
})->with([
    [SubscriptionState::Incomplete, false],
    [SubscriptionState::Trialing, true],
    [SubscriptionState::Active, true],
    // past_due: türelmi időn belül még jár — a dunning dönti el, mikor nem.
    [SubscriptionState::PastDue, true],
    [SubscriptionState::Unpaid, false],
    [SubscriptionState::IncompleteExpired, false],
]);

it('a szüneteltetett előfizetés entitlementje konfigurált, alapból nincs', function () {
    expect(SubscriptionState::Paused->grantsEntitlement())->toBeFalse();
});

it('a lemondott előfizetés a periódus végéig jogosult lehet', function () {
    // A canceled önmagában nem mond semmit arról, hogy a periódus véget
    // ért-e — ezt a lemondás módja dönti el, és a hívónak ezt kell néznie.
    expect(SubscriptionState::Canceled->grantsEntitlement())->toBeFalse()
        ->and(SubscriptionState::Canceled->isTerminal())->toBeTrue();
});

it('a számlázás az állapotból következik', function (SubscriptionState $state, bool $bills) {
    expect($state->isBillable())->toBe($bills);
})->with([
    [SubscriptionState::Incomplete, false],
    [SubscriptionState::Trialing, false],
    [SubscriptionState::Active, true],
    [SubscriptionState::PastDue, false],
    [SubscriptionState::Unpaid, false],
    [SubscriptionState::Paused, false],
    [SubscriptionState::Canceled, false],
]);
