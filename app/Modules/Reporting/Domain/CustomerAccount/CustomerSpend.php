<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\CustomerAccount;

/**
 * What one customer was billed, month by month, in forint.
 */
final readonly class CustomerSpend
{
    /**
     * @param  array<string, int>  $months  `YYYY-MM` => forint, oldest first, every month present
     */
    public function __construct(
        /** Where the exchange rates come from (`ventpay.fx.provider`): `mnb` in production. */
        public string $fxSource,
        public array $months,
    ) {}
}
