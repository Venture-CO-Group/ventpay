<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

final readonly class ApiRequestLogPage
{
    /** @param  list<ApiRequestLine>  $lines */
    public function __construct(public array $lines, public ?string $nextCursor) {}
}
