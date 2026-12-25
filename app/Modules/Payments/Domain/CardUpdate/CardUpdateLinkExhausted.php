<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\CardUpdate;

use RuntimeException;

/**
 * The link has opened as many provider pages as it may
 * (`ventpay.payments.card_update.max_checkouts`): final for this link — the
 * customer asks for a new one.
 */
final class CardUpdateLinkExhausted extends RuntimeException
{
    public static function make(): self
    {
        return new self('This card update link has opened as many card pages as it may.');
    }
}
