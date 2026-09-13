<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Problem\Unprocessable;
use RuntimeException;

/**
 * More would be given back than was ever taken.
 *
 * Measured against the sum of what has already been refunded, not against the
 * payment alone: three refunds that each fit inside the payment can add up to
 * twice it, and the provider will happily send all three.
 */
final class RefundTooLarge extends RuntimeException implements Unprocessable
{
    private function __construct(
        string $message,
        private readonly int $requestedMinor,
        private readonly int $refundableMinor,
        private readonly string $currency,
    ) {
        parent::__construct($message);
    }

    public static function of(Money $requested, Money $alreadyRefunded, Money $payment): self
    {
        $remaining = $payment->amountMinor - $alreadyRefunded->amountMinor;

        return new self(
            "A refund of {$requested->amountMinor} {$requested->currency->code} leaves only "
            ."{$remaining} refundable on a payment of {$payment->amountMinor}. "
            .'Money that was never taken cannot be given back.',
            $requested->amountMinor,
            $remaining,
            $payment->currency->code,
        );
    }

    public function problemType(): string
    {
        return 'refund-too-large';
    }

    /**
     * Amounts, not a message. The caller needs to know how much is still
     * refundable to ask for a smaller one; the sentence is the renderer's.
     *
     * @return array<string, scalar|null>
     */
    public function problemParameters(): array
    {
        return [
            'requested_minor' => $this->requestedMinor,
            'refundable_minor' => $this->refundableMinor,
            'currency' => $this->currency,
        ];
    }
}
