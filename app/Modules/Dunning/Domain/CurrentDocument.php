<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use App\Modules\Billing\Domain\Documents\DocumentRef;
use Illuminate\Support\Carbon;

/**
 * Whether a document is the subscription's present one — the owner's rule for a
 * lost dispute (HUMAN-QUEUE #105 (c), 2026-10-15): only a dispute on the
 * current period's document takes access away.
 *
 * "Current" is the latest the subscription was billed for. In advance that is
 * the document whose period runs past the current period's start; last month's
 * ends exactly there and is NOT current (A14 review). In arrears the current
 * period has no document yet, so it is the one that just closed: ending at the
 * current period's start and raised after its own end — which is what billing
 * in arrears means.
 */
final class CurrentDocument
{
    public static function is(DocumentRef $document, Carbon $currentPeriodStart): bool
    {
        if ($document->periodEnd->greaterThan($currentPeriodStart)) {
            return true;
        }

        return $document->periodEnd->equalTo($currentPeriodStart)
            && $document->raisedAt !== null
            && $document->raisedAt->greaterThanOrEqualTo($document->periodEnd);
    }
}
