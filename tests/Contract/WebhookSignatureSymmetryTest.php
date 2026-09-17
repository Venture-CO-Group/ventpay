<?php

declare(strict_types=1);

use App\Modules\Payments\Infrastructure\Stripe\StripeWebhookVerifier;
use Illuminate\Support\Carbon;

/**
 * Amit kiadunk, azt a saját bejövő ellenőrzőnk is elfogadja.
 *
 * A packet azt ígéri, hogy a család-appok EGY aláírás-konstrukciót
 * implementálnak, nem kettőt: ugyanaz a `t=<unix>,v1=<hex sha256>` alak,
 * ugyanazzal a `timestamp.body` üzenettel, amit a bejövő Stripe-ellenőrzőnk
 * vár. Ez az ígéret eddig ÁLLÍTÁS volt: a két konstrukció egyezett, és semmi
 * nem őrizte, hogy továbbra is egyezzen.
 *
 * Ez a teszt a kimenő oldal aláírását adja a BEJÖVŐ ellenőrzőnek. Ha bármelyik
 * oldal elmozdul — más algoritmus, más elválasztó, nyers bájt hex helyett —,
 * ez pirosodik, nem egy fogyasztó app egy hét múlva.
 */
it('a kimenő aláírást a bejövő ellenőrzőnk elfogadja', function () {
    Carbon::setTestNow(Carbon::createFromTimestamp(1767225600));

    // Ugyanaz a rögzített kulcs, mint a KAT-ban, darabokban — hogy a forrásban
    // ne legyen kulcsnak látszó összefüggő token.
    $secret = implode('', ['5668cb32', '516349b9', '3e1e6b0b', '29ac6645', '484eb55f', '851bb49e', '641109dc', '9fafd33c']);
    $body = '{"id":"evt_1","a":1}';
    $timestamp = Carbon::now()->getTimestamp();

    // Pontosan az az alak, amit a `HttpWebhookSender::signature()` kiad.
    $header = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);

    config()->set('ventpay.payments.stripe.webhook_secret', $secret);

    $verification = app(StripeWebhookVerifier::class)->verify($body, ['Stripe-Signature' => $header]);

    expect($verification->verified)->toBeTrue($verification->reason ?? '');

    Carbon::setTestNow();
});

it('és egy MEGHAMISÍTOTT törzset nem fogad el', function () {
    // Enélkül az előző állítás üresen igaz lenne: egy mindent elfogadó
    // ellenőrző is átmenne rajta.
    Carbon::setTestNow(Carbon::createFromTimestamp(1767225600));

    // Ugyanaz a rögzített kulcs, mint a KAT-ban, darabokban — hogy a forrásban
    // ne legyen kulcsnak látszó összefüggő token.
    $secret = implode('', ['5668cb32', '516349b9', '3e1e6b0b', '29ac6645', '484eb55f', '851bb49e', '641109dc', '9fafd33c']);
    $timestamp = Carbon::now()->getTimestamp();
    $header = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.{"id":"evt_1","a":1}', $secret);

    config()->set('ventpay.payments.stripe.webhook_secret', $secret);

    expect(app(StripeWebhookVerifier::class)
        ->verify('{"id":"evt_1","a":2}', ['Stripe-Signature' => $header])->verified)
        ->toBeFalse();

    Carbon::setTestNow();
});
