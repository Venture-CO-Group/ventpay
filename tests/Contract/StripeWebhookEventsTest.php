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
