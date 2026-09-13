<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The provider refused to cancel, and the payment is still live there.
 *
 * A conflict rather than a server error: nothing is broken, the payment simply
 * cannot be abandoned right now. The document stays held on purpose — freeing
 * it while a challenge the customer can still finish is live is how an invoice
 * gets paid twice.
 */
final class GatewayWouldNotCancel extends RuntimeException implements Conflict
{
    public function __construct(string $paymentId, string $because)
    {
        parent::__construct(
            "The gateway would not cancel payment {$paymentId} ({$because}). The document stays held "
            .'rather than being freed while a live intent could still be completed.'
        );
    }

    public function problemType(): string
    {
        return 'gateway-would-not-cancel';
    }
}
