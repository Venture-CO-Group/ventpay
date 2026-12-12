<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Application\DeliverWebhook;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookDeadLetter;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use App\Modules\Webhooks\Domain\Contracts\WebhookSender;
use App\Modules\Webhooks\Domain\EndpointSecret;
use App\Modules\Webhooks\Domain\PublishedPayload;
use App\Modules\Webhooks\Domain\WebhookSignature;
use App\Modules\Webhooks\Infrastructure\HttpWebhookSender;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\AllowsAnyOutboundAddress;
use Tests\Doubles\RefusesEveryOutboundAddress;

uses(RefreshesSchema::class);

/**
 * Specifikáció 19: a család-appok innen tudják meg, mi történt.
 *
 * A kézbesítés két dolgot ígér, és egyiket sem az, hogy „megérkezik". Azt
 * ígéri, hogy ami megérkezik, az TŐLÜNK jött (HMAC), és hogy amit egyszer
 * elküldtünk, az egyszer kerül pénzbe a fogyasztónál — vagyis a fogadó
 * idempotens lehet, mert minden kézbesítés ugyanazt az esemény-azonosítót
 * viszi.
 */
beforeEach(function () {
    // A sor hamisítva: a `fanOut` az ELSŐ kísérletet azonnal kiadja egy jobra,
    // és szinkron sor mellett az futna le a teszt saját `deliverDue()` hívása
    // helyett — vagyis minden teszt a job útját mérné, a söprésé helyett. A
    // job kiadását külön teszt állítja.
    Queue::fake();
    Http::preventStrayRequests();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    // A címőr készenlétbe helyezve: ezek a tesztek a létráról, az aláírásról
    // és az idempotenciáról szólnak, és egyik sem függhet egy DNS-lekérdezéstől.
    // Magát az őrt a `OutboundAddressTest` méri, literál címeken.
    app()->instance(OutboundAddresses::class, new AllowsAnyOutboundAddress);

    $this->endpoints = app(WebhookEndpoints::class);
    $this->sender = app(WebhookSender::class);
});

afterEach(function () {
    Carbon::setTestNow();

    // A `beforeExecuting` hookról nem lehet leiratkozni; elsütve hagyva többé
    // nem avatkozik be.
    if (isset($this->raceArmed)) {
        $this->raceArmed->fired = true;
    }
});

/**
 * Az outbox uuid-t ad, tehát a teszt is azt adjon — egy „evt-1" alakú
 * azonosító olyan bemenet, amit a valódi út soha nem állít elő.
 */
function outbox_event_id(string $seed): string
{
    // Stabil, hogy a duplikátum-teszt kétszer UGYANAZT az azonosítót adja.
    return sprintf('%08x-0000-4000-8000-%012x', crc32($seed), crc32('ventpay:'.$seed));
}

it('a feliratkozott végpont megkapja az eseményt, ALÁÍRVA', function () {
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', ['subscription_id' => 'abc'], outbox_event_id('evt-1'));
    $this->sender->deliverDue();

    Http::assertSent(function ($request) use ($endpoint): bool {
        $signature = $request->header('X-VentPay-Signature')[0] ?? '';

        expect($signature)->toMatch('/^t=\d+,v1=[a-f0-9]{64}$/');

        // Az aláírás a TIMESTAMPOT ÉS a törzset fedi. Csak a törzset aláírva
        // egy elkapott kérés örökre újrajátszható lenne.
        [$t, $v1] = explode(',', $signature);
        $timestamp = substr($t, 2);
        $expected = hash_hmac(
            'sha256',
            $timestamp.'.'.$request->body(),
            app(EndpointSecret::class)->for($endpoint->id, 1),
        );

        return hash_equals($expected, substr($v1, 3));
    });

    expect(DB::table('webhook_deliveries')->where('status', 'delivered')->count())->toBe(1);
});

it('a fel NEM iratkozott eseményt nem küldi el', function () {
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('payment.succeeded', ['payment_id' => 'p1'], outbox_event_id('evt-2'));

    expect(DB::table('webhook_deliveries')->count())->toBe(0);
});

it('UGYANAZ az esemény kétszer EGY kézbesítés marad', function () {
    // A relay legalább-egyszer működik. Két kézbesítési sor azt jelentené,
    // hogy a fogyasztó kétszer kapja meg ugyanazt más azonosítóval, és az
    // idempotenciája nem tudná összekötni őket.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', ['subscription_id' => 'abc'], outbox_event_id('evt-3'));
    $this->sender->fanOut('subscription.changed', ['subscription_id' => 'abc'], outbox_event_id('evt-3'));

    expect(DB::table('webhook_deliveries')->count())->toBe(1);
});

it('a SIKERTELEN kézbesítés a spec létrája szerint próbálkozik újra', function () {
    Http::fake(['https://ventsign.test/*' => Http::response('nope', 500)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('evt-4'));

    $ladder = config('ventpay.outbox.retry_minutes');

    foreach ($ladder as $index => $minutes) {
        $this->sender->deliverDue();

        $row = DB::table('webhook_deliveries')->first();

        expect((int) $row->attempts)->toBe($index + 1)
            ->and($row->status)->toBe('pending')
            ->and(Carbon::parse($row->next_attempt_at)->toIso8601String())
            ->toBe(Carbon::now()->addMinutes($minutes)->toIso8601String());

        Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
    }

    // A létra végén holtlevél — nem végtelen próbálkozás.
    $this->sender->deliverDue();

    $row = DB::table('webhook_deliveries')->first();

    expect($row->status)->toBe('dead_lettered')
        ->and($row->dead_lettered_at)->not->toBeNull()
        ->and((int) $row->response_status)->toBe(500);
});

it('a MÉG NEM esedékes kézbesítést nem próbálja újra', function () {
    Http::fake(['https://ventsign.test/*' => Http::response('nope', 500)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('evt-5'));

    $this->sender->deliverDue();
    $this->sender->deliverDue();

    expect((int) DB::table('webhook_deliveries')->value('attempts'))->toBe(1);
});

it('a válasz TÖRZSÉT csak csonkolva tárolja', function () {
    // Egy válasz törzse egy MÁSIK rendszer payloadja. Egészben eltárolva egy
    // idegen rendszer személyes adata kerül a mi tábláinkba, megőrzési szabály
    // és törlési út nélkül.
    Http::fake(['https://ventsign.test/*' => Http::response(str_repeat('x', 5_000), 500)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('evt-6'));
    $this->sender->deliverDue();

    expect(strlen((string) DB::table('webhook_deliveries')->value('response_snippet')))
        ->toBeLessThanOrEqual(500);
});

it('a KIKAPCSOLT végpontnak nem küld', function () {
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->endpoints->deactivate($endpoint->id);

    $this->sender->fanOut('subscription.changed', [], outbox_event_id('evt-7'));

    expect(DB::table('webhook_deliveries')->count())->toBe(0);
});

it('a KULCSFORGATÁS után MÁS aláírás megy ki', function () {
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $secrets = app(EndpointSecret::class);

    $before = $secrets->for($endpoint->id, 1);

    $this->endpoints->rotateSecret($endpoint->id);

    expect($secrets->for($endpoint->id, 2))->not->toBe($before);

    // És a forgatás CSAK ezt a végpontot érinti.
    $other = $this->endpoints->register('https://ventstudio.test/hooks', ['subscription.changed']);

    expect($secrets->for($other->id, 1))->not->toBe($secrets->for($endpoint->id, 1));
});

it('MÁSIK bérlő eseménye csak a SAJÁT végpontjára megy', function () {
    // A korábbi alak alfa kontextusában állította, hogy nulla sor van — ez
    // viszont az RLS SELECT-szűrőjét méri, nem a fan-outot: a `record()`
    // mindig az AKTUÁLIS bérlő azonosítóját írja a sorba, tehát az a nulla
    // akkor is kijön, ha a `listeningFor()` idegen bérlő végpontját adná
    // vissza. Most bétában állítunk, és azt is, hova ment a HTTP.
    Http::fake(['https://*' => Http::response('', 200)]);

    $alpha = $this->endpoints->register('https://alpha.test/hooks', ['subscription.changed']);

    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    $betaEndpoint = $this->context->runFor($beta->id, function (): string {
        $endpoint = app(WebhookEndpoints::class)->register('https://beta.test/hooks', ['subscription.changed']);
        app(WebhookSender::class)->fanOut('subscription.changed', [], outbox_event_id('evt-8'));
        app(WebhookSender::class)->deliverDue();

        return $endpoint->id;
    }, Mode::Test);

    // Bétában PONTOSAN egy sor, és BÉTA végpontjára mutat.
    $this->context->runFor($beta->id, function () use ($betaEndpoint): void {
        $rows = DB::table('webhook_deliveries')->get();

        expect($rows)->toHaveCount(1)
            ->and((string) $rows[0]->endpoint_id)->toBe($betaEndpoint);
    }, Mode::Test);

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(DB::table('webhook_deliveries')->count())->toBe(0)
        ->and($alpha->id)->not->toBe($betaEndpoint);

    // És a HTTP sem ment alfához — ezt az RLS-szűrő nem tudja megmondani.
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'alpha.test'));
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'beta.test'));
});

it('a HTTP végpontot elutasítja — csak HTTPS', function () {
    expect(fn () => $this->endpoints->register('http://ventsign.test/hooks', ['subscription.changed']))
        ->toThrow(InvalidArgumentException::class);
});

it('a RELAY eseménye eljut a végpontig, kézzel hívott fanOut nélkül', function () {
    // A többi teszt közvetlenül hívja a `fanOut`-ot. Ez azt méri, ami élesben
    // történik: a relay kiadja az eseményt, és a bekötés viszi tovább. Enélkül
    // a listener hiánya minden tesztet átengedne.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);

    event(new OutboxEvent(
        name: 'subscription.changed',
        payload: ['subscription_id' => 'abc', 'customer_id' => 'cust-1'],
        id: outbox_event_id('relayed'),
        tenantId: $this->tenant->id,
    ));

    expect(DB::table('webhook_deliveries')->count())->toBe(1)
        ->and(DB::table('webhook_deliveries')->value('event_name'))->toBe('subscription.changed');
});

it('a BELSŐ esemény nem hagyja el a rendszert', function () {
    // Az outbox a rendszer saját idegrendszere is: riadókat visz, amikről egy
    // fogyasztó appnak semmi köze tudni. Engedélylistázás nélkül minden belső
    // eseménynév véletlenül a publikus kontraktus része lenne, és az első
    // átnevezés tönkretenne egy integrációt.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['payment.outcome_unknown']);

    event(new OutboxEvent(
        name: 'payment.outcome_unknown',
        payload: ['payment_id' => 'p1'],
        id: outbox_event_id('alarm'),
        tenantId: $this->tenant->id,
    ));

    expect(DB::table('webhook_deliveries')->count())->toBe(0);
});

it('a HOLTLEVÉL újraküldhető, és a létra elölről kezdődik', function () {
    // Egy kapcsolóval vezérelt csonk: a `Http::fake` újrahívása a korábbi
    // szabályt nem cseréli le, és a teszt lényege pont az, hogy ugyanaz a
    // végpont előbb hibázik, aztán javul.
    // Objektumban, mert a nyílfüggvény ÉRTÉK szerint zárja be a változót: egy
    // sima `$healthy` a definíció pillanatában befagyna hamisra.
    $consumer = new stdClass;
    $consumer->healthy = false;

    Http::fake(fn () => $consumer->healthy ? Http::response('', 200) : Http::response('nope', 500));

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('dead'));

    foreach (config('ventpay.outbox.retry_minutes') as $minutes) {
        $this->sender->deliverDue();
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
    }

    $this->sender->deliverDue();

    $deadLetter = app(WebhookDeadLetter::class);
    $pending = $deadLetter->pending();

    expect($pending)->toHaveCount(1)
        ->and($pending[0]['event_name'])->toBe('subscription.changed');

    $deadLetter->resend($pending[0]['id']);

    $row = DB::table('webhook_deliveries')->first();

    // A létra a fogyasztó kiesését mérte, és azt valaki megjavította. A régi
    // számot továbbvive a megjavított végpont EGY próbát kapna, mielőtt megint
    // halottnak nyilvánítjuk.
    expect($row->status)->toBe('pending')
        ->and((int) $row->attempts)->toBe(0)
        ->and($row->dead_lettered_at)->toBeNull();

    // És most már sikerül.
    $consumer->healthy = true;
    $this->sender->deliverDue();

    expect(DB::table('webhook_deliveries')->value('status'))->toBe('delivered')
        ->and((int) DB::table('webhook_deliveries')->value('attempts'))->toBe(1);
});

it('a NEM holtlevelet nem lehet újraküldeni', function () {
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('live'));
    $this->sender->deliverDue();

    $id = (string) DB::table('webhook_deliveries')->value('id');

    // Egy kézbesített sor újraküldése MÁSODIK másolat lenne, egy függőben lévő
    // magától is visszajön. A csendes elnyelés azt hagyná hinni, hogy sikerült.
    expect(fn () => app(WebhookDeadLetter::class)->resend($id))
        ->toThrow(InvalidArgumentException::class);
});

it('a SIKERES kézbesítés nem tárolja a fogyasztó válaszát', function () {
    // Egy siker mellett nincs mit diagnosztizálni, a válasz törzse viszont a
    // fogyasztó adata. Megőrizni olyasmit, ami semmilyen kérdésre nem felel,
    // kitettség a semmiért.
    Http::fake(['https://ventsign.test/*' => Http::response('{"ok":true,"user":"kovacs@example.test"}', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('quiet'));
    $this->sender->deliverDue();

    expect(DB::table('webhook_deliveries')->value('response_snippet'))->toBeNull();
});

it('az ELSŐ kísérlet azonnal kimegy, a saját során', function () {
    // A söprés percenként fut, a spec 22 kézbesítési budgetje 10 s p95. Egy
    // percenkénti söprés ezt semennyire gyors HTTP-hívással sem tudja tartani,
    // tehát az első kísérlet nem várhat rá.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('prompt'));

    Queue::assertPushed(
        DeliverWebhook::class,
        fn (DeliverWebhook $job): bool => $job->tenantId === $this->tenant->id
            && $job->queue === DeliverWebhook::QUEUE,
    );
});

it('ha NINCS feliratkozó, nem ad ki jobot', function () {
    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('payment.succeeded', [], outbox_event_id('nobody'));

    Queue::assertNothingPushed();
});

it('a JOB a saját bérlőjében kézbesít', function () {
    // A job csak azonosítókat visz, és a sorból futva a bérlő nincs bekötve —
    // kötés nélkül az RLS semmit nem látna, és a kézbesítés csendben nem
    // történne meg.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('by-job'));

    $tenantId = $this->tenant->id;
    $this->context->forget();

    app(DeliverWebhook::class, ['tenantId' => $tenantId, 'mode' => Mode::Test])
        ->handle(app(TenantContext::class), $this->sender);

    $this->context->bind($tenantId, Mode::Test);

    expect(DB::table('webhook_deliveries')->value('status'))->toBe('delivered');
});

it('ALÁÍRÓ TITOK nélkül a kézbesítés a LÉTRÁN megy le, nem tűnik el', function () {
    // Egy üres titok melletti HMAC a payload determinisztikus függvénye, amit
    // bárki ki tud számolni: az aláírás jelen lenne és semmit nem jelentene.
    // A korábbi alak csak annyit állított, hogy az `EndpointSecret` dob — hogy
    // a kivétellel mi történik a kézbesítési hurokban, nem nézte meg, és épp
    // ott nyelődött el: örök újrapróbálkozás, nulla holtlevél, nulla riasztás.
    // Ez egy FRISS telepítés alapértelmezett állapota.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('no-secret'));

    config()->set('ventpay.webhooks.signing_secret', '');

    foreach (config('ventpay.webhooks.retry_minutes') as $minutes) {
        $this->sender->deliverDue();
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
    }

    $this->sender->deliverDue();

    $row = DB::table('webhook_deliveries')->first();

    expect($row->status)->toBe('dead_lettered')
        ->and($row->failure)->toBe('unattemptable');

    Http::assertNothingSent();
});

it('és maga a származtatás is hangosan utasít vissza üres titkot', function () {
    config()->set('ventpay.webhooks.signing_secret', '');

    expect(fn () => app(EndpointSecret::class)->for((string) Str::uuid(), 1))
        ->toThrow(RuntimeException::class);
});

it('a FORGATÁS ablakában MINDKÉT kulcs aláírása kimegy', function () {
    // Egyetlen aláírással a forgatás kemény vágás: a fogyasztónak ugyanabban a
    // pillanatban kellene kulcsot váltania, mint nekünk, és ami épp a létrán
    // van, az a holtlevélig bukik. A bejövő ellenőrzőnk pont ezért fogad el
    // többet — a szimmetria eddig pont ott hiányzott, ahol számít.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->endpoints->rotateSecret($endpoint->id);

    $this->sender->fanOut('subscription.changed', [], outbox_event_id('rotated'));
    $this->sender->deliverDue();

    $secrets = app(EndpointSecret::class);

    Http::assertSent(function ($request) use ($endpoint, $secrets): bool {
        $parts = explode(',', $request->header('X-VentPay-Signature')[0]);
        $timestamp = substr($parts[0], 2);

        $offered = array_map(fn (string $part): string => substr($part, 3), array_slice($parts, 1));

        $current = hash_hmac('sha256', $timestamp.'.'.$request->body(), $secrets->for($endpoint->id, 2));
        $previous = hash_hmac('sha256', $timestamp.'.'.$request->body(), $secrets->for($endpoint->id, 1));

        return count($offered) === 2
            && in_array($current, $offered, true)
            && in_array($previous, $offered, true);
    });
});

it('az ablak LEJÁRTA után csak az ÚJ kulcs megy', function () {
    // Egy örökre elfogadott régi kulcs nem forgatás, hanem duplikálás.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->endpoints->rotateSecret($endpoint->id);

    Carbon::setTestNow(Carbon::now()->addHours((int) config('ventpay.webhooks.rotation_overlap_hours') + 1));

    $this->sender->fanOut('subscription.changed', [], outbox_event_id('expired-window'));
    $this->sender->deliverDue();

    Http::assertSent(function ($request): bool {
        $parts = explode(',', $request->header('X-VentPay-Signature')[0]);

        return count($parts) === 2;
    });
});

it('a KIKAPCSOLT végpont sorban álló kézbesítései MEGÁLLNAK', function () {
    // A kikapcsolás az egyetlen vészfék. Ha a sorban álló kézbesítéseket nem
    // állítja meg, egy feltört fogyasztó a létra teljes hosszán — nagyjából
    // harminchat órán át — kap aláírt, valódi payloadokat. A kulcsforgatás sem
    // segít: az aláírás nem titkosítás, a payload attól még megérkezik.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('after-kill'));

    $this->endpoints->deactivate($endpoint->id);
    $this->sender->deliverDue();

    Http::assertNothingSent();

    $row = DB::table('webhook_deliveries')->first();

    expect($row->status)->toBe('dead_lettered')
        ->and($row->failure)->toBe('endpoint_inactive');
});

it('a KAPCSOLATI hiba is lépteti a létrát', function () {
    // Timeout, halott DNS, lejárt tanúsítvány — a fogyasztó-kiesés
    // legtipikusabb formái, és mindegyik KIVÉTELT dob, nem választ ad.
    // Elkapatlanul átugorták a létrát: a kísérletszám nem nőtt, a következő
    // időpont nem mozdult, és a sor ÖRÖKRE esedékes maradt.
    Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('no-connection'));

    foreach (config('ventpay.webhooks.retry_minutes') as $minutes) {
        $this->sender->deliverDue();
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
    }

    $this->sender->deliverDue();

    $row = DB::table('webhook_deliveries')->first();

    expect($row->status)->toBe('dead_lettered')
        ->and($row->failure)->toBe('connection_error')
        ->and((int) $row->attempts)->toBe(count(config('ventpay.webhooks.retry_minutes')) + 1);
});

it('a SZABAD SZÖVEG nem hagyja el a rendszert', function () {
    // Az outbox payloadja NEKÜNK íródott, és egy része az, amit egy ember
    // beírt — a `billing_document.voided` az operátor saját szavait viszi.
    // Publikálva ez egy bizalmi határon átkelő szabad szöveg egy fogyasztó
    // logjaiban, megőrzési szabály nélkül és visszavonhatatlanul.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['billing_document.voided']);

    $this->sender->fanOut('billing_document.voided', [
        'billing_document_id' => 'doc-1',
        'total_minor' => 12_700,
        'currency' => 'EUR',
        'reason' => 'Kovács Péter telefonon kérte, mert a felesége elhunyt',
    ], outbox_event_id('prose'));

    $payload = json_decode((string) DB::table('webhook_deliveries')->value('payload'), true);

    expect($payload['reason'])->toBe(PublishedPayload::REDACTED)
        ->and($payload['total_minor'])->toBe(12_700)
        ->and($payload['billing_document_id'])->toBe('doc-1');
});

it('a cím ellenőrzése a KÉZBESÍTÉSKOR is lefut, nem csak regisztrációkor', function () {
    // A regisztráció azt ellenőrizte, amit a DNS AKKOR mondott. Egy név utólag
    // átállítható 127.0.0.1-re, és a végpont sora nem változik semmit. Ezt a
    // dublé cseréje modellezi: a sor már megvan, a cím időközben tiltottá vált.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('rebound'));

    app()->instance(OutboundAddresses::class, new RefusesEveryOutboundAddress);
    // A küldő szingleton, és a megengedő őrrel épült: el kell felejteni, hogy
    // az újraépítéskor a szigorút kapja.
    app()->forgetInstance(WebhookSender::class);

    app(WebhookSender::class)->deliverDue();

    Http::assertNothingSent();

    expect(DB::table('webhook_deliveries')->value('failure'))->toBe('unattemptable')
        ->and((int) DB::table('webhook_deliveries')->value('attempts'))->toBe(1);
});

it('az ÁTIRÁNYÍTÁST nem követi', function () {
    // A `https` kényszer — a séma-ellenőrzés és a DB CHECK is — csak az ELSŐ
    // ugrásra vonatkozik. Egy 302 `http://169.254.169.254/`-re mindkettőt
    // megkerülné, aláírt payloaddal a kezében.
    Http::fake([
        'https://ventsign.test/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/']),
        '*' => Http::response('titok', 200),
    ]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('redirect'));
    $this->sender->deliverDue();

    // Egyetlen kérés ment ki, és az a 302 nem sikeres válasz: a létrára megy.
    Http::assertSentCount(1);

    $row = DB::table('webhook_deliveries')->first();

    expect($row->status)->toBe('pending')
        ->and((int) $row->response_status)->toBe(302);
});

it('a CLAIM megakadályozza, hogy két söprés kétszer küldje ki', function () {
    // Az azonnali job és a percenkénti söprés UGYANAZT az esedékes sort látja.
    // Claim nélkül mindkettő kiküldi, és mindkettő „első kísérletet" ír — a
    // fogyasztó két másolatot kap, a létra pedig két kiesést egynek számol.
    //
    // Egymás utáni hívással ez nem mérhető: a második söprés már a megmozdult
    // sort látja. A verseny az, amikor a MÁSODIK a SELECT-je után, de az ELSŐ
    // claimje előtt fut le — ezt egy beavatkozás modellezi, közvetlenül a
    // claim UPDATE-je előtt.
    // A versenytárs kísérlete BUKIK, tehát a sor `pending` marad. Ez a
    // lényeg: sikeres kézbesítésnél a státusz-feltétel önmagában is kizárná a
    // másodikat, és a teszt a kísérletszám-feltételről semmit nem mondana.
    Http::fake(['https://ventsign.test/*' => Http::response('nope', 500)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('two-sweeps'));

    $armed = new stdClass;
    $armed->fired = false;
    $this->raceArmed = $armed;

    DB::beforeExecuting(function (string $query) use ($armed): void {
        if ($armed->fired || ! str_contains($query, 'update "webhook_deliveries"')) {
            return;
        }

        $armed->fired = true;

        // A versenytárs söprés: ugyanazt a sort látja esedékesnek, claimel és
        // kiküldi — MIELŐTT a mi claimünk megtörténne.
        app(WebhookSender::class)->deliverDue();
    });

    $this->sender->deliverDue();

    // Egyetlen kérés ment ki: a vesztes claim nulla sort érintett, és kihagyta.
    Http::assertSentCount(1);

    expect((int) DB::table('webhook_deliveries')->value('attempts'))->toBe(1)
        ->and(DB::table('webhook_deliveries')->value('status'))->toBe('pending');
});

it('a LEASE alatt egy párhuzamos söprés nem viszi el a sort', function () {
    // A claim korábban csak a számlálót léptette: a sor a HTTP-hívás teljes
    // idejére `pending` maradt múltbeli esedékességgel, tehát egy másodperccel
    // később induló söprés elvitte és MÁSODSZOR is kiküldte.
    Http::fake(['https://ventsign.test/*' => Http::response('nope', 500)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('lease'));

    $this->sender->deliverDue();

    // A hiba a létra első fokára tette; de ha a kísérlet félbeszakadt volna, a
    // lease akkor is a jövőben tartaná az esedékességet.
    $next = Carbon::parse((string) DB::table('webhook_deliveries')->value('next_attempt_at'));

    expect($next->isAfter(Carbon::now()))->toBeTrue();
});

it('a SZIVÁRGÁS miatti forgatás AZONNAL vág, átfedés nélkül', function () {
    // Az aláírás az egyetlen, ami a fogyasztónak megmondja, hogy tőlünk jött —
    // egy kiszivárgott kulcs tehát esemény-hamisítási képesség. A tervezett
    // csere ablaka az incidens UTÁN már a támadóé.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->endpoints->rotateSecret($endpoint->id, overlap: false);

    $this->sender->fanOut('subscription.changed', [], outbox_event_id('leaked'));
    $this->sender->deliverDue();

    Http::assertSent(function ($request): bool {
        // Egyetlen aláírás megy ki, a régi kulcsé nem.
        return count(explode(',', $request->header('X-VentPay-Signature')[0])) === 2;
    });
});

it('a customer_ref a VEZETÉKEN is megjelenik, aláírva', function () {
    // M6 family-integration: a fogyasztó app a MI `customer_id`-nkat nem
    // ismeri, csak a saját hivatkozását — ez a mező azért megy ki, hogy a
    // `subscription.changed`-ből tudja, melyik saját bérlőjét frissítse.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventcookie:tenant_42',
        'from' => 'active',
        'to' => 'past_due',
        'reason' => 'payment failed',
    ], outbox_event_id('customer-ref'));
    $this->sender->deliverDue();

    Http::assertSent(function ($request) use ($endpoint): bool {
        $signature = $request->header('X-VentPay-Signature')[0] ?? '';
        [$t, $v1] = explode(',', $signature);
        $timestamp = substr($t, 2);
        $expected = hash_hmac(
            'sha256',
            $timestamp.'.'.$request->body(),
            app(EndpointSecret::class)->for($endpoint->id, 1),
        );

        $body = json_decode($request->body(), true);

        return hash_equals($expected, substr($v1, 3))
            && $body['customer_ref'] === 'ventcookie:tenant_42';
    });
});

it('a customer_ref híján a RÉGI outbox-esemény is kézbesíthető marad — visszafelé kompatibilis', function () {
    // Egy régebbi `subscription.changed` sor a bevezetés előtti alakot
    // hordozza: nincs `customer_ref` a payloadjában. A `PublishedPayload`
    // engedélyező listája ezt a mezőt is felveszi, de egy HIÁNYZÓ kulcsot nem
    // talál ki — a kézbesítés attól még sikeres, csak a mező marad el.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-old',
        'customer_id' => 'cust-old',
        'from' => 'active',
        'to' => 'past_due',
        'reason' => 'payment failed',
    ], outbox_event_id('pre-existing'));
    $this->sender->deliverDue();

    expect(DB::table('webhook_deliveries')->where('status', 'delivered')->count())->toBe(1);

    $payload = json_decode((string) DB::table('webhook_deliveries')->value('payload'), true);

    expect($payload)->not->toHaveKey('customer_ref')
        ->and($payload['subscription_id'])->toBe('sub-old');
});

it('a BEHAJTÁSI események eljutnak a fogyasztóhoz', function () {
    // Kibocsátva az M4.2 óta, fogyasztó nélkül. Nélkülük a vevő a szolgáltatás
    // megszűnésekor értesül először arról, hogy a fizetése elakadt.
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventsign.test/hooks', ['dunning.started']);

    event(new OutboxEvent(
        name: 'dunning.started',
        payload: ['dunning_process_id' => 'd1', 'customer_id' => 'c1', 'failure_code' => 'card_declined'],
        id: outbox_event_id('dunning'),
        tenantId: $this->tenant->id,
    ));

    expect(DB::table('webhook_deliveries')->where('event_name', 'dunning.started')->count())->toBe(1);
});

it('a KIKAPCSOLT végpont holtlevelét nem lehet visszaküldeni', function () {
    // Visszatéve azonnal `endpoint_inactive`-ra menne, közben elégetne egy
    // fokot — az operátor meg azt látná, hogy sikerült.
    Http::fake(['https://ventsign.test/*' => Http::response('nope', 500)]);

    $endpoint = $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', [], outbox_event_id('off-resend'));

    foreach (config('ventpay.webhooks.retry_minutes') as $minutes) {
        $this->sender->deliverDue();
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
    }

    $this->sender->deliverDue();

    $this->endpoints->deactivate($endpoint->id);

    $deadLetter = app(WebhookDeadLetter::class);
    $id = (string) DB::table('webhook_deliveries')->value('id');

    expect(fn () => $deadLetter->resend($id))->toThrow(InvalidArgumentException::class);
});

/**
 * Security review, PR #96: a `customer_ref` szűrő által holtlevélre tett sor
 * ugyanúgy nem küldhető vissza, mint a kikapcsolt végponté — egy visszaküldés
 * azt jelentené, hogy egy olyan hivatkozás megy ki, amit a végpont már nem
 * vállal magáénak.
 */
it('a customer_ref_prefix_mismatch miatt holtlevélre került sor nem küldhető újra', function () {
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventsign:tenant_1',
    ], outbox_event_id('resend-prefix-mismatch'));

    $this->endpoints->setCustomerRefPrefix($endpoint->id, 'ventcookie', 'ops-anna');

    $this->sender->deliverDue();

    $id = (string) DB::table('webhook_deliveries')->value('id');

    expect(DB::table('webhook_deliveries')->where('id', $id)->value('failure'))->toBe('customer_ref_prefix_mismatch');

    expect(fn () => app(WebhookDeadLetter::class)->resend($id))->toThrow(InvalidArgumentException::class);
});

it('a customer_forgotten miatt holtlevélre került sor nem küldhető újra', function () {
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventcookie:tenant_1',
    ], outbox_event_id('resend-forgotten'));

    DB::table('webhook_deliveries')->update([
        'payload' => DB::raw('payload || \'{"customer_ref":"[forgotten]"}\'::jsonb'),
    ]);

    $this->sender->deliverDue();

    $id = (string) DB::table('webhook_deliveries')->value('id');

    expect(DB::table('webhook_deliveries')->where('id', $id)->value('failure'))->toBe('customer_forgotten');

    expect(fn () => app(WebhookDeadLetter::class)->resend($id))->toThrow(InvalidArgumentException::class);
});

it('egy KÉZZEL pendingre állított, prefix-mismatch miatt holtlevélre került sor a kézbesítéskor is megáll — a MÁSODIK véderő', function () {
    // A `resend()` tiltása az ELSŐ véderő — ez azt méri, mi van, ha valaki
    // megkerüli (egy kézi SQL, vagy egy jövőbeli hívási út, ami nem ezen a
    // metóduson megy keresztül): a sort közvetlenül állítjuk vissza
    // `pending`-re, a `WebhookDeadLetter::resend()` érintése nélkül.
    // `HttpWebhookSender::attempt()` saját maga is újraellenőriz, és ez a
    // sor attól még nem megy ki.
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventsign:tenant_1',
    ], outbox_event_id('bypassed-resend'));

    $this->endpoints->setCustomerRefPrefix($endpoint->id, 'ventcookie', 'ops-anna');

    $this->sender->deliverDue();

    expect(DB::table('webhook_deliveries')->value('failure'))->toBe('customer_ref_prefix_mismatch');

    DB::table('webhook_deliveries')->update([
        'status' => 'pending',
        'attempts' => 0,
        'next_attempt_at' => now(),
        'dead_lettered_at' => null,
        'failure' => null,
    ]);

    $this->sender->deliverDue();

    Http::assertNothingSent();

    $row = DB::table('webhook_deliveries')->first();

    expect($row->status)->toBe('dead_lettered')
        ->and($row->failure)->toBe('customer_ref_prefix_mismatch');
});

it('a KÉZBESÍTHETETLEN sor egy söprést sem állít meg', function () {
    // Egy végpont baja nem lehet mindenkié: enélkül az első törött
    // tanúsítványú fogyasztó megállítja a söprést, és minden mögötte lévő
    // bérlő vár, amíg valaki észreveszi.
    Http::fake(['https://*' => Http::response('', 200)]);

    $first = $this->endpoints->register('https://elso.test/hooks', ['subscription.changed']);
    $this->endpoints->register('https://masodik.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [], outbox_event_id('two-endpoints'));

    // Az elsőt kikapcsoljuk: annak a kézbesítése megáll, a másiké nem.
    $this->endpoints->deactivate($first->id);

    $delivered = $this->sender->deliverDue();

    expect($delivered)->toBe(1)
        ->and(DB::table('webhook_deliveries')->where('status', 'delivered')->count())->toBe(1)
        ->and(DB::table('webhook_deliveries')->where('failure', 'endpoint_inactive')->count())->toBe(1);
});

/**
 * HUMAN-QUEUE #101 (tulajdonosi döntés, 2026-10-01): végpontonkénti
 * `customer_ref`-előtag szűrő, hogy a ventCookie végpontja ne lássa a
 * ventSign bérlő-leképezését, és fordítva (PR #95 review).
 *
 * `null` előtag = a mai viselkedés, változatlanul: mindent megkap. Ez a
 * visszafelé kompatibilitás — egy meglévő végpont, amin senki nem állított
 * be semmit, nem veszít el forgalmat a migráció lefutásától.
 */
it('az előtag NÉLKÜLI végpont mindent megkap, változatlanul — visszafelé kompatibilis', function () {
    Http::fake(['https://ventstudio.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventstudio.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventcookie:tenant_42',
    ], outbox_event_id('no-prefix-gets-all'));

    expect(DB::table('webhook_deliveries')->count())->toBe(1);
});

it('a SAJÁT előtagú customer_ref eljut az előtaggal regisztrált végpontig', function () {
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventcookie:tenant_42',
    ], outbox_event_id('own-prefix'));
    $this->sender->deliverDue();

    expect(DB::table('webhook_deliveries')->where('status', 'delivered')->count())->toBe(1);
    Http::assertSentCount(1);
});

it('a MÁSIK app előtagú customer_ref NEM jut el az előtaggal regisztrált végpontig', function () {
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventsign:tenant_1',
    ], outbox_event_id('other-prefix'));

    expect(DB::table('webhook_deliveries')->count())->toBe(0);
    Http::assertNothingSent();
});

/**
 * Connect V3b (ADR 0012 13.): the prefix filter covers `merchant_ref` too — an
 * app sees only its own merchants' `merchant.updated`, which carries no
 * `customer_ref` at all.
 */
it('a merchant_ref is az előtag-szűrő alá esik: saját merchant átmegy, másé és a hiányzó nem', function () {
    Http::fake(['https://vemoa.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://vemoa.test/hooks', ['merchant.updated'], customerRefPrefix: 'vemoa');

    $event = fn (?string $ref) => ['merchant_id' => 'm-1', 'status' => 'active', 'charges_enabled' => true, 'payouts_enabled' => true, 'merchant_ref' => $ref];

    $this->sender->fanOut('merchant.updated', $event('vemoa:salon-1'), outbox_event_id('merchant-own'));
    $this->sender->fanOut('merchant.updated', $event('ventsign:salon-1'), outbox_event_id('merchant-other'));
    $this->sender->fanOut('merchant.updated', $event('vemoa2:salon-1'), outbox_event_id('merchant-near'));
    $this->sender->fanOut('merchant.updated', $event(null), outbox_event_id('merchant-null'));

    expect(DB::table('webhook_deliveries')->count())->toBe(1);
});

it('előtag nélküli végpont a merchant.updated-et is megkapja', function () {
    Http::fake(['https://admin.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://admin.test/hooks', ['merchant.updated']);

    $this->sender->fanOut('merchant.updated', ['merchant_id' => 'm-1', 'status' => 'active', 'charges_enabled' => true, 'payouts_enabled' => true, 'merchant_ref' => 'vemoa:salon-1'], outbox_event_id('merchant-no-prefix'));

    expect(DB::table('webhook_deliveries')->count())->toBe(1);
});

it('az előtag-egyezés CSAK a pontos előtagra enged — "ventcookie2:" nem szivárog át', function () {
    // `str_starts_with($ref, "{$prefix}:")`, nem `str_starts_with($ref,
    // $prefix)`: enélkül a `ventcookie` előtag beengedné a `ventcookie2:…`
    // hivatkozást is, ami egy MÁSIK app sajátja.
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventcookie2:tenant_1',
    ], outbox_event_id('near-miss-prefix'));

    expect(DB::table('webhook_deliveries')->count())->toBe(0);
});

it('a NULL customer_ref csak az ELŐTAG NÉLKÜLI végpontra megy — egy app nem lehet tulajdonosa egy neki soha át nem adott hivatkozásnak', function () {
    Http::fake(['https://*' => Http::response('', 200)]);

    $prefixed = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');
    $unprefixed = $this->endpoints->register('https://ventstudio.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => null,
    ], outbox_event_id('null-ref'));

    $rows = DB::table('webhook_deliveries')->get();

    expect($rows)->toHaveCount(1)
        ->and((string) $rows[0]->endpoint_id)->toBe($unprefixed->id)
        ->and((string) $rows[0]->endpoint_id)->not->toBe($prefixed->id);
});

it('a "[forgotten]" customer_ref csak az ELŐTAG NÉLKÜLI végpontra megy', function () {
    Http::fake(['https://*' => Http::response('', 200)]);

    $prefixed = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');
    $unprefixed = $this->endpoints->register('https://ventstudio.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => '[forgotten]',
    ], outbox_event_id('forgotten-ref'));

    $rows = DB::table('webhook_deliveries')->get();

    expect($rows)->toHaveCount(1)
        ->and((string) $rows[0]->endpoint_id)->toBe($unprefixed->id);
});

it('a HIÁNYZÓ customer_ref kulcs minden feliratkozott végpontra megy, előtaggal is — a mai viselkedés marad', function () {
    // Egy RÉGI (a bevezetés előtti alakú) `subscription.changed` payload, és
    // minden más eseménytípus: nincs `customer_ref` kulcs a payloadban
    // egyáltalán, tehát az előtag-szűrő nem tud dönteni — és nem is dönt.
    Http::fake(['https://*' => Http::response('', 200)]);

    $prefixed = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');
    $unprefixed = $this->endpoints->register('https://ventstudio.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-old',
        'customer_id' => 'cust-old',
        'from' => 'active',
        'to' => 'past_due',
    ], outbox_event_id('missing-key-both'));

    $rows = DB::table('webhook_deliveries')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('endpoint_id')->map(fn ($id) => (string) $id)->sort()->values()->all())
        ->toBe(collect([$prefixed->id, $unprefixed->id])->sort()->values()->all());
});

it('a customer_ref-et SOSEM hordozó eseménytípust az előtag-szűrő nem érinti', function () {
    // `dunning.started` nincs a `customer_ref`-et publikáló listán (3.0.3) —
    // egy előtaggal felvett végpont ugyanúgy megkapja, mint bármelyik másik
    // eseményét, mert a payloadban a kulcs soha nincs jelen.
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventcookie.test/hooks', ['dunning.started'], customerRefPrefix: 'ventcookie');

    event(new OutboxEvent(
        name: 'dunning.started',
        payload: ['dunning_process_id' => 'd1', 'customer_id' => 'c1', 'failure_code' => 'card_declined'],
        id: outbox_event_id('dunning-unfiltered'),
        tenantId: $this->tenant->id,
    ));

    expect(DB::table('webhook_deliveries')->where('event_name', 'dunning.started')->count())->toBe(1);
});

it('érvénytelen előtag-formátumot elutasít regisztrációkor', function (string $invalid) {
    expect(fn () => $this->endpoints->register(
        'https://ventcookie.test/hooks',
        ['subscription.changed'],
        customerRefPrefix: $invalid,
    ))->toThrow(InvalidArgumentException::class);
})->with([
    'nagybetű' => ['VentCookie'],
    'szóköz' => ['vent cookie'],
    'kettőspont — ez az ALAK, nem az ELŐTAG oszlopa' => ['vent:cookie'],
    'számmal kezdődik' => ['1ventcookie'],
    'üres szöveg' => [''],
    // `$` a `^…$` alakban sort VÉGET jelent, nem SZÖVEG véget — egy záró
    // sortörés előtt is illeszkedik. A PHP-oldali ellenőrzés enélkül átenged
    // egy "ventcookie\n" alakú bemenetet, amit aztán a DB CHECK (ami a
    // Postgres saját `~` operátorával, soronkénti illeszkedés nélkül fut)
    // elutasít — de egy `QueryException` üzenetében, ami a nyers bemenetet
    // viszi tovább, pont azt, amit ez a validáció meg akar előzni.
    'záró sortörés' => ["ventcookie\n"],
]);

it('a MÁSIK bérlő UGYANAZT az előtagot használhatja, egymást nem látva', function () {
    Http::fake(['https://*' => Http::response('', 200)]);

    $alpha = $this->endpoints->register('https://alpha.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');

    $beta = Tenant::create(['slug' => 'beta-prefix', 'name' => 'Beta', 'timezone' => 'UTC']);

    $betaEndpoint = $this->context->runFor($beta->id, function (): string {
        $endpoint = app(WebhookEndpoints::class)->register(
            'https://beta.test/hooks',
            ['subscription.changed'],
            customerRefPrefix: 'ventcookie',
        );

        app(WebhookSender::class)->fanOut('subscription.changed', [
            'subscription_id' => 'sub-1',
            'customer_id' => 'cust-1',
            'customer_ref' => 'ventcookie:beta-tenant',
        ], outbox_event_id('tenant-isolation-prefix'));

        return $endpoint->id;
    }, Mode::Test);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventcookie:alpha-tenant',
    ], outbox_event_id('tenant-isolation-prefix'));

    $this->context->runFor($beta->id, function () use ($betaEndpoint): void {
        $rows = DB::table('webhook_deliveries')->get();

        expect($rows)->toHaveCount(1)
            ->and((string) $rows[0]->endpoint_id)->toBe($betaEndpoint);
    }, Mode::Test);

    expect(DB::table('webhook_deliveries')->count())->toBe(1)
        ->and(DB::table('webhook_deliveries')->value('endpoint_id'))->not->toBe($betaEndpoint)
        ->and($alpha->id)->not->toBe($betaEndpoint);
});

/**
 * PR #96 review (HUMAN-QUEUE #101 followup): a szűrőnek a PUBLIKÁLT
 * payloadon kell döntenie, mert `record()` is azt írja a sorba — egy
 * `customer_ref` ami a nyers payloadban ott van, de az esemény
 * `published_fields` listáján nincs rajta, SOSEM hagyja el a rendszert, tehát
 * nem is szűrhet rá semmit.
 */
it('a szűrő a PUBLIKÁLT payloadon dönt, nem a nyersen — ami ki sem megy, azt nem tarthatja vissza', function () {
    // `payment.succeeded` publikált mezői (config/ventpay.php) nem tartalmazzák
    // a `customer_ref`-et — csak a `subscription.*`/`entitlement.changed` teszi.
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventcookie.test/hooks', ['payment.succeeded'], customerRefPrefix: 'ventcookie');

    $this->sender->fanOut('payment.succeeded', [
        'payment_id' => 'pay-1',
        'billing_document_id' => 'bd-1',
        'customer_id' => 'cust-1',
        'amount_minor' => 1_000,
        'currency' => 'HUF',
        // Nem publikált mező — a nyers payloadban ott van, de ez MÁS appé.
        'customer_ref' => 'ventsign:not-mine',
    ], outbox_event_id('published-not-raw'));

    expect(DB::table('webhook_deliveries')->where('status', 'pending')->count())->toBe(1);

    $payload = json_decode((string) DB::table('webhook_deliveries')->value('payload'), true);

    expect($payload)->not->toHaveKey('customer_ref');
});

it('egy ÜRES SZÖVEG customer_ref csak az ELŐTAG NÉLKÜLI végpontra megy', function () {
    // Nem `null`, nem `'[forgotten]'` — egyik különleges eset sem fedi, de a
    // `str_starts_with('', 'ventcookie:')` magától is hamis, úgyhogy külön
    // kezelés nélkül is a helyes oldalra esik.
    Http::fake(['https://*' => Http::response('', 200)]);

    $prefixed = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');
    $unprefixed = $this->endpoints->register('https://ventstudio.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => '',
    ], outbox_event_id('empty-string-ref'));

    $rows = DB::table('webhook_deliveries')->get();

    expect($rows)->toHaveCount(1)
        ->and((string) $rows[0]->endpoint_id)->toBe($unprefixed->id)
        ->and((string) $rows[0]->endpoint_id)->not->toBe($prefixed->id);
});

it('az előtag 50 karakternél hosszabb nem lehet', function () {
    expect(fn () => $this->endpoints->register(
        'https://ventcookie.test/hooks',
        ['subscription.changed'],
        customerRefPrefix: str_repeat('a', 51),
    ))->toThrow(InvalidArgumentException::class);
});

it('az 50 karakteres előtag még éppen elfogadott', function () {
    $endpoint = $this->endpoints->register(
        'https://ventcookie.test/hooks',
        ['subscription.changed'],
        customerRefPrefix: str_repeat('a', 50),
    );

    expect($endpoint->customerRefPrefix)->toBe(str_repeat('a', 50));
});

it('az érvénytelen előtag hibaüzenete NEM visszhangozza a bemenetet', function () {
    $secret = 'VentCookie-Titkos-Belso-Azonosito';
    $message = null;

    try {
        $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: $secret);
    } catch (InvalidArgumentException $e) {
        $message = $e->getMessage();
    }

    expect($message)->not->toBeNull()
        ->and($message)->not->toContain($secret);
});

it('a webhook_endpoints tábla CHECK kényszere egy közvetlen INSERT-et is elutasít', function () {
    $row = [
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'url' => 'https://ventcookie.test/hooks',
        'event_names' => json_encode(['subscription.changed']),
        'secret_version' => 1,
        'active' => true,
        'customer_ref_prefix' => 'InvalidPrefix',
        'created_at' => now(),
        'updated_at' => now(),
    ];

    expect(fn () => DB::transaction(fn () => DB::table('webhook_endpoints')->insert($row)))
        ->toThrow(QueryException::class);
});

it('a webhook_endpoint.registered auditsora tartalmazza a customer_ref_prefix ÉRTÉKÉT', function () {
    $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');

    $row = DB::table('audit_logs')->where('action', 'webhook_endpoint.registered')->latest('created_at')->first();
    $changes = json_decode((string) $row->changes, true);

    expect($changes)->toHaveKey('customer_ref_prefix')
        ->and($changes['customer_ref_prefix'])->toBe('ventcookie');
});

it('a webhook_endpoint.registered auditsora NULL-t rögzít, ha nincs beállítva előtag', function () {
    $this->endpoints->register('https://ventstudio.test/hooks', ['subscription.changed']);

    $row = DB::table('audit_logs')->where('action', 'webhook_endpoint.registered')->latest('created_at')->first();
    $changes = json_decode((string) $row->changes, true);

    expect($changes)->toHaveKey('customer_ref_prefix')
        ->and($changes['customer_ref_prefix'])->toBeNull();
});

/**
 * `setCustomerRefPrefix` — egy MEGLÉVŐ végpont előtagja módosítható a
 * regisztráció után is (PR #96 review).
 */
it('setCustomerRefPrefix beállít egy előtagot egy korábban SZŰRETLEN végponton', function () {
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed']);

    $this->endpoints->setCustomerRefPrefix($endpoint->id, 'ventcookie', 'ops-anna');

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventsign:not-mine',
    ], outbox_event_id('prefix-set-after-register'));

    expect(DB::table('webhook_deliveries')->count())->toBe(0);
});

it('setCustomerRefPrefix(null) törli a szűrőt — a végpont ismét mindent megkap', function () {
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');

    $this->endpoints->setCustomerRefPrefix($endpoint->id, null, 'ops-anna');

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventsign:anybody',
    ], outbox_event_id('prefix-cleared'));

    expect(DB::table('webhook_deliveries')->count())->toBe(1);
});

it('setCustomerRefPrefix ugyanazt a formátumot és hosszkorlátot kényszeríti ki, mint a register', function (string $invalid) {
    $endpoint = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed']);

    expect(fn () => $this->endpoints->setCustomerRefPrefix($endpoint->id, $invalid, 'ops-anna'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'nagybetű' => ['VentCookie'],
    'kettőspont' => ['vent:cookie'],
    'túl hosszú' => [str_repeat('a', 51)],
    'záró sortörés' => ["ventcookie\n"],
]);

it('a customer_ref_prefix módosítása auditált — a RÉGI és az ÚJ érték is a nyomban', function () {
    $endpoint = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');

    $this->endpoints->setCustomerRefPrefix($endpoint->id, 'ventsign', 'ops-anna');

    $row = DB::table('audit_logs')->where('action', 'webhook_endpoint.customer_ref_prefix_set')->latest('created_at')->first();
    $changes = json_decode((string) $row->changes, true);

    expect($changes['from'])->toBe('ventcookie')
        ->and($changes['to'])->toBe('ventsign')
        // The reference only (HUMAN-QUEUE #72, #95 c kiterjesztése) — "ki
        // kérte" szabad szöveg, a `reasons` táblában él, pruntolható.
        ->and($changes)->not->toHaveKey('requested_by')
        ->and(app(Reasons::class)->find($changes['requested_by_ref']))->toBe('ops-anna')
        // `reasons.action` az AUDIT sor saját action-je (koordinátori NIT),
        // nem egy erre a célra kitalált rövid címke.
        ->and(DB::table('reasons')->where('id', $changes['requested_by_ref'])->value('action'))
        ->toBe('webhook_endpoint.customer_ref_prefix_set');
});

it('a KÉZBESÍTÉS KÖZBEN MEGVÁLTOZOTT előtag megállítja a sorban álló kézbesítést, nem küldi ki', function () {
    // A `fanOut` a feliratkozáskori előtaggal dönt; ha az előtag KÉSŐBB
    // változik — admin állítja be, vagy épp törli —, a sorban már váró sor a
    // RÉGI döntést viszi. Kiküldve egy olyan `customer_ref` menne egy
    // végpontra, amit az már nem vállal magáénak — ezt `attempt()` ellenőrzi
    // újra, ugyanúgy, ahogy a címet és az aktív állapotot is.
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventsign:tenant_1',
    ], outbox_event_id('prefix-changed-after-queue'));

    $this->endpoints->setCustomerRefPrefix($endpoint->id, 'ventcookie', 'ops-anna');

    $this->sender->deliverDue();

    Http::assertNothingSent();

    $row = DB::table('webhook_deliveries')->first();

    expect($row->status)->toBe('dead_lettered')
        ->and($row->failure)->toBe('customer_ref_prefix_mismatch')
        ->and($row->dead_lettered_at)->not->toBeNull();
});

it('a kézbesítéskor MÉG mindig egyező előtagú sor rendesen kimegy', function () {
    // Az ellenpélda az előzőhöz: az újraellenőrzés nem állít meg mindent, csak
    // azt, ami ténylegesen nem egyezik.
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventcookie:tenant_1',
    ], outbox_event_id('prefix-still-matches'));

    $this->sender->deliverDue();

    expect(DB::table('webhook_deliveries')->value('status'))->toBe('delivered');
    Http::assertSentCount(1);
});

/**
 * PR #96 review, round 2 (HUMAN-QUEUE #101 followup): egy elfelejtett ügyfél
 * — `ventpay:forget-customer` a tárolt payload `customer_ref`-jét
 * `'[forgotten]'`-re írja (lásd `ForgetCustomerCommandTest` a valódi
 * parancson keresztül) — a korábbi kóddal a generikus
 * `customer_ref_prefix_mismatch`-csel állt meg, ami FÉLREVEZETŐ: a sor nem
 * azért nem megy ki, mert egy MÁSIK appé a hivatkozás, hanem mert az ügyfelet
 * elfelejtettük. Ez a teszt a réteget önmagában méri, a parancstól
 * függetlenül, közvetlenül a tárolt payloadot írva át — ugyanaz a JSONB
 * összefésülés, amit a parancs maga is végez.
 */
it('egy ELFELEJTETT ügyfél sorban álló kézbesítése SAJÁT hibakóddal áll meg: customer_forgotten', function () {
    Http::fake(['https://ventcookie.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventcookie:tenant_1',
    ], outbox_event_id('customer-forgotten-before-send'));

    DB::table('webhook_deliveries')->update([
        'payload' => DB::raw('payload || \'{"customer_ref":"[forgotten]"}\'::jsonb'),
    ]);

    $this->sender->deliverDue();

    Http::assertNothingSent();

    $row = DB::table('webhook_deliveries')->first();

    expect($row->status)->toBe('dead_lettered')
        ->and($row->failure)->toBe('customer_forgotten')
        ->and($row->dead_lettered_at)->not->toBeNull();
});

it('egy ELFELEJTETT ügyfél kézbesítése az ELŐTAG NÉLKÜLI végpontra változatlanul kimegy', function () {
    // Az előtag nélküli végpontnak sosem volt elvárható "tulajdonosi"
    // állítása — ezt a réteg nem is kérdezi meg tőle, ahogy `null`/eltérő
    // előtag esetén sem.
    Http::fake(['https://ventstudio.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://ventstudio.test/hooks', ['subscription.changed']);

    $this->sender->fanOut('subscription.changed', [
        'subscription_id' => 'sub-1',
        'customer_id' => 'cust-1',
        'customer_ref' => 'ventcookie:tenant_1',
    ], outbox_event_id('customer-forgotten-unprefixed'));

    DB::table('webhook_deliveries')->update([
        'payload' => DB::raw('payload || \'{"customer_ref":"[forgotten]"}\'::jsonb'),
    ]);

    $this->sender->deliverDue();

    expect(DB::table('webhook_deliveries')->value('status'))->toBe('delivered');
    Http::assertSentCount(1);
});

it('egy SIKERTELEN audit-írás VISSZAGÖRDÍTI az előtag-módosítást — egy tranzakcióban történik', function () {
    // A `rotateSecret()` mintáját követve: egyetlen tranzakció, `lockForUpdate`
    // a végpont során, az UPDATE és az audit EGYÜTT. Enélkül egy audit-hiba az
    // UPDATE UTÁN hagyná a módosítást élve — a nyom azt mondaná, hogy sosem
    // történt semmi, miközben a szűrő már az ÚJ előtaggal dolgozik.
    $endpoint = $this->endpoints->register('https://ventcookie.test/hooks', ['subscription.changed'], customerRefPrefix: 'ventcookie');

    app()->instance(AuditLog::class, new class implements AuditLog
    {
        public function record(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, ?array $changes = null): void
        {
            if ($action === 'webhook_endpoint.customer_ref_prefix_set') {
                throw new RuntimeException('simulated audit failure');
            }
        }

        public function recordChange(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, array $before, array $after): void {}
    });
    // `WebhookEndpoints` is `scoped`: already resolved once in `beforeEach`
    // with the REAL `AuditLog` built in. Forgetting it is what makes the next
    // resolution see the fake.
    app()->forgetInstance(WebhookEndpoints::class);

    expect(fn () => app(WebhookEndpoints::class)->setCustomerRefPrefix($endpoint->id, 'ventsign', 'ops-anna'))
        ->toThrow(RuntimeException::class);

    expect(DB::table('webhook_endpoints')->where('id', $endpoint->id)->value('customer_ref_prefix'))->toBe('ventcookie')
        // The `reasons` row goes down with the same transaction — an orphan
        // reason with no audit entry pointing at it would be a leak the
        // rollback was supposed to prevent.
        ->and(DB::table('reasons')->where('subject_id', $endpoint->id)->count())->toBe(0);
});

/**
 * Wizard packet 1, KAT mirror: the fixed vector ventCookie's own test suite
 * holds for OUR signing construction — written down independently on their
 * side, so a drift here breaks every consumer silently rather than loudly.
 *
 * Both sides implement the one `t=<unix>,v1=hex(hmac_sha256(timestamp + "."
 * + body, secret))` scheme (`WebhookSignatureSymmetryTest` pins the identical
 * formula from the other direction, against our own inbound Stripe
 * verifier). `HttpWebhookSender::signature()` signs with the endpoint's OWN
 * derived key (`EndpointSecret`, an HMAC over `endpoint_id:version` under the
 * platform secret) rather than a fixed one, so this does not — and cannot —
 * run the vector through the real delivery path; it pins the formula itself,
 * the one `HttpWebhookSender::signature()` is written as.
 */
it('KAT: a rögzített vektor, amit ventCookie a saját tesztjében tart', function () {
    // `WebhookSignature::sign()`-on keresztül (SHOULD #2, wizard packet 1
    // review): ez a vektor azt a függvényt rögzíti, amit a kimenő küldő ÉS a
    // próba is hív, nem egy harmadik, külön tartott `hash_hmac` hívást.
    $signature = WebhookSignature::sign(
        1700000000,
        '{"customer_ref":"ventcookie:tenant_1"}',
        str_repeat('0123456789abcdef', 4),
    );

    expect($signature)->toBe('4a2e378d4ea6b5a890885561779faf70f5259ab9ca1abfbacf6d096431b516d7');
});

it('a kézbesítés az ellenőrzött címre van rögzítve — a beállítás a valódi küldésen ott van (#102)', function () {
    app()->instance(OutboundAddresses::class, new class implements OutboundAddresses
    {
        public function assertDeliverable(string $url): void {}

        public function pinFor(string $url): ?string
        {
            return 'ventsign.test:443:93.184.216.34';
        }
    });
    app()->forgetInstance(WebhookSender::class);
    $this->sender = app()->make(HttpWebhookSender::class);

    $seen = 'not sent';
    Http::fake(function ($request, array $options) use (&$seen) {
        $seen = $options['curl'][CURLOPT_RESOLVE] ?? null;

        return Http::response('', 200);
    });

    $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->sender->fanOut('subscription.changed', ['subscription_id' => 'abc'], outbox_event_id('evt-pin'));
    $this->sender->deliverDue();

    expect($seen)->toBe(['ventsign.test:443:93.184.216.34']);
});

it('v2: a kézbesítés az esemény azonosítóját és típusát is aláírja, a v1 mellett (webhook-consumers.md 1.1)', function () {
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $eventId = outbox_event_id('evt-v2');

    $this->sender->fanOut('subscription.changed', ['subscription_id' => 'abc'], $eventId);
    $this->sender->deliverDue();

    Http::assertSent(function ($request) use ($endpoint, $eventId): bool {
        $v1 = $request->header('X-VentPay-Signature')[0] ?? '';
        $v2 = $request->header('X-VentPay-Signature-V2')[0] ?? '';

        expect($v1)->toMatch('/^t=\d+,v1=[a-f0-9]{64}$/')
            ->and($v2)->toMatch('/^t=\d+,v2=[a-f0-9]{64}$/')
            ->and($request->header('X-VentPay-Event-Id')[0] ?? null)->toBe($eventId);

        [$t, $sig] = explode(',', $v2);
        // Ugyanaz az időbélyeg, mint a v1-é: egy fogyasztó a kettőt egy
        // toleranciaablakkal méri.
        expect($t)->toBe(explode(',', $v1)[0]);

        // Független újraszámolás a dokumentált alakból, nem a kód függvényével.
        $expected = hash_hmac(
            'sha256',
            substr($t, 2)."\n".$eventId."\nsubscription.changed\n".$request->body(),
            app(EndpointSecret::class)->for($endpoint->id, 1),
        );

        return hash_equals($expected, substr($sig, 3));
    });
});

it('v2: kulcsforgatás alatt a v2 fejléc is két aláírást visz', function () {
    Http::fake(['https://ventsign.test/*' => Http::response('', 200)]);

    $endpoint = $this->endpoints->register('https://ventsign.test/hooks', ['subscription.changed']);
    $this->endpoints->rotateSecret($endpoint->id);

    $this->sender->fanOut('subscription.changed', ['subscription_id' => 'abc'], outbox_event_id('evt-v2-rot'));
    $this->sender->deliverDue();

    Http::assertSent(fn ($request): bool => count(explode(',', $request->header('X-VentPay-Signature-V2')[0] ?? '')) === 3);
});

/*
 * Connect V4a (ADR 0012 13.): `merchant_payment.*` carries both references,
 * and a prefixed endpoint gets it only if both are its own.
 */
it('a merchant_payment.succeeded csak akkor megy ki egy előtagos végpontra, ha a merchant_ref és a customer_ref is a sajátja', function () {
    Http::fake(['https://vemoa.test/*' => Http::response('', 200)]);

    $this->endpoints->register('https://vemoa.test/hooks', ['merchant_payment.succeeded'], customerRefPrefix: 'vemoa');

    $event = fn (?string $merchantRef, ?string $customerRef) => [
        'merchant_payment_id' => 'mp-1', 'merchant_id' => 'm-1', 'status' => 'succeeded', 'purpose' => 'deposit',
        'amount_minor' => 12000, 'currency' => 'HUF', 'external_ref' => 'booking_1',
        'customer_ref' => $customerRef, 'merchant_ref' => $merchantRef,
    ];

    $this->sender->fanOut('merchant_payment.succeeded', $event('vemoa:salon-1', 'vemoa:guest-1'), outbox_event_id('mp-own'));
    $this->sender->fanOut('merchant_payment.succeeded', $event('other:salon-1', 'vemoa:guest-1'), outbox_event_id('mp-other-merchant'));
    $this->sender->fanOut('merchant_payment.succeeded', $event('vemoa:salon-1', 'other:guest-1'), outbox_event_id('mp-other-guest'));

    expect(DB::table('webhook_deliveries')->count())->toBe(1);

    $payload = json_decode((string) DB::table('webhook_deliveries')->value('payload'), true);
    expect(array_keys($payload))->toEqualCanonicalizing(['merchant_payment_id', 'merchant_id', 'status', 'purpose', 'amount_minor', 'currency', 'external_ref', 'customer_ref', 'merchant_ref']);
});
