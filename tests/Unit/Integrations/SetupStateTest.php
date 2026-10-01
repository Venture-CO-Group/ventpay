<?php

declare(strict_types=1);

use App\Modules\Integrations\Domain\InvalidTransition;
use App\Modules\Integrations\Domain\SetupState;

/**
 * The wizard's own state machine (ADR 0003 §2) — pure domain logic, no
 * database.
 */
it('a sorrend pontosan a draft → … → completed lánc, lépésenként egyet lép', function () {
    $sequence = [
        SetupState::Draft,
        SetupState::Named,
        SetupState::Scoped,
        SetupState::ClientRegistered,
        SetupState::EndpointRegistered,
        SetupState::KeyRevealed,
        SetupState::Tested,
        SetupState::AwaitingVentsso,
        SetupState::Completed,
    ];

    for ($i = 0; $i < count($sequence) - 1; $i++) {
        $sequence[$i]->assertCanMoveTo($sequence[$i + 1]);
    }

    expect(true)->toBeTrue();
});

it('egy lépés kihagyása InvalidTransition', function () {
    expect(fn () => SetupState::Named->assertCanMoveTo(SetupState::ClientRegistered))
        ->toThrow(InvalidTransition::class);

    expect(fn () => SetupState::Draft->assertCanMoveTo(SetupState::Scoped))
        ->toThrow(InvalidTransition::class);
});

it('visszalépés InvalidTransition', function () {
    expect(fn () => SetupState::Scoped->assertCanMoveTo(SetupState::Named))
        ->toThrow(InvalidTransition::class);
});

it('abandoned bármelyik nem-végállapotból elérhető', function () {
    foreach ([
        SetupState::Draft, SetupState::Named, SetupState::Scoped, SetupState::ClientRegistered,
        SetupState::EndpointRegistered, SetupState::KeyRevealed, SetupState::Tested, SetupState::AwaitingVentsso,
    ] as $state) {
        $state->assertCanMoveTo(SetupState::Abandoned);
    }

    expect(true)->toBeTrue();
});

it('completed-ből nem lehet abandoned, és abandoned-ből sem másodszor', function () {
    expect(fn () => SetupState::Completed->assertCanMoveTo(SetupState::Abandoned))
        ->toThrow(InvalidTransition::class);

    expect(fn () => SetupState::Abandoned->assertCanMoveTo(SetupState::Abandoned))
        ->toThrow(InvalidTransition::class);
});

it('completed és abandoned végállapot', function () {
    expect(SetupState::Completed->isTerminal())->toBeTrue()
        ->and(SetupState::Abandoned->isTerminal())->toBeTrue()
        ->and(SetupState::Tested->isTerminal())->toBeFalse();
});
