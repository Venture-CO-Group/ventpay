<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Webhooks\Application\ProcessGatewayEvent;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use App\Modules\Webhooks\Domain\UnresolvedGatewayObject;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A packet lényege: a webhook csak trigger. Minden itteni állítás azt méri,
 * hogy a rendszer a VISSZAKAPOTT állapot szerint dönt, nem a payload szerint —
 * és a kettőt ezért mondjuk szándékosan ellentmondónak.
 */
// The recorded intent the payment starts from (3DS stopped it): its own id,
// not an invented one that the recording never carried.
define('INTENT', json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/stripe/payment_intent_requires_action.json'), true, 512, JSON_THROW_ON_ERROR)['id']);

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
    return array_replace(webhook_stripe_body($fixture), ['id' => INTENT]);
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

/**
 * Ugyanaz, egy VITA alakjával: a `data.object.object` és a
 * `data.object.payment_intent` mező, ami a routernek megmondja, kié a
 * bérlő, MIELŐTT a vita saját referenciáját valaha is látta volna
 * (`RoutingEventProcessor::process()`, `StripeGateway::parseEvent()`).
 */
function webhook_stored_dispute_event(string $type, string $disputeReference, string $paymentIntentReference): string
{
    $externalId = 'evt_'.substr(hash('sha256', $type.$disputeReference), 0, 16);

    $payload = (string) json_encode([
        'id' => $externalId,
        'type' => $type,
        'created' => Carbon::now()->getTimestamp(),
        'data' => ['object' => [
            'id' => $disputeReference,
            'object' => 'dispute',
            'payment_intent' => $paymentIntentReference,
        ]],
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
        'api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(
            webhook_intent_response('payment_intent_requires_action')
        ),
    ]);

    $eventId = webhook_stored_event('payment_intent.succeeded', INTENT);

    $this->processor->process($eventId);

    // Kimenő GET a hivatkozott objektumra. POST-tal újraküldeni a létrehozást
    // nem kérdés, hanem második fizetés.
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://api.stripe.com/v1/payment_intents/'.INTENT));

    expect(DB::table('payments')->where('id', $paymentId)->value('state'))
        ->toBe(PaymentState::RequiresAction->value)
        // És nem lett kifizetve a bizonylat egy állítás alapján.
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))
        ->toBe('open');
});

it('a visszakapott „sikerült" viszont rendezi a fizetést és a bizonylatot', function () {
    $paymentId = webhook_payment_awaiting_action();

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(webhook_intent_response('payment_intent_succeeded')),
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
        'api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(webhook_intent_response('payment_intent_succeeded')),
    ]);

    $eventId = webhook_stored_event('payment_intent.succeeded', INTENT);

    $this->processor->process($eventId);
    $this->processor->process($eventId);

    expect(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(1);
});

it('a fordított sorrendben érkező RÉGEBBI esemény nem ír felül újabb állapotot', function () {
    webhook_payment_awaiting_action();

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(webhook_intent_response('payment_intent_succeeded')),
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

    expect(fn () => $this->processor->process($eventId))->toThrow(UnresolvedGatewayObject::class);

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

it('egy VITA-esemény holtlevélbe kerülése külön riaszt — azonosítókkal, payload nélkül (HUMAN-QUEUE #92 b)', function () {
    // A #60 riasztási útjával együtt kezelendő: a szolgáltató nem tud
    // tartósan válaszolni, és a vita `respond_by` határideje eközben fut —
    // ez nem lehet ugyanaz a néma sor, amit egy sikertelen fogyasztás-mérés
    // vagy egy szinkronizálási hiba kap.
    Http::fake();
    Log::spy();

    $eventId = webhook_stored_event('charge.dispute.created', 'dp_probe_reference');

    (new ProcessGatewayEvent($eventId))->failed(new RuntimeException('a szolgáltató nem válaszolt'));

    Log::shouldHaveReceived('error')
        ->withArgs(function (string $message, array $context) use ($eventId) {
            return str_contains($message, 'dispute')
                && str_contains($message, 'respond_by')
                && ($context['gateway_event_id'] ?? null) === $eventId
                && ($context['type'] ?? null) === 'charge.dispute.created'
                && ($context['object_reference'] ?? null) === 'dp_probe_reference'
                // Azonosítók, nem a nyers törzs — a payload sem kulcsként, sem
                // értékként nem szabad hogy megjelenjen ebben a bejegyzésben.
                && ! array_key_exists('payload', $context);
        })
        ->once();
});

it('egy NEM vita-eseményre nem fut a vita-specifikus riasztás', function () {
    Http::fake();
    Log::spy();

    $eventId = webhook_stored_event('payment_intent.succeeded', 'pi_soha_nem_lattuk');

    (new ProcessGatewayEvent($eventId))->failed(new RuntimeException('a szolgáltató nem válaszolt'));

    Log::shouldNotHaveReceived('error', function (string $message): bool {
        return str_contains($message, 'respond_by');
    });
});

it('a bérlő a hivatkozásból derül ki, és a feldolgozás nem hagy kötést maga után', function () {
    webhook_payment_awaiting_action();

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(webhook_intent_response('payment_intent_succeeded')),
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
        'api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(webhook_intent_response('payment_intent_succeeded')),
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

it('a MEGELŐZÖTT kísérlet intentjéről szóló esemény hazatalál', function () {
    // Egy elutasított kártya után a vevő másikat ad: a `retryWith` új intentet
    // nyit, és a fizetés hivatkozása az újra mutat. A régi intent onnantól
    // csak a kísérlet során van meg — a fizetés felől keresve minden róla
    // szóló esemény holtlevél lenne.
    $paymentId = webhook_payment_awaiting_action();
    $oldIntent = INTENT;

    DB::table('payments')->where('id', $paymentId)->update([
        'state' => 'requires_payment_method',
        'gateway_reference' => 'pi_ujabb_probalkozas',
    ]);

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.$oldIntent.'*' => Http::response(
            webhook_intent_response('payment_intent_succeeded')
        ),
    ]);

    $eventId = webhook_stored_event('payment_intent.succeeded', $oldIntent);

    $this->processor->process($eventId);

    // A pénz a RÉGI intenten van, és a számla nincs kifizetve — tehát ez a
    // fizetés rendezése, akármilyen régi az intent.
    expect(DB::table('payments')->where('id', $paymentId)->value('state'))->toBe('succeeded')
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('paid')
        ->and(DB::table('payments')->where('id', $paymentId)->value('gateway_reference'))->toBe($oldIntent);
});

it('ha MINDKÉT intent fizetett, az kétszeres terhelés — hangosan, felülírás nélkül', function () {
    $paymentId = webhook_payment_awaiting_action();
    $oldIntent = INTENT;

    // A fizetés egy MÁSIK intenten már rendeződött.
    DB::table('payments')->where('id', $paymentId)->update([
        'state' => 'succeeded',
        'gateway_reference' => 'pi_ujabb_probalkozas',
        'settled_at' => now(),
    ]);

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.$oldIntent.'*' => Http::response(
            webhook_intent_response('payment_intent_succeeded')
        ),
    ]);

    $eventId = webhook_stored_event('payment_intent.succeeded', $oldIntent);

    $this->processor->process($eventId);

    expect(DB::table('outbox_events')->where('name', 'payment.money_after_close')->count())->toBe(1)
        // A fizetés hivatkozása NEM mozdul: nem tudjuk, melyiket kellene
        // visszaadni, és ez egy döntés, aminek a másik végén egy vevő van.
        ->and(DB::table('payments')->where('id', $paymentId)->value('gateway_reference'))
        ->toBe('pi_ujabb_probalkozas')
        ->and(DB::table('audit_logs')->where('action', 'payment.money_after_close')->count())->toBe(1);
});

it('a LEZÁRT, de nem rendezett fizetésre érkező pénz is riadó — nem kivétel', function () {
    // A negyedik eset. Az `isSettled()` csak a `succeeded`-et jelenti, az
    // állapotgép viszont a `failed`-ből és a `canceled`-ből sem enged nyilat
    // sehová: a „nem rendezett, tehát nyitott" olvasat itt kivételbe fut,
    // holott ez pont az az eset, amire a riadó készült.
    //
    // Az út: elutasított kártya → újrapróbálás → az is véglegesen bukik → a
    // vevő a nyitva hagyott fülön befejezi az ELSŐ intentet. A pénz a bankban,
    // a fizetés `failed`, a bizonylat nyitva, a dunning újra terhel.
    $paymentId = webhook_payment_awaiting_action();

    DB::table('payments')->where('id', $paymentId)->update([
        'state' => 'failed',
        'gateway_reference' => 'pi_ujabb_probalkozas',
    ]);

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(
            webhook_intent_response('payment_intent_succeeded')
        ),
    ]);

    $eventId = webhook_stored_event('payment_intent.succeeded', INTENT);

    $this->processor->process($eventId);

    expect(webhook_work_state($eventId)->state)->toBe('processed')
        ->and(DB::table('outbox_events')->where('name', 'payment.money_after_close')->count())->toBe(1)
        // A fizetés lezárt marad: az újranyitás döntés, nem következmény.
        ->and(DB::table('payments')->where('id', $paymentId)->value('state'))->toBe('failed');
});

it('a megelőzött kísérlet NEM rendezett kimenetele csak a kísérlet sorát írja', function () {
    $paymentId = webhook_payment_awaiting_action();

    DB::table('payments')->where('id', $paymentId)->update([
        'state' => 'succeeded',
        'gateway_reference' => 'pi_ujabb_probalkozas',
        'settled_at' => now(),
    ]);

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(
            webhook_intent_response('payment_intent_requires_action')
        ),
    ]);

    $eventId = webhook_stored_event('payment_intent.requires_action', INTENT);

    $this->processor->process($eventId);

    // Az állapotgépnek nincs nyila a rendezettből visszafelé; egy vak
    // `settle()` itt kivételt dobott volna egy ártalmatlan, elkésett
    // értesítésre, és holtlevélbe tette volna.
    expect(DB::table('payments')->where('id', $paymentId)->value('state'))->toBe('succeeded')
        ->and(webhook_work_state($eventId)->state)->toBe('processed')
        ->and(DB::table('payment_attempts')->where('gateway_reference', INTENT)->value('state'))
        ->toBe('requires_action');
});

it('egy másodpercen belüli két esemény MINDEGYIKE lefut', function () {
    // A szolgáltatói óra másodpercet számol, és egy azonnali fizetésnél a
    // `processing` meg a `succeeded` ugyanabba a másodpercbe esik. A `>=`
    // mellett a második megelőzöttnek számított, a visszakérdezés el sem ment,
    // és a fizetés `processing`-ben ragadt nyitott számlával.
    webhook_payment_awaiting_action();

    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(
            webhook_intent_response('payment_intent_succeeded')
        ),
    ]);

    $first = webhook_stored_event('payment_intent.processing', INTENT, created: 1_772_409_600);
    $this->processor->process($first);

    $requests = count(Http::recorded());

    $second = webhook_stored_event('payment_intent.succeeded', INTENT, created: 1_772_409_600);
    $this->processor->process($second);

    expect(count(Http::recorded()))->toBe($requests + 1)
        ->and(DB::table('payments')->value('state'))->toBe('succeeded');
});

it('ugyanaz a bukás többször jelentve egy dunning-lépés marad', function () {
    // A szolgáltató egy intentről több eseményt küld, és az M2.3 óta
    // mindegyik ideér. Deduplikálás nélkül a dunning annyi lépést indít és
    // annyi levelet küld, ahány értesítés jött ugyanarról az elutasításról.
    // Az elutasított létrehozás saját intentet nevez meg a hibatestben — ezt
    // jegyzi be a rendszer, és erről fog szólni a webhook is.
    $declined = webhook_stripe_body('payment_intent_card_declined')['error']['payment_intent']['id'];

    Http::fake([
        'api.stripe.com/v1/payment_intents' => Http::response(stripe_declined_create(), 402),
        // The recorded GET of a declined intent is another intent than the
        // recorded refusal's; that they are one payment is this test's link.
        'api.stripe.com/v1/payment_intents/'.$declined.'*' => Http::response(
            array_replace(webhook_stripe_body('payment_intent_card_declined_object'), ['id' => $declined])
        ),
    ]);

    $this->payments->payDocument($this->documentId, $this->method->id);

    expect(DB::table('outbox_events')->where('name', 'payment.failed')->count())->toBe(1)
        ->and(DB::table('payments')->value('gateway_reference'))->toBe($declined);

    foreach (['payment_intent.payment_failed', 'payment_intent.processing'] as $index => $type) {
        $eventId = webhook_stored_event($type, $declined, created: 1_772_409_600 + $index);
        $this->processor->process($eventId);
    }

    expect(DB::table('outbox_events')->where('name', 'payment.failed')->count())->toBe(1);
});

function stripe_declined_create(): array
{
    return webhook_stripe_body('payment_intent_card_declined');
}

function webhook_refund_key(): string
{
    return (string) DB::table('refunds')->value('idempotency_key');
}

it('a KIMENT, majd elbukott visszatérítés visszajött pénz — mindkét dátum megmarad, és a főkönyv visszakönyvel (HUMAN-QUEUE #37)', function () {
    $refundReference = 're_3Oq1aB2eZvKYlo2C0qrstuvw';
    $status = 'succeeded';
    $stripeAmount = 1_000_000;

    Http::fake(function (Request $request) use (&$refundReference, &$status, &$stripeAmount) {
        $url = $request->url();

        if (str_contains($url, '/payment_intents')) {
            return Http::response(webhook_intent_response('payment_intent_succeeded'));
        }

        $refund = [
            'id' => $refundReference,
            'object' => 'refund',
            'amount' => $stripeAmount,
            'currency' => 'huf',
            'status' => $status,
            'metadata' => ['ventpay_refund_id' => webhook_refund_key()],
        ] + ($status === 'failed' ? ['failure_balance_transaction' => ['id' => 'txn_vissza', 'created' => 1776600000]] : []);

        return $request->method() === 'POST'
            ? Http::response($refund)
            : Http::response(['object' => 'list', 'data' => [$refund]]);
    });

    $huf = new Currency('HUF', 0);
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $refund = $this->payments->refund($payment->id, Money::of(10_000, $huf), 'requested_by_customer', 'ticket-1');
    $refundedAt = DB::table('refunds')->where('id', $refund->id)->value('refunded_at');

    expect(DB::table('refunds')->where('id', $refund->id)->value('state'))->toBe('succeeded')
        ->and($refundedAt)->not->toBeNull();

    // A kártya megszűnt; a szolgáltató `refund_failure`-t könyvel.
    $status = 'failed';
    Carbon::setTestNow(Carbon::now()->addDays(3));
    $this->processor->process(webhook_stored_event('refund.failed', $refundReference));

    $row = DB::table('refunds')->where('id', $refund->id)->first();

    expect($row->state)->toBe('failed')
        // Az első mozgás napja NEM tűnik el — a szolgáltató könyvében áll.
        ->and($row->refunded_at)->toBe($refundedAt)
        // A szolgáltató saját pillanata, nem a mi óránk.
        ->and(Carbon::parse((string) $row->reversed_at)->getTimestamp())->toBe(1776600000)
        ->and(DB::table('outbox_events')->where('name', 'payment.refund_reversed')->count())->toBe(1)
        // Nem „soha ki nem ment" visszatérítés.
        ->and(DB::table('outbox_events')->where('name', 'payment.refund_failed')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'payment.refund_reversed')->count())->toBe(1);

    // Mindkét esemény a visszatérítés SAJÁT jegyzésén vált át — különben egy
    // devizás visszajövetel forint-maradványt hagy (27-es aranyminta).
    $refundedEvent = json_decode((string) DB::table('outbox_events')->where('name', 'payment.refunded')->value('payload'), true);
    $reversedEvent = json_decode((string) DB::table('outbox_events')->where('name', 'payment.refund_reversed')->value('payload'), true);

    expect(Carbon::parse($refundedEvent['ledger_fx_as_of'])->equalTo(Carbon::parse((string) $refundedAt)))->toBeTrue()
        ->and($reversedEvent['ledger_fx_as_of'])->toBe($refundedEvent['ledger_fx_as_of']);

    // Egy visszajátszott értesítés semmit nem töröl és nem ismétel.
    Carbon::setTestNow(Carbon::now()->addDay());
    $this->processor->process(webhook_stored_event('refund.failed', $refundReference, Carbon::now()->getTimestamp()));

    $again = DB::table('refunds')->where('id', $refund->id)->first();

    expect($again->refunded_at)->toBe($refundedAt)
        ->and($again->reversed_at)->toBe($row->reversed_at)
        ->and(DB::table('outbox_events')->where('name', 'payment.refund_reversed')->count())->toBe(1);

    // A plafon újra nyitva: a visszajött 10 000 megint visszatéríthető, így a
    // TELJES 31 000 kimehet — a vevőnek ennyi jár. Ha a visszajött összeg a
    // plafonban maradna, ez elutasítás lenne.
    $refundReference = 're_3Oq1aB2eZvKYlo2C0masodik';
    $status = 'succeeded';
    $stripeAmount = 3_100_000;
    $second = $this->payments->refund($payment->id, Money::of(31_000, $huf), 'requested_by_customer', 'ticket-2');

    expect($second->state->value)->toBe('succeeded')
        // És a pénz ezután már nincs nálunk.
        ->and($this->payments->retainsMoneyFor($this->documentId))->toBeFalse();
});

/**
 * Egy visszatérítés, ami nálunk még FÜGGŐBEN van, és a szolgáltató válasza
 * szerint elbukik — `$failure` a szolgáltató jele, hogy előtte már mozgatta
 * a pénzt.
 */
function webhook_pending_refund_fails(?array $failure): string
{
    $refundReference = 're_3Oq1aB2eZvKYlo2C0qrstuvw';
    $status = 'pending';

    Http::fake(function (Request $request) use ($refundReference, &$status, $failure) {
        if (str_contains($request->url(), '/payment_intents')) {
            return Http::response(webhook_intent_response('payment_intent_succeeded'));
        }

        $refund = [
            'id' => $refundReference, 'object' => 'refund', 'amount' => 1_000_000, 'currency' => 'huf',
            'status' => $status, 'metadata' => ['ventpay_refund_id' => webhook_refund_key()],
            'balance_transaction' => ['id' => 'txn_ki', 'created' => 1776000000],
        ] + ($status === 'failed' && $failure !== null ? ['failure_balance_transaction' => $failure] : []);

        return $request->method() === 'POST' ? Http::response($refund) : Http::response(['object' => 'list', 'data' => [$refund]]);
    });

    $payment = test()->payments->payDocument(test()->documentId, test()->method->id);
    $refund = test()->payments->refund($payment->id, Money::of(10_000, new Currency('HUF', 0)), 'requested_by_customer', 'ticket-1');

    expect(DB::table('refunds')->where('id', $refund->id)->value('state'))->toBe('processing');

    $status = 'failed';
    test()->processor->process(webhook_stored_event('refund.failed', $refundReference));

    return $refund->id;
}

it('a FÜGGŐBEN elbukott visszatérítés, ha a szolgáltató közben mozgatta a pénzt: két rekonciliációs dátum, főkönyvi tétel nélkül', function () {
    $refundId = webhook_pending_refund_fails(['id' => 'txn_vissza', 'created' => 1776600000]);
    $row = DB::table('refunds')->where('id', $refundId)->first();

    // A szolgáltató könyvében két tétel áll; nálunk mindkét napja.
    expect(Carbon::parse((string) $row->refunded_at)->getTimestamp())->toBe(1776000000)
        ->and(Carbon::parse((string) $row->reversed_at)->getTimestamp())->toBe(1776600000)
        // A főkönyv sosem könyvelte ki — nincs mit visszakönyvelni.
        ->and(DB::table('outbox_events')->where('name', 'payment.refunded')->count())->toBe(0)
        ->and(DB::table('outbox_events')->where('name', 'payment.refund_reversed')->count())->toBe(0)
        ->and(DB::table('outbox_events')->where('name', 'payment.refund_failed')->count())->toBe(1)
        // Nem könyvelt, de két pénzmozgás rögzült — a nyomban is.
        ->and(DB::table('audit_logs')->where('action', 'payment.refund_moved_and_failed')->count())->toBe(1);

    // És a visszajövetel napját a KIBONTOTT hibatételből olvassuk: ha a
    // kibontás kiesik, a mező csak azonosító, és a jel csendben eltűnik.
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && str_contains(urldecode($request->url()), 'data.failure_balance_transaction'));
});

it('a FÜGGŐBEN elbukott visszatérítés a szolgáltató jele nélkül nem visszajövetel — nem ment ki', function () {
    $refundId = webhook_pending_refund_fails(null);
    $row = DB::table('refunds')->where('id', $refundId)->first();

    expect($row->state)->toBe('failed')
        ->and($row->refunded_at)->toBeNull()
        ->and($row->reversed_at)->toBeNull()
        ->and(DB::table('outbox_events')->where('name', 'payment.refund_reversed')->count())->toBe(0)
        ->and(DB::table('outbox_events')->where('name', 'payment.refund_failed')->count())->toBe(1);
});

it('a visszajött visszatérítésről érkező ELLENTMONDÓ „sikerült" semmit nem ír át — csak jelez', function () {
    $refundReference = 're_3Oq1aB2eZvKYlo2C0qrstuvw';
    $status = 'succeeded';
    $failure = ['id' => 'txn_vissza', 'created' => 1776600000];

    Http::fake(function (Request $request) use ($refundReference, &$status, &$failure) {
        if (str_contains($request->url(), '/payment_intents')) {
            return Http::response(webhook_intent_response('payment_intent_succeeded'));
        }

        $refund = [
            'id' => $refundReference, 'object' => 'refund', 'amount' => 1_000_000, 'currency' => 'huf',
            'status' => $status, 'metadata' => ['ventpay_refund_id' => webhook_refund_key()],
        ] + ($status === 'failed' && $failure !== null ? ['failure_balance_transaction' => $failure] : []);

        return $request->method() === 'POST' ? Http::response($refund) : Http::response(['object' => 'list', 'data' => [$refund]]);
    });

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $refund = $this->payments->refund($payment->id, Money::of(10_000, new Currency('HUF', 0)), 'requested_by_customer', 'ticket-1');

    // A szolgáltató nem mondja meg, mikor jött vissza: a mi óránk, jelezve.
    $failure = null;
    $status = 'failed';
    Log::spy();
    $this->processor->process(webhook_stored_event('refund.failed', $refundReference));

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'did not say when a refund came back'))->once();

    $reversed = DB::table('refunds')->where('id', $refund->id)->first();

    expect($reversed->reversed_at)->not->toBeNull();

    // Utána a szolgáltató — hibásan vagy késve — „sikerült"-et mond.
    $status = 'succeeded';
    Carbon::setTestNow(Carbon::now()->addDay());
    $this->processor->process(webhook_stored_event('refund.updated', $refundReference, Carbon::now()->getTimestamp()));

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'had already come back'))->once();

    $after = DB::table('refunds')->where('id', $refund->id)->first();

    expect($after->state)->toBe('failed')
        ->and($after->reversed_at)->toBe($reversed->reversed_at)
        ->and(DB::table('outbox_events')->where('name', 'payment.refund_reversed')->count())->toBe(1);
});

it('két worker ugyanarra a visszajövetelre: a vesztes nem ír, és auditsort sem hagy', function () {
    $refundReference = 're_3Oq1aB2eZvKYlo2C0qrstuvw';
    $status = 'pending';

    Http::fake(function (Request $request) use ($refundReference, &$status) {
        if (str_contains($request->url(), '/payment_intents')) {
            return Http::response(webhook_intent_response('payment_intent_succeeded'));
        }

        $refund = [
            'id' => $refundReference, 'object' => 'refund', 'amount' => 1_000_000, 'currency' => 'huf',
            'status' => $status, 'metadata' => ['ventpay_refund_id' => webhook_refund_key()],
            'balance_transaction' => ['id' => 'txn_ki', 'created' => 1776000000],
        ] + ($status === 'failed' ? ['failure_balance_transaction' => ['id' => 'txn_vissza', 'created' => 1776600000]] : []);

        return $request->method() === 'POST' ? Http::response($refund) : Http::response(['object' => 'list', 'data' => [$refund]]);
    });

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $refund = $this->payments->refund($payment->id, Money::of(10_000, new Currency('HUF', 0)), 'requested_by_customer', 'ticket-1');

    // A másik worker a mi ellenőrzésünk UTÁN, az írásunk ELŐTT rögzíti a
    // visszajövetelt (és a saját auditsorát, amit itt nem utánzunk).
    $armed = true;
    DB::listen(function ($query) use (&$armed, $refund): void {
        if ($armed && str_contains($query->sql, 'from "refunds"') && str_contains($query->sql, '"reversed_at" is not null')) {
            $armed = false;
            DB::table('refunds')->where('id', $refund->id)->update([
                'state' => 'failed', 'refunded_at' => now(), 'reversed_at' => now(),
            ]);
        }
    });

    $status = 'failed';
    $this->processor->process(webhook_stored_event('refund.failed', $refundReference));

    expect($armed)->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'payment.refund_moved_and_failed')->count())->toBe(0);
});

/**
 * HUMAN-QUEUE #96 (c): the ledger has mappings and golden fixtures for
 * `psp_fee.observed` and `dispute.fee_charged`, but nothing produced either
 * — the fee sat unbooked. Both re-query the provider (the fourth
 * prohibition): the webhook only says WHICH intent or dispute to ask about,
 * never a figure to trust.
 */
it('a rendezett fizetés díja megkérdezve, egyszer jelentve — psp_fee.observed', function () {
    webhook_payment_awaiting_action();

    Http::fake(['api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(
        array_replace(webhook_stripe_body('payment_intent_succeeded'), ['id' => INTENT, 'latest_charge' => [
            'id' => 'ch_probe', 'object' => 'charge', 'created' => 1_772_409_600,
            // Század: 32 000 = 320 Ft.
            'balance_transaction' => ['id' => 'txn_probe', 'created' => 1_772_409_650, 'fee' => 32_000, 'currency' => 'huf'],
        ]])
    )]);

    $this->processor->process(webhook_stored_event('payment_intent.succeeded', INTENT));

    $paymentId = (string) DB::table('payments')->value('id');
    $events = DB::table('outbox_events')->where('name', 'psp_fee.observed')->get();

    expect($events)->toHaveCount(1);

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $events[0]->payload, true, flags: JSON_THROW_ON_ERROR);

    expect($payload)->toMatchArray([
        'payment_id' => $paymentId,
        'fee_minor' => 320,
        'currency' => 'HUF',
    ])->and($payload)->toHaveKey('occurred_at');
});

/**
 * HUMAN-QUEUE #97 (b), owner decision 2026-10-01, PR #103 review 5: the fee's
 * OWN currency has to travel all the way to the outbox even when it differs
 * from the charge — a EUR charge settled on a HUF balance. Built on its own
 * EUR subscription/document, not the shared HUF one from `beforeEach()`,
 * because the mismatch has to be real at the layer that validates it:
 * `findPaymentIntent()` checks the settled amount's currency against what
 * OUR OWN payment row asked for, and that only proves anything if the
 * payment itself is genuinely EUR — StripeGatewayTest already covers the
 * adapter in isolation; this is the same claim end to end, through the
 * webhook processor and into the outbox.
 */
it('az EUR terhelésnél a HUF egyenlegen jelentkező díj is a SAJÁT devizájában jelenik meg a psp_fee.observed-ben', function () {
    $eur = new Currency('EUR', 2);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro-eur', 'Pro EUR');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $eur, 'month', PricingModel::Flat, Money::of(12_700, $eur));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customer = untaxed_customer(app(Customers::class)->create('EUR Kft.')->id);
    $subscription = app(Subscriptions::class)->create($customer, $version->id, 'EUR');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $documentId = (string) DB::table('billing_documents')->where('customer_id', $customer)->value('id');
    app(BillingDocuments::class)->finalize($documentId);

    $method = $this->payments->storePaymentMethod($customer, 'pm_eur_probe', 'visa', '4242');

    Http::fake(['api.stripe.com/v1/payment_intents' => Http::response([
        'id' => 'pi_eur_probe',
        'object' => 'payment_intent',
        'amount' => 12_700,
        'currency' => 'eur',
        'status' => 'requires_action',
        'client_secret' => 'example-client-secret-placeholder',
        'next_action' => [
            'type' => 'redirect_to_url',
            'redirect_to_url' => [
                'url' => 'https://hooks.stripe.com/3d_secure_2/hosted?merchant=acct_1&payment_intent=pi_eur_probe',
                'return_url' => 'https://dev.ventpay.app/checkout/return',
            ],
        ],
        'livemode' => false,
        'created' => 1_772_409_600,
    ])]);

    $payment = $this->payments->payDocument($documentId, $method->id);

    expect($payment->state)->toBe(PaymentState::RequiresAction);

    Http::fake(['api.stripe.com/v1/payment_intents/pi_eur_probe*' => Http::response([
        'id' => 'pi_eur_probe',
        'object' => 'payment_intent',
        'amount' => 12_700,
        'amount_received' => 12_700,
        'currency' => 'eur',
        'status' => 'succeeded',
        'client_secret' => 'example-client-secret-placeholder',
        'livemode' => false,
        'created' => 1_772_409_600,
        'latest_charge' => [
            'id' => 'ch_eur_probe', 'object' => 'charge', 'created' => 1_772_409_600,
            // A szolgáltató HUF egyenlegén jelentkező díj, EUR terhelésen —
            // nincs FX-konverzió, a díj a saját devizájában megy tovább.
            'balance_transaction' => ['id' => 'txn_eur_probe', 'created' => 1_772_409_650, 'fee' => 15_000, 'currency' => 'huf'],
        ],
    ])]);

    $this->processor->process(webhook_stored_event('payment_intent.succeeded', 'pi_eur_probe'));

    $events = DB::table('outbox_events')->where('name', 'psp_fee.observed')->get();

    expect($events)->toHaveCount(1);

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $events[0]->payload, true, flags: JSON_THROW_ON_ERROR);

    expect($payload)->toMatchArray([
        'payment_id' => $payment->id,
        'fee_minor' => 150,
        'currency' => 'HUF',
    ]);
});

it('a duplikáltan feldolgozott rendezés egyetlen psp_fee.observed eseményt hagy', function () {
    webhook_payment_awaiting_action();

    Http::fake(['api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(
        array_replace(webhook_stripe_body('payment_intent_succeeded'), ['id' => INTENT, 'latest_charge' => [
            'id' => 'ch_probe', 'object' => 'charge', 'created' => 1_772_409_600,
            'balance_transaction' => ['id' => 'txn_probe', 'created' => 1_772_409_650, 'fee' => 32_000, 'currency' => 'huf'],
        ]])
    )]);

    // Két KÜLÖN esemény ugyanarról az intentről — a provider ismétel, vagy
    // egy holtlevél újra megy. A dedupe-kulcs a fizetésé, nem az eseményé.
    $this->processor->process(webhook_stored_event('payment_intent.succeeded', INTENT, created: 1));
    $this->processor->process(webhook_stored_event('payment_intent.succeeded', INTENT, created: 2));

    expect(DB::table('outbox_events')->where('name', 'psp_fee.observed')->count())->toBe(1);
});

it('kibontott terhelés nélkül nincs psp_fee.observed — a képesség hiánya nem tippel', function () {
    webhook_payment_awaiting_action();

    // A meglévő rögzítés (`payment_intent_succeeded.json`) nem visz
    // `latest_charge`-ot — pontosan az az alak, amit egy szinkron úton kapott
    // válasz vagy egy kevesebbet kibontó jövőbeli hívás adna.
    Http::fake([
        'api.stripe.com/v1/payment_intents/'.INTENT.'*' => Http::response(webhook_intent_response('payment_intent_succeeded')),
    ]);

    $this->processor->process(webhook_stored_event('payment_intent.succeeded', INTENT));

    expect(DB::table('outbox_events')->where('name', 'psp_fee.observed')->count())->toBe(0);
});

/**
 * HUMAN-QUEUE #97 (b), PR #103 review 5 — a dispute oldala. A vita a
 * `beforeEach()` HUF fizetésén nyílik (a referenciáját `syncDispute()` a
 * `payment_intent`-en találja meg, a tulajdonos pedig a már lekötött
 * `gateway_object_owners` sort, amit `payDocument()` maga claim-elt); a
 * KÜLÖNBÖZŐ devizájúság itt a díjon áll: a vita HUF-ban van, a díja EUR-ban.
 */
it('a vita devizájától eltérő díj is a SAJÁT devizájában jelenik meg a dispute.fee_charged-ben', function () {
    $paymentId = webhook_payment_awaiting_action();

    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response([
        'id' => 'dp_eur_fee_probe',
        'payment_intent' => INTENT,
        'amount' => 3_100_000,
        'currency' => 'huf',
        'status' => 'lost',
        'balance_transactions' => [
            // A vita maga HUF, a díj-tétel EUR — a díj a sajátjában könyvel,
            // FX nélkül.
            ['amount' => -3_100_000, 'created' => 1_775_037_660, 'fee' => 1_000, 'currency' => 'eur'],
        ],
    ])]);

    $this->processor->process(
        webhook_stored_dispute_event('charge.dispute.funds_withdrawn', 'dp_eur_fee_probe', INTENT)
    );

    $disputeId = (string) DB::table('disputes')->where('gateway_reference', 'dp_eur_fee_probe')->value('id');
    $events = DB::table('outbox_events')->where('name', 'dispute.fee_charged')->get();

    expect($paymentId)->not->toBeNull()
        ->and($events)->toHaveCount(1);

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $events[0]->payload, true, flags: JSON_THROW_ON_ERROR);

    expect($payload)->toMatchArray([
        'dispute_id' => $disputeId,
        'fee_minor' => 1_000,
        'currency' => 'EUR',
    ]);
});
