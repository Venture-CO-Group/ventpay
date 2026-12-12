<?php

declare(strict_types=1);

use App\Modules\Webhooks\Infrastructure\RoutingEventProcessor;

/**
 * A Stripe webhook-végpont pontosan azokra az eseményekre iratkozik fel,
 * amelyeket a ventPay irányít (`RoutingEventProcessor::HANDLED`). Egy
 * kimaradt típus egy fizetés, ami sosem rendeződik; egy fölösleges egy
 * eltárolt, de figyelmen kívül hagyott esemény minden alkalommal.
 */
it('a deploy/stripe-webhook-endpoint.sh eseménylistája = a ventPay által irányított Stripe-típusok', function () {
    $handled = array_keys((new ReflectionClassConstant(RoutingEventProcessor::class, 'HANDLED'))->getValue());
    $stripe = array_values(array_filter($handled, fn (string $type) => ! str_starts_with($type, 'simplepay.') && ! str_starts_with($type, 'elavon.')));

    $script = (string) file_get_contents(base_path('deploy/stripe-webhook-endpoint.sh'));
    preg_match('/^EVENTS=\(\n(.*?)\n\)/ms', $script, $m);
    $subscribed = array_values(array_filter(array_map('trim', explode("\n", $m[1] ?? ''))));

    sort($stripe);
    sort($subscribed);

    expect($subscribed)->not->toBeEmpty()->and($subscribed)->toBe($stripe);
});

/**
 * Connect V3b: a `--connect` végpont az ADR 0012 11. EGYETLEN listájára
 * iratkozik fel, és ebben benne van minden, amire a feldolgozó már lép.
 */
it('a --connect most PONTOSAN a feldolgozott fiók-eseményekre iratkozik fel; a V4-cél = az ADR 0012 11. listája', function () {
    $script = (string) file_get_contents(base_path('deploy/stripe-webhook-endpoint.sh'));
    preg_match('/^CONNECT_EVENTS=\(\n(.*?)\n\)/ms', $script, $now);
    $subscribedNow = array_values(array_filter(array_map('trim', explode("\n", $now[1] ?? ''))));
    $handled = RoutingEventProcessor::connectAccountEvents();
    sort($subscribedNow);
    sort($handled);

    expect($subscribedNow)->toBe($handled);

    preg_match('/^CONNECT_EVENTS_V4=\(\n(.*?)\n\)/ms', $script, $m);
    $subscribed = array_values(array_filter(array_map('trim', explode("\n", $m[1] ?? ''))));

    $adr = (string) file_get_contents(base_path('docs/adr/0012-connect-orchestracio.md'));
    preg_match('/Feliratkozott események.*?:(.*?)\n- A webhook csak trigger/s', $adr, $section);
    preg_match_all('/`([a-z_]+(?:\.[a-z_]+)+)`/', $section[1] ?? '', $listed);
    $decided = array_values(array_unique($listed[1]));

    sort($subscribed);
    sort($decided);

    expect($subscribed)->not->toBeEmpty()
        ->and($subscribed)->toBe($decided)
        ->and(array_diff(RoutingEventProcessor::connectAccountEvents(), $subscribed))->toBe([]);
});
