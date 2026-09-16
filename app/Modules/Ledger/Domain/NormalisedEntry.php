<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

/**
 * An entry with its forint column filled in, and the citation for it.
 *
 * The rate ids travel with the entry because the money rules require a
 * conversion to record which quotation it used. Without them the forint column
 * is a number somebody computed once, and a question about it a year later has
 * no answer.
 */
final readonly class NormalisedEntry
{
    /**
     * @param  list<string>  $rateIds  empty when nothing was converted
     */
    public function __construct(
        public JournalEntryDraft $entry,
        public array $rateIds = [],
        public ?string $quoteDate = null,
    ) {}
}
