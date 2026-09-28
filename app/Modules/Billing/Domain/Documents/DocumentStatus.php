<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

/**
 * The billing document's states (specifikáció 10.2).
 *
 * draft ──> open ──> paid
 *   │        │
 *   │        ├──> void
 *   │        ├──> uncollectible
 *   │        └──> credited
 *   └──> void
 */
enum DocumentStatus: string
{
    /** Still being assembled: lines may be added, amounts may move. */
    case Draft = 'draft';

    /** Finalised. The amounts are frozen and the tax is determined. */
    case Open = 'open';

    case Paid = 'paid';

    case Void = 'void';

    /** Given up on after dunning. Still a real document. */
    case Uncollectible = 'uncollectible';

    /**
     * Credit notes took an unpaid document down to nothing owed (HUMAN-QUEUE
     * #65). A paid document credited in full stays `paid`: the money arrived,
     * and the credit made money to give back, not a claim that ended.
     */
    case Credited = 'credited';

    /**
     * Whether the amounts can still move.
     *
     * The freeze is the point of finalising: specifikáció 10.2 says a later
     * change in a tax rate must not reach back into a document that has
     * already been issued.
     */
    public function isMutable(): bool
    {
        return $this === self::Draft;
    }

    public function isTerminal(): bool
    {
        return $this === self::Paid || $this === self::Void || $this === self::Uncollectible || $this === self::Credited;
    }
}
