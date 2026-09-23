<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

final readonly class DocumentPage
{
    /**
     * @param  list<DocumentRef>  $documents
     * @param  string|null  $nextCursor  null when this is the last page
     */
    public function __construct(
        public array $documents,
        public ?string $nextCursor = null,
    ) {}
}
