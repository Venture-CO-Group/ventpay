<?php

declare(strict_types=1);

use App\Modules\Webhooks\Domain\PublishedPayload;
use Illuminate\Support\Facades\Config;

/**
 * Amit egy publikált esemény VISZ, az a szerződés része.
 *
 * A `PublishedPayload` deny-listája a prózát fogja meg, és a gyengesége
 * kimondott: ami nincs a listán, az kimegy. A valódi kockázat viszont nem a
 * következő prózamező, hanem a következő ADATMEZŐ — ha egy kibocsátó holnap
 * `customer_email`-t vagy `ip`-t tesz egy publikált esemény payloadjába, az
 * szó nélkül elhagyja a rendszert.
 *
 * Ezért a mezőnevek eseményenként RÖGZÍTVE vannak, aranyminta-szerűen. Egy új
 * mező nem hiba — de döntés, és ez a teszt kényszeríti ki, hogy valaki
 * meghozza.
 *
 * @var array<string, list<string>>
 */
const PUBLISHED_FIELDS = [
    'subscription.created' => ['subscription_id', 'customer_id', 'state', 'plan_version_id'],
    'subscription.changed' => ['subscription_id', 'customer_id', 'state', 'plan_version_id'],
    'subscription.canceled' => ['subscription_id', 'customer_id', 'state', 'plan_version_id'],
    'entitlement.changed' => ['customer_id', 'etag'],
    'billing_document.finalized' => ['billing_document_id', 'subscription_id', 'customer_id', 'total_minor', 'currency'],
    'billing_document.paid' => ['billing_document_id', 'subscription_id', 'customer_id', 'total_minor', 'currency'],
    'billing_document.voided' => ['billing_document_id', 'subscription_id', 'reason', 'total_minor', 'currency'],
    // A helyesbítő: a fogyasztó appnak tudnia kell, hogy egy bizonylatból
    // levettek. A KÉT ELLENSZÁMLA összegei NINCSENEK itt — azok könyvelési
    // belsőségek (mi engedünk el követelést és mit adunk vissza), a
    // fogyasztót a `total_minor` és a maradék érdekli.
    'billing_document.credited' => ['billing_document_id', 'subscription_id', 'customer_id', 'reason', 'total_minor', 'tax_minor', 'currency'],
    'payment.succeeded' => ['payment_id', 'billing_document_id', 'customer_id', 'amount_minor', 'currency'],
    'payment.failed' => ['payment_id', 'billing_document_id', 'customer_id', 'failure_code'],
    'payment.refunded' => ['payment_id', 'refund_id', 'amount_minor', 'currency'],
    'payment.requires_action' => ['payment_id', 'billing_document_id', 'customer_id'],
    'dispute.opened' => ['dispute_id', 'payment_id', 'amount_minor', 'currency'],
    'dispute.lost' => ['dispute_id', 'payment_id', 'amount_minor', 'currency'],
    'dispute.won' => ['dispute_id', 'payment_id', 'amount_minor', 'currency'],
    'token.balance_low' => ['wallet_id', 'customer_id', 'balance', 'threshold'],
    'token_wallet.credited' => ['wallet_id', 'customer_id', 'tokens', 'reference'],
    'token_wallet.debited' => ['wallet_id', 'customer_id', 'tokens', 'consumption_key'],
    'token_wallet.expired' => ['wallet_id', 'customer_id', 'tokens', 'lot_id'],
    'dunning.started' => ['dunning_process_id', 'billing_document_id', 'customer_id', 'failure_code'],
    'dunning.recovered' => ['dunning_process_id', 'billing_document_id', 'customer_id', 'reason'],
    'dunning.exhausted' => ['dunning_process_id', 'billing_document_id', 'customer_id', 'reason'],
    'dunning.customer_action_required' => ['dunning_process_id', 'billing_document_id', 'customer_id'],
];

it('minden publikálható eseménynek van rögzített mezőlistája', function () {
    /** @var list<string> $deliverable */
    $deliverable = Config::get('ventpay.webhooks.deliverable', []);

    $undocumented = array_values(array_diff($deliverable, array_keys(PUBLISHED_FIELDS)));

    expect($undocumented)->toBe([], implode("\n", [
        'Publikálható esemény rögzített mezőlista nélkül: '.implode(', ', $undocumented),
        'Ami egy publikált esemény payloadjában van, az a SZERZŐDÉS része — és a',
        'kockázat nem a következő prózamező, hanem a következő adatmező.',
    ]));
});

it('a lista nem hivatkozik nem publikálható eseményre', function () {
    /** @var list<string> $deliverable */
    $deliverable = Config::get('ventpay.webhooks.deliverable', []);

    $stale = array_values(array_diff(array_keys(PUBLISHED_FIELDS), $deliverable));

    expect($stale)->toBe([], 'Rögzített mezőlista olyan eseményre, ami nem megy ki: '.implode(', ', $stale));
});

it('a PRÓZAMEZŐK ki vannak véve a publikált alakból', function () {
    // A listán szereplő `reason` mezők szándékosan ott vannak: a payload
    // hordozza őket, a publikált alak viszont `[not published]`-ként adja ki.
    $published = (new PublishedPayload)->of([
        'billing_document_id' => 'doc-1',
        'reason' => 'amit egy ember beírt',
        'total_minor' => 1_000,
    ]);

    expect($published['reason'])->toBe(PublishedPayload::REDACTED)
        ->and($published['total_minor'])->toBe(1_000);
});
