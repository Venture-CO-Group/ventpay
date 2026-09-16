<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain\Contracts;

use App\Modules\Tax\Domain\TaxDecision;

/**
 * Where a decision is written down (specifikáció 11).
 *
 * Separate from the engine on purpose. The engine answers a question and can be
 * asked any number of times — a preview, a quote, a what-if. Recording is the
 * moment the answer becomes what a document says, and the fourteen prohibitions
 * forbid recomputing it afterwards on an open document. Two interfaces make
 * that a boundary somebody has to cross deliberately.
 */
interface TaxDeterminations
{
    /**
     * @param  ?string  $billingDocumentId  the document this decides, when
     *                                      there is one. Null while the
     *                                      decision is taken ahead of a
     *                                      document — a preview, or M3.2 before
     *                                      the Billing wiring in M3.3. The
     *                                      column carries a foreign key, so a
     *                                      non-null value has to name a real
     *                                      document of this tenant.
     * @return string the determination's id, for the document to cite
     */
    public function record(?string $billingDocumentId, TaxDecision $decision): string;
}
