<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use InvalidArgumentException;
use RuntimeException;

/**
 * The Domain refused a credit note before it wrote anything.
 *
 * `BillingDocuments::credit()` validates, then does all of its writing in ONE
 * transaction, so an `InvalidArgumentException` out of it means nothing was
 * done. A bare `InvalidArgumentException` from anywhere else in the action
 * means nothing of the kind — so the credit controller wraps exactly the
 * Domain call in this, and only this releases the day's reservation.
 */
final class CreditRefused extends RuntimeException
{
    public static function by(InvalidArgumentException $e): self
    {
        return new self('The credit note was refused.', 0, $e);
    }
}
