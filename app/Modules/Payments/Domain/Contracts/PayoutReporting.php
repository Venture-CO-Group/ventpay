<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\ExpectedPayout;

/**
 * A gateway that can say when a settled payment is paid out (the
 * `payout_reporting` capability, M7.12).
 *
 * Apart from {@see PaymentGateway} on purpose: a provider with no payout
 * schedule to read implements nothing here, and the screen hides the field
 * instead of estimating it. The capability is declared in `capabilities()`
 * and asked by `ExpectedPayouts` — an adapter that declares it without
 * implementing this, or the other way round, fails
 * `PayoutReportingIsNotALieTest`.
 */
interface PayoutReporting
{
    /**
     * The expected payout day of the payment behind this provider reference,
     * from the provider's schedule, read back from its API. Null whenever the
     * provider could not answer, has no automatic payout for it (a manual
     * schedule) or the payment has not settled there: never a guess, never an
     * exception for a screen's sake.
     */
    public function expectedPayout(string $paymentReference): ?ExpectedPayout;
}
