<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

use App\Modules\Webhooks\Domain\WebhookDeliveryPage;

/**
 * Outbound deliveries of the BOUND tenant and mode, newest first. Read side of
 * `WebhookDeadLetter::resend()` — the screen lists here and replays there.
 */
interface WebhookDeliveryLog
{
    /** `$status`: pending, delivered or dead_lettered; anything else is no filter. */
    public function page(?string $cursor = null, int $limit = 25, ?string $status = null): WebhookDeliveryPage;
}
