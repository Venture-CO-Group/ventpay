<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use DateTimeImmutable;

/**
 * A guest's saved card at a merchant, as `/v1` shows it: brand, last four and
 * expiry (2nd prohibition, owner decision 2026-10-14 D1) — never a provider
 * reference.
 */
final readonly class MerchantPaymentMethodView
{
    public function __construct(
        public string $id,
        public string $scope,
        public CardBrand $brand,
        public string $last4,
        public int $expMonth,
        public int $expYear,
        public DateTimeImmutable $mandateRecordedAt,
    ) {}
}
