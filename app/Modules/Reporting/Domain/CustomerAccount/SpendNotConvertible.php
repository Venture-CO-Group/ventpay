<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\CustomerAccount;

use RuntimeException;

/**
 * A billed amount has no usable MNB quotation for its day. The whole answer
 * is refused rather than given without it: a total that is quietly smaller
 * than what the customer paid is the number somebody would act on.
 */
final class SpendNotConvertible extends RuntimeException
{
    public static function currency(string $code): self
    {
        return new self("A billed amount in {$code} could not be converted to HUF.");
    }
}
