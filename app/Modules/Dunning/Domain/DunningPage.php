<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

final readonly class DunningPage
{
    /**
     * @param  list<DunningProcess>  $processes
     * @param  string|null  $nextCursor  null when this is the last page
     */
    public function __construct(
        public array $processes,
        public ?string $nextCursor = null,
    ) {}
}
