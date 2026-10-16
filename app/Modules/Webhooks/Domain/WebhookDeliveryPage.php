<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

final readonly class WebhookDeliveryPage
{
    /** @param  list<WebhookDeliveryLine>  $lines */
    public function __construct(public array $lines, public ?string $nextCursor) {}
}
