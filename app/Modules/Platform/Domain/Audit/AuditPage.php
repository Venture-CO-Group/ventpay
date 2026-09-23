<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Audit;

final readonly class AuditPage
{
    /**
     * @param  list<AuditEntry>  $entries  newest first
     * @param  string|null  $nextCursor  null when this is the oldest page
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor = null,
    ) {}
}
