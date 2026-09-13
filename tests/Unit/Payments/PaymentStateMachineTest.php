<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Payment\ForbiddenPaymentTransition;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\Payment\PaymentStateMachine;

/**
 * A spec 12.2 diagramja, táblázatként — és a teljes mátrix végigjárva.
 *
 * @return list<array{PaymentState, PaymentState}>
 */
function allowed_payment_transitions(): array
{
    return [
        [PaymentState::RequiresPaymentMethod, PaymentState::RequiresConfirmation],
        // Másik kártya az elutasított után: ugyanazt a két választ kaphatja,
        // mint bármelyik első kísérlet — ez az, amit „a szándék él" jelent.
        [PaymentState::RequiresPaymentMethod, PaymentState::Succeeded],
        [PaymentState::RequiresPaymentMethod, PaymentState::RequiresAction],
        [PaymentState::RequiresPaymentMethod, PaymentState::Processing],
        [PaymentState::RequiresPaymentMethod, PaymentState::Canceled],
        [PaymentState::RequiresPaymentMethod, PaymentState::Failed],
        [PaymentState::RequiresConfirmation, PaymentState::RequiresAction],
        // Elutasított kártya: a vevő adhat másikat. Nem `failed` — a szándék
        // él, és bukottnak nevezve eldobnánk egy még befejezhető fizetést.
        [PaymentState::RequiresConfirmation, PaymentState::RequiresPaymentMethod],
        // A szinkron megerősítés egy hívásban rendez — a 12.2 diagram a
        // leghosszabb utat rajzolja, nem az egyetlent.
        [PaymentState::RequiresConfirmation, PaymentState::Succeeded],
        [PaymentState::RequiresConfirmation, PaymentState::Processing],
        [PaymentState::RequiresConfirmation, PaymentState::Canceled],
        [PaymentState::RequiresConfirmation, PaymentState::Failed],
        [PaymentState::RequiresAction, PaymentState::Processing],
        [PaymentState::RequiresAction, PaymentState::Succeeded],
        [PaymentState::RequiresAction, PaymentState::Canceled],
        [PaymentState::RequiresAction, PaymentState::Failed],
        [PaymentState::RequiresAction, PaymentState::RequiresPaymentMethod],
        [PaymentState::Processing, PaymentState::Succeeded],
        [PaymentState::Processing, PaymentState::Failed],
        [PaymentState::Processing, PaymentState::Canceled],
        [PaymentState::Processing, PaymentState::RequiresAction],
        // „Nem tudjuk" minden olyan útról elérhető, ahol már kimehetett a
        // terhelés — és csak a szolgáltatótól való visszakérdezés oldja fel.
        [PaymentState::RequiresPaymentMethod, PaymentState::Unknown],
        [PaymentState::RequiresConfirmation, PaymentState::Unknown],
        [PaymentState::RequiresAction, PaymentState::Unknown],
        [PaymentState::Processing, PaymentState::Unknown],
        [PaymentState::Unknown, PaymentState::Succeeded],
        [PaymentState::Unknown, PaymentState::Failed],
        [PaymentState::Unknown, PaymentState::Canceled],
        [PaymentState::Unknown, PaymentState::Processing],
        [PaymentState::Unknown, PaymentState::RequiresAction],
        [PaymentState::Unknown, PaymentState::RequiresPaymentMethod],
    ];
}

beforeEach(fn () => $this->machine = new PaymentStateMachine);

it('a megengedett átmenetek működnek', function (PaymentState $from, PaymentState $to) {
    expect($this->machine->allows($from, $to))->toBeTrue()
        ->and($this->machine->assert($from, $to, 'teszt'))->toBeNull();
})->with(allowed_payment_transitions());

it('minden más átmenet kivétel — a teljes mátrix', function () {
    $allowed = array_map(
        fn (array $pair): string => $pair[0]->value.'→'.$pair[1]->value,
        allowed_payment_transitions(),
    );

    $unexpected = [];

    foreach (PaymentState::cases() as $from) {
        foreach (PaymentState::cases() as $to) {
            $key = $from->value.'→'.$to->value;

            if (! in_array($key, $allowed, true) && $this->machine->allows($from, $to)) {
                $unexpected[] = $key;
            }
        }
    }

    expect($unexpected)->toBe([]);
});

it('a beérkezett pénz állapota nem mozdul', function () {
    // Ez a tábla legfontosabb sora. Egy `succeeded → failed` átmenet egy már
    // beszedett fizetést tenne meg nem történtté, a bizonylat viszont
    // kiegyenlítettként áll — a visszatérítés a saját rekordja, nem
    // állapotváltás.
    foreach (PaymentState::cases() as $to) {
        expect($this->machine->allows(PaymentState::Succeeded, $to))->toBeFalse()
            ->and(fn () => $this->machine->assert(PaymentState::Succeeded, $to, 'próba'))
            ->toThrow(ForbiddenPaymentTransition::class);
    }
});

it('a bukott fizetés nem éled újra — a dunning ÚJAT nyit', function () {
    // Újraéledve a próbálkozások története elveszne: egy sor, ami hol bukott,
    // hol nem. A dunningnak viszont pont az kell, hogy mit próbáltunk már.
    foreach ([PaymentState::Failed, PaymentState::Canceled] as $terminal) {
        foreach (PaymentState::cases() as $to) {
            expect($this->machine->allows($terminal, $to))->toBeFalse();
        }
    }
});

it('minden állapotra kimondott, hogy végleges-e és kell-e hozzá a vevő', function () {
    // Ha valaki új állapotot vesz fel, itt kell megmondania, mit jelent —
    // különben a dunning és a jogosultság találgat.
    foreach (PaymentState::cases() as $state) {
        expect($state->isFinal())->toBeBool()
            ->and($state->needsCustomer())->toBeBool();

        // Végleges állapot nem várhat a vevőre, és fordítva.
        if ($state->isFinal()) {
            expect($state->needsCustomer())->toBeFalse("{$state->value}: végleges, mégis a vevőre vár");
        }
    }

    expect(PaymentState::Succeeded->isSettled())->toBeTrue()
        ->and(PaymentState::Processing->isSettled())->toBeFalse();

    // A „nem tudjuk" se nem végleges, se nem rendezett, és senkitől nem vár
    // semmit: a vevőt újra fizetésre kérni pont a kétszeres terhelés.
    expect(PaymentState::Unknown->isFinal())->toBeFalse()
        ->and(PaymentState::Unknown->isSettled())->toBeFalse()
        ->and(PaymentState::Unknown->needsCustomer())->toBeFalse();
});
