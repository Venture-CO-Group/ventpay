<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

uses(CommitsToDatabase::class);

/**
 * HUMAN-QUEUE #96 (c), PR #91 review (B3): `psp_fee.observed` needs a
 * DETERMINISTIC outbox id, or a fee re-observed after its first outbox row
 * is pruned books a second journal entry for the same money.
 *
 * `CommitsToDatabase`, not `RefreshesSchema`: the scenario needs the owner
 * connection to prune a row the application-role connection wrote — two
 * separate database sessions, so the row has to actually be committed for
 * the second one to see it and to have DELETE on `outbox_events` at all
 * (the application role does not).
 */
const FEE_INTENT = 'pi_3Oq1aB2eZvKYlo2C0feeprune';

beforeEach(function () {
    $this->useCommittedSchema();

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

    $this->documentId = (string) DB::table('billing_documents')->value('id');
    app(BillingDocuments::class)->finalize($this->documentId);

    $this->payments = app(Payments::class);
    $this->method = $this->payments->storePaymentMethod($customer, 'pm_teszt', 'visa', '4242');
    $this->processor = app(GatewayEventProcessor::class);
});

afterEach(function () {
    Carbon::setTestNow();
    $this->clearCommittedData();
});

/**
 * A stored, pending event on the real webhook path — the signature and the
 * storage both go through exactly as they do in production.
 */
function fee_prune_stored_event(string $type, string $reference, ?int $created = null): string
{
    $externalId = 'evt_'.substr(hash('sha256', $type.$reference.(string) $created), 0, 16);

    $payload = (string) json_encode([
        'id' => $externalId,
        'type' => $type,
        'created' => $created ?? Carbon::now()->getTimestamp(),
        'data' => ['object' => ['id' => $reference, 'object' => 'payment_intent']],
    ]);

    $timestamp = Carbon::now()->getTimestamp();
    $signature = 't='.$timestamp.',v1='.hash_hmac(
        'sha256',
        $timestamp.'.'.$payload,
        'ventpay-test-webhook-signing-value'
    );

    test()->call('POST', '/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $signature,
    ], $payload)->assertOk();

    return (string) DB::table('gateway_events')->where('external_event_id', $externalId)->value('id');
}

it('a psp_fee.observed kivágott outbox-sor után is csak EGY könyvelési tételt hagy', function () {
    Http::fake([
        'api.stripe.com/v1/payment_intents' => Http::response([
            'id' => FEE_INTENT, 'object' => 'payment_intent', 'amount' => 3_100_000, 'currency' => 'huf',
            'status' => 'requires_action', 'client_secret' => 'secret',
            'next_action' => ['type' => 'use_stripe_sdk', 'redirect_to_url' => ['url' => 'https://example.test']],
        ]),
    ]);

    $this->payments->payDocument($this->documentId, $this->method->id);

    Http::fake(['api.stripe.com/v1/payment_intents/'.FEE_INTENT.'*' => Http::response([
        'id' => FEE_INTENT, 'object' => 'payment_intent', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'succeeded',
        'latest_charge' => [
            'id' => 'ch_probe', 'object' => 'charge', 'created' => 1_772_409_600,
            'balance_transaction' => ['id' => 'txn_probe', 'created' => 1_772_409_650, 'fee' => 32_000, 'currency' => 'huf'],
        ],
    ])]);

    $this->processor->process(fee_prune_stored_event('payment_intent.succeeded', FEE_INTENT, created: 1));

    $row = DB::table('outbox_events')->where('name', 'psp_fee.observed')->first();
    expect($row)->not->toBeNull();

    $posting = app(PostLedgerEntries::class);
    $posting->handle(new OutboxEvent(
        name: 'psp_fee.observed',
        payload: json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR),
        id: $row->id,
        tenantId: $this->tenant->id,
    ));

    expect(DB::table('journal_entries')->where('description', 'Provider fee')->count())->toBe(1);

    // Pruned — exactly what ventpay:prune-kernel does to a delivered row
    // past ventpay.retention.outbox_days, which a dispute (or, as here, a
    // late-settling payment) easily outlives.
    DB::connection('pgsql_owner')->table('outbox_events')->where('id', $row->id)->delete();

    // A second webhook on the same intent re-syncs and re-emits the fee.
    $this->processor->process(fee_prune_stored_event('payment_intent.succeeded', FEE_INTENT, created: 2));

    $secondRow = DB::table('outbox_events')->where('name', 'psp_fee.observed')->first();

    expect($secondRow)->not->toBeNull()
        // Deterministic: the SAME id as the pruned row, though this is a
        // brand new outbox_events row.
        ->and($secondRow->id)->toBe($row->id);

    $posting->handle(new OutboxEvent(
        name: 'psp_fee.observed',
        payload: json_decode((string) $secondRow->payload, true, flags: JSON_THROW_ON_ERROR),
        id: $secondRow->id,
        tenantId: $this->tenant->id,
    ));

    // Still one — the ledger's own source_event_id idempotency caught the
    // re-emission, even though the outbox row that first carried it is gone.
    expect(DB::table('journal_entries')->where('description', 'Provider fee')->count())->toBe(1);
});
