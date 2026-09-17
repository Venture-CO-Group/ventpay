<?php

declare(strict_types=1);

/**
 * Minden `subscription.*` esemény megmondja, KIRŐL szól.
 *
 * Valódi hibából: az Entitlements gyorsítótár-érvénytelenítése az ügyfél
 * azonosítójára épül, és az események négy kibocsátási helyen nem vitték. A
 * listener csendben visszatért, a lemondott ügyfél pedig a TTL végéig
 * megtartotta a terméket — semmi nem bukott el, mert egy hiányzó mező nem
 * kivétel, hanem egy `if`, ami korábban kilép.
 *
 * Forrásszkennelés, nem futtatás: a hat kibocsátási helyből egy forgatókönyv
 * legfeljebb kettőt jár be, és a többit csak egy ilyen teszt fogja meg.
 */
it('minden előfizetés-esemény payloadja tartalmaz customer_id-t', function () {
    $source = (string) file_get_contents(
        base_path('app/Modules/Subscriptions/Infrastructure/DatabaseSubscriptions.php')
    );

    preg_match_all(
        "/new OutboxEvent\(\s*(?:'(subscription\.[a-z_]+)'|\\\$this->eventNameFor\([^)]*\))\s*,\s*\[(.*?)\]\s*\)/s",
        $source,
        $matches,
        PREG_SET_ORDER
    );

    expect($matches)->not->toBeEmpty();

    $missing = [];

    foreach ($matches as $match) {
        if (! str_contains($match[2], 'customer_id')) {
            $missing[] = $match[1] === '' ? 'eventNameFor(...)' : $match[1];
        }
    }

    expect($missing)->toBe([]);
});
