<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

final readonly class GatewayEventPage
{
    /** @param  list<GatewayEventLine>  $lines */
    public function __construct(public array $lines, public ?string $nextCursor) {}
}
