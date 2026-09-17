<?php

declare(strict_types=1);

use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Mail\MailMessage;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 15: a sikertelen fizetés nem vége, hanem folyamat kezdete.
 *
 * A fokozatosság szándékos. Az azonnali kizárás visszaszerezhetetlenné teszi az
 * ügyfelet, a végtelen türelem pedig ingyen szolgáltatás — és a kettő között a
 * hibakód dönti el, hogy egyáltalán van-e értelme újra kérdezni.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T08:00:00+02:00'));

    config()->set('ventpay.dunning.schedule_days', [1, 3, 5, 7]);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $this->dunning = app(DunningProcesses::class);
});

afterEach(fn () => Carbon::setTestNow());

function dunning_failure(string $documentId, string $code): OutboxEvent
{
    /** @var object{customer_id: string, subscription_id: string} $document */
    $document = DB::table('billing_documents')->where('id', $documentId)->first();

    return new OutboxEvent('payment.failed', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $documentId,
        'customer_id' => (string) $document->customer_id,
        'payment_state' => 'failed',
        'failure_code' => $code,
    ], (string) Str::uuid(), test()->tenant->id);
}

it('az újrapróbálható hiba FOLYAMATOT nyit, ütemezett következő kísérlettel', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    /** @var object{state: string, attempts: int, next_attempt_at: string, last_failure_code: string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process)->not->toBeNull()
        ->and($process->state)->toBe('active')
        ->and((int) $process->attempts)->toBe(0)
        ->and($process->last_failure_code)->toBe('insufficient_funds')
        // Hétfő + 1 nap = kedd.
        ->and(Carbon::parse($process->next_attempt_at)->setTimezone('Europe/Budapest')->toDateString())
        ->toBe('2026-05-05');
});

it('a LOPOTT kártya nem nyit ütemtervet, és a fizetési mód megy', function () {
    $detached = [];

    // A leválasztandó kártya a BUKOTT fizetésé, nem „az ügyfél aktuálisa": a
    // kettő pont akkor tér el, amikor számít.
    $paymentId = (string) Str::uuid();
    $methodId = (string) Str::uuid();

    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('find')->andReturn(new PaymentRef(
        id: $paymentId,
        billingDocumentId: $this->documentId,
        customerId: (string) DB::table('billing_documents')->where('id', $this->documentId)->value('customer_id'),
        state: PaymentState::Failed,
        amount: Money::of(12_700, new Currency('HUF', 0)),
        paymentMethodId: $methodId,
    ));
    $payments->shouldReceive('detachPaymentMethod')->andReturnUsing(function (string $id, string $reason) use (&$detached): void {
        $detached[] = $reason;
    });
    app()->instance(Payments::class, $payments);
    app()->forgetInstance(DunningProcesses::class);

    Event::dispatch(dunning_failure($this->documentId, 'card_stolen'));

    expect($detached)->toBe(['card_stolen']);

    /** @var object{state: string, ended_reason: string, next_attempt_at: ?string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('stopped')
        ->and($process->ended_reason)->toBe('card_stolen')
        // Nulla kísérlet: az ismételt próbálkozást a kibocsátó csalásként olvassa.
        ->and($process->next_attempt_at)->toBeNull();
});

it('az ERŐS HITELESÍTÉS az ügyfélre vár — nem próbál újra némán', function () {
    Event::dispatch(dunning_failure($this->documentId, 'authentication_required'));

    /** @var object{state: string, next_attempt_at: ?string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('awaiting_customer')
        ->and($process->next_attempt_at)->toBeNull();
});

it('az ügyfélre váró folyamatról ÉRTESÍTÉS megy — a ventMail gazdáján keresztül', function () {
    // Nem saját levélküldés: a döntést rögzítjük, a küldést a ventMail végzi.
    // Amíg nem él, a null mailer logol — de az ITT mérendő tény az, hogy a
    // dunning egyáltalán értesítést kér.
    $sent = [];

    $mailer = Mockery::mock(Mailer::class);
    $mailer->shouldReceive('send')->andReturnUsing(function (MailMessage $message) use (&$sent): void {
        $sent[] = $message->template;
    });
    app()->instance(Mailer::class, $mailer);
    // A folyamat a konstruktorában kapja a mailert, és a beforeEach már
    // feloldotta egyszer — a kötés csere után újra kell kérni.
    app()->forgetInstance(DunningProcesses::class);

    Event::dispatch(dunning_failure($this->documentId, 'authentication_required'));

    expect($sent)->toBe(['dunning.customer_action_required']);
});

it('UGYANARRA a bizonylatra nem nyit második folyamatot', function () {
    // Két ütemterv egy számlára két terhelés, amibe a vevő nem egyezett bele.
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    Event::dispatch(dunning_failure($this->documentId, 'declined'));

    expect(DB::table('dunning_processes')->count())->toBe(1)
        ->and(DB::table('dunning_processes')->value('last_failure_code'))->toBe('declined');
});

it('a SIKERES fizetés lezárja a folyamatot', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    Event::dispatch(new OutboxEvent('payment.succeeded', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $this->documentId,
        'amount_minor' => 12_700,
        'currency' => 'HUF',
    ], (string) Str::uuid(), $this->tenant->id));

    /** @var object{state: string, ended_reason: string, next_attempt_at: ?string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('recovered')
        ->and($process->ended_reason)->toBe('paid')
        ->and($process->next_attempt_at)->toBeNull();
});

it('a lezárt folyamatot egy újabb hiba nem támasztja fel', function () {
    // Egy rendezett számlára érkező késői hibaesemény — például egy
    // újrajátszott webhook — nem indíthat új követelést.
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    Event::dispatch(new OutboxEvent('payment.succeeded', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $this->documentId,
        'amount_minor' => 12_700,
        'currency' => 'HUF',
    ], (string) Str::uuid(), $this->tenant->id));

    Event::dispatch(dunning_failure($this->documentId, 'declined'));

    expect(DB::table('dunning_processes')->value('state'))->toBe('recovered');
});

it('a nem könyvelendő esemény nem nyit folyamatot', function () {
    Event::dispatch(new OutboxEvent('subscription.created', ['subscription_id' => 's-1'], (string) Str::uuid(), $this->tenant->id));

    expect(DB::table('dunning_processes')->count())->toBe(0);
});

it('a kísérlet-sorok append-only-k', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    $processId = (string) DB::table('dunning_processes')->value('id');

    DB::table('dunning_attempts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'dunning_process_id' => $processId,
        'attempt' => 1,
        'scheduled_for' => now(),
        'attempted_at' => now(),
        'outcome' => 'failed',
        'failure_code' => 'insufficient_funds',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => DB::table('dunning_attempts')->update(['outcome' => 'succeeded']))
        ->toThrow(QueryException::class);
});
