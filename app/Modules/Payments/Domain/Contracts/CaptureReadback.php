<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\CaptureReading;
use App\Modules\Platform\Domain\Money\Money;

/**
 * A gateway whose merchant-initiated charges are taken as paid on an issuer's
 * approval, before the money is captured (owner decision, Tamás 2026-11-05,
 * option A) — and which can therefore be asked, later, whether the capture
 * happened. The capture watchdog (`ventpay:check-captures`) is its only
 * caller. A read, never a write.
 */
interface CaptureReadback
{
    /**
     * What became of a charge this gateway reported succeeded: its money taken,
     * still only authorised, or lost (voided, lapsed, declined) — or a
     * contradiction (gone, another amount). Throws GatewayCallFailed when the
     * provider did not answer: the next run asks again.
     */
    public function captureReading(string $reference, Money $expected): CaptureReading;
}
