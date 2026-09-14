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
     * @return string the determination's id, for the document to cite
     */
    public function record(string $billingDocumentId, TaxDecision $decision): string;
}
