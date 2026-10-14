<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Néhány esemény nem hír, hanem kérdés, amire valakinek válaszolnia kell.
 *
 * Amíg nincs outbox-fogyasztó, egy sor ebben a táblában senkihez nem jut el —
 * a HUMAN-QUEUE #26 pont ezért mondja ki, hogy kemény korlátot csak akkor
 * szabad riadóra cserélni, ha a riadóra valaki ránéz. Addig a meglévő,
 * log-alapú riasztás az, ami ránéz.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
});

it('a riadó-listán szereplő esemény a logba is elmegy', function () {
    Log::spy();

    app(Outbox::class)->record(new OutboxEvent('payment.money_after_close', ['payment_id' => 'x']));

    Log::shouldHaveReceived('error')->once();
});

it('a hétköznapi esemény nem', function () {
    // Egy riasztás, ami mindenre szól, olyan, mintha semmire nem szólna.
    Log::spy();

    app(Outbox::class)->record(new OutboxEvent('payment.succeeded', ['payment_id' => 'x']));

    Log::shouldNotHaveReceived('error');
});

it('a deduplikált riadó is elmegy — de csak egyszer, mert a második be sem kerül', function () {
    Log::spy();

    $event = new OutboxEvent('payment.outcome_unknown', ['payment_id' => 'x']);

    expect(app(Outbox::class)->recordOnce($event, 'payment.outcome_unknown:x'))->toBeTrue()
        ->and(app(Outbox::class)->recordOnce($event, 'payment.outcome_unknown:x'))->toBeFalse();

    Log::shouldHaveReceived('error')->once();
});

it('minden pénzben kétséges eseményt fog a lista — mind az ötöt', function () {
    /** @var list<string> $alarms */
    $alarms = config('ventpay.outbox.alarms');

    // Ez a lista a HUMAN-QUEUE #26 tárgya: mindegyiknek gazdát kell találni a
    // `PAYMENTS_LIVE` billentése előtt. Kimondva, hogy ne lehessen csendben
    // rövidülni.
    expect($alarms)->toContain('payment.outcome_unknown')
        ->toContain('payment.refund_outcome_unknown')
        ->toContain('payment.refund_contradicted')
        ->toContain('dispute.exceeds_payment')
        ->toContain('payment.money_after_close');
});
