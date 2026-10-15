<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Application\ProcessGatewayEvent;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 12.5 — a packet, ami a legtöbb éles hibát előzi meg.
 *
 * Négy szabály, mindegyikre teszt: aláírás nélkül semmi nem tárolódik; a
 * válasz azonnal megy, feldolgozás nélkül; ugyanaz az esemény kétszer egy sor;
 * és a payload SOHA nem adatforrás — a feldolgozó visszakérdez.
 */
beforeEach(function () {
    // A Stripe adapter kell hozzá: a Null driver — helyesen — minden webhookot
    // elutasít, mert nincs aláírás-sémája, és a „hitelesített" válasz tőle azt
    // tanítaná a rendszernek, hogy aláíratlan payloadban bízzon.
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');
    Carbon::setTestNow(Carbon::parse('2026-09-16T12:00:00Z'));

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
});

afterEach(fn () => Carbon::setTestNow());

function webhook_event_payload(array $overrides = []): string
{
    return (string) json_encode($overrides + [
        'id' => 'evt_probe',
        'type' => 'payment_intent.succeeded',
        'created' => Carbon::now()->getTimestamp(),
        'data' => ['object' => ['id' => 'pi_probe', 'object' => 'payment_intent']],
    ]);
}

function webhook_signature_header(string $payload, ?int $timestamp = null): string
{
    $timestamp ??= Carbon::now()->getTimestamp();

    return 't='.$timestamp.',v1='
        .hash_hmac('sha256', $timestamp.'.'.$payload, 'ventpay-test-webhook-signing-value');
}

function post_stripe_webhook(string $payload, ?string $signature = null)
{
    $headers = ['CONTENT_TYPE' => 'application/json'];

    if ($signature !== null) {
        $headers['HTTP_STRIPE_SIGNATURE'] = $signature;
    }

    return test()->call('POST', '/webhooks/stripe', [], [], [], $headers, $payload);
}

function stored_webhook_events()
{
    return DB::table('gateway_events');
}

it('az érvénytelen aláírásra 400, és SEMMI nem tárolódik', function () {
    $payload = webhook_event_payload();

    post_stripe_webhook($payload, 't='.Carbon::now()->getTimestamp().',v1='.str_repeat('a', 64))
        ->assertStatus(400);

    expect(stored_webhook_events()->count())->toBe(0);
});

it('aláírás nélkül sem tárol', function () {
    post_stripe_webhook(webhook_event_payload())->assertStatus(400);

    expect(stored_webhook_events()->count())->toBe(0);
});

it('a 300 másodpercnél régebbi kérést elutasítja — újrajátszás-védelem', function () {
    $payload = webhook_event_payload();

    post_stripe_webhook($payload, webhook_signature_header($payload, Carbon::now()->getTimestamp() - 301))
        ->assertStatus(400);

    expect(stored_webhook_events()->count())->toBe(0);
});

it('az érvényes eseményt NYERSEN tárolja, és 200-zal válaszol — feldolgozás nélkül', function () {
    Queue::fake();

    $payload = webhook_event_payload();

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertOk();

    /** @var object{payload: string, type: string} $row */
    $row = stored_webhook_events()->first();

    // Bitre az, ami érkezett: az aláírás EZEKRE a bájtokra szól, és egy
    // újraszerializált másolat már nem ellenőrizhető.
    expect($row->payload)->toBe($payload)
        ->and($row->type)->toBe('payment_intent.succeeded')
        // A feldolgozás nem a kérésben történik: a munkaállapot függőben áll,
        // és a sor a queue-n vár.
        ->and(DB::table('gateway_event_processing')->value('state'))->toBe('pending');

    Queue::assertPushed(ProcessGatewayEvent::class);
});

it('ugyanaz az esemény kétszer: 200, de egy sor és egy feldolgozás', function () {
    Queue::fake();

    $payload = webhook_event_payload();
    $signature = webhook_signature_header($payload);

    post_stripe_webhook($payload, $signature)->assertOk();
    post_stripe_webhook($payload, $signature)->assertOk();

    expect(stored_webhook_events()->count())->toBe(1);

    Queue::assertPushed(ProcessGatewayEvent::class, 1);
});

it('az objektum-hivatkozást kiemeli — de csak azért, hogy legyen MIRE visszakérdezni', function () {
    Queue::fake();

    $payload = webhook_event_payload();

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertOk();

    expect(stored_webhook_events()->value('object_reference'))->toBe('pi_probe');
});

it('a feldolgozás a saját során megy, nem a közösön', function () {
    Queue::fake();

    $payload = webhook_event_payload();

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertOk();

    Queue::assertPushed(
        ProcessGatewayEvent::class,
        fn (ProcessGatewayEvent $job): bool => $job->queue === ProcessGatewayEvent::QUEUE
    );
});

it('a nyers esemény append-only — a jog védi, nem az alkalmazáslogika', function () {
    // A payload teljes értéke az, hogy szó szerint a szolgáltató üzenete. Egy
    // UPDATE jog pont azt a jogot adná meg, amivel ez átírható — ezért van a
    // munkaállapot külön táblában.
    foreach (['update', 'delete', 'truncate'] as $privilege) {
        /** @var object{granted: bool} $result */
        $result = DB::selectOne(
            'select has_table_privilege(?, ?, ?) as granted',
            [config('ventpay.tenancy.app_role'), 'gateway_events', $privilege]
        );

        expect($result->granted)->toBeFalse("gateway_events: {$privilege} jog van");
    }
});

it('a nyers eseményt a tulajdonos sem írja át futás közben', function () {
    Queue::fake();

    $payload = webhook_event_payload();

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertOk();

    expect(fn () => DB::update("update gateway_events set payload = '{}'"))
        ->toThrow(QueryException::class);
});

it('a munkaállapot a nyers esemény mellett áll, és függőben indul', function () {
    Queue::fake();

    $payload = webhook_event_payload();

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertOk();

    /** @var object{state: string, attempts: int, resolved_tenant_id: ?string} $work */
    $work = DB::table('gateway_event_processing')->first();

    expect($work->state)->toBe('pending')
        ->and((int) $work->attempts)->toBe(0)
        // A bérlő még nincs meg: a webhook nem mondta meg, és nem is mondhatta.
        ->and($work->resolved_tenant_id)->toBeNull();
});

it('a végpont feldolgozás nélkül válaszol — és ezt méri is', function () {
    Queue::fake();

    $payload = webhook_event_payload();
    $signature = webhook_signature_header($payload);

    $started = hrtime(true);
    post_stripe_webhook($payload, $signature)->assertOk();
    $elapsedMs = (hrtime(true) - $started) / 1_000_000;

    // A fázisterv 100 ms-ot mond. Egy CI-futtató gép nem stabil órajel, ezért
    // ez a szám nem teljesítmény-állítás: azt fogja meg, ha valaki a
    // feldolgozást visszateszi a kérésbe — az egy visszakérdezés a
    // szolgáltatóhoz, ami nagyságrendekkel van a küszöb fölött.
    expect($elapsedMs)->toBeLessThan(100.0);

    // És a mérés melletti bizonyíték: a munka a soron van, nem itt.
    expect(DB::table('gateway_event_processing')->value('state'))->toBe('pending');

    Queue::assertPushed(ProcessGatewayEvent::class);
});

it('a szolgáltatóhoz egyetlen hívás sem megy a kérés alatt', function () {
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake();

    $payload = webhook_event_payload();

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertOk();

    // Ez a negyedik tiltás másik fele: a kérés alatt nem kérdezünk vissza,
    // mert akkor a szolgáltató lassúsága a mi válaszidőnk lenne.
    expect(Http::recorded())->toHaveCount(0);
});

it('kikapcsolt adapternél 503, és a szolgáltató később újra próbálhat', function () {
    // Nem a kérés rossz — mi nem állunk készen. Egy 400 azt mondaná a
    // szolgáltatónak, hogy ne is próbálja többet.
    // Kapcsoló nélkül, és test kulcs nélkül: teszt módban sem épülhet adapter.
    config()->set('ventpay.live.payments', false);
    config()->set('ventpay.payments.stripe.secret', '');

    $payload = webhook_event_payload();

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertStatus(503);

    expect(stored_webhook_events()->count())->toBe(0);
});

it('nem létező szolgáltatóra nincs végpont', function () {
    // Zárt lista: egy ismeretlen név nem juthat el a gyárig, ahol egy
    // hibaüzenetből kiderülne, milyen adaptereink vannak.
    test()->call('POST', '/webhooks/kitalalt', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], '{}')->assertNotFound();
});

it('aláírt, de olvashatatlan törzsre 400 — és nem tárol félig értett eseményt', function () {
    // Az aláírás stimmel, tehát nem hamisítvány: a mi értelmezésünk és a
    // szolgáltató üzenete tér el. Riasztás igen, tárolás nem — nincs mihez
    // kötni, és a feldolgozó sem tudna mit kezdeni vele.
    $payload = (string) json_encode(['id' => 'evt_csonka', 'type' => 'payment_intent.succeeded']);

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertStatus(400);

    expect(stored_webhook_events()->count())->toBe(0);
});

it('üres holtlevélre a parancs nem csinál semmit, és ezt ki is mondja', function () {
    $this->artisan('ventpay:replay-gateway-events')
        ->expectsOutputToContain('No gateway event is waiting in the dead letter.')
        ->assertSuccessful();
});

it('a semmit sem megnevező eseményt holtlevélbe teszi, nem dolgozza fel', function () {
    $stored = app(GatewayEvents::class)->record(
        'stripe',
        new GatewayEvent('evt_ures', 'payment_intent.succeeded', '', '2026-09-16T12:00:00+00:00'),
        '{"id":"evt_ures"}',
        livemode: false,
    );

    expect($stored?->objectReference)->toBeNull();

    app(GatewayEventProcessor::class)->process((string) $stored?->id);

    /** @var object{state: string, last_error: string} $work */
    $work = DB::table('gateway_event_processing')->where('gateway_event_id', $stored?->id)->first();

    expect($work->state)->toBe('failed')
        ->and($work->last_error)->toContain('names no object');
});

it('a tárolt törzs már szűrt, és a lenyomat arról szól, ami érkezett', function () {
    Queue::fake();

    $payload = (string) json_encode([
        'id' => 'evt_kartyas',
        'type' => 'payment_intent.payment_failed',
        'created' => Carbon::now()->getTimestamp(),
        'data' => ['object' => [
            'id' => 'pi_kartyas',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
            'last_payment_error' => ['payment_method' => ['card' => [
                'brand' => 'visa', 'last4' => '4242', 'exp_month' => 11, 'exp_year' => 2031,
            ]]],
        ]],
    ]);

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertOk();

    /** @var object{payload: string, payload_digest: string} $row */
    $row = stored_webhook_events()->first();

    // A 2. tiltás egy olyan táblán, aminek nincs DELETE joga: ha bekerül, soha
    // nem jön ki.
    expect($row->payload)->not->toContain('exp_month')
        ->and($row->payload)->not->toContain('2031')
        // És ami érkezett, az bizonyítható marad anélkül, hogy megtartanánk.
        ->and($row->payload_digest)->toBe(hash('sha256', $payload));
});

it('a túl nagy törzsre 413, és HMAC-ot sem számolunk rá', function () {
    // Explicit korlát nélkül a plafon a PHP `post_max_size`-a, ami üres
    // törzset ad — tehát egy jogos, nagy esemény HAMIS ALÁÍRÁSKÉNT naplózódna.
    $payload = (string) json_encode([
        'id' => 'evt_nagy',
        'type' => 'payment_intent.succeeded',
        'created' => Carbon::now()->getTimestamp(),
        'data' => ['object' => ['id' => 'pi_nagy', 'toltelek' => str_repeat('a', 1_100_000)]],
    ]);

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertStatus(413);

    expect(stored_webhook_events()->count())->toBe(0);
});

it('az oszlopnál hosszabb azonosítóra 400, nem 500', function () {
    // Egy 22001 a szolgáltató felé 500, amit újrapróbál, majd letiltja a
    // végpontot. Egy eseményt elveszíteni olcsóbb, mint a csatornát.
    $payload = (string) json_encode([
        'id' => 'evt_hosszu',
        'type' => str_repeat('a', 300),
        'created' => Carbon::now()->getTimestamp(),
        'data' => ['object' => ['id' => 'pi_hosszu']],
    ]);

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertStatus(400);

    expect(stored_webhook_events()->count())->toBe(0);
});

it('a beállított drivertől eltérő szolgáltatóra nem indul feldolgozás', function () {
    // Egy bennmaradt STRIPE_WEBHOOK_SECRET mellett egy null driveren álló
    // telepítés különben valódi eseményeket kezdene feldolgozni.
    config()->set('ventpay.payments.driver', 'null');

    $payload = webhook_event_payload();

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertStatus(503);

    expect(stored_webhook_events()->count())->toBe(0);
});

it('az app role akkor sem törölheti, ha a megőrzési idő letelt', function () {
    Queue::fake();

    $payload = webhook_event_payload();
    post_stripe_webhook($payload, webhook_signature_header($payload))->assertOk();

    // A takarítás a tulajdonos kapcsolatán fut. DELETE jogot adni ide azért
    // nem lehet, mert azzal a kérés útvonala is megkapná — és egy append-only
    // tábla, amit a kérés útvonala kiüríthet, nem append-only.
    expect(fn () => DB::delete('delete from gateway_events'))->toThrow(QueryException::class);
});

/*
 * U2b-2 (ADR 0004 §7): egy esemény világa annak a végpont-titoknak a világa,
 * amelyik az aláírást igazolta — soha nem a payload `livemode` mezője. Ha a
 * payload ellentmond a titoknak, az esemény elutasítva, nem csendben feldolgozva.
 */
function live_webhook_signature_header(string $payload): string
{
    $timestamp = Carbon::now()->getTimestamp();

    return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'ventpay-live-webhook-signing-value');
}

it('a teszt titokkal igazolt esemény a teszt világé', function () {
    Queue::fake();
    $payload = webhook_event_payload(['id' => 'evt_test_world', 'livemode' => false]);

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertOk();

    expect((bool) stored_webhook_events()->where('external_event_id', 'evt_test_world')->value('livemode'))->toBeFalse();
});

it('az éles titokkal igazolt esemény az éles világé', function () {
    Queue::fake();
    config()->set('ventpay.payments.stripe.live_webhook_secret', 'ventpay-live-webhook-signing-value');
    $payload = webhook_event_payload(['id' => 'evt_live_world', 'livemode' => true]);

    post_stripe_webhook($payload, live_webhook_signature_header($payload))->assertOk();

    expect((bool) stored_webhook_events()->where('external_event_id', 'evt_live_world')->value('livemode'))->toBeTrue();
});

it('kikapcsolt PAYMENTS_LIVE mellett az éles esemény TÁROLÓDIK, de nem dolgozódik fel (#136 b)', function () {
    // Tulajdonosi döntés (2026-10-15, HUMAN-QUEUE #136 (b)): ha a kapcsoló
    // élesítés után visszabillen, az éles végpont eseményei (visszatérítés,
    // vita) nem vesznek el a Stripe háromnapos újrapróbálása után — az éles
    // titok igazol, az esemény tárolódik, és csak bekapcsolt kapcsolónál
    // indul a feldolgozás.
    Queue::fake();
    config()->set('ventpay.live.payments', false);
    config()->set('ventpay.payments.stripe.live_webhook_secret', 'ventpay-live-webhook-signing-value');
    $payload = webhook_event_payload(['id' => 'evt_live_off', 'livemode' => true]);

    post_stripe_webhook($payload, live_webhook_signature_header($payload))->assertOk();

    $row = stored_webhook_events()->where('external_event_id', 'evt_live_off')->first();

    expect((bool) $row->livemode)->toBeTrue()
        ->and(DB::table('gateway_event_processing')->where('gateway_event_id', $row->id)->value('state'))->toBe('pending');
    Queue::assertNotPushed(ProcessGatewayEvent::class);
});

it('kikapcsolt PAYMENTS_LIVE mellett a TESZT esemény feldolgozása változatlanul indul', function () {
    Queue::fake();
    config()->set('ventpay.live.payments', false);
    config()->set('ventpay.payments.stripe.live_webhook_secret', 'ventpay-live-webhook-signing-value');
    $payload = webhook_event_payload(['id' => 'evt_test_off', 'livemode' => false]);

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertOk();

    Queue::assertPushed(ProcessGatewayEvent::class, 1);
});

it('a várakozó éles eseményt a feldolgozó sem érinti kikapcsolt kapcsolónál, és a parancs bekapcsolva sorba állítja', function () {
    Queue::fake();
    config()->set('ventpay.live.payments', false);
    config()->set('ventpay.payments.stripe.live_webhook_secret', 'ventpay-live-webhook-signing-value');
    $payload = webhook_event_payload(['id' => 'evt_held', 'livemode' => true]);
    post_stripe_webhook($payload, live_webhook_signature_header($payload))->assertOk();
    $id = (string) stored_webhook_events()->where('external_event_id', 'evt_held')->value('id');

    // A második védvonal: egy kézzel sorba tett feladat sem dolgozza fel.
    app(GatewayEventProcessor::class)->process($id);
    expect(DB::table('gateway_event_processing')->where('gateway_event_id', $id)->value('state'))->toBe('pending');

    // Kikapcsolva a parancs semmit nem tesz.
    $this->artisan('ventpay:process-held-live-events')->assertSuccessful();
    Queue::assertNotPushed(ProcessGatewayEvent::class);

    // Bekapcsolva sorba állítja — egy óránál régebbi, soha nem próbált
    // eseményt (a normál sorban várót nem küldi újra).
    config()->set('ventpay.live.payments', true);
    Carbon::setTestNow(Carbon::now()->addHours(2));
    $this->artisan('ventpay:process-held-live-events')->assertSuccessful();
    Queue::assertPushed(ProcessGatewayEvent::class, fn (ProcessGatewayEvent $job): bool => $job->gatewayEventId === $id);
});

it('a titoknak ellentmondó livemode elutasítva és riasztva, nem tárolva', function () {
    Log::spy();
    $payload = webhook_event_payload(['id' => 'evt_mismatch', 'livemode' => true]);

    post_stripe_webhook($payload, webhook_signature_header($payload))->assertStatus(400);

    expect(stored_webhook_events()->where('external_event_id', 'evt_mismatch')->exists())->toBeFalse();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'contradicts the world'))->once();
});

it('a várakoztatott éles VITA-esemény hangosan naplóz — a válaszhatáridő fut (#136 b)', function () {
    Queue::fake();
    Log::spy();
    config()->set('ventpay.live.payments', false);
    config()->set('ventpay.payments.stripe.live_webhook_secret', 'ventpay-live-webhook-signing-value');
    $payload = webhook_event_payload(['id' => 'evt_live_dispute', 'type' => 'charge.dispute.created', 'livemode' => true]);

    post_stripe_webhook($payload, live_webhook_signature_header($payload))->assertOk();

    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'response deadline is running'))->once();
});

it('a frissen, normál úton sorba tett éles esemény NEM kerül újra sorba a paranccsal', function () {
    Queue::fake();
    config()->set('ventpay.payments.stripe.live_webhook_secret', 'ventpay-live-webhook-signing-value');
    $payload = webhook_event_payload(['id' => 'evt_live_on', 'livemode' => true]);
    post_stripe_webhook($payload, live_webhook_signature_header($payload))->assertOk();

    $this->artisan('ventpay:process-held-live-events')->assertSuccessful();

    Queue::assertPushed(ProcessGatewayEvent::class, 1);
});
