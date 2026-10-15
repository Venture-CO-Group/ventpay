<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class, CreatesBillingDocuments::class);

/**
 * HUMAN-QUEUE #80 (a): a kivezetett bérlő behajtása megáll.
 *
 * NEM a #71-es „paused" mintát követi — az minden menetben egy sort ír a
 * `dunning_attempts`-be, ami a #95 (d) szerint már az éles leállításnál is
 * append-only naplózási gond. Egy kivezetett bérlőnél ez a gond VÉGLEGES: a
 * bérlő soha nem jön vissza, a menetek pedig hatónként maradnának örökké.
 * Ezért itt csendes kihagyás — sem kísérlet, sem napló sor nem íródik —, és a
 * folyamat EGYSZERŰEN NEM MOZDUL, amíg a bérlő ki van vezetve.
 *
 * `RebuildsSchemaWithoutTransaction`, nem `RefreshesSchema` (mint a
 * `DunningRunTest` többi tesztje): a kivezetés jelzőjét csak az OWNER
 * kapcsolat írhatja — az alkalmazás-szerep csak SELECT-et és INSERT-et kap a
 * `tenants` táblán (`enable_row_level_security` migráció) —, és egy másik
 * kapcsolat nem látja ennek a tesztnek a (különben visszagörgetett)
 * tranzakciójában még el nem köteleződött bérlő-sort. Tranzakció nélkül
 * mindkét kapcsolat ugyanazt a, valóban elkötelezett, sort látja.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T08:00:00+02:00'));

    config()->set('ventpay.dunning.schedule_days', [1, 3]);
    config()->set('ventpay.dunning.readonly_after_days', 14);
    config()->set('ventpay.dunning.cancel_after_days', 30);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'off-dun', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    DB::table('billing_documents')->where('id', $this->documentId)->update([
        'status' => 'open', 'finalized_at' => now(),
        'subtotal_minor' => 10_000, 'tax_minor' => 2_700, 'total_minor' => 12_700,
    ]);

    $this->customerId = (string) DB::table('billing_documents')->where('id', $this->documentId)->value('customer_id');
    $this->subscriptionId = (string) DB::table('billing_documents')->where('id', $this->documentId)->value('subscription_id');

    $this->methodId = (string) Str::uuid();
    DB::table('payment_methods')->insert([
        'id' => $this->methodId, 'tenant_id' => $this->tenant->id, 'customer_id' => $this->customerId,
        'gateway_token' => 'pm_'.Str::random(8), 'provider' => 'null', 'brand' => 'visa', 'last_four' => '4242',
        'created_at' => now(), 'updated_at' => now(),
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    Mockery::close();
});

function offboarded_dunning_start(string $documentId, string $customerId): void
{
    Event::dispatch(new OutboxEvent('payment.failed', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $documentId,
        'customer_id' => $customerId,
        'failure_code' => 'insufficient_funds',
    ], (string) Str::uuid(), test()->tenant->id));
}

function offboarded_dunning_charged(string $state): PaymentRef
{
    return new PaymentRef(
        id: (string) Str::uuid(),
        billingDocumentId: 'bd',
        customerId: 'c',
        state: PaymentState::from($state),
        amount: Money::of(12_700, new Currency('HUF', 0)),
    );
}

function offboarded_dunning_fake_payments(callable $onCharge): void
{
    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('chargeOffSession')->andReturnUsing($onCharge);
    $payments->shouldReceive('detachPaymentMethod')->andReturnNull();
    $payments->shouldReceive('latestOffSessionFor')->andReturnNull()->byDefault();
    $payments->shouldReceive('takesNewCharges')->andReturnTrue()->byDefault();
    $payments->shouldReceive('documentsWithMoneyInFlight')->andReturn([])->byDefault();
    $payments->shouldReceive('usablePaymentMethodFor')->andReturnUsing(
        fn (string $customerId): ?string => DB::table('payment_methods')
            ->where('customer_id', $customerId)
            ->whereNull('detached_at')
            ->orderByDesc('created_at')
            ->value('id')
    );

    app()->instance(Payments::class, $payments);
}

function offboarded_dunning_offboard(string $tenantId): void
{
    DB::connection('pgsql_owner')->table('tenants')->where('id', $tenantId)->update(['offboarded_at' => now()]);
}

it('a kivezetett bérlő folyamatát a futás kihagyja — nincs új kísérlet, nincs napló sor, a folyamat nem mozdul', function () {
    $charges = 0;
    offboarded_dunning_fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return offboarded_dunning_charged('succeeded');
    });

    offboarded_dunning_start($this->documentId, $this->customerId);
    $before = DB::table('dunning_processes')->where('billing_document_id', $this->documentId)->first();

    offboarded_dunning_offboard($this->tenant->id);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    $after = DB::table('dunning_processes')->where('billing_document_id', $this->documentId)->first();

    expect($charges)->toBe(0)
        ->and(DB::table('dunning_attempts')->count())->toBe(0)
        ->and($after->state)->toBe($before->state)
        ->and($after->attempts)->toBe($before->attempts)
        ->and(Carbon::parse((string) $after->next_attempt_at)->equalTo(Carbon::parse((string) $before->next_attempt_at)))->toBeTrue();
});

it('a kivezetett bérlőnél a jogosultsági lépcső sem lép — az előfizetés nem mozdul', function () {
    offboarded_dunning_fake_payments(fn (): PaymentRef => offboarded_dunning_charged('failed'));
    offboarded_dunning_start($this->documentId, $this->customerId);

    offboarded_dunning_offboard($this->tenant->id);

    // A harmincadik napon a lépcső enélkül lemondaná az előfizetést.
    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('active')
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('open');
});

it('nem kivezetett bérlőnél a kihagyás nem fut le — a behajtás a szokásos módon megy', function () {
    $charges = 0;
    offboarded_dunning_fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return offboarded_dunning_charged('succeeded');
    });

    offboarded_dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(1)
        ->and(DB::table('dunning_attempts')->count())->toBe(1)
        ->and(DB::table('dunning_processes')->value('state'))->toBe('recovered');
});
