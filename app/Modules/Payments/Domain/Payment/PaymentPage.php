<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

final readonly class PaymentPage
{
    /**
     * @param  list<PaymentRef>  $payments
     * @param  string|null  $nextCursor  null when this is the last page
     */
    public function __construct(
        public array $payments,
        public ?string $nextCursor = null,
    ) {}
}
