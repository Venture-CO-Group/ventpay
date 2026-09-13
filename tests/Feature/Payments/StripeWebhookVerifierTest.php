<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\WebhookNotVerified;
use App\Modules\Payments\Infrastructure\Stripe\StripeWebhookVerifier;
use Illuminate\Support\Carbon;

beforeEach(function () {
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');
    Carbon::setTestNow(Carbon::parse('2026-09-14T12:00:00Z'));

    $this->verifier = new StripeWebhookVerifier;
    $this->payload = (string) json_encode([
        'id' => 'evt_1Oq1aB2eZvKYlo2C0abcdefg',
        'type' => 'payment_intent.succeeded',
        'created' => 1_789_128_000,
        'data' => ['object' => ['id' => 'pi_3Oq1aB2eZvKYlo2C0abcdefg']],
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function stripe_signature(string $payload, ?int $timestamp = null, string $secret = 'ventpay-test-webhook-signing-value'): string
{
    $timestamp ??= Carbon::now()->getTimestamp();

    return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
}

it('az érvényes aláírást elfogadja, és az esemény azonosítóját adja', function () {
    $verification = $this->verifier->verify($this->payload, [
        'Stripe-Signature' => stripe_signature($this->payload),
    ]);

    expect($verification->eventIdOrFail())->toBe('evt_1Oq1aB2eZvKYlo2C0abcdefg');
});

it('a hamis aláírást elutasítja', function () {
    $verification = $this->verifier->verify($this->payload, [
        'Stripe-Signature' => 't='.Carbon::now()->getTimestamp().',v1='.str_repeat('a', 64),
    ]);

    expect($verification->verified)->toBeFalse()
        ->and(fn () => $verification->eventIdOrFail())->toThrow(WebhookNotVerified::class);
});

it('a MÁSIK titokkal aláírt kérést is elutasítja', function () {
    // Az az eset, amikor a végpont titkát kicserélik, de a régi kulcsú
    // forgalom még érkezik — vagy amikor valaki egy másik tenant titkát
    // szerezte meg.
    $verification = $this->verifier->verify($this->payload, [
        'Stripe-Signature' => stripe_signature($this->payload, secret: 'ventpay-test-other-signing-value'),
    ]);

    expect($verification->verified)->toBeFalse();
});

it('a 300 másodpercnél régebbi kérést elutasítja — újrajátszás-védelem', function () {
    $old = Carbon::now()->getTimestamp() - 301;

    $verification = $this->verifier->verify($this->payload, [
        'Stripe-Signature' => stripe_signature($this->payload, $old),
    ]);

    expect($verification->verified)->toBeFalse();

    // A határon belül viszont elfogadja.
    $fresh = $this->verifier->verify($this->payload, [
        'Stripe-Signature' => stripe_signature($this->payload, Carbon::now()->getTimestamp() - 299),
    ]);

    expect($fresh->verified)->toBeTrue();
});

it('a JÖVŐBELI időbélyeget is elutasítja', function () {
    // Csak a múltat nézve egy elfogott kérés előretolt órával újrajátszható.
    $verification = $this->verifier->verify($this->payload, [
        'Stripe-Signature' => stripe_signature($this->payload, Carbon::now()->getTimestamp() + 400),
    ]);

    expect($verification->verified)->toBeFalse();
});

it('az aláírás a TÖRZSRE szól — egy bájt változás is elutasítás', function () {
    $signature = stripe_signature($this->payload);
    $tampered = str_replace('payment_intent.succeeded', 'payment_intent.payment_failed', $this->payload);

    expect($this->verifier->verify($tampered, ['Stripe-Signature' => $signature])->verified)->toBeFalse();
});

it('a fejléc nevét kis- és nagybetűtől függetlenül megtalálja', function () {
    // A PHP a fejléceket a szerver kénye szerint adja; egy elvétett
    // kisbetű „nincs aláírás"-t jelentene, ami néma elutasítás.
    expect($this->verifier->verify($this->payload, ['stripe-signature' => stripe_signature($this->payload)])->verified)
        ->toBeTrue();
});

it('ismeretlen aláírási sémát nem fogad el', function () {
    // Egy `v2=` séma olyan, amit nem ellenőriztünk. Elfogadni azért, mert ott
    // van, annyi, mint ellenőrizetlen törzset elfogadni.
    $timestamp = Carbon::now()->getTimestamp();

    $verification = $this->verifier->verify($this->payload, [
        'Stripe-Signature' => 't='.$timestamp.',v2='.hash_hmac('sha256', $timestamp.'.'.$this->payload, 'ventpay-test-webhook-signing-value'),
    ]);

    expect($verification->verified)->toBeFalse();
});

it('több aláírás közül egy egyezés elég — ez a titokcsere útja', function () {
    // Stripe a titok cseréjekor átmenetileg két aláírást küld. Csak az elsőt
    // nézve a csere pillanatában minden webhook elveszne.
    $timestamp = Carbon::now()->getTimestamp();
    $good = hash_hmac('sha256', $timestamp.'.'.$this->payload, 'ventpay-test-webhook-signing-value');

    $verification = $this->verifier->verify($this->payload, [
        'Stripe-Signature' => 't='.$timestamp.',v1='.str_repeat('b', 64).',v1='.$good,
    ]);

    expect($verification->verified)->toBeTrue();
});

it('titok nélkül semmit nem fogad el', function () {
    config()->set('ventpay.payments.stripe.webhook_secret', '');

    expect($this->verifier->verify($this->payload, ['Stripe-Signature' => stripe_signature($this->payload)])->verified)
        ->toBeFalse();
});

it('az aláírás nélküli kérést elutasítja, nem hasal el', function () {
    expect($this->verifier->verify($this->payload, [])->verified)->toBeFalse()
        ->and($this->verifier->verify($this->payload, ['Stripe-Signature' => 'szemét'])->verified)->toBeFalse();
});

it('rögzített vektor: az aláírás konstrukciója befagyasztva', function () {
    // KAT. A többi teszt ugyanazzal a `hash_hmac('sha256', $t.'.'.$payload,
    // $secret)` kifejezéssel állítja elő az elvárt aláírást, amit az
    // implementáció is használ — vagyis azt méri, amit futtat. Ha valaki a
    // szeparátort vagy a sorrendet megváltoztatja MINDKÉT helyen, az mind zöld
    // marad, és a Stripe forgalma némán elutasításra kerül.
    //
    // Ez a digest `openssl dgst -sha256 -hmac` kimenete, nem a PHP-é:
    //
    //   printf '%s.%s' 1789128000 '<törzs>' \
    //     | openssl dgst -sha256 -hmac ventpay-test-webhook-signing-value
    //
    // A titok szándékosan NEM a szolgáltató `whsec_` alakját viseli: egy
    // hitelesítő-alakú sztring a repóban akkor is találat egy titok-szkennernek,
    // ha csak fixtúra — és a kivétel kérése rossz szokás. A HMAC-nek a
    // sztring alakja közömbös.
    //
    // Ha ez a teszt bukik, a kérdés nem az, hogy a teszt rossz-e, hanem hogy
    // a konstrukció változott-e — és akkor a Stripe már nem ért meg minket.
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');
    Carbon::setTestNow(Carbon::createFromTimestampUTC(1_789_128_000));

    $payload = '{"id":"evt_kat","type":"payment_intent.succeeded","created":1789128000}';
    $digest = '36522e5fd8f662c9765a9fd290414a494294e4c86f743a954d364c864e91daa6';

    $verification = $this->verifier->verify($payload, [
        'Stripe-Signature' => 't=1789128000,v1='.$digest,
    ]);

    expect($verification->eventIdOrFail())->toBe('evt_kat');
});

it('a tömbként érkező fejlécet is kezeli, nem 500-zal válaszol', function () {
    // A Symfony `HeaderBag::all()` tömböt ad fejlécenként. Egy TypeError itt
    // 500-as választ jelent a Stripe felé: az újrapróbálja, majd a végpontot
    // letiltja — vagyis egy típushiba a webhook-csatorna elvesztése.
    $signature = stripe_signature($this->payload);

    expect($this->verifier->verify($this->payload, ['Stripe-Signature' => [$signature]])->verified)
        ->toBeTrue();
});

it('nem fogad el korlátlan aláírást egy fejlécben', function () {
    // Olcsó felső korlát: ezer aláírás végigmérése CPU, amit egy hitelesítetlen
    // kérés kér tőlünk.
    $header = 't='.Carbon::now()->getTimestamp();

    for ($i = 0; $i < 64; $i++) {
        $header .= ',v1='.str_repeat('c', 64);
    }

    expect($this->verifier->verify($this->payload, ['Stripe-Signature' => $header])->verified)
        ->toBeFalse();
});

it('az aláírt, de nem JSON törzset sem fogadja el', function () {
    // Az aláírás igaz, a tartalom viszont nem esemény. Az azonosító hiánya azt
    // jelenti, hogy nincs mire visszakérdezni — a webhook csak trigger.
    $payload = 'ez aláírt, de nem json';

    expect($this->verifier->verify($payload, ['Stripe-Signature' => stripe_signature($payload)])->verified)
        ->toBeFalse();

    $noId = '{"type":"payment_intent.succeeded"}';

    expect($this->verifier->verify($noId, ['Stripe-Signature' => stripe_signature($noId)])->verified)
        ->toBeFalse();
});

it('az üres tömbként érkező fejléc sem dob', function () {
    expect($this->verifier->verify($this->payload, ['Stripe-Signature' => []])->verified)->toBeFalse();
});
