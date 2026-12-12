<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * One page of a guest's chargeable cards at a merchant.
 */
final readonly class MerchantPaymentMethodPage
{
    /**
     * @param  list<MerchantPaymentMethodView>  $methods
     */
    public function __construct(
        public array $methods,
        public ?string $nextCursor,
    ) {}
}
