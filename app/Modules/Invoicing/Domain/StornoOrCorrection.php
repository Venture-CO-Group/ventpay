<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain;

use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * Which document a correction takes (specifikáció 13.3).
 *
 * One place, because the two are legally different statements and the
 * difference is not a matter of degree. A storno says the transaction did not
 * happen; a correction says it happened differently. Choosing between them by
 * eye at each call site is how the same situation ends up documented two ways
 * in one ledger.
 *
 * The rule: a refund of the whole amount is a storno, anything less is a
 * correction, and a fix to the data with no money moving is a correction too —
 * the supply happened, the paper was wrong about it.
 */
final class StornoOrCorrection
{
    public static function forRefund(Money $invoiced, Money $refunded): FiscalDocumentKind
    {
        if ($invoiced->currency->code !== $refunded->currency->code) {
            throw new InvalidArgumentException(
                'A refund and the invoice it corrects are in the same currency, or the comparison means nothing.'
            );
        }

        if ($refunded->amountMinor <= 0) {
            throw new InvalidArgumentException('A refund of nothing needs no document.');
        }

        if ($refunded->amountMinor > $invoiced->amountMinor) {
            // The money rules forbid it outright, and it matters here for a
            // second reason: a naive "greater than or equal" would read an
            // over-refund as a storno and cancel an invoice that was partly
            // legitimate.
            throw new InvalidArgumentException(
                'A refund cannot exceed the invoice it corrects; this one does, and no document describes that.'
            );
        }

        return $refunded->amountMinor === $invoiced->amountMinor
            ? FiscalDocumentKind::Storno
            : FiscalDocumentKind::Correction;
    }

    /**
     * A fix with no money moving — a mistyped name, a wrong tax number.
     *
     * Always a correction. The supply happened; a storno would assert it did
     * not, and the customer would be left holding a cancelled invoice for
     * something they actually bought.
     */
    public static function forDataFix(): FiscalDocumentKind
    {
        return FiscalDocumentKind::Correction;
    }
}
