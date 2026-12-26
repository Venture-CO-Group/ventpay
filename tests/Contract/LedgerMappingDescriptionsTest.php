<?php

declare(strict_types=1);

/**
 * The accounting report finds an entry's booking rule by its DESCRIPTION: the
 * journal carries no source-event type (BACKLOG: a `source_event_type` column is
 * the long-term replacement). Until then the descriptions are an interface, and
 * this test is what keeps it one.
 *
 * @return list<array{event: string, description: string, moves_vat: bool}>
 */
function ledger_rule_descriptions(): array
{
    $rules = [];

    /** @var array<string, array<string, array<string, mixed>>> $groups */
    $groups = config('ventpay.ledger.mappings');

    foreach ($groups as $group => $events) {
        foreach ($events as $event => $mapping) {
            $accounts = array_column($mapping['lines'], 'account');

            $rules[] = [
                'event' => $group.'.'.$event,
                'description' => (string) $mapping['description'],
                'moves_vat' => in_array('2100', $accounts, true),
            ];
        }
    }

    return $rules;
}

it('minden könyvelési szabály leírása egyedi', function () {
    $descriptions = array_column(ledger_rule_descriptions(), 'description');

    expect($descriptions)->not->toBeEmpty()
        ->and(array_values(array_diff_assoc($descriptions, array_unique($descriptions))))->toBe([]);
});

it('az ÁFA-számlát mozgató szabályok leírásainak listája befagyasztott', function () {
    $vatMoving = array_values(array_map(
        fn (array $rule): string => $rule['description'],
        array_filter(ledger_rule_descriptions(), fn (array $rule): bool => $rule['moves_vat']),
    ));

    sort($vatMoving);

    // A rename of any of these changes which entries the VAT report recognises: it
    // is a deliberate migration decision (the old descriptions stay in the journal
    // for ever), not a drive-by edit. Change this list only together with that decision.
    $frozen = [
        'Billing document finalised',
        'Billing document voided',
        'Credit note issued',
        'Token package credited',
        'Token package purchased',
        'Token package voided',
        'VAT reversed on an uncollectible receivable',
        'Written-off receivable recovered',
    ];
    sort($frozen);

    expect($vatMoving)->toBe($frozen);
});
