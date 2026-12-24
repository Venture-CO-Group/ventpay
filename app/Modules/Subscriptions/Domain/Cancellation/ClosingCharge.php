<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

/**
 * What the current period still brings after a cancellation at its end (the
 * hosted page's money sentence, review of PR #179): nothing more; the whole
 * period's fee (billing in arrears); or the period's usage (a usage-based
 * price, billed at the end in either timing).
 */
enum ClosingCharge: string
{
    case None = 'none';
    case Period = 'period';
    case Usage = 'usage';
}
