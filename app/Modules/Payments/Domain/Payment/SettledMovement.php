<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Payments\Domain\Gateway\BalanceTransactionType;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * One movement of money as ventPay recorded it.
 *
 * `$amount` is signed: money in is positive, money back out — a refund, a lost
 * dispute — is negative. The sign is not decoration. Summed as absolute values
 * the total disagrees with the provider by exactly twice the refunds, and a
 * month of that looks like a systematic provider error rather than our
 * arithmetic.
 */
final readonly class SettledMovement
{
    public function __construct(
        public string $gatewayReference,
        public BalanceTransactionType $type,
        public Money $amount,
        public Carbon $occurredAt,
    ) {}
}
