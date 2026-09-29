<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\FeeEvent;

/**
 * HUMAN-QUEUE #96 (c), PR #91 review (B3): `psp_fee.observed` and
 * `dispute.fee_charged` need a DETERMINISTIC id, the same reason
 * `VoidEvent`/`FinalizedEvent` already have one — the ledger's own
 * idempotency is keyed on `source_event_id`, and `outbox_events` is pruned
 * (`ventpay.retention.outbox_days`) long before a dispute (which can run
 * 60-75 days) stops generating webhooks. A random id survives only as long
 * as the row does; a deterministic one survives forever, because it is the
 * same value whether this is the first time the fee was observed or the
 * fifth outbox row a re-sync ever created for it.
 */
it('ugyanarra a bérlőre és objektumra mindig ugyanazt az id-t adja', function () {
    $first = FeeEvent::idFor(FeeEvent::PSP_FEE_OBSERVED, 'tenant-1', 'payment-1');
    $second = FeeEvent::idFor(FeeEvent::PSP_FEE_OBSERVED, 'tenant-1', 'payment-1');

    expect($first)->toBe($second);
});

it('más objektumra más id-t ad, ugyanazon a bérlőn és eseménynéven belül is', function () {
    expect(FeeEvent::idFor(FeeEvent::PSP_FEE_OBSERVED, 'tenant-1', 'payment-1'))
        ->not->toBe(FeeEvent::idFor(FeeEvent::PSP_FEE_OBSERVED, 'tenant-1', 'payment-2'));
});

it('más bérlőre más id-t ad, ugyanarra az objektum-azonosítóra is', function () {
    // Payment/dispute id-k amúgy is UUID-k, tehát bérlők között gyakorlatilag
    // nem ütköznének — de az id-nek AKKOR IS a bérlőtől kell függenie.
    expect(FeeEvent::idFor(FeeEvent::PSP_FEE_OBSERVED, 'tenant-1', 'payment-1'))
        ->not->toBe(FeeEvent::idFor(FeeEvent::PSP_FEE_OBSERVED, 'tenant-2', 'payment-1'));
});

it('a két eseménynév külön névteret használ — egy fizetés és egy vita id-je soha nem ütközik', function () {
    expect(FeeEvent::idFor(FeeEvent::PSP_FEE_OBSERVED, 'tenant-1', 'same-id'))
        ->not->toBe(FeeEvent::idFor(FeeEvent::DISPUTE_FEE_CHARGED, 'tenant-1', 'same-id'));
});

it('mindig érvényes UUID-t ad', function () {
    expect(FeeEvent::idFor(FeeEvent::PSP_FEE_OBSERVED, 'tenant-1', 'payment-1'))
        ->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/');
});
