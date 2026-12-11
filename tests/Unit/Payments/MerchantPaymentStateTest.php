<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;

/**
 * A merchant-fizetés állapotgépe (ADR 0012, OpenAPI-tervezet `MerchantPayment.status`):
 * a 12.2 mintája, kiegészítve a visszatérítési és a lejárati állapottal. A
 * visszatérítési állapotokba csak a visszatérítés rögzítése visz, közvetlen
 * állapotváltás nem.
 */
it('a fizetés állapotai pontosan a tervezet listája', function () {
    expect(array_map(fn (MerchantPaymentStatus $s): string => $s->value, MerchantPaymentStatus::cases()))->toBe([
        'requires_payment_method', 'requires_action', 'processing', 'succeeded',
        'partially_refunded', 'refunded', 'failed', 'canceled', 'expired',
    ]);
});

it('a megengedett állapotváltások', function (MerchantPaymentStatus $from, MerchantPaymentStatus $to, bool $allowed) {
    expect($from->canMoveTo($to))->toBe($allowed);
})->with([
    [MerchantPaymentStatus::RequiresPaymentMethod, MerchantPaymentStatus::Processing, true],
    [MerchantPaymentStatus::RequiresPaymentMethod, MerchantPaymentStatus::Succeeded, true],
    [MerchantPaymentStatus::RequiresPaymentMethod, MerchantPaymentStatus::Expired, true],
    [MerchantPaymentStatus::RequiresAction, MerchantPaymentStatus::Succeeded, true],
    [MerchantPaymentStatus::RequiresAction, MerchantPaymentStatus::RequiresPaymentMethod, true],
    [MerchantPaymentStatus::Processing, MerchantPaymentStatus::Failed, true],
    [MerchantPaymentStatus::Processing, MerchantPaymentStatus::Expired, false],
    // A beérkezett pénz állapotváltással nem tűnik el; csak visszatérítéssel.
    [MerchantPaymentStatus::Succeeded, MerchantPaymentStatus::Failed, false],
    [MerchantPaymentStatus::Succeeded, MerchantPaymentStatus::Canceled, false],
    // A visszatérítési állapotba nem lehet „átállni".
    [MerchantPaymentStatus::Succeeded, MerchantPaymentStatus::Refunded, false],
    [MerchantPaymentStatus::Succeeded, MerchantPaymentStatus::PartiallyRefunded, false],
    [MerchantPaymentStatus::Failed, MerchantPaymentStatus::Succeeded, false],
    [MerchantPaymentStatus::Expired, MerchantPaymentStatus::Processing, false],
    [MerchantPaymentStatus::Refunded, MerchantPaymentStatus::Succeeded, false],
]);

it('visszatéríteni csak beérkezett pénzt lehet; a teljesen visszatérített nem végleges (egy visszajött visszatérítés visszanyitja)', function () {
    $refundable = array_values(array_filter(
        MerchantPaymentStatus::cases(),
        fn (MerchantPaymentStatus $s): bool => $s->isRefundable(),
    ));

    expect($refundable)->toBe([MerchantPaymentStatus::Succeeded, MerchantPaymentStatus::PartiallyRefunded])
        ->and(MerchantPaymentStatus::Refunded->isFinal())->toBeFalse()
        ->and(MerchantPaymentStatus::Expired->isFinal())->toBeTrue()
        ->and(MerchantPaymentStatus::Succeeded->isFinal())->toBeFalse()
        ->and(MerchantPaymentStatus::Processing->isFinal())->toBeFalse();
});

it('a vita: needs_response → under_review → won | lost, a lezárt végleges', function () {
    expect(MerchantDisputeStatus::NeedsResponse->canMoveTo(MerchantDisputeStatus::UnderReview))->toBeTrue()
        ->and(MerchantDisputeStatus::NeedsResponse->canMoveTo(MerchantDisputeStatus::Lost))->toBeTrue()
        ->and(MerchantDisputeStatus::UnderReview->canMoveTo(MerchantDisputeStatus::Won))->toBeTrue()
        ->and(MerchantDisputeStatus::UnderReview->canMoveTo(MerchantDisputeStatus::NeedsResponse))->toBeFalse()
        ->and(MerchantDisputeStatus::Won->canMoveTo(MerchantDisputeStatus::Lost))->toBeFalse()
        ->and(MerchantDisputeStatus::Lost->canMoveTo(MerchantDisputeStatus::Won))->toBeFalse()
        ->and(MerchantDisputeStatus::Lost->isClosed())->toBeTrue();
});

it('a visszatérítés: pending → succeeded | failed | canceled; a sikeres még visszajöhet (failed), más nem', function () {
    expect(MerchantRefundStatus::Pending->canMoveTo(MerchantRefundStatus::Succeeded))->toBeTrue()
        ->and(MerchantRefundStatus::Succeeded->canMoveTo(MerchantRefundStatus::Failed))->toBeTrue()
        ->and(MerchantRefundStatus::Succeeded->canMoveTo(MerchantRefundStatus::Pending))->toBeFalse()
        ->and(MerchantRefundStatus::Failed->canMoveTo(MerchantRefundStatus::Succeeded))->toBeFalse()
        ->and(MerchantRefundStatus::Canceled->canMoveTo(MerchantRefundStatus::Succeeded))->toBeFalse();
});
