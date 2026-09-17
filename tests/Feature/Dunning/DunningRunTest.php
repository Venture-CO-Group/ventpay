<?php

declare(strict_types=1);

use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 15.1–15.2: az ütemezett kísérletek és az entitlement-lépcső.
 *
 * A lépcső a packet lelke: a nulladik napon teljes hozzáférés, a tizennegyediken
 * írás nélkül, a harmincadikon visszavonva. A fokozatosság nem kedvesség —
 * az azonnal kizárt ügyfél nem jön vissza, a végtelen türelem pedig ingyen
 * szolgáltatás.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T08:00:00+02:00'));

    config()->set('ventpay.dunning.schedule_days', [1, 3]);
    config()->set('ventpay.dunning.readonly_after_days', 14);
    config()->set('ventpay.dunning.cancel_after_days', 30);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    // Nyitott, tehát véglegesített: a séma a kettőt együtt kényszeríti ki, és
    // helyesen — egy „nyitott" bizonylat véglegesítés nélkül olyan követelés,
    // amit soha senki nem állított ki.
    DB::table('billing_documents')->where('id', $this->documentId)->update([
        'status' => 'open',
        'finalized_at' => now(),
    ]);

    $this->customerId = (string) DB::table('billing_documents')->where('id', $this->documentId)->value('customer_id');
    $this->subscriptionId = (string) DB::table('billing_documents')->where('id', $this->documentId)->value('subscription_id');

    $this->methodId = (string) Str::uuid();
    DB::table('payment_methods')->insert([
        'id' => $this->methodId,
        'tenant_id' => $this->tenant->id,
        'customer_id' => $this->customerId,
        'gateway_token' => 'pm_'.Str::random(8),
        'provider' => 'null',
        'brand' => 'visa',
        'last_four' => '4242',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    Mockery::close();
});

function dunning_start(string $documentId, string $customerId, string $code = 'insufficient_funds'): void
{
    Event::dispatch(new OutboxEvent('payment.failed', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $documentId,
        'customer_id' => $customerId,
        'failure_code' => $code,
    ], (string) Str::uuid(), test()->tenant->id));
}

function fake_payments(callable $onCharge): void
{
    // A kísérlet kimenetele a lényeg, tehát a hívás MINDEN argumentuma
    // számít: egy rossz aláírás miatt eldobott kivétel „sikertelen
    // kísérletként" jelenne meg, és a teszt a rossz dolgot mérné.
    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('chargeOffSession')->andReturnUsing($onCharge);
    $payments->shouldReceive('detachPaymentMethod')->andReturnNull();
    // A fizethető mód kérdése mostantól a Payments dolga — a dunning nem
    // olvassa a tábláját. A teszt ugyanazt adja, amit a valódi: a nem
    // leválasztott, legutóbb hozzáadott kártyát.
    $payments->shouldReceive('usablePaymentMethodFor')->andReturnUsing(
        fn (string $customerId): ?string => DB::table('payment_methods')
            ->where('customer_id', $customerId)
            ->whereNull('detached_at')
            ->orderByDesc('created_at')
            ->value('id')
    );

    app()->instance(Payments::class, $payments);
    app()->forgetInstance(DunningProcesses::class);
}

function charged(string $state): PaymentRef
{
    return new PaymentRef(
        id: (string) Str::uuid(),
        billingDocumentId: 'bd',
        customerId: 'c',
        state: PaymentState::from($state),
        amount: Money::of(12_700, new Currency('HUF', 0)),
        failureCode: $state === 'failed' ? 'insufficient_funds' : null,
    );
}

it('az ESEDÉKES folyamatot megpróbálja, és a kísérletet feljegyzi', function () {
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('succeeded');
    });

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(1);

    /** @var object{attempt: int, outcome: string} $attempt */
    $attempt = DB::table('dunning_attempts')->first();

    expect((int) $attempt->attempt)->toBe(1)
        ->and($attempt->outcome)->toBe('succeeded')
        ->and(DB::table('dunning_processes')->value('state'))->toBe('recovered');
});

it('a NEM esedékes folyamathoz nem nyúl', function () {
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('succeeded');
    });

    dunning_start($this->documentId, $this->customerId);

    // Még aznap: a következő kísérlet holnap van.
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(0)
        ->and(DB::table('dunning_attempts')->count())->toBe(0);
});

it('a sikertelen kísérlet után a KÖVETKEZŐ van ütemezve', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    /** @var object{state: string, attempts: int, next_attempt_at: string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('active')
        ->and((int) $process->attempts)->toBe(1)
        ->and(Carbon::parse($process->next_attempt_at)->setTimezone('Europe/Budapest')->toDateString())
        ->toBe('2026-05-07');
});

it('az ütemterv VÉGÉN kimerül — hangosan, nem csendben', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    Carbon::setTestNow(Carbon::parse('2026-05-07T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('dunning_processes')->value('state'))->toBe('exhausted')
        ->and(DB::table('outbox_events')->where('name', 'dunning.exhausted')->count())->toBe(1);
});

it('az ELŐFIZETÉS a lépcső szerint lép — nem azonnal, és nem soha', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    // A nulladik napon: past_due, teljes hozzáférés.
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('past_due');

    // A tizennegyediken: unpaid — az adat elérhető, az írás tiltva.
    Carbon::setTestNow(Carbon::parse('2026-05-18T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('unpaid');

    // A harmincadikon: visszavonva.
    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('canceled');
});

it('a lemondáskor a bizonylat BEHAJTHATATLAN — és ezt a ledger is megkapja', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    /** @var object{payload: string} $event */
    $event = DB::table('outbox_events')->where('name', 'billing_document.uncollectible')->first();

    expect($event)->not->toBeNull();

    $payload = json_decode((string) $event->payload, true);

    // A leképzésnek ÁFA-bontás kell: enélkül a ledgeren akadna el.
    expect($payload['billing_document_id'])->toBe($this->documentId)
        ->and($payload)->toHaveKeys(['total_minor', 'tax_minor', 'currency']);
});

it('a KIFIZETETT bizonylat nem lép a lépcsőn', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    Event::dispatch(new OutboxEvent('payment.succeeded', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $this->documentId,
        'amount_minor' => 12_700,
        'currency' => 'HUF',
    ], (string) Str::uuid(), $this->tenant->id));

    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('active');
});

it('fizetési mód nélkül a kísérlet KIHAGYVA, nem sikertelen', function () {
    // A kettő különbözik: a „nincs mivel fizetni" nem a kártya elutasítása, és
    // nem is fogyaszthatja el az ütemtervet úgy, mintha megpróbáltuk volna.
    fake_payments(fn (): PaymentRef => charged('succeeded'));

    dunning_start($this->documentId, $this->customerId);
    DB::table('payment_methods')->where('id', $this->methodId)->update(['detached_at' => now()]);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('dunning_attempts')->value('outcome'))->toBe('skipped')
        ->and(DB::table('dunning_processes')->value('state'))->toBe('awaiting_customer');
});
