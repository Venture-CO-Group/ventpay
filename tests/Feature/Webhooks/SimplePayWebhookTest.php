<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use App\Modules\Webhooks\Domain\PayloadRedaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A második szolgáltató értesítése — a VÉGPONTTÓL a feldolgozásig.
 *
 * Ez a teszt egy mérésből született, és a mérés kellemetlen volt: az adapter
 * kész volt, a tesztjei zöldek, és a webhook **soha nem ért el feldolgozásig.**
 * Két független törés, egyik sem látszott az adapter határán belülről:
 *
 * 1. A `RoutingEventProcessor` ismert típuslistája csak Stripe-neveket
 *    tartalmazott, tehát a `simplepay.finished` „nem érdekel minket"
 *    kategóriába esett — tárolva, feldolgozatlanul, **riadó nélkül**. Az a
 *    csend a Stripe-nál helyes (rengeteg típust küld, amire senki nem
 *    iratkozott fel), és itt pont a fordítottja volt igaz.
 * 2. A `parseEvent` a MEGRENDELÉS hivatkozását adta objektum-hivatkozásnak,
 *    miközben a mag a TRANZAKCIÓ azonosítóját claimeli — tehát a feloldás nem
 *    talált tulajdonost: öt újrapróbálás, aztán dead letter.
 *
 * És mindez azon a szolgáltatón, ahol a fizetés a hosztolt oldalon fejeződik
 * be — az IPN az EGYETLEN értesítés —, és ahol `payout_reporting` híján
 * rekonciliáció sincs, ami utólag megtalálná. Egy SimplePay-jel kifizetett
 * számla soha nem lett volna kiegyenlítve.
 *
 * Az adapter határán belül minden teszt zöld volt. A határ az, ahol nem volt
 * egy sem.
 */
const SP_SECRET = 'ventpay-testing-simplepay-secret-0001';

const SP_HOST = 'https://sandbox.simplepay.hu/payment/v2';

beforeEach(function () {
    Queue::fake();

    config()->set('ventpay.payments.driver', 'simplepay');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.simplepay.merchant', 'TESZTMERCHANT');
    config()->set('ventpay.payments.simplepay.secret', SP_SECRET);
    config()->set('ventpay.payments.simplepay.endpoint', SP_HOST);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'simplepay',
        'external_account_id' => 'TESZTMERCHANT',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'Alpha sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->context->forget();
});

/**
 * @param  array<string, mixed>  $body
 */
function post_simplepay_ipn(array $body): string
{
    $payload = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    test()->call('POST', '/webhooks/simplepay', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_SIGNATURE' => base64_encode(hash_hmac('sha384', $payload, SP_SECRET, true)),
    ], $payload)->assertOk();

    // A TÖRZS digestje szerint, nem időbélyeg szerint. A `received_at`
    // másodperc-pontosságú, tehát egy ciklusban letett hét értesítés mind
    // ugyanabba a másodpercbe esik, döntetlen-feloldás nincs — mérve: a
    // negyediktől kezdve ez a helper MÁS esemény azonosítóját adta vissza, és
    // a hét állapotot végigjáró teszt valójában hármat járt be. A többi négy
    // `HANDLED` bejegyzés semmit nem őrzött.
    return (string) DB::table('gateway_events')
        ->where('provider', 'simplepay')
        ->where('payload_digest', PayloadRedaction::digest($payload))
        ->value('id');
}

it('az ÉRTESÍTÉS eljut a feldolgozásig — nem esik a „nem érdekel" kategóriába', function () {
    $stored = post_simplepay_ipn([
        'transactionId' => '9912345',
        'orderRef' => 'vp-1',
        'status' => 'FINISHED',
        'finishDate' => '2026-04-01T10:00:00+02:00',
    ]);

    expect($stored)->not->toBe('');

    // A szolgáltatót visszakérdezzük — a payload csak trigger. Az objektumnak
    // nincs tulajdonosa (ebben a tesztben nincs fizetés mögötte), tehát a
    // feloldás jogosan bukik; amit MÉRÜNK, az hogy egyáltalán ELINDUL.
    Http::fake([SP_HOST.'/query' => function ($request) {
        $raw = (string) json_encode(['transactions' => []]);

        return Http::response($raw, 200, [
            'Signature' => base64_encode(hash_hmac('sha384', $raw, SP_SECRET, true)),
        ]);
    }]);

    try {
        app(GatewayEventProcessor::class)->process($stored);
    } catch (Throwable) {
        // A feloldatlan objektum a helyes viselkedés itt; a csendes
        // „ignored" lenne a hiba.
    }

    expect(DB::table('gateway_event_processing')->where('gateway_event_id', $stored)->value('state'))
        ->not->toBe('ignored', 'A simplepay értesítés a „nem érdekel" ágra esett');
});

it('MINDEN útra tett állapot elér a feldolgozásig, nem csak a FINISHED', function () {
    // A típuslista kilenc nevet tart, és egy tesztje volt: a `finished`. Mérve:
    // mind a kilencet törölve UGYANAZ az egy teszt bukott — vagyis a másik
    // nyolc bejegyzés semmit nem őrzött.
    Http::fake([SP_HOST.'/query' => function () {
        $raw = (string) json_encode(['transactions' => []]);

        return Http::response($raw, 200, [
            'Signature' => base64_encode(hash_hmac('sha384', $raw, SP_SECRET, true)),
        ]);
    }]);

    foreach (['AUTHORIZED', 'NOTAUTHORIZED', 'FRAUD', 'CANCELLED', 'TIMEOUT', 'INIT', 'INPROGRESS'] as $status) {
        $stored = post_simplepay_ipn([
            'transactionId' => '99123'.crc32($status),
            'orderRef' => 'vp-'.strtolower($status),
            'status' => $status,
            'finishDate' => '2026-04-01T10:00:00+02:00',
        ]);

        try {
            app(GatewayEventProcessor::class)->process($stored);
        } catch (Throwable) {
            // A feloldatlan objektum itt a helyes viselkedés; a csendes
            // „ignored" lenne a hiba.
        }

        expect(DB::table('gateway_event_processing')->where('gateway_event_id', $stored)->value('state'))
            ->not->toBe('ignored', $status);
    }
});

it('az ALÁÍRATLAN értesítést a végpont visszautasítja', function () {
    $payload = (string) json_encode(['transactionId' => '9912345', 'status' => 'FINISHED']);

    $this->call('POST', '/webhooks/simplepay', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], $payload)->assertStatus(400);

    expect(DB::table('gateway_events')->where('provider', 'simplepay')->count())->toBe(0);
});

it('a MÁSODIK állapotról szóló értesítés nem duplikátum', function () {
    // A szolgáltató ugyanarról a tranzakcióról többször értesít. Az
    // azonosítót a tranzakcióra kulcsolva a második — a pénz beérkezése —
    // duplikátumként eldobódna, és a `(szolgáltató, esemény-id)` egyedi index
    // csendben nyelné el.
    post_simplepay_ipn([
        'transactionId' => '9912345',
        'orderRef' => 'vp-1',
        'status' => 'AUTHORIZED',
        'finishDate' => '2026-04-01T10:00:00+02:00',
    ]);

    post_simplepay_ipn([
        'transactionId' => '9912345',
        'orderRef' => 'vp-1',
        'status' => 'FINISHED',
        'finishDate' => '2026-04-01T10:05:00+02:00',
    ]);

    expect(DB::table('gateway_events')->where('provider', 'simplepay')->count())->toBe(2);
});

it('AZONOS vagy HIÁNYZÓ dátum mellett is két esemény, ha az ÁLLAPOT más', function () {
    // A digest három részből áll, és eddig csak a dátum-komponenst mérte
    // teszt: a „második állapot" esete két KÜLÖNBÖZŐ `finishDate`-tel dolgozott,
    // tehát a státuszt kivéve a digestből minden zöld maradt — mérve, a teljes
    // készleten.
    //
    // Ahol a szolgáltató ugyanazt a dátumot küldi, vagy egyáltalán nem küld —
    // az `INIT`/`INPROGRESS` értesítéseknél reális —, ott az engedélyezés és a
    // rá következő kifizetés EGYETLEN eseménnyé olvadna, és az egyediségi
    // index a másodikat, a pénz megérkezését, csendben elnyelné. Ezen a
    // szolgáltatón az IPN az egyetlen értesítés, és rekonciliáció sincs.
    post_simplepay_ipn([
        'transactionId' => '9912777',
        'orderRef' => 'vp-azonos',
        'status' => 'AUTHORIZED',
        'finishDate' => '2026-04-01T10:00:00+02:00',
    ]);

    post_simplepay_ipn([
        'transactionId' => '9912777',
        'orderRef' => 'vp-azonos',
        'status' => 'FINISHED',
        'finishDate' => '2026-04-01T10:00:00+02:00',
    ]);

    // És dátum nélkül is.
    post_simplepay_ipn(['transactionId' => '9912778', 'orderRef' => 'vp-datum-nelkul', 'status' => 'INIT']);
    post_simplepay_ipn(['transactionId' => '9912778', 'orderRef' => 'vp-datum-nelkul', 'status' => 'FINISHED']);

    // És a harmadik láb: KÉT KÜLÖNBÖZŐ tranzakció, azonos állapottal és
    // azonos másodpercre eső dátummal. A `transactionId` komponenst kivéve a
    // digestből ezek egyetlen eseménnyé olvadnának, és a második — egy
    // beérkezett fizetés — csendben elveszne. Terhelés alatt ez nem
    // elméleti.
    post_simplepay_ipn([
        'transactionId' => '9912801', 'orderRef' => 'vp-a',
        'status' => 'FINISHED', 'finishDate' => '2026-04-01T11:00:00+02:00',
    ]);
    post_simplepay_ipn([
        'transactionId' => '9912802', 'orderRef' => 'vp-b',
        'status' => 'FINISHED', 'finishDate' => '2026-04-01T11:00:00+02:00',
    ]);

    expect(DB::table('gateway_events')->where('provider', 'simplepay')->count())->toBe(6);
});

it('ISMERETLEN típus ennél a szolgáltatónál nem tűnhet el csendben', function () {
    // A csendes „tárolva, feldolgozatlan, riadó nélkül" ág a Stripe-nál helyes:
    // az rengeteg típust küld, amire senki nem iratkozott fel. Itt a típus a
    // szolgáltató SAJÁT státuszszavából képződik, az IPN az egyetlen értesítés,
    // és rekonciliáció sincs mögötte — tehát egy listán kívüli `simplepay.*`
    // definíció szerint olyasmi, amire nem számítottunk.
    //
    // Mérve, a két eltávolított típussal: 200-as válasz, `ignored`, riadó
    // nélkül — miközben ugyanaz az esemény egy listás típus alatt dob, és
    // láthatóan a dead letterig megy.
    $stored = post_simplepay_ipn([
        'transactionId' => '9912888',
        'orderRef' => 'vp-ismeretlen-tipus',
        'status' => 'VALAMI_UJ_ALLAPOT',
        'finishDate' => '2026-04-01T10:00:00+02:00',
    ]);

    expect(fn () => app(GatewayEventProcessor::class)->process($stored))
        ->toThrow(RuntimeException::class, 'nothing handles it');

    // `pending`, nem csak „nem ignored": az esemény ÚJRAJÁTSZHATÓ marad, és ez
    // az, ami itt számít. A `not->toBe()` `null`-ra is átmenne.
    expect(DB::table('gateway_event_processing')->where('gateway_event_id', $stored)->value('state'))
        ->toBe('pending');
});

it('a BITAZONOS újraküldés viszont duplikátum', function () {
    // A másik fele ugyanannak: az azonosítónak stabilnak kell lennie, mert az
    // aláírásban nincs időbélyeg, tehát a visszajátszás elleni EGYETLEN
    // védelem az egyediségi index.
    $body = [
        'transactionId' => '9912345',
        'orderRef' => 'vp-1',
        'status' => 'FINISHED',
        'finishDate' => '2026-04-01T10:00:00+02:00',
    ];

    post_simplepay_ipn($body);
    post_simplepay_ipn($body);

    expect(DB::table('gateway_events')->where('provider', 'simplepay')->count())->toBe(1);
});
