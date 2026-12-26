<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain\Contracts;

use App\Modules\Tax\Domain\RecordedDetermination;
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

    /**
     * What was decided for a document, for a module that has to print it.
     *
     * Reading, not deciding — and separate from the engine for the same
     * reason `record()` is: the answer a document carries was fixed when it
     * was finalised, and asking the engine again could give a different one.
     *
     * Invoicing needs it because the provider's schema makes the VAT RATE a
     * required element on every line, and refuses to derive anything itself.
     * Deriving the rate from the amounts instead would be arithmetic standing
     * in for a decision, and would have no answer at all for a zero-rated
     * supply, where the rate is a legal basis and not a number.
     *
     * @return RecordedDetermination|null null when nothing was recorded for
     *                                    this document
     */
    public function forDocument(string $billingDocumentId): ?RecordedDetermination;

    /**
     * The determinations of many documents in ONE query — for a report over a
     * period, which would otherwise ask once per document.
     *
     * Documents with none recorded are simply absent from the answer, and so
     * is anything that is not a document id.
     *
     * @param  list<string>  $billingDocumentIds
     * @return array<string, RecordedDetermination> keyed by billing document id
     */
    public function forDocuments(array $billingDocumentIds): array;
}
