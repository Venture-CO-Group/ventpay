<?php

declare(strict_types=1);

use App\Modules\Admin\Application\MerchantRefundCeiling;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundView;
use App\Modules\Payments\Domain\MerchantPayment\RefundOrigin;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * Pénzt számoló kód → property-based teszt (CLAUDE.md 8.). A merchant-fizetés
 * admin-oldali visszatéríthető maradéka (Connect V6a): a függő és a sikeres
 * visszatérítés számít, a sikertelen és a megszakított nem; a maradék sosem
 * negatív, a pénznem a fizetésé, és minor egészben bitre egyezik egy
 * egyszerű oracle-lel.
 */
function ceiling_payment(int $minor, Currency $currency): MerchantPaymentView
{
    $zero = Money::zero($currency);

    return new MerchantPaymentView(
        id: 'p', merchantId: 'm', customerId: 'c', purpose: MerchantPaymentPurpose::Balance,
        status: MerchantPaymentStatus::Succeeded, amount: Money::of($minor, $currency), amountRefunded: $zero,
        platformFee: $zero, platformFeeRefunded: $zero, offSession: true, disputed: false, failureCode: null,
        externalRef: null, createdAt: new DateTimeImmutable, succeededAt: new DateTimeImmutable,
    );
}

it('tetszőleges visszatérítés-sorozaton a maradék = max(0, összeg − Σ számító visszatérítés), a fizetés pénznemében', function () {
    mt_srand(20261212);

    $currencies = [new Currency('HUF', 0), new Currency('EUR', 2), new Currency('USD', 2)];
    $statuses = MerchantRefundStatus::cases();

    foreach (range(1, 500) as $case) {
        $currency = $currencies[mt_rand(0, 2)];
        $amount = mt_rand(1, 5_000_000);
        $refunds = [];
        $oracle = $amount;

        for ($i = 0, $n = mt_rand(0, 6); $i < $n; $i++) {
            $status = $statuses[mt_rand(0, count($statuses) - 1)];
            $minor = mt_rand(1, (int) max(1, intdiv($amount, 2)));
            $refunds[] = new MerchantRefundView(
                id: "r{$i}", paymentId: 'p', amount: Money::of($minor, $currency), platformFeeRefunded: Money::zero($currency),
                status: $status, origin: RefundOrigin::Api, reason: null, createdAt: new DateTimeImmutable,
            );

            if ($status === MerchantRefundStatus::Pending || $status === MerchantRefundStatus::Succeeded) {
                $oracle -= $minor;
            }
        }

        $left = MerchantRefundCeiling::of(ceiling_payment($amount, $currency), $refunds);

        expect($left->amountMinor)->toBe(max(0, $oracle), "eset {$case}")
            ->and($left->currency->code)->toBe($currency->code);
    }
});

it('visszatérítés nélkül a teljes összeg; a sikertelen és a megszakított nem fogy', function () {
    $huf = new Currency('HUF', 0);
    $payment = ceiling_payment(30_000, $huf);
    $refund = fn (int $minor, MerchantRefundStatus $s) => new MerchantRefundView(
        id: 'r', paymentId: 'p', amount: Money::of($minor, $huf), platformFeeRefunded: Money::zero($huf),
        status: $s, origin: RefundOrigin::Api, reason: null, createdAt: new DateTimeImmutable,
    );

    expect(MerchantRefundCeiling::of($payment, [])->amountMinor)->toBe(30_000)
        ->and(MerchantRefundCeiling::of($payment, [$refund(10_000, MerchantRefundStatus::Failed), $refund(5_000, MerchantRefundStatus::Canceled)])->amountMinor)->toBe(30_000)
        ->and(MerchantRefundCeiling::of($payment, [$refund(10_000, MerchantRefundStatus::Pending), $refund(5_000, MerchantRefundStatus::Succeeded)])->amountMinor)->toBe(15_000)
        ->and(MerchantRefundCeiling::of($payment, [$refund(40_000, MerchantRefundStatus::Succeeded)])->amountMinor)->toBe(0);
});
