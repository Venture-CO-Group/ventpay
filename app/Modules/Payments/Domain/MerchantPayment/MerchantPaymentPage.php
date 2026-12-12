<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

final readonly class MerchantPaymentPage
{
    /**
     * @param  list<MerchantPaymentView>  $payments
     */
    public function __construct(
        public array $payments,
        public ?string $nextCursor,
    ) {}
}
