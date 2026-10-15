<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\UnknownGatewayObject;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use App\Modules\Webhooks\Domain\UnresolvedGatewayObject;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A vita-webhook útja (HUMAN-QUEUE #28, #35).
 *
 * Egy `charge.dispute.*` esemény egy `dp_…` objektumot nevez meg, amit még
 * soha nem láttunk — a bérlőt tehát a mellette álló, általunk ismert
 * `payment_intent` adja meg, de CSAK a bérlőt. Hogy mi a vita, azt a
 * szolgáltatótól kérdezzük meg (negyedik tiltás), és a pénzmozgás napja a
 * szolgáltató saját balance transaction-jéé, nem a mi óránké és nem az
 * esemény érkezéséé.
 */
/**
 * The ids are the RECORDED dispute's own (`dispute_needs_response.json`; the
 * won recording is the same dispute a step later). The recordings of the
 * other stages are other disputes with ids of their own — see
 * `dispute_stripe_body()` for how a test makes them one dispute.
 */
const DISPUTE = 'du_1UQtgmHeGp0bw5jA5vR8GIeS';

const DISPUTED_INTENT = 'pi_3UQtgkHeGp0bw5jA0mpTCgF7';

beforeEach(function () {
    Queue::fake();

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'Alpha sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customer = untaxed_customer(app(Customers::class)->create('Fizető Kft.')->id);
    $subscription = app(Subscriptions::class)->create($customer, $version->id, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $documentId = (string) DB::table('billing_documents')->value('id');
    app(BillingDocuments::class)->finalize($documentId);

    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($customer, 'pm_teszt', 'visa', '4242');

    // The recorded succeeded intent is not the intent the recorded dispute is
    // about; that the payment IS the disputed one is this test's own link.
    Http::fake(['api.stripe.com/v1/payment_intents' => Http::response(
        array_replace(dispute_stripe_body('payment_intent_succeeded'), ['id' => DISPUTED_INTENT])
    )]);
    $this->payment = $payments->payDocument($documentId, $method->id);

    expect($this->payment->state)->toBe(PaymentState::Succeeded);

    $this->processor = app(GatewayEventProcessor::class);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @return array<string, mixed>
 */
function dispute_stripe_body(string $name): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) file_get_contents(base_path("tests/Fixtures/stripe/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);

    // The four dispute recordings are four sandbox disputes, each with its own
    // `du_…` and its own intent. These tests walk ONE dispute through its
    // stages, so the id and the intent are made the same here — the link is
    // the test's own, everything else (amount, status, balance transactions,
    // dates) stays exactly as recorded.
    if (str_starts_with($name, 'dispute_')) {
        $decoded = array_replace($decoded, ['id' => DISPUTE, 'payment_intent' => DISPUTED_INTENT]);
    }

    return $decoded;
}

/**
 * Egy aláírt `charge.dispute.*` esemény a valódi végponton át — a payload
 * SZÁNDÉKOSAN mást állít, mint a szolgáltató (összeg, állapot): a feldolgozás
 * nem olvashat belőle mást, mint a hivatkozásokat.
 */
function dispute_event(string $type, string $intent = DISPUTED_INTENT): string
{
    $externalId = 'evt_'.substr(hash('sha256', $type.microtime()), 0, 16);

    $payload = (string) json_encode([
        'id' => $externalId,
        'type' => $type,
        'created' => Carbon::now()->getTimestamp(),
        'data' => ['object' => [
            'id' => DISPUTE,
            'object' => 'dispute',
            'payment_intent' => $intent,
            'amount' => 1,
            'status' => 'lost',
        ]],
    ]);

    $timestamp = Carbon::now()->getTimestamp();
    $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'ventpay-test-webhook-signing-value');

    test()->call('POST', '/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $signature,
    ], $payload)->assertOk();

    return (string) DB::table('gateway_events')->where('external_event_id', $externalId)->value('id');
}

it('a vita első eseménye a VITATOTT fizetésen át talál haza, és a szolgáltató válaszát rögzíti', function () {
    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::response(dispute_stripe_body('dispute_needs_response'))]);

    $eventId = dispute_event('charge.dispute.created');
    $this->processor->process($eventId);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://api.stripe.com/v1/disputes/'.DISPUTE));

    $dispute = DB::table('disputes')->where('gateway_reference', DISPUTE)->first();

    // A szolgáltató szava, nem a payloadé: needs_response és a teljes összeg,
    // nem `lost` és 1.
    expect($dispute)->not->toBeNull()
        ->and($dispute->payment_id)->toBe($this->payment->id)
        ->and($dispute->state)->toBe('needs_response')
        ->and((int) $dispute->amount_minor)->toBe(31_000)
        ->and($dispute->reason)->toBe('fraudulent')
        // #35: a pénzmozgás napja a szolgáltató balance transaction-jéé.
        ->and(Carbon::parse((string) $dispute->provider_opened_at)->getTimestamp())->toBe(1792090060)
        ->and(Carbon::parse((string) $dispute->respond_by)->getTimestamp())->toBe(1792799999)
        ->and(DB::table('gateway_event_processing')->where('gateway_event_id', $eventId)->value('state'))->toBe('processed')
        ->and(DB::table('gateway_object_owners')->where('object_reference', DISPUTE)->exists())->toBeTrue();
});

it('a megnyert vita lezárul, és a visszaadás napja a szolgáltató pozitív tételéé', function () {
    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::sequence()
        ->push(dispute_stripe_body('dispute_needs_response'))
        ->push(dispute_stripe_body('dispute_won'))]);

    $this->processor->process(dispute_event('charge.dispute.created'));
    Carbon::setTestNow(Carbon::now()->addMonth());
    $this->processor->process(dispute_event('charge.dispute.closed'));

    $dispute = DB::table('disputes')->where('gateway_reference', DISPUTE)->first();

    expect($dispute->state)->toBe('won')
        ->and(Carbon::parse((string) $dispute->provider_resolved_at)->getTimestamp())->toBe(1792090071)
        ->and(DB::table('outbox_events')->where('name', 'dispute.won')->count())->toBe(1);
});

it('a figyelmeztetés (inquiry) nem pénzmozgás — és ha vita lesz belőle, a mozgás napja utólag kerül rá', function () {
    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::sequence()
        ->push(dispute_stripe_body('dispute_warning'))
        ->push(dispute_stripe_body('dispute_needs_response'))]);

    $this->processor->process(dispute_event('charge.dispute.created'));

    expect(DB::table('disputes')->where('gateway_reference', DISPUTE)->value('provider_opened_at'))->toBeNull()
        ->and(DB::table('disputes')->where('gateway_reference', DISPUTE)->value('state'))->toBe('warning_needs_response');

    $this->processor->process(dispute_event('charge.dispute.updated'));

    $dispute = DB::table('disputes')->where('gateway_reference', DISPUTE)->first();

    expect($dispute->state)->toBe('needs_response')
        ->and(Carbon::parse((string) $dispute->provider_opened_at)->getTimestamp())->toBe(1792090060)
        ->and(DB::table('audit_logs')->where('action', 'dispute.funds_withdrawn')->count())->toBe(1);
});

it('ha a szolgáltató szerint a vita MÁS fizetésre szól, semmi nem íródik — a tipp csak a bérlőt választja', function () {
    $foreign = array_replace(dispute_stripe_body('dispute_needs_response'), ['payment_intent' => 'pi_3Oq1aB2eZvKYlo2Cidegen']);
    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::response($foreign)]);

    $eventId = dispute_event('charge.dispute.created');

    expect(fn () => $this->processor->process($eventId))->toThrow(UnknownGatewayObject::class);

    expect(DB::table('disputes')->count())->toBe(0);
});

it('ismeretlen fizetésre mutató vita-esemény nem talál bérlőt — újrapróbálható, nem csendes', function () {
    Http::fake();

    $eventId = dispute_event('charge.dispute.created', 'pi_3Oq1aB2eZvKYlo2Cismeretlen');

    expect(fn () => $this->processor->process($eventId))->toThrow(UnresolvedGatewayObject::class);

    Http::assertNothingSent();
    expect(DB::table('disputes')->count())->toBe(0);
});

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function dispute_answer(string $fixture, array $changes): array
{
    return array_replace(dispute_stripe_body($fixture), $changes);
}

it('a RÉGEBBI szolgáltatói válasz nem írja vissza az újabb állapotot — és nem talál ki megnyert vitát', function () {
    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::sequence()
        ->push(dispute_answer('dispute_needs_response', ['status' => 'under_review']))
        // A lassabb worker egy korábbi verziót olvasott.
        ->push(dispute_stripe_body('dispute_needs_response'))
        ->push(dispute_stripe_body('dispute_warning'))]);

    $this->processor->process(dispute_event('charge.dispute.created'));
    $this->processor->process(dispute_event('charge.dispute.updated'));
    $this->processor->process(dispute_event('charge.dispute.updated'));

    expect(DB::table('disputes')->where('gateway_reference', DISPUTE)->value('state'))->toBe('under_review')
        ->and(DB::table('outbox_events')->where('name', 'dispute.won')->count())->toBe(0)
        ->and(DB::table('outbox_events')->where('name', 'dispute.lost')->count())->toBe(0);
});

it('a KIHAGYOTT lépésen át halad: figyelmeztetésből egyenesen felülvizsgálatba', function () {
    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::sequence()
        ->push(dispute_stripe_body('dispute_warning'))
        ->push(dispute_answer('dispute_needs_response', ['status' => 'under_review']))]);

    $this->processor->process(dispute_event('charge.dispute.created'));
    $this->processor->process(dispute_event('charge.dispute.updated'));

    expect(DB::table('disputes')->where('gateway_reference', DISPUTE)->value('state'))->toBe('under_review')
        ->and(DB::table('audit_logs')->where('action', 'dispute.needs_response')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'dispute.under_review')->count())->toBe(1);
});

it('az elveszített vita elveszítettként zárul — válaszra várásból, figyelmeztetésből és első látásra is', function (string $first) {
    $lost = dispute_answer('dispute_needs_response', ['status' => 'lost']);
    $sequence = Http::sequence();

    if ($first !== 'lost') {
        $sequence->push(dispute_stripe_body($first));
    }

    $sequence->push($lost);
    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => $sequence]);

    if ($first !== 'lost') {
        $this->processor->process(dispute_event('charge.dispute.created'));
    }

    $this->processor->process(dispute_event('charge.dispute.closed'));

    expect(DB::table('disputes')->where('gateway_reference', DISPUTE)->value('state'))->toBe('lost')
        ->and(DB::table('outbox_events')->where('name', 'dispute.lost')->count())->toBe(1)
        ->and(DB::table('outbox_events')->where('name', 'dispute.won')->count())->toBe(0);
})->with(['dispute_needs_response', 'dispute_warning', 'lost']);

it('a megnyert vita visszaadásának napja utólag is rákerül, ha a lezárás előbb érkezett', function () {
    $wonWithoutReturn = dispute_answer('dispute_won', ['balance_transactions' => dispute_stripe_body('dispute_needs_response')['balance_transactions']]);

    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::sequence()
        ->push(dispute_stripe_body('dispute_needs_response'))
        ->push($wonWithoutReturn)
        ->push(dispute_stripe_body('dispute_won'))]);

    $this->processor->process(dispute_event('charge.dispute.created'));
    $this->processor->process(dispute_event('charge.dispute.closed'));

    expect(DB::table('disputes')->where('gateway_reference', DISPUTE)->value('provider_resolved_at'))->toBeNull();

    $this->processor->process(dispute_event('charge.dispute.funds_reinstated'));

    expect(Carbon::parse((string) DB::table('disputes')->where('gateway_reference', DISPUTE)->value('provider_resolved_at'))->getTimestamp())->toBe(1792090071)
        ->and(DB::table('audit_logs')->where('action', 'dispute.funds_reinstated')->count())->toBe(1)
        ->and(DB::table('outbox_events')->where('name', 'dispute.won')->count())->toBe(1);
});

it('a lezárt figyelmeztetés `won`, pénzmozgás nélkül — és a fogyasztó tudja, hogy pénz sosem ment el', function () {
    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::response(dispute_answer('dispute_warning', ['status' => 'warning_closed']))]);

    $this->processor->process(dispute_event('charge.dispute.closed'));

    $dispute = DB::table('disputes')->where('gateway_reference', DISPUTE)->first();
    $won = json_decode((string) DB::table('outbox_events')->where('name', 'dispute.won')->value('payload'), true);

    expect($dispute->state)->toBe('won')
        ->and($dispute->provider_opened_at)->toBeNull()
        ->and($dispute->provider_resolved_at)->toBeNull()
        ->and($won['funds_withdrawn'])->toBeFalse();
});

it('egy MÁSIK bérlő valódi fizetésére szóló válasz itt semmit nem ír', function () {
    // A teszt tranzakcióján belül, mert a tulajdonosi kapcsolat a még nem
    // véglegesített sorokat nem látja; a bérlő kötése a beszúrás idejére a
    // másiké, ahogy az RLS megköveteli.
    $other = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->runFor($other->id, function () use ($other): void {
        $documentId = test()->createFinalizableDocument($other->id, 31_000, 0);
        $document = DB::table('billing_documents')->where('id', $documentId)->first();

        DB::table('payments')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $other->id,
            'billing_document_id' => $documentId,
            'customer_id' => $document->customer_id,
            'state' => 'succeeded',
            'amount_minor' => 31_000,
            'currency' => 'HUF',
            'gateway_reference' => 'pi_3Oq1aB2eZvKYlo2Cbetafizet',
            'settled_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }, Mode::Test);

    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::response(dispute_answer('dispute_needs_response', ['payment_intent' => 'pi_3Oq1aB2eZvKYlo2Cbetafizet']))]);

    expect(fn () => $this->processor->process(dispute_event('charge.dispute.created')))->toThrow(UnknownGatewayObject::class);

    expect(DB::table('disputes')->count())->toBe(0)
        ->and($this->context->runFor($other->id, fn (): int => DB::table('disputes')->count(), Mode::Test))->toBe(0);
});

/**
 * HUMAN-QUEUE #96 (c): the chargeback fee, once the provider's own answer
 * carries one — re-queried the same way the dispute itself is, never taken
 * from the webhook payload.
 */
it('a vita díja megkérdezve, egyszer jelentve — dispute.fee_charged', function () {
    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::response(dispute_answer('dispute_needs_response', [
        // Század: 600 000 = 6000 Ft, az aranyminta 07-es forgatókönyvének
        // pontosan ez a díja.
        'balance_transactions' => [
            ['id' => 'txn_1', 'object' => 'balance_transaction', 'amount' => -3_100_000, 'currency' => 'huf', 'created' => 1792090060, 'fee' => 600_000, 'type' => 'adjustment'],
        ],
    ]))]);

    $eventId = dispute_event('charge.dispute.created');
    $this->processor->process($eventId);

    $disputeId = (string) DB::table('disputes')->where('gateway_reference', DISPUTE)->value('id');
    $events = DB::table('outbox_events')->where('name', 'dispute.fee_charged')->get();

    expect($events)->toHaveCount(1);

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $events[0]->payload, true, flags: JSON_THROW_ON_ERROR);

    expect($payload)->toMatchArray([
        'dispute_id' => $disputeId,
        'fee_minor' => 6_000,
        'currency' => 'HUF',
        // PR #91 review (S6 a): the earliest withdrawal's own moment, the
        // same one `provider_opened_at` is dated from — not the moment the
        // relay happened to publish the event.
        'occurred_at' => Carbon::createFromTimestampUTC(1792090060)->toIso8601String(),
    ]);
});

it('a vita minden újabb eseménye újra megkérdezi a díjat, de csak egyszer jelenti', function () {
    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::response(dispute_answer('dispute_needs_response', [
        'balance_transactions' => [
            ['id' => 'txn_1', 'object' => 'balance_transaction', 'amount' => -3_100_000, 'currency' => 'huf', 'created' => 1792090060, 'fee' => 600_000, 'type' => 'adjustment'],
        ],
    ]))]);

    $this->processor->process(dispute_event('charge.dispute.created'));
    $this->processor->process(dispute_event('charge.dispute.updated'));

    expect(DB::table('outbox_events')->where('name', 'dispute.fee_charged')->count())->toBe(1);
});

it('elvitel-tétel nélküli vitára nincs dispute.fee_charged — a díj ismeretlen, nem nulla', function () {
    // `dispute_warning.json`: egy figyelmeztetés, ami még nem vitt pénzt.
    Http::fake(['api.stripe.com/v1/disputes/'.DISPUTE.'*' => Http::response(dispute_stripe_body('dispute_warning'))]);

    $this->processor->process(dispute_event('charge.dispute.created'));

    expect(DB::table('outbox_events')->where('name', 'dispute.fee_charged')->count())->toBe(0);
});
