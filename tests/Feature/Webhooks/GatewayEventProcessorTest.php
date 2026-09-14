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
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Webhooks\Application\ProcessGatewayEvent;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A packet lényege: a webhook csak trigger. Minden itteni állítás azt méri,
 * hogy a rendszer a VISSZAKAPOTT állapot szerint dönt, nem a payload szerint —
 * és a kettőt ezért mondjuk szándékosan ellentmondónak.
 */
const INTENT = 'pi_3Oq1aB2eZvKYlo2C0hijklmn';

beforeEach(function () {
    // A soron dolgozó job itt nem fut: a feldolgozást ezek a tesztek maguk
    // indítják, egyesével, hogy a sorrend az állítás része legyen.
    Queue::fake();

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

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

    $customer = app(Customers::class)->create('Fizető Kft.')->id;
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

afterEach(fn () => Carbon::setTestNow());

function webhook_stripe_body(string $name): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(
        (string) file_get_contents(base_path("tests/Fixtures/stripe/{$name}.json")),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    return $decoded;
}

/**
 * A visszakérdezés válasza EGY intentről.
 *
 * A fixtúrák önálló pillanatképek, mindegyik a saját azonosítójával; ez a
 * teszt viszont egyetlen intent útját méri több álláson át. Az azonosító
 * ezért a kérdezetté — az adapter külön ellenőrzi, hogy a válasz arról szól-e,
 * amiről kérdeztünk, és egy idegen id itt jogosan bukna el.
 */
function webhook_intent_response(string $fixture): array
{
    return ['id' => INTENT] + webhook_stripe_body($fixture);
}

/**
 * Egy fizetés, ami a 3DS-nél megállt. Innen indul minden teszt: ez az az
 * állapot, amiről a webhook majd azt állítja, hogy megváltozott.
 */
function webhook_payment_awaiting_action(): string
{
    Http::fake([
        'api.stripe.com/v1/payment_intents' => Http::response(webhook_stripe_body('payment_intent_requires_action')),
    ]);

    $payment = test()->payments->payDocument(test()->documentId, test()->method->id);

    expect($payment->state)->toBe(PaymentState::RequiresAction);

    return $payment->id;
}

/**
 * Egy tárolt, feldolgozásra váró esemény — a HTTP úton, hogy az aláírás és a
 * tárolás is ugyanaz legyen, mint élesben.
 */
function webhook_stored_event(string $type, string $reference, ?int $created = null): string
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

    // A szolgáltatói azonosító szerint, nem érkezési idő szerint: a tesztóra
    // áll, tehát két esemény `received_at`-je bitre egyezik, és a „legutóbbi"
    // közülük az, amelyiket a Postgres éppen előbb adja vissza. Ezen a
    // véletlenen múlt, hogy a sorrend-teszt egyáltalán mért-e valamit.
    return (string) DB::table('gateway_events')
        ->where('external_event_id', $externalId)
        ->value('id');
}

function webhook_work_state(string $eventId): object
{
    /** @var object{state: string, resolved_tenant_id: ?string, last_error: ?string, attempts: int|string} $row */
    $row = DB::table('gateway_event_processing')->where('gateway_event_id', $eventId)->first();

    return $row;
}

it('a feldolgozó VISSZAKÉRDEZ, és a kapott állapotot használja — nem a payload mezőit', function () {
    $paymentId = webhook_payment_awaiting_action();

    // A payload azt mondja, sikerült. A szolgáltató lekérdezve azt mondja,
    // még mindig megerősítésre vár. Az utóbbi az igaz — a webhook csak annyi,
    // hogy érdemes megkérdezni.
    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT => Http::response(
            webhook_intent_response('payment_intent_requires_action')
        ),
    ]);

    $eventId = webhook_stored_event('payment_intent.succeeded', INTENT);

    $this->processor->process($eventId);

    // Kimenő GET a hivatkozott objektumra. POST-tal újraküldeni a létrehozást
    // nem kérdés, hanem második fizetés.
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.stripe.com/v1/payment_intents/'.INTENT);

    expect(DB::table('payments')->where('id', $paymentId)->value('state'))
        ->toBe(PaymentState::RequiresAction->value)
        // És nem lett kifizetve a bizonylat egy állítás alapján.
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))
        ->toBe('open');
});

it('a visszakapott „sikerült" viszont rendezi a fizetést és a bizonylatot', function () {
    $paymentId = webhook_payment_awaiting_action();

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT => Http::response(webhook_intent_response('payment_intent_succeeded')),
    ]);

    $eventId = webhook_stored_event('payment_intent.succeeded', INTENT);

    $this->processor->process($eventId);

    expect(DB::table('payments')->where('id', $paymentId)->value('state'))
        ->toBe(PaymentState::Succeeded->value)
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('paid')
        ->and(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(1);

    expect(webhook_work_state($eventId)->state)->toBe('processed')
        // A bérlő a feldolgozáskor derül ki, nem a kérésből.
        ->and(webhook_work_state($eventId)->resolved_tenant_id)->toBe($this->tenant->id);
});

it('ugyanaz az esemény kétszer feldolgozva egyszer könyvel', function () {
    webhook_payment_awaiting_action();

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT => Http::response(webhook_intent_response('payment_intent_succeeded')),
    ]);

    $eventId = webhook_stored_event('payment_intent.succeeded', INTENT);

    $this->processor->process($eventId);
    $this->processor->process($eventId);

    expect(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(1);
});

it('a fordított sorrendben érkező RÉGEBBI esemény nem ír felül újabb állapotot', function () {
    webhook_payment_awaiting_action();

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT => Http::response(webhook_intent_response('payment_intent_succeeded')),
    ]);

    // Az újabb esemény érkezik előbb — ez a valóság, nem kivétel.
    $newer = webhook_stored_event('payment_intent.succeeded', INTENT, created: 1_772_409_600);
    $this->processor->process($newer);

    $requestsAfterNewer = count(Http::recorded());

    // A régebbi utána. A szolgáltatói óra szerint régebbi, tehát nincs mit
    // megtudni belőle: a kérdés fel sem megy.
    $older = webhook_stored_event('payment_intent.requires_action', INTENT, created: 1_772_409_000);
    $this->processor->process($older);

    expect(count(Http::recorded()))->toBe($requestsAfterNewer)
        ->and(DB::table('payments')->value('state'))->toBe(PaymentState::Succeeded->value)
        // Feldolgozottnak számít: nem hiba, nincs mit újrapróbálni rajta.
        ->and(webhook_work_state($older)->state)->toBe('processed');
});

it('ismeretlen esemény-típus: tárolva, feldolgozatlanul, riasztás nélkül', function () {
    Http::fake();

    $eventId = webhook_stored_event('invoice.upcoming', INTENT);

    $this->processor->process($eventId);

    expect(webhook_work_state($eventId)->state)->toBe('ignored')
        ->and(webhook_work_state($eventId)->last_error)->toBeNull()
        // Nem kérdezünk vissza olyasmiről, amivel nem kezdünk semmit.
        ->and(Http::recorded())->toHaveCount(0)
        // A nyers törzs viszont megvan — ha holnap kell, itt lesz.
        ->and(DB::table('gateway_events')->where('id', $eventId)->value('payload'))->not->toBeEmpty();
});

it('ismeretlen objektumra nem talál ki semmit — újrapróbálható hibát dob', function () {
    Http::fake();

    // Jellemzően verseny: a Stripe hamarabb szól, mint ahogy a mi
    // tranzakciónk commitolt. Ezért kivétel, nem csendes eldobás.
    $eventId = webhook_stored_event('payment_intent.succeeded', 'pi_soha_nem_lattuk');

    expect(fn () => $this->processor->process($eventId))->toThrow(UnknownGatewayObject::class);

    expect(webhook_work_state($eventId)->state)->toBe('pending');
});

it('a kimerült újrapróbálkozás holtlevélbe kerül, a nyers törzzsel együtt', function () {
    Http::fake();

    $eventId = webhook_stored_event('payment_intent.succeeded', 'pi_soha_nem_lattuk');

    (new ProcessGatewayEvent($eventId))->failed(new RuntimeException('a szolgáltató nem válaszolt'));

    expect(webhook_work_state($eventId)->state)->toBe('failed')
        ->and(webhook_work_state($eventId)->last_error)->toContain('nem válaszolt')
        ->and(DB::table('gateway_events')->where('id', $eventId)->value('payload'))->not->toBeEmpty();
});

it('a bérlő a hivatkozásból derül ki, és a feldolgozás nem hagy kötést maga után', function () {
    webhook_payment_awaiting_action();

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT => Http::response(webhook_intent_response('payment_intent_succeeded')),
    ]);

    $this->context->forget();

    $eventId = webhook_stored_event('payment_intent.succeeded', INTENT);

    $this->processor->process($eventId);

    expect(DB::table('gateway_object_owners')->where('object_reference', INTENT)->value('tenant_id'))
        ->toBe($this->tenant->id);

    // A job a következő eseményt egy másik bérlőnek dolgozza fel; egy itt
    // ragadt kötés azt a másikat írná a miénk nevében.
    expect($this->context->has())->toBeFalse();
});

it('a visszatérítésről szóló esemény lezárja a függőben maradt visszatérítést', function () {
    // A M2.2 nyitva hagyott kérdése: a szolgáltató `pending`-gel válaszol, és a
    // visszatérítés `processing`-ben marad, amíg valaki meg nem kérdezi. A
    // webhook az, ami megkérdezteti.
    $refundReference = 're_3Oq1aB2eZvKYlo2C0qrstuvw';

    // EGY closure az egész tesztre: a `Http::fake` hívások gyűlnek, és az
    // elsőként illeszkedő minta nyer — egy második regisztráció sosem futna le.
    Http::fake(function (Request $request) use ($refundReference) {
        $url = $request->url();

        if (str_contains($url, '/payment_intents')) {
            return Http::response(webhook_intent_response('payment_intent_succeeded'));
        }

        if ($request->method() === 'POST' && str_contains($url, '/refunds')) {
            return Http::response([
                'id' => $refundReference,
                'object' => 'refund',
                'amount' => 1_000_000,
                'currency' => 'huf',
                // A szolgáltatónál még úton van. Nálunk ez `processing`, és
                // sem a mennyezetből nem esik ki, sem eseményt nem szül.
                'status' => 'pending',
            ]);
        }

        return Http::response([
            'object' => 'list',
            'data' => [[
                'id' => $refundReference,
                'object' => 'refund',
                'amount' => 1_000_000,
                'currency' => 'huf',
                'status' => 'succeeded',
                'metadata' => ['ventpay_refund_id' => webhook_refund_key()],
            ]],
        ]);
    });

    $huf = new Currency('HUF', 0);
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $refund = $this->payments->refund($payment->id, Money::of(10_000, $huf), 'requested_by_customer', 'ticket-1');

    expect(DB::table('refunds')->where('id', $refund->id)->value('state'))->toBe('processing')
        ->and(DB::table('outbox_events')->where('name', 'payment.refunded')->count())->toBe(0);

    $eventId = webhook_stored_event('refund.updated', $refundReference);

    $this->processor->process($eventId);

    expect(DB::table('refunds')->where('id', $refund->id)->value('state'))->toBe('succeeded')
        ->and(DB::table('outbox_events')->where('name', 'payment.refunded')->count())->toBe(1)
        ->and(webhook_work_state($eventId)->state)->toBe('processed');
});

it('a holtlevél újrajátszva a MOSTANI állapotot kérdezi meg, nem a régit', function () {
    webhook_payment_awaiting_action();

    $eventId = webhook_stored_event('payment_intent.succeeded', INTENT);

    // Az esemény akkor bukott el, amikor még nem tudtuk kiszolgálni.
    (new ProcessGatewayEvent($eventId))->failed(new RuntimeException('a szolgáltató nem válaszolt'));

    expect(webhook_work_state($eventId)->state)->toBe('failed');

    // Azóta a fizetés rendeződött. Az újrajátszás nem az eseményt hiszi el,
    // hanem újra kérdez — ezért nem számít, mennyi idő telt el.
    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT => Http::response(webhook_intent_response('payment_intent_succeeded')),
    ]);

    $this->artisan('ventpay:replay-gateway-events')->assertSuccessful();

    expect(webhook_work_state($eventId)->state)->toBe('pending');

    $this->processor->process($eventId);

    expect(webhook_work_state($eventId)->state)->toBe('processed')
        // A hibaüzenet elszáll — egy feldolgozott soron a legutóbbi bukás oka
        // azt mutatná, hogy ez a kimenet. A tény, hogy egyszer elbukott,
        // viszont megmarad a számlálón.
        ->and(webhook_work_state($eventId)->last_error)->toBeNull()
        ->and((int) webhook_work_state($eventId)->attempts)->toBe(1)
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('paid');
});

function webhook_refund_key(): string
{
    return (string) DB::table('refunds')->value('idempotency_key');
}
