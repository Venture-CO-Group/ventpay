<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Billing\Domain\Proration\ProrationLineKind;

/**
 * The line types of specifikáció 10.3.
 */
enum LineKind: string
{
    /** The recurring fee for the period. */
    case Subscription = 'subscription';

    case ProrationCredit = 'proration_credit';

    case ProrationDebit = 'proration_debit';

    /** A metered aggregate, which arrives with metering. */
    case Usage = 'usage';

    case OneTime = 'one_time';

    /** Negative, and its own line rather than a changed unit price. */
    case Discount = 'discount';

    /** A one-off token package — a single-purpose voucher (M6.4b). */
    case TokenPackage = 'token_package';

    public static function fromProration(ProrationLineKind $kind): self
    {
        return match ($kind) {
            ProrationLineKind::Credit => self::ProrationCredit,
            ProrationLineKind::Debit => self::ProrationDebit,
        };
    }
}
