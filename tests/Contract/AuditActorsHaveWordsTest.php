<?php

declare(strict_types=1);

/**
 * Az audit-képernyő minden szereplő-fajtát szóval nevez meg.
 *
 * A money rail B2 hibájának testvére: egy fajta, aminek nincs szava, a
 * képernyőn nyers i18n-kulcsként jelenik meg — `audit.actor.webhook` ott,
 * ahol annak kellene állnia, KI írt. A forrás az `AuditActor` maga: a privát
 * konstruktor miatt minden fajta egy `new self('…'` literál, tehát egy új
 * fajta itt bukik el, nem egy auditornál.
 */
it('mindkét szótár néven nevez MINDEN AuditActor-fajtát', function (string $locale) {
    $actor = (string) file_get_contents(app_path('Modules/Platform/Domain/Audit/AuditActor.php'));

    preg_match_all("/new self\\('([a-z_]+)'/", $actor, $kinds);

    expect($kinds[1])->not->toBeEmpty('Nem találom az AuditActor fajtáit — más alakot kapott a konstruktor.');

    $dictionary = (string) file_get_contents(base_path("resources/js/admin/i18n/{$locale}.ts"));

    preg_match('/\n        actor: \{(.*?)\n        \},/s', $dictionary, $block);

    expect($block)->not->toBeEmpty("Nincs `audit.actor` blokk a {$locale}.ts-ben.");

    preg_match_all('/^\s{12}([a-z_]+):/m', $block[1], $keys);

    $expected = array_values(array_unique($kinds[1]));
    $declared = $keys[1];
    sort($expected);
    sort($declared);

    expect($declared)->toBe($expected, "A {$locale} szótár szereplő-listája elmozdult az AuditActor alól.");
})->with(['en', 'hu']);
