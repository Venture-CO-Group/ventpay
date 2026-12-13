<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use RuntimeException;

/**
 * The card is not one the guest may use here: another guest's, detached, saved
 * without a mandate, at another provider, or none at all — one answer for all
 * of them, so a token page is no oracle for who owns which card.
 */
final class PlatformCardNotOffered extends RuntimeException
{
    public static function make(): self
    {
        return new self('That card is not available for this payment.');
    }
}
